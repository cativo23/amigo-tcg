<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Middleware\WaitForRateLimit;
use App\Modules\Catalog\Exceptions\CardNotFoundException;
use App\Modules\Catalog\Exceptions\CatalogIdentityMismatchException;
use App\Modules\Catalog\Exceptions\DuplicateCardNumberException;
use App\Modules\Catalog\Exceptions\InvalidTcgdexIdException;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Exceptions\SetNotFoundException;
use App\Modules\Catalog\Services\CatalogSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SyncCardPricingJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * $tries is effectively superseded by retryUntil() below (Laravel
     * checks retryUntil() first when both are defined) — kept only as
     * documentation of intent for a genuine transient tcgdex failure. Do
     * NOT rely on this number alone: see retryUntil()'s docblock for why.
     */
    public int $tries = 3;

    public function __construct(public readonly string $tcgdexCardId) {}

    /**
     * One pending sync per card: a dispatch while the same card is still
     * queued or running is skipped, whichever path dispatched it. The work
     * is identical (re-read the card and its prices), so a skipped dispatch
     * loses nothing, and an import retry cannot double up on cards still
     * waiting from the first wave.
     */
    public function uniqueId(): string
    {
        return $this->tcgdexCardId;
    }

    /**
     * A ceiling on the lock, not its length (it is released when the job
     * finishes or fails). Longer than retryUntil() so a card still inside
     * its retry window stays locked, and short enough that the next daily
     * refresh is never blocked by a lock a lost worker left behind.
     */
    public function uniqueFor(): int
    {
        return 4 * 3600;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60]; // seconds
    }

    /**
     * Laravel increments a job's attempt count the instant a worker takes it
     * off the queue, before any middleware runs, so every release consumes
     * one of $tries=3 even when handle() never reached tcgdex. A worker
     * waits in place for its rate-limit slot (WaitForRateLimit), but the
     * wait is capped and a job still blocked after it is released, as is
     * one retryLater() puts back after a 5xx, 429 or connection failure.
     * retryUntil() is a wall-clock deadline that supersedes $tries-based
     * exhaustion, so those releases alone can never fail the job. The
     * deadline is fixed at dispatch time, so the whole nightly
     * catalog:refresh-prices fan-out shares one expiry; the drain runs at
     * the 2-a-second limit at best and longer when a set import or a tcgdex
     * outage holds it up. 3 hours covers that and catalog growth.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(3);
    }

    /**
     * The worker waits for a slot in the tcgdex limiter instead of releasing
     * the job, so a queue of thousands is taken about once per job rather
     * than cycled through until a slot happens to be free. The 'imports'
     * queue has its own, smaller budget (AppServiceProvider) so a large
     * set-import backlog can never use up the whole limit; 'default' and
     * 'refresh' (the nightly catalog:refresh-prices) share the other one.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new WaitForRateLimit($this->queue === 'imports' ? 'tcgdex-imports' : 'tcgdex-default')];
    }

    public function handle(CatalogSyncService $syncService): void
    {
        try {
            $syncService->syncCard($this->tcgdexCardId);
        } catch (CardNotFoundException|SetNotFoundException|InvalidTcgdexIdException|MalformedCatalogResponseException|CatalogIdentityMismatchException|DuplicateCardNumberException $e) {
            // Not transient — every one of these means something about
            // this specific ID or tcgdex's response shape is wrong, not
            // that the request merely failed to go through. Retrying the
            // exact same ID 3 times would never fix a card that's gone,
            // an ID that never had a valid shape, a set mismatch, or a
            // response tcgdex sends the same way every time. Log and let
            // this ONE card's failure end here; the day's other jobs are
            // unaffected (each SyncCardPricingJob is independent).
            Log::warning('SyncCardPricingJob: card sync failed permanently, not retrying', [
                'tcgdex_card_id' => $this->tcgdexCardId,
                'reason' => $e->getMessage(),
            ]);
        } catch (ConnectionException $e) {
            $this->retryLater(null, $e);
        } catch (RequestException $e) {
            // tcgdex's load balancer answers 503 "no available server"
            // for a few seconds on some nights, and the next attempt
            // succeeds. Released rather than rethrown: the worker reports
            // a rethrown exception on every attempt, so each blip became
            // an error report. Any other client error is still rethrown —
            // the queue then retries it until retryUntil() as well,
            // reporting each attempt.
            if (! $e->response->serverError() && $e->response->status() !== 429) {
                throw $e;
            }

            $this->retryLater($e->response->status(), $e);
        }
    }

    /**
     * Called when the job is failed — usually because retryUntil() passed
     * before the card synced, which the worker also reports. The reason is
     * then the framework's generic "attempted too many times"; the last
     * tcgdex error is in the retry warnings logged before it. A job that
     * only ever ran out its rate-limit wait never reached tcgdex and leaves
     * no warning.
     */
    public function failed(?Throwable $e): void
    {
        Log::error('SyncCardPricingJob: card did not sync before the job failed', [
            'tcgdex_card_id' => $this->tcgdexCardId,
            'reason' => $e?->getMessage(),
        ]);
    }

    /**
     * A warning, not a report: it goes to the log, so a long outage or a
     * run of 429s still leaves a trace without one error report per
     * attempt. queue_attempt counts trips through the queue, including
     * releases after a capped rate-limit wait, not calls to tcgdex.
     */
    private function retryLater(?int $status, Throwable $e): void
    {
        $delays = $this->backoff();
        $delay = $delays[min($this->attempts(), count($delays)) - 1];

        Log::warning('SyncCardPricingJob: tcgdex unavailable, retrying', [
            'tcgdex_card_id' => $this->tcgdexCardId,
            'status' => $status,
            'queue_attempt' => $this->attempts(),
            'retry_in_seconds' => $delay,
            'reason' => $e->getMessage(),
        ]);

        $this->release($delay);
    }
}
