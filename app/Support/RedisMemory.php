<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What the production Redis reports about its memory, and how many cache
 * keys match a pattern. An interface so the checks that read it can be
 * tested without a Redis whose cap and eviction count they control.
 */
interface RedisMemory
{
    /**
     * INFO's memory figures and eviction count since the server started.
     *
     * @return array{used: int, max: int, policy: string, evicted: int} bytes, except evicted (a count)
     */
    public function stats(): array;

    /**
     * How many keys of the Redis cache store match a pattern written as the
     * app names cache keys (no prefixes), e.g. 'tcgcsv:fallback:*'.
     */
    public function countCacheKeys(string $pattern): int;
}
