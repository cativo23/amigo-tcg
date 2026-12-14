<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\PriceDelta;
use App\Modules\Catalog\Support\MarketplaceSync;
use Illuminate\Support\Collection;
use Tests\Support\LegacyCardPriceResolver;

/*
 * Every public method of CardPriceResolver must pick exactly the row the
 * frozen LegacyCardPriceResolver picks, for every card and every variant a
 * screen can ask about. The dataset mixes hand-written edge cases with a
 * seeded random history, and every relation is loaded in shuffled order.
 */

const PARITY_SPECIAL_COSMOS = 'holofoil:cosmos+player-rewards-program';
const PARITY_SPECIAL_STAMP = 'normal+player-rewards-program';

/**
 * Rows per hand-written card: [source, variant, days ago, market_minor,
 * days ago TCGplayer last updated it?, origin?].
 *
 * @return array<string, list<array{0: string, 1: string, 2: int, 3: ?int, 4?: ?int, 5?: string}>>
 */
function parityScenarios(): array
{
    $stale = CardPriceResolver::STALE_AFTER_DAYS;

    return [
        'every base print' => [
            ['tcgplayer', 'normal', 0, 100], ['tcgplayer', 'holofoil', 0, 900], ['tcgplayer', 'reverse-holofoil', 0, 300],
            ['tcgplayer', 'normal', 1, 110],
        ],
        'frozen tcgplayer behind a current manual price' => [
            ['tcgplayer', 'normal', $stale + 5, 400], ['tcgplayer', 'holofoil', $stale + 5, 700],
            ['manual', 'normal', 0, 350], ['manual', 'normal', 1, 340],
        ],
        'special prints next to a base print' => [
            ['tcgplayer', PARITY_SPECIAL_COSMOS, 0, 5000], ['tcgplayer', PARITY_SPECIAL_STAMP, 0, 2500],
            ['tcgplayer', 'normal', 0, 120], ['tcgplayer', PARITY_SPECIAL_COSMOS, 2, 4900],
        ],
        'only special prints' => [
            ['tcgplayer', PARITY_SPECIAL_COSMOS, 0, 5000], ['tcgplayer', PARITY_SPECIAL_STAMP, 1, 2100],
        ],
        'old and new manual rows over a frozen reverse' => [
            ['manual', 'reverse-holofoil', 90, 700], ['manual', 'reverse-holofoil', 0, 750],
            ['tcgplayer', 'reverse-holofoil', $stale + 4, 600], ['tcgplayer', 'normal', 0, 80],
            ['manual', 'holofoil', 60, 1200],
        ],
        'only manual rows' => [
            ['manual', 'normal', 120, 300], ['manual', 'holofoil', 5, 900],
        ],
        'unpriced newest rows over priced older ones' => [
            ['tcgplayer', 'normal', 0, null], ['tcgplayer', 'normal', 1, 500], ['tcgplayer', 'normal', 2, 480],
        ],
        'same-day ties across sources and variants' => [
            ['manual', 'normal', 0, 200], ['tcgplayer', 'holofoil', 0, 300], ['manual', 'holofoil', 0, 280],
            ['tcgplayer', 'reverse-holofoil', 0, 150], ['manual', 'reverse-holofoil', 0, 140],
        ],
        // No tcgplayer normal/holofoil, so the card-level pick falls to the base TCGplayer-or-manual
        // step, where only the source then variant tie order separates same-day rows: manual|normal
        // wins, and flipping either comparison picks another row.
        'card-level tie order alone decides' => [
            ['tcgplayer', 'reverse-holofoil', 0, 140], ['manual', 'reverse-holofoil', 0, 300],
            ['manual', 'normal', 0, 200],
        ],
        'exactly at and one past the staleness edge' => [
            ['tcgplayer', 'normal', $stale, 100], ['tcgplayer', 'holofoil', $stale + 1, 900],
            ['manual', 'holofoil', 0, 80], ['manual', 'reverse-holofoil', $stale + 1, 70],
        ],
        'an unpriced holofoil over a frozen normal' => [
            ['tcgplayer', 'normal', $stale + 10, 300], ['tcgplayer', 'holofoil', 0, null],
        ],
        'a frozen holo-only card beside a current manual price' => [
            ['tcgplayer', 'holofoil', $stale + 2, 1500], ['manual', 'holofoil', 0, 1300],
        ],
        // Captured daily, TCGplayer update frozen six days back: stale today, current on the
        // days up to three after the freeze.
        'a print re-sent daily with a frozen TCGplayer update time' => array_merge(
            array_map(fn (int $d) => ['tcgplayer', 'normal', $d, 1000 + $d, 6], range(0, 6)),
            [['manual', 'normal', 20, 450], ['tcgplayer', 'holofoil', 0, 2000, 1]],
        ),
        'update times exactly three and four days behind' => [
            ['tcgplayer', 'normal', 0, 100, $stale], ['tcgplayer', 'holofoil', 0, 900, $stale + 1],
            ['manual', 'holofoil', 30, 850], ['tcgplayer', 'reverse-holofoil', 1, 300, $stale + 1],
        ],
        // tcgcsv has written nothing for four days (no parity card has a newer tcgcsv row): its rows
        // are judged against its own newest day, where tcgdex's today would call the reverse stale.
        'tcgcsv prints during a tcgcsv outage beside a lagging tcgdex one' => [
            ['tcgplayer', 'normal', 4, 500, 4, 'tcgcsv'], ['tcgplayer', 'holofoil', 1, 900, 3],
            ['manual', 'holofoil', 10, 880], ['tcgplayer', 'reverse-holofoil', 5, 300, 6, 'tcgcsv'],
            ['manual', 'reverse-holofoil', 30, 280],
        ],
        'no price rows at all' => [],
    ];
}

/**
 * A seeded random history: a few (source, variant) series per card, each
 * running over its own span of days with gaps and unpriced days, some of it
 * through tcgcsv, with TCGplayer update times that trail the capture or froze.
 *
 * @return list<list<array{0: string, 1: string, 2: int, 3: ?int, 4: ?int, 5: string}>>
 */
function parityRandomCards(int $count): array
{
    mt_srand(20261014);
    $sources = ['tcgplayer', 'tcgplayer', 'manual'];
    $variants = ['normal', 'holofoil', 'reverse-holofoil', 'default', PARITY_SPECIAL_COSMOS, PARITY_SPECIAL_STAMP, 'reverse-holofoil:pokeball'];
    $cards = [];

    for ($c = 0; $c < $count; $c++) {
        $rows = [];
        $series = mt_rand(1, 7);

        for ($s = 0; $s < $series; $s++) {
            $source = $sources[mt_rand(0, count($sources) - 1)];
            $variant = $variants[mt_rand(0, count($variants) - 1)];
            $origin = $source === 'manual' ? 'hand' : (mt_rand(0, 3) === 0 ? 'tcgcsv' : 'tcgdex');
            // tcgcsv has been silent for the last four days, so its anchor differs from tcgdex's.
            $newest = mt_rand($origin === 'tcgcsv' ? 4 : 0, 12);
            $oldest = $newest + mt_rand(0, $source === 'manual' ? 3 : 20);
            $frozenAt = $source === 'tcgplayer' && mt_rand(0, 3) === 0 ? $oldest : null;

            for ($day = $newest; $day <= $oldest; $day++) {
                if (mt_rand(0, 3) === 0 && $day !== $newest) {
                    continue;
                }
                $updated = $source === 'tcgplayer' && mt_rand(0, 5) > 0 ? ($frozenAt ?? $day + mt_rand(0, 6)) : null;
                $rows["{$source}|{$variant}|{$day}"] = [$source, $variant, $day, mt_rand(0, 4) === 0 ? null : mt_rand(1, 20000), $updated, $origin];
            }
        }

        $cards[] = array_values($rows);
    }

    return $cards;
}

/**
 * @param  list<array{0: string, 1: string, 2: int, 3: ?int, 4?: ?int, 5?: string}>  $rows
 */
function parityCard(Set $set, int $n, array $rows): Card
{
    $card = Card::create(['tcgdex_id' => "par-{$n}", 'set_id' => $set->id, 'local_id' => (string) $n, 'name' => "Parity {$n}"]);
    $now = now();

    if ($rows !== []) {
        CardPriceSnapshot::insert(array_map(fn (array $r) => [
            'card_id' => $card->id,
            'source' => $r[0],
            'origin' => $r[5] ?? ($r[0] === 'manual' ? 'hand' : 'tcgdex'),
            'variant' => $r[1],
            'captured_on' => today()->subDays($r[2])->toDateString(),
            'market_minor' => $r[3],
            // Half past midnight UTC: the evening before in a time zone behind UTC.
            'source_updated_at' => isset($r[4]) ? today()->subDays($r[4])->setTime(0, 30)->toDateTimeString() : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $rows));
    }

    return $card;
}

/**
 * The rows in a seeded random order (mt_srand), so a failing run repeats.
 *
 * @param  Collection<int, CardPriceSnapshot>  $rows
 * @return Collection<int, CardPriceSnapshot>
 */
function parityShuffled(Collection $rows): Collection
{
    $all = $rows->values()->all();
    for ($i = count($all) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        [$all[$i], $all[$j]] = [$all[$j], $all[$i]];
    }

    return new Illuminate\Database\Eloquent\Collection($all);
}

/** A comparable fingerprint of whatever a resolver method returned. */
function parityKey(mixed $value): mixed
{
    return match (true) {
        $value === null, is_bool($value) => $value,
        $value instanceof CardPriceSnapshot => $value->id,
        $value instanceof PriceDelta => [$value->latest->id, $value->previous->id, $value->deltaMinor],
        $value instanceof Collection => $value->map(fn ($v) => parityKey($v))->values()->all(),
        $value instanceof DateTimeInterface => $value->format('Y-m-d'),
        is_array($value) => array_map(fn ($v) => parityKey($v), $value),
        default => $value,
    };
}

test('every public method picks the same row as the legacy resolver', function () {
    $set = Set::create(['tcgdex_id' => 'par', 'name' => 'Parity']);
    $histories = array_merge(array_values(parityScenarios()), parityRandomCards(30));
    $ids = [];
    foreach ($histories as $n => $rows) {
        $ids[] = parityCard($set, $n, $rows)->id;
    }

    $legacy = new LegacyCardPriceResolver;
    $resolver = new CardPriceResolver;
    $asOfDays = [today(), today()->subDays(2), today()->subDays(CardPriceResolver::STALE_AFTER_DAYS + 1), today()->subDays(15)];
    $dayKeys = collect(range(0, 20))->map(fn (int $d) => today()->subDays($d)->toDateString());
    $checked = 0;
    $mismatches = [];

    $compare = function (string $what, Closure $call, int $passes = 1) use ($legacy, $resolver, &$checked, &$mismatches): void {
        $expected = parityKey($call($legacy));
        foreach (range(1, $passes) as $pass) {
            $actual = parityKey($call($resolver));
            $checked++;
            if ($actual !== $expected) {
                $mismatches[] = "{$what} (pass {$pass}): expected ".json_encode($expected).', got '.json_encode($actual);
            }
        }
    };

    mt_srand(7);
    // Both the full history and the recent() window the screens load.
    $loads = [
        'all' => fn () => Card::with('priceSnapshots')->whereIn('id', $ids)->get(),
        'recent' => fn () => Card::with(['priceSnapshots' => fn ($q) => $q->recent()])->whereIn('id', $ids)->get(),
    ];

    foreach ($loads as $load => $query) {
        foreach ($query() as $card) {
            $card->setRelation('priceSnapshots', parityShuffled($card->priceSnapshots));
            $tag = "{$load} card {$card->tcgdex_id}";
            $variants = array_values(array_unique(array_merge(
                [null, 'normal', 'holofoil', 'reverse-holofoil', 'default', 'unknown-print', PARITY_SPECIAL_COSMOS, PARITY_SPECIAL_STAMP],
                $card->priceSnapshots->pluck('variant')->all(),
            )));

            // Twice where a pick is memoized: the second call is served from the memo.
            $compare("{$tag} resolve", fn ($r) => $r->resolve($card), 2);
            $compare("{$tag} resolveDelta", fn ($r) => $r->resolveDelta($card));
            $compare("{$tag} distinctSnapshotDates", fn ($r) => $r->distinctSnapshotDates($card));

            foreach ($asOfDays as $asOf) {
                $compare("{$tag} resolveAsOf {$asOf->toDateString()}", fn ($r) => $r->resolveAsOf($card, $asOf));
            }

            foreach ($variants as $variant) {
                $v = $variant ?? 'null';
                $compare("{$tag} resolveForVariant {$v}", fn ($r) => $r->resolveForVariant($card, $variant), 2);
                $compare("{$tag} resolveForVariantOnDays {$v}", fn ($r) => $r->resolveForVariantOnDays($card, $variant, $dayKeys));

                foreach ($asOfDays as $asOf) {
                    $compare("{$tag} resolveForVariantAsOf {$v} {$asOf->toDateString()}", fn ($r) => $r->resolveForVariantAsOf($card, $variant, $asOf));
                }

                if ($variant !== null) {
                    $compare("{$tag} hasCurrentMarketPrice {$v}", fn ($r) => $r->hasCurrentMarketPrice($card, $variant));
                }

                $picked = $legacy->resolveForVariant($card, $variant);
                $compare("{$tag} deltaFor pick {$v}", fn ($r) => $r->deltaFor($card, $picked));
                // Read from the database, so the relation's window doesn't matter.
                if ($load === 'all') {
                    $compare("{$tag} historyIn pick {$v}", fn ($r) => $r->historyIn($picked, today()->subDays(10)));
                    $compare("{$tag} historySpan pick {$v}", fn ($r) => $r->historySpan($picked));
                }
            }

            foreach ($card->priceSnapshots as $row) {
                $compare("{$tag} previousComparable row {$row->id}", fn ($r) => $r->previousComparable($card, $row));
                $compare("{$tag} deltaFor row {$row->id}", fn ($r) => $r->deltaFor($card, $row));
            }
        }
    }

    expect($mismatches)->toBe([])
        ->and($checked)->toBeGreaterThan(5000);
});

test('a new load of the relation is resolved afresh, never from an earlier load\'s memo', function () {
    $set = Set::create(['tcgdex_id' => 'par', 'name' => 'Parity']);
    $card = parityCard($set, 1, [['tcgplayer', 'normal', 0, 100]]);
    $resolver = new CardPriceResolver;
    $card->load('priceSnapshots');
    $first = $resolver->resolve($card);

    $newer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->addDay(), 'market_minor' => 150]);
    $card->load('priceSnapshots');

    expect($first->id)->not->toBe($newer->id)
        ->and($resolver->resolve($card)->id)->toBe($newer->id)
        ->and($resolver->resolveForVariant($card, 'normal')->id)->toBe($newer->id);

    $card->setRelation('priceSnapshots', collect([$first]));

    expect($resolver->resolve($card)->id)->toBe($first->id);
});

test('the newest priced marketplace day is what the rows scan finds, for every card and both loads', function () {
    $set = Set::create(['tcgdex_id' => 'par', 'name' => 'Parity']);
    $ids = [];
    foreach (array_merge(array_values(parityScenarios()), parityRandomCards(30)) as $n => $rows) {
        $ids[] = parityCard($set, $n, $rows)->id;
    }
    $resolver = new CardPriceResolver;
    $mismatches = [];
    $checked = 0;

    mt_srand(11);
    foreach ([
        'all' => Card::with('priceSnapshots')->whereIn('id', $ids)->get(),
        'recent' => Card::with(['priceSnapshots' => fn ($q) => $q->recent()])->whereIn('id', $ids)->get(),
    ] as $load => $cards) {
        foreach ($cards as $card) {
            $card->setRelation('priceSnapshots', parityShuffled($card->priceSnapshots));
            $expected = MarketplaceSync::latestDay(MarketplaceSync::rows(collect([$card])))?->toDateString();
            $checked++;

            if ($resolver->syncedDay($card) !== $expected) {
                $mismatches[] = "{$load} card {$card->tcgdex_id}: expected ".json_encode($expected).', got '.json_encode($resolver->syncedDay($card));
            }
        }
    }

    expect($mismatches)->toBe([])->and($checked)->toBeGreaterThan(40);
});
