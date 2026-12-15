<?php

declare(strict_types=1);

use App\Jobs\Middleware\WaitForRateLimit;
use App\Jobs\SyncCardPricingJob;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    Carbon::setTestNow('2026-12-15 00:00:00');

    RateLimiter::for('test-wait', fn () => Limit::perSecond(2));
    RateLimiter::for('test-wait-minute', fn () => Limit::perMinute(1));
});

function waitingJob(): SyncCardPricingJob
{
    return (new SyncCardPricingJob('me05-116'))->withFakeQueueInteractions();
}

test('admits jobs up to the limit without sleeping', function () {
    $ran = 0;
    $middleware = new WaitForRateLimit('test-wait');

    $middleware->handle(waitingJob(), function () use (&$ran) {
        $ran++;
    });
    $middleware->handle(waitingJob(), function () use (&$ran) {
        $ran++;
    });

    expect($ran)->toBe(2);
    // Each admitted job used up a slot, so a third one would have to wait.
    expect(RateLimiter::attempts(md5('test-wait')))->toBe(2);
    Sleep::assertNeverSlept();
});

test('a job over the limit waits for the next window instead of being released', function () {
    // Another worker already took both of this second's slots.
    RateLimiter::hit(md5('test-wait'), 1);
    RateLimiter::hit(md5('test-wait'), 1);

    $job = waitingJob();
    $ran = false;

    (new WaitForRateLimit('test-wait'))->handle($job, function () use (&$ran) {
        $ran = true;
    });

    expect($ran)->toBeTrue();
    $job->assertNotReleased();
    // The window lasts one second from its first hit; ten 100 ms polls reach it.
    Sleep::assertSleptTimes(10);
});

test('a job still blocked after the maximum wait is released with the bucket\'s remaining time', function () {
    RateLimiter::hit(md5('test-wait-minute'), 60);

    $job = waitingJob();
    $ran = false;

    (new WaitForRateLimit('test-wait-minute'))->handle($job, function () use (&$ran) {
        $ran = true;
    });

    expect($ran)->toBeFalse();
    // 60 s window, 10 s spent waiting, plus one second of margin.
    $job->assertReleased(delay: 51);
    // It gives up once 10 s have passed: 100 polls of 100 ms, not one more.
    Sleep::assertSleptTimes(100);
});

test('an undefined or unlimited limiter lets the job straight through', function () {
    RateLimiter::for('test-unlimited', fn () => Limit::none());
    $ran = 0;

    (new WaitForRateLimit('no-such-limiter'))->handle(waitingJob(), function () use (&$ran) {
        $ran++;
    });
    (new WaitForRateLimit('test-unlimited'))->handle(waitingJob(), function () use (&$ran) {
        $ran++;
    });

    expect($ran)->toBe(2);
    Sleep::assertNeverSlept();
});

test('a limiter that returns something other than a limit is refused', function () {
    RateLimiter::for('test-not-a-limit', fn () => 'per-second');

    (new WaitForRateLimit('test-not-a-limit'))->handle(waitingJob(), fn () => null);
})->throws(LogicException::class);

test('a limiter that returns several limits is refused', function () {
    RateLimiter::for('test-multi', fn () => [Limit::perSecond(1), Limit::perMinute(10)]);

    (new WaitForRateLimit('test-multi'))->handle(waitingJob(), fn () => null);
})->throws(LogicException::class);
