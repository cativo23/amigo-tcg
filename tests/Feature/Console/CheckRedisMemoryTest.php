<?php

declare(strict_types=1);

use App\Support\RedisMemory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Stands in for the real Redis: what INFO reports and how many cache keys
 * match each pattern.
 */
final class FakeRedisMemory implements RedisMemory
{
    /** @var list<string> */
    public array $counted = [];

    /**
     * @param  array<string, int>  $keyCounts
     */
    public function __construct(
        public int $max = 96 * 1024 * 1024,
        public string $policy = 'volatile-lru',
        public int $evicted = 0,
        public int $used = 40 * 1024 * 1024,
        public array $keyCounts = [],
    ) {}

    public function stats(): array
    {
        return ['used' => $this->used, 'max' => $this->max, 'policy' => $this->policy, 'evicted' => $this->evicted];
    }

    public function countCacheKeys(string $pattern): int
    {
        $this->counted[] = $pattern;

        return $this->keyCounts[$pattern] ?? 0;
    }
}

beforeEach(function () {
    config(['services.discord.alert_webhook_url' => 'https://discord.com/api/webhooks/test']);
    Http::fake();
});

function fakeRedis(FakeRedisMemory $fake): FakeRedisMemory
{
    app()->instance(RedisMemory::class, $fake);

    return $fake;
}

function tcgcsvRunsToday(int ...$kept): void
{
    Cache::put('tcgcsv:shadow:'.now()->toDateString(), array_map(fn (int $k) => ['fallback_kept' => $k], $kept), now()->addDays(30));
}

test('sends nothing when redis is capped, evicting slowly and holding every fallback price', function () {
    Cache::forever('redis-check:evicted_keys', 1_000);
    fakeRedis(new FakeRedisMemory(evicted: 2_500, keyCounts: ['tcgcsv:fallback:*' => 9_510]));
    tcgcsvRunsToday(9_510);

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertNothingSent();
});

test('alerts when redis runs with no memory cap', function () {
    fakeRedis(new FakeRedisMemory(max: 0, policy: 'noeviction'));

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertSent(fn ($request) => str_contains($request['content'], 'no memory cap'));
});

test('alerts when redis evicts by any policy other than volatile-lru', function () {
    // allkeys-lru would evict the queue and the forever keys too.
    fakeRedis(new FakeRedisMemory(policy: 'allkeys-lru'));

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertSent(fn ($request) => str_contains($request['content'], 'allkeys-lru'));
});

test('alerts when evictions since the last check outrun idle guest sessions', function () {
    Cache::forever('redis-check:evicted_keys', 1_000);
    fakeRedis(new FakeRedisMemory(evicted: 6_000));

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertSent(fn ($request) => str_contains($request['content'], 'evicted 5000 keys'));
});

test('records the eviction count for the next check without alerting on the first one', function () {
    fakeRedis(new FakeRedisMemory(evicted: 50_000));

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertNothingSent();
    expect(Cache::get('redis-check:evicted_keys'))->toBe(50_000);
});

test('starts counting again after a redis restart reset its eviction count', function () {
    Cache::forever('redis-check:evicted_keys', 40_000);
    fakeRedis(new FakeRedisMemory(evicted: 200));

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertNothingSent();
    expect(Cache::get('redis-check:evicted_keys'))->toBe(200);
});

test('alerts when fewer fallback prices remain than tonight\'s tcgcsv run kept', function () {
    // They live 36 hours, so before midnight none has expired: a missing one
    // was evicted, and the midnight sync would date a frozen price as today's.
    fakeRedis(new FakeRedisMemory(keyCounts: ['tcgcsv:fallback:*' => 9_000]));
    tcgcsvRunsToday(9_510, 40);

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertSent(fn ($request) => str_contains($request['content'], '510 of 9510 tcgcsv fallback prices'));
});

test('does not count fallback prices on a day tcgcsv kept none', function () {
    $fake = fakeRedis(new FakeRedisMemory);
    tcgcsvRunsToday(0);

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertNothingSent();
    expect($fake->counted)->toBe([]);
});

test('does not count fallback prices when tcgcsv has not run today', function () {
    $fake = fakeRedis(new FakeRedisMemory);

    $this->artisan('redis:check-memory')->assertSuccessful();

    Http::assertNothingSent();
    expect($fake->counted)->toBe([]);
});

test('runs every evening after the tcgcsv run and before the midnight price sync', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('50 23 * * *  php artisan redis:check-memory')
        ->assertSuccessful();
});
