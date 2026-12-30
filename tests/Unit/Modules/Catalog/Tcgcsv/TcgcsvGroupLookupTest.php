<?php

declare(strict_types=1);

use App\Jobs\SyncTcgcsvPricesJob;
use App\Modules\Catalog\Tcgcsv\TcgcsvGroupLookup;
use App\Modules\Catalog\Tcgcsv\TcgcsvPriceRow;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake();
});

function putMepLookup(string $build = '2026-10-05T20:05:57+00:00'): void
{
    app(TcgcsvGroupLookup::class)->put(24451, $build, [709969 => ['name' => 'Treecko', 'number' => '055'], 709999 => ['name' => 'Booster Pack', 'number' => null]], [
        new TcgcsvPriceRow(24451, 709969, 'Holofoil', 125, 90),
        new TcgcsvPriceRow(24451, 709969, 'Reverse Holofoil', null, null),
    ]);
}

test('a group put by the nightly job is read back with its build, products and subtypes', function () {
    putMepLookup();

    expect(app(TcgcsvGroupLookup::class)->get(24451))->toBe([
        'build' => '2026-10-05T20:05:57+00:00',
        'products' => [709969 => ['name' => 'Treecko', 'number' => '055'], 709999 => ['name' => 'Booster Pack', 'number' => null]],
        'subTypes' => [709969 => ['Holofoil' => ['market' => 125, 'low' => 90], 'Reverse Holofoil' => ['market' => null, 'low' => null]]],
    ]);
    Http::assertNothingSent();
});

test('a group that was not put returns nothing and asks tcgcsv for nothing', function () {
    expect(app(TcgcsvGroupLookup::class)->get(24451))->toBeNull();
    Http::assertNothingSent();
});

test('the lookup is kept for two days', function () {
    putMepLookup();

    $this->travel(47)->hours();
    expect(app(TcgcsvGroupLookup::class)->get(24451))->not->toBeNull();

    $this->travel(2)->hours();
    expect(app(TcgcsvGroupLookup::class)->get(24451))->toBeNull();
});

test('it leaves the nightly job\'s markers alone', function () {
    putMepLookup();
    app(TcgcsvGroupLookup::class)->get(24451);

    expect(Cache::has('tcgcsv:group:24451'))->toBeFalse()
        ->and(Cache::has(SyncTcgcsvPricesJob::BUILD_CACHE_KEY))->toBeFalse();
});

test('a cached value of another shape is a miss', function (mixed $stored) {
    Cache::put('tcgcsv:link-lookup:5', $stored);

    expect(app(TcgcsvGroupLookup::class)->get(5))->toBeNull();
})->with(['text' => ['x'], 'no products' => [['build' => 'b', 'subTypes' => []]], 'a numeric build' => [['build' => 1, 'products' => [], 'subTypes' => []]]]);
