<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\DiscordAlerter;
use App\Support\RedisMemory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Watches the capped Redis (docker/prod/compose.prod.yml). At the cap,
 * volatile-lru evicts the least recently used key with a TTL, which should
 * be a long-idle guest session. Three things would mean it is not:
 *
 * - no cap, or another policy: a manual start without compose's flags, so
 *   Redis either grows until it is killed or evicts the queue too;
 * - more evictions since the last check than new guest sessions explain,
 *   so locks, the price version or other live keys may be going;
 * - fewer tcgcsv fallback prices than the evening run kept. They live 36
 *   hours, so before midnight a missing one was evicted, and the midnight
 *   sync would then date a frozen price as today's. This is the one
 *   eviction that writes wrong data instead of costing a cold cache.
 */
final class CheckRedisMemory extends Command
{
    /** About twice the guest sessions created a day: the normal eviction rate at the cap. */
    public const MAX_EVICTIONS_BETWEEN_CHECKS = 3_500;

    /** No TTL, so the cap can never evict it. */
    public const EVICTED_KEYS_CACHE_KEY = 'redis-check:evicted_keys';

    private const EXPECTED_POLICY = 'volatile-lru';

    protected $signature = 'redis:check-memory';

    protected $description = 'Alert Discord if Redis is uncapped, evicting more than idle sessions, or has lost tcgcsv fallback prices.';

    public function handle(RedisMemory $redis, DiscordAlerter $alerter): int
    {
        $stats = $redis->stats();
        $brand = config()->string('brand.name');
        $usedMb = round($stats['used'] / 1048576, 1);
        $maxMb = round($stats['max'] / 1048576, 1);

        $this->info("Redis uses {$usedMb} of {$maxMb} MB ({$stats['policy']}), {$stats['evicted']} keys evicted since it started.");

        if ($stats['max'] === 0) {
            $alerter->send("⚠️ {$brand}: Redis runs with no memory cap ({$stats['policy']}, {$usedMb} MB used). It should start with compose's --maxmemory 96mb --maxmemory-policy volatile-lru: was it started by hand?");
        } elseif ($stats['policy'] !== self::EXPECTED_POLICY) {
            $alerter->send("⚠️ {$brand}: Redis evicts with {$stats['policy']}, not ".self::EXPECTED_POLICY.'. Any other policy can evict the queue or the keys kept forever: was it started by hand?');
        }

        $this->checkEvictions($alerter, $stats['evicted'], $usedMb, $maxMb);
        $this->checkFallbackPrices($redis, $alerter);

        return self::SUCCESS;
    }

    private function checkEvictions(DiscordAlerter $alerter, int $evicted, float $usedMb, float $maxMb): void
    {
        // The Redis store keeps a number as a plain string and returns it as
        // one, so the baseline is read as numeric, not as an int.
        $last = Cache::get(self::EVICTED_KEYS_CACHE_KEY);
        Cache::forever(self::EVICTED_KEYS_CACHE_KEY, $evicted);

        // No baseline yet, or Redis restarted and its count began again.
        if (! is_numeric($last) || $evicted < (int) $last) {
            return;
        }

        $since = $evicted - (int) $last;
        if ($since > self::MAX_EVICTIONS_BETWEEN_CHECKS) {
            $alerter->send('⚠️ '.config()->string('brand.name').": Redis evicted {$since} keys since the last check, more than idle guest sessions explain. Locks, the price version or fallback prices may be going ({$usedMb} of {$maxMb} MB used).");
        }
    }

    private function checkFallbackPrices(RedisMemory $redis, DiscordAlerter $alerter): void
    {
        // A partial retry adds a summary counting only the groups it
        // re-fetched; the first run's prices are still stored.
        $runs = Cache::get('tcgcsv:shadow:'.now()->toDateString(), []);
        $kept = is_array($runs) ? (int) max([0, ...array_map(
            fn (mixed $run): int => is_array($run) && is_int($run['fallback_kept'] ?? null) ? $run['fallback_kept'] : 0,
            $runs,
        )]) : 0;

        if ($kept === 0) {
            return;
        }

        $present = $redis->countCacheKeys('tcgcsv:fallback:*');
        if ($present < $kept) {
            $missing = $kept - $present;
            $alerter->send('⚠️ '.config()->string('brand.name').": {$missing} of {$kept} tcgcsv fallback prices are missing from Redis, evicted before tonight's tcgdex sync reads them. That sync may date a frozen price as today's.");
        }
    }
}
