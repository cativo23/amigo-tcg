<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Support\Cast;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use LogicException;

/**
 * Holds a job until a slot in a named rate limiter is free, instead of
 * releasing it. Laravel's RateLimited releases a job when the bucket is full;
 * with thousands queued, the worker then picks up the next job and releases
 * that one too, so the workers spend the night taking jobs and putting them
 * back while real throughput stays at the limit. Here the worker sleeps and
 * polls instead, so each job is picked up about once.
 *
 * The slot is taken with RateLimiter::hit(), whose returned count comes from
 * an atomic INCRBY on Redis, so two workers do not both take the last slot of
 * a window. RateLimiter::increment() has one rare race left: two hits landing
 * as a window opens can reset the count and admit one extra job. A poll that
 * finds the bucket full still adds to the count; that only lasts until the
 * window expires, because the window's length is set by its first hit.
 *
 * The wait is capped (10 s by default) because it counts against the job's
 * timeout and holds up a horizon stop during a deploy. A job still blocked
 * then is released for the bucket's remaining time plus one second.
 *
 * The limit counts jobs that pass through this middleware, not every request
 * the app sends to the limited service.
 */
final class WaitForRateLimit
{
    public function __construct(
        public readonly string $limiterName,
        public readonly int $maxWaitSeconds = 10,
        public readonly int $pollMilliseconds = 100,
    ) {}

    /**
     * @param  mixed  $job  a queued job using InteractsWithQueue, as Laravel's own RateLimited takes it
     */
    public function handle(mixed $job, Closure $next): mixed
    {
        $limiter = RateLimiter::limiter($this->limiterName);

        if ($limiter === null) {
            return $next($job);
        }

        $limits = Arr::wrap($limiter($job));

        if (count($limits) !== 1) {
            throw new LogicException("Rate limiter [{$this->limiterName}] must return exactly one limit.");
        }

        $limit = Arr::first($limits);

        if (! $limit instanceof Limit) {
            throw new LogicException("Rate limiter [{$this->limiterName}] must return a Limit.");
        }

        if ($limit instanceof Unlimited) {
            return $next($job);
        }

        $key = md5($this->limiterName.Cast::string($limit->key));
        $giveUpAt = Carbon::now()->addSeconds($this->maxWaitSeconds);

        while (RateLimiter::hit($key, $limit->decaySeconds) > $limit->maxAttempts) {
            if (Carbon::now()->greaterThanOrEqualTo($giveUpAt)) {
                if (! is_object($job) || ! method_exists($job, 'release')) {
                    throw new LogicException("Rate limiter [{$this->limiterName}] was given a job that cannot be released.");
                }

                $job->release(RateLimiter::availableIn($key) + 1);

                return null;
            }

            Sleep::for($this->pollMilliseconds)->milliseconds();
        }

        return $next($job);
    }
}
