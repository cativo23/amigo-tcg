<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The days each TCGplayer feed captured prices on, per origin (`tcgdex`,
 * `tcgcsv`): the anchors CardPriceResolver measures a row's staleness
 * against. A row is judged against its own feed's newest day, so one feed's
 * outage never makes the other's rows stale, and a feed that stopped
 * altogether keeps its rows current (its anchor stops with it), while a
 * single print whose TCGplayer update time froze still falls behind.
 *
 * The days are read once per price-data version (PriceDataVersion), cached
 * in the cache store under it and kept on the instance for the request; a
 * price written since moves the version and the next call reads them
 * again. Bound as a scoped singleton.
 */
final class TcgplayerDays
{
    /** @var list<string> */
    public const ORIGINS = ['tcgdex', 'tcgcsv'];

    /**
     * Per origin, its distinct TCGplayer capture days, walked newest first
     * one step at a time (a loose index scan: each step asks only for the
     * newest day before the last one), so the cost follows the number of
     * days, not of rows, once an index leads with (source, captured_on).
     * Read-only: BumpPriceDataVersion must never take it for a write.
     */
    public const SQL = <<<'SQL'
        with recursive tcgplayer_days (origin, day) as (
            select feeds.origin,
                (select max(s.captured_on) from card_price_snapshots s where s.source = 'tcgplayer' and s.origin = feeds.origin)
            from (values ('tcgdex'), ('tcgcsv')) as feeds (origin)
            union all
            select d.origin,
                (select max(s.captured_on) from card_price_snapshots s where s.source = 'tcgplayer' and s.origin = d.origin and s.captured_on < d.day)
            from tcgplayer_days d
            where d.day is not null
        )
        select origin, day::text as day from tcgplayer_days where day is not null order by origin, day
        SQL;

    private const TTL_SECONDS = 86400;

    /** @var array{version: int, days: array<string, list<string>>}|null */
    private ?array $memo = null;

    public function __construct(private readonly PriceDataVersion $version) {}

    /**
     * Every origin's capture days, 'Y-m-d', oldest first; an origin with no
     * TCGplayer row lists none.
     *
     * @return array<string, list<string>>
     */
    public function all(): array
    {
        // Read before the days: a write that commits after this bumps past it.
        $version = $this->version->current();

        if ($this->memo !== null && $this->memo['version'] === $version) {
            return $this->memo['days'];
        }

        $key = 'tcgplayer-days:'.$version;
        $days = self::validDays(Cache::get($key));

        if ($days === null) {
            $days = $this->query();
            Cache::put($key, $days, self::TTL_SECONDS);
        }

        $this->memo = ['version' => $version, 'days' => $days];

        return $days;
    }

    /**
     * The newest day $origin captured on, on or before $day ('Y-m-d'), or null when it has none.
     * The resolver reads all() once and walks the lists itself; this is the one-off form.
     */
    public function anchorFor(string $origin, string $day): ?string
    {
        return self::newestOnOrBefore($this->all()[$origin] ?? [], $day);
    }

    /**
     * The newest of $days (sorted oldest first) on or before $day, or null.
     *
     * @param  list<string>  $days
     */
    public static function newestOnOrBefore(array $days, string $day): ?string
    {
        // Binary search for the last day <= $day.
        $low = 0;
        $high = count($days) - 1;
        $found = null;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);

            if ($days[$mid] <= $day) {
                $found = $days[$mid];
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $found;
    }

    /** @return array<string, list<string>> */
    private function query(): array
    {
        $days = array_fill_keys(self::ORIGINS, []);

        foreach (DB::select(self::SQL) as $row) {
            $days[(string) $row->origin][] = (string) $row->day;
        }

        return $days;
    }

    /**
     * A cached entry, or null when it is not one this class wrote.
     *
     * @return array<string, list<string>>|null
     */
    private static function validDays(mixed $entry): ?array
    {
        if (! is_array($entry) || array_keys($entry) !== self::ORIGINS) {
            return null;
        }

        foreach ($entry as $days) {
            if (! is_array($days) || ! array_is_list($days)) {
                return null;
            }

            foreach ($days as $day) {
                if (! is_string($day)) {
                    return null;
                }
            }
        }

        /** @var array<string, list<string>> $entry */
        return $entry;
    }
}
