<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\PriceDataVersion;
use App\Modules\Catalog\Services\TcgplayerDays;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * The days each TCGplayer feed (tcgdex, tcgcsv) captured prices on: the
 * anchors CardPriceResolver judges a row's staleness against.
 */

function daysCard(string $id): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'days'], ['name' => 'Days']);

    return Card::create(['tcgdex_id' => "days-{$id}", 'set_id' => $set->id, 'local_id' => $id, 'name' => "Days {$id}"]);
}

function daysRow(Card $card, string $source, string $origin, string $variant, int $daysAgo): void
{
    CardPriceSnapshot::create([
        'card_id' => $card->id, 'source' => $source, 'origin' => $origin, 'variant' => $variant,
        'captured_on' => today()->subDays($daysAgo), 'currency' => $source === 'cardmarket' ? 'EUR' : 'USD', 'market_minor' => 100,
    ]);
}

function daysAgo(int ...$days): array
{
    return array_map(fn (int $d) => today()->subDays($d)->toDateString(), $days);
}

/** How many times the days query ran while $callback did. */
function daysQueries(callable $callback): int
{
    $count = 0;
    $listening = true;
    DB::listen(function (QueryExecuted $query) use (&$count, &$listening): void {
        if ($listening && $query->sql === TcgplayerDays::SQL) {
            $count++;
        }
    });

    try {
        $callback();
    } finally {
        $listening = false;
    }

    return $count;
}

function seedFeedDays(): void
{
    $a = daysCard('1');
    $b = daysCard('2');
    daysRow($a, 'tcgplayer', 'tcgdex', 'normal', 5);
    daysRow($a, 'tcgplayer', 'tcgdex', 'normal', 3);
    daysRow($b, 'tcgplayer', 'tcgdex', 'holofoil', 3);
    daysRow($a, 'tcgplayer', 'tcgdex', 'normal', 0);
    daysRow($b, 'tcgplayer', 'tcgcsv', 'normal', 4);
    daysRow($b, 'tcgplayer', 'tcgcsv', 'normal', 1);
    // Neither a manual price nor a Cardmarket row is a TCGplayer capture.
    daysRow($a, 'manual', 'hand', 'reverse-holofoil', 0);
    daysRow($b, 'cardmarket', 'tcgdex', 'default', 2);
    daysRow($b, 'cardmarket', 'tcgdex', 'default', 6);
}

test('lists, per origin, the distinct days TCGplayer rows were captured on, oldest first', function () {
    seedFeedDays();

    expect(app(TcgplayerDays::class)->all())->toBe([
        'tcgdex' => daysAgo(5, 3, 0),
        'tcgcsv' => daysAgo(4, 1),
    ]);
});

test('an empty table lists no day for either origin', function () {
    expect(app(TcgplayerDays::class)->all())->toBe(['tcgdex' => [], 'tcgcsv' => []]);
});

test('the anchor is the newest listed day on or before the day asked, and null when there is none', function () {
    seedFeedDays();
    $days = app(TcgplayerDays::class);
    [$today, $one, $two, $four, $six] = daysAgo(0, 1, 2, 4, 6);

    expect($days->anchorFor('tcgdex', $today))->toBe($today)
        ->and($days->anchorFor('tcgdex', $one))->toBe(daysAgo(3)[0])
        ->and($days->anchorFor('tcgdex', $six))->toBeNull()
        ->and($days->anchorFor('tcgcsv', $today))->toBe($one)
        ->and($days->anchorFor('tcgcsv', $two))->toBe($four)
        ->and($days->anchorFor('hand', $today))->toBeNull();
});

test('reads the days once per price-data version: not again on a repeat, nor in the next request, until a price is written', function () {
    seedFeedDays();

    $first = daysQueries(function (): void {
        $days = app(TcgplayerDays::class);
        $days->all();
        $days->all();
        $days->anchorFor('tcgdex', today()->toDateString());
    });
    // A new request gets a new instance, which finds the days in the cache.
    app()->forgetScopedInstances();
    $nextRequest = daysQueries(fn () => app(TcgplayerDays::class)->all());

    expect($first)->toBe(1)->and($nextRequest)->toBe(0);
});

test('a price written since moves the version, so the days are read again, even by an instance that read them before', function () {
    seedFeedDays();
    $days = app(TcgplayerDays::class);
    $before = $days->all();
    $version = app(PriceDataVersion::class)->current();

    daysRow(daysCard('3'), 'tcgplayer', 'tcgcsv', 'normal', 0);

    $queries = daysQueries(fn () => $days->all());

    expect(app(PriceDataVersion::class)->current())->not->toBe($version)
        ->and($queries)->toBe(1)
        ->and($before['tcgcsv'])->toBe(daysAgo(4, 1))
        ->and($days->all()['tcgcsv'])->toBe(daysAgo(4, 1, 0));
});

test('is one instance per request', function () {
    $first = app(TcgplayerDays::class);

    expect(app(TcgplayerDays::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app(TcgplayerDays::class))->not->toBe($first);
});
