<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use LogicException;
use Redis;

/**
 * RedisMemory read through the Redis cache store's own phpredis connection.
 *
 * A cache key is stored under two prefixes: the connection's (phpredis
 * OPT_PREFIX) and the store's. phpredis adds the first to a command's keys
 * but not to a SCAN pattern, so the pattern is built with both and sent as
 * a raw command, which adds neither.
 */
final class PhpRedisMemory implements RedisMemory
{
    private const SCAN_BATCH = 1000;

    public function __construct(private readonly CacheFactory $cache) {}

    public function stats(): array
    {
        $client = $this->client();
        $memory = $client->info('memory');
        $stats = $client->info('stats');

        if (! is_array($memory) || ! is_array($stats)) {
            throw new LogicException('Redis INFO returned no data.');
        }

        return [
            'used' => Cast::int($memory['used_memory'] ?? null),
            'max' => Cast::int($memory['maxmemory'] ?? null),
            'policy' => Cast::string($memory['maxmemory_policy'] ?? null),
            'evicted' => Cast::int($stats['evicted_keys'] ?? null),
        ];
    }

    public function countCacheKeys(string $pattern): int
    {
        $client = $this->client();
        $match = Cast::string($client->getOption(Redis::OPT_PREFIX)).$this->store()->getPrefix().$pattern;

        $cursor = '0';
        $count = 0;
        do {
            $reply = $client->rawCommand('SCAN', $cursor, 'MATCH', $match, 'COUNT', self::SCAN_BATCH);
            if (! is_array($reply) || count($reply) !== 2 || ! is_array($reply[1])) {
                throw new LogicException('Redis SCAN returned an unexpected reply.');
            }
            $cursor = Cast::string($reply[0], '0');
            $count += count($reply[1]);
        } while ($cursor !== '0');

        return $count;
    }

    private function store(): RedisStore
    {
        $store = $this->cache->store('redis')->getStore();
        if (! $store instanceof RedisStore) {
            throw new LogicException('The redis cache store is not a RedisStore.');
        }

        return $store;
    }

    private function client(): Redis
    {
        $client = $this->store()->connection()->client();
        if (! $client instanceof Redis) {
            throw new LogicException('PhpRedisMemory needs the phpredis client.');
        }

        return $client;
    }
}
