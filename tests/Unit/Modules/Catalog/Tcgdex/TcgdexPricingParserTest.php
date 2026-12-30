<?php

declare(strict_types=1);

use App\Modules\Catalog\Data\PriceEntryData;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Tcgdex\TcgdexPricingParser;
use Illuminate\Support\Facades\Log;

/** @return array<string, mixed> */
function pricedCard(mixed $tcgplayer): array
{
    return [
        'id' => 'me05-001',
        'variants' => ['normal' => true],
        'pricing' => ['tcgplayer' => $tcgplayer],
    ];
}

/**
 * A card with one Poké Ball reverse priced on its own product.
 *
 * @return array<string, mixed>
 */
function specialCard(mixed $tcgplayer): array
{
    return [
        'id' => 'me05-002',
        'variants' => ['reverse' => true],
        'variants_detailed' => [
            ['type' => 'reverse'],
            ['type' => 'reverse', 'foil' => 'pokeball', 'pricing' => ['tcgplayer' => $tcgplayer]],
        ],
    ];
}

/**
 * @param  list<PriceEntryData>  $entries
 * @return list<array{string, ?int, ?int}>
 */
function priceRows(array $entries): array
{
    return array_map(fn (PriceEntryData $e) => [$e->variant, $e->marketMinor, $e->lowMinor], $entries);
}

test('a base price is read in minor units under its label', function () {
    $entries = (new TcgdexPricingParser)->base('me05-001', pricedCard([
        'unit' => 'USD',
        'updated' => '2026-09-14T17:11:20.936Z',
        'normal' => ['marketPrice' => 1.5, 'lowPrice' => '0.25'],
    ]));

    expect(priceRows($entries))->toBe([['normal', 150, 25]])
        ->and($entries[0]->sourceUpdatedAt?->toIso8601String())->toBe('2026-09-14T17:11:20+00:00')
        ->and($entries[0]->raw)->toBe(['marketPrice' => 1.5, 'lowPrice' => '0.25']);
});

test('an amount that is not a number leaves that figure empty', function (mixed $amount, ?int $expected) {
    $entries = (new TcgdexPricingParser)->base('me05-001', pricedCard(['normal' => ['marketPrice' => $amount, 'lowPrice' => $amount]]));

    expect(priceRows($entries))->toBe([['normal', $expected, $expected]]);
})->with([
    'a word' => ['abc', null],
    'an array' => [[1], null],
    'a bool' => [true, null],
    'a numeric string' => ['1.5', 150],
    'zero' => [0, 0],
]);

test('a pricing block that is not an object gives no prices', function (array $card) {
    expect((new TcgdexPricingParser)->base('me05-001', $card))->toBe([])
        ->and((new TcgdexPricingParser)->special('me05-001', $card))->toBe([]);
})->with([
    'pricing is a string' => [['pricing' => 'x']],
    'tcgplayer is a string' => [['pricing' => ['tcgplayer' => 'x']]],
    'tcgplayer is a number' => [['pricing' => ['tcgplayer' => 5]]],
    'no pricing' => [[]],
    'variants_detailed is a string' => [['variants_detailed' => 'x']],
]);

test('a block in another currency is dropped with a warning', function (mixed $unit) {
    Log::spy();

    expect((new TcgdexPricingParser)->base('me05-001', pricedCard(['unit' => $unit, 'normal' => ['marketPrice' => 1]])))->toBe([]);

    Log::shouldHaveReceived('warning')->once();
})->with(['EUR', 'EURO', 5]);

test('a timestamp that is not a date rejects the card', function (mixed $updated) {
    $card = pricedCard(['updated' => $updated, 'normal' => ['marketPrice' => 1]]);

    expect(fn () => (new TcgdexPricingParser)->base('me05-001', $card))
        ->toThrow(MalformedCatalogResponseException::class, 'me05-001');
})->with([
    'a word' => ['garbage'],
    'a number' => [5],
    'an array' => [['2026-01-01']],
    'an empty string' => [''],
]);

test('a null timestamp is no timestamp', function () {
    $entries = (new TcgdexPricingParser)->base('me05-001', pricedCard(['updated' => null, 'normal' => ['marketPrice' => 1]]));

    expect($entries[0]->sourceUpdatedAt)->toBeNull();
});

test('a special print is priced from its own block, under its own key', function () {
    $entries = (new TcgdexPricingParser)->special('me05-002', specialCard(['holofoil' => ['marketPrice' => 2, 'lowPrice' => [1]]]));

    expect(priceRows($entries))->toBe([['reverse-holofoil:pokeball', 200, null]]);
});

test('a bad timestamp on a special print rejects the card', function () {
    $card = specialCard(['updated' => 'garbage', 'holofoil' => ['marketPrice' => 2]]);

    expect(fn () => (new TcgdexPricingParser)->special('me05-002', $card))
        ->toThrow(MalformedCatalogResponseException::class);
});
