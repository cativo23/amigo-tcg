<?php

declare(strict_types=1);

use App\Console\Commands\CheckRedisMemory;
use App\Support\PhpRedisMemory;
use App\Support\RedisMemory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

/*
 * Runs against a real Redis: the key prefixes and INFO's fields are what can
 * go wrong, and a fake would only repeat the assumptions. CI starts a Redis
 * service and sets REDIS_REQUIRED, so a missing server fails there instead of
 * silently skipping. Production uses phpredis whatever the local .env says,
 * and the cache connection is moved to database 15 so a local run never
 * touches the dev cache.
 */

beforeEach(function () {
    config(['database.redis.client' => 'phpredis', 'database.redis.cache.database' => 15]);
    app('redis')->setDriver('phpredis');
    Redis::purge('cache');
    Cache::purge('redis');

    try {
        Redis::connection('cache')->ping();
    } catch (Throwable $e) {
        if (getenv('REDIS_REQUIRED')) {
            $this->fail('Redis is required for these tests but cannot be reached: '.$e->getMessage());
        }
        $this->markTestSkipped('Redis cannot be reached.');
    }

    $this->tag = 'redis-memory-test-'.bin2hex(random_bytes(4));
});

afterEach(function () {
    if (isset($this->tag)) {
        foreach (['a', 'b', 'c', 'other'] as $suffix) {
            Cache::store('redis')->forget("{$this->tag}:{$suffix}");
        }
    }
});

test('the container gives the phpredis implementation', function () {
    expect(app(RedisMemory::class))->toBeInstanceOf(PhpRedisMemory::class);
});

test('counts the cache store\'s keys by the pattern the app writes them under', function () {
    $store = Cache::store('redis');
    $store->put("{$this->tag}:a", 1, 60);
    $store->put("{$this->tag}:b", 1, 60);
    $store->forever("{$this->tag}:c", 1);
    $store->put("{$this->tag}-other", 1, 60);

    expect(app(RedisMemory::class)->countCacheKeys("{$this->tag}:*"))->toBe(3);

    $store->forget("{$this->tag}-other");
});

test('reads the memory cap, policy and eviction count the server reports', function () {
    $stats = app(RedisMemory::class)->stats();
    $config = Redis::connection('cache')->client()->config('GET', 'maxmemory*');

    expect($stats['max'])->toBe((int) $config['maxmemory'])
        ->and($stats['policy'])->toBe($config['maxmemory-policy'])
        ->and($stats['used'])->toBeGreaterThan(0)
        ->and($stats['evicted'])->toBeGreaterThanOrEqual(0);
});

test('the eviction check reads its baseline back from the redis cache store', function () {
    // RedisStore keeps a number as a plain Redis string and returns it as
    // one; the array store the other command tests use keeps an int.
    config(['cache.default' => 'redis', 'services.discord.alert_webhook_url' => 'https://discord.com/api/webhooks/test']);
    Http::fake();
    Cache::forever(CheckRedisMemory::EVICTED_KEYS_CACHE_KEY, 1_000);

    $redis = Mockery::mock(RedisMemory::class);
    $redis->allows('stats')->andReturn(['used' => 40 * 1048576, 'max' => 96 * 1048576, 'policy' => 'volatile-lru', 'evicted' => 6_000]);
    app()->instance(RedisMemory::class, $redis);

    try {
        $this->artisan('redis:check-memory')->assertSuccessful();
    } finally {
        Cache::forget(CheckRedisMemory::EVICTED_KEYS_CACHE_KEY);
    }

    Http::assertSent(fn ($request) => str_contains($request['content'], 'evicted 5000 keys'));
});
