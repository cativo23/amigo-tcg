<?php

declare(strict_types=1);

use App\Modules\Catalog\Exceptions\CardNotFoundException;
use App\Modules\Catalog\Exceptions\InvalidTcgdexIdException;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Exceptions\SetNotFoundException;
use App\Modules\Catalog\Providers\TcgdexCardCatalogProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function fakeTcgdexCardPayload(): array
{
    // Trimmed but structurally real response for me05-116 (Mega Darkrai ex),
    // captured against the live API during design — see design spec §3.
    return [
        'id' => 'me05-116',
        'localId' => '116',
        'name' => 'Mega Darkrai ex',
        'rarity' => 'Special Illustration Rare',
        'image' => 'https://assets.tcgdex.net/en/me/me05/116',
        'set' => ['id' => 'me05', 'name' => 'Pitch Black'],
        'variants' => ['holo' => true, 'normal' => false, 'reverse' => false],
        'pricing' => [
            'cardmarket' => [
                'updated' => '2026-09-14T17:09:10.051Z',
                'unit' => 'EUR',
                'avg' => 178.40,
                'low' => 134.99,
                'trend' => 182.10,
            ],
            'tcgplayer' => [
                'unit' => 'USD',
                'updated' => '2026-09-14T17:11:20.936Z',
                'holofoil' => [
                    'lowPrice' => 190.16,
                    'midPrice' => 218.50,
                    'highPrice' => 999.99,
                    'marketPrice' => 195.24,
                ],
            ],
        ],
    ];
}

test('findCard maps a tcgdex payload into a CardDetailData with normalized prices', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards/me05-116' => Http::response(fakeTcgdexCardPayload(), 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $card = $provider->findCard('me05-116');

    expect($card->tcgdexId)->toBe('me05-116');
    expect($card->setTcgdexId)->toBe('me05');
    expect($card->localId)->toBe('116'); // zero-padded string preserved, not cast to int
    expect($card->officialImageUrl)->toBe('https://assets.tcgdex.net/en/me/me05/116/high.webp');

    expect($card->prices)->toHaveCount(1);

    $tcgplayer = $card->prices->first(fn ($p) => $p->source === 'tcgplayer');
    expect($tcgplayer->variant)->toBe('holofoil');
    expect($tcgplayer->marketMinor)->toBe(19524); // 195.24 USD -> minor units
    expect($tcgplayer->lowMinor)->toBe(19016);
});

test('a card priced only on cardmarket yields an empty price list, with the product ids kept in raw', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards/me03-068' => Http::response([
            'id' => 'me03-068',
            'localId' => '068',
            'name' => 'Antique Jaw Fossil',
            'set' => ['id' => 'me03', 'name' => 'Perfect Order'],
            'variants' => ['holo' => false, 'normal' => true, 'reverse' => true],
            'pricing' => [
                'cardmarket' => [
                    'idProduct' => 869794,
                    'unit' => 'EUR',
                    'avg' => 0.04, 'low' => 0.02, 'trend' => 0.03,
                    'avg-holo' => 0.09, 'low-holo' => 0.02, 'trend-holo' => 0.13,
                ],
            ],
            'variants_detailed' => [
                ['type' => 'normal', 'size' => 'standard', 'thirdParty' => ['cardmarket' => 869794]],
            ],
        ], 200),
    ]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('me03-068');

    expect($card->prices->toCollection()->all())->toBe([])
        ->and($card->raw['pricing']['cardmarket']['idProduct'])->toBe(869794)
        ->and($card->raw['variants_detailed'][0]['thirdParty']['cardmarket'])->toBe(869794);
});

test('the provider emits no cardmarket and no default entry, whatever the foil flags are', function (array $flags) {
    Http::fake([
        'api.tcgdex.net/v2/en/cards/me05-777' => Http::response([
            'id' => 'me05-777',
            'localId' => '777',
            'name' => 'Some Card',
            'set' => ['id' => 'me05', 'name' => 'Pitch Black'],
            'variants' => $flags,
            'pricing' => [
                'cardmarket' => ['unit' => 'EUR', 'avg' => 1.0, 'avg-holo' => 5.0],
                'tcgplayer' => ['unit' => 'USD', 'normal' => ['marketPrice' => 0.5]],
            ],
        ], 200),
    ]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('me05-777');
    $entries = $card->prices->toCollection();

    expect($entries->where('source', 'cardmarket')->all())->toBe([])
        ->and($entries->where('variant', 'default')->all())->toBe([])
        ->and($entries->pluck('source')->unique()->all())->toBe(['tcgplayer']);
})->with([
    'holo and reverse' => [['holo' => true, 'normal' => true, 'reverse' => true]],
    'holo only' => [['holo' => true, 'normal' => false, 'reverse' => false]],
    'normal and reverse' => [['holo' => false, 'normal' => true, 'reverse' => true]],
]);

test('a tcgplayer entry whose unit is not USD is skipped with a warning naming the card and the unit, never thrown', function () {
    Log::spy();
    Http::fake([
        'api.tcgdex.net/v2/en/cards/me05-116' => Http::response([
            'id' => 'me05-116',
            'localId' => '116',
            'name' => 'Mega Darkrai ex',
            'set' => ['id' => 'me05'],
            'pricing' => [
                'tcgplayer' => ['unit' => 'EUR', 'holofoil' => ['marketPrice' => 10.0]],
            ],
        ], 200),
    ]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('me05-116');

    expect($card->prices->toCollection()->all())->toBe([]);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message) => str_contains($message, 'me05-116') && str_contains($message, 'EUR'))
        ->once();
});

test('a tcgplayer special print whose unit is not USD is skipped, the base prices stay', function () {
    Log::spy();
    $payload = fakeBudewPayload();
    $payload['variants_detailed'][3]['pricing']['tcgplayer']['unit'] = 'DOLLARS';
    Http::fake(['api.tcgdex.net/v2/en/cards/sv08.5-004' => Http::response($payload, 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('sv08.5-004');

    expect($card->prices->toCollection()->pluck('variant')->all())->not->toContain('reverse-holofoil:masterball')
        ->and($card->prices->toCollection()->pluck('variant')->all())->toContain('reverse-holofoil:pokeball', 'normal');
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message) => str_contains($message, 'sv08.5-004') && str_contains($message, 'DOLLARS'))
        ->once();
});

test('a tcgplayer entry with no unit is read as USD', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards/me05-116' => Http::response([
            'id' => 'me05-116',
            'localId' => '116',
            'name' => 'Mega Darkrai ex',
            'set' => ['id' => 'me05'],
            'pricing' => ['tcgplayer' => ['holofoil' => ['marketPrice' => 1.5]]],
        ], 200),
    ]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('me05-116');

    expect($card->prices->toCollection()->map(fn ($p) => [$p->source, $p->marketMinor])->all())
        ->toBe([['tcgplayer', 150]]);
});

test('a cardmarket unit that is not a valid currency code no longer fails the import', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards/me05-116' => Http::response([
            'id' => 'me05-116',
            'localId' => '116',
            'name' => 'Mega Darkrai ex',
            'set' => ['id' => 'me05'],
            'pricing' => ['cardmarket' => ['unit' => 'EURO', 'avg' => 10.0]],
        ], 200),
    ]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('me05-116');

    expect($card->prices->toCollection()->all())->toBe([]);
});

function fakeBudewPayload(): array
{
    // Trimmed real response for sv08.5-004 (Budew, Prismatic Evolutions):
    // a normal + reverse common whose Poké Ball and Master Ball pattern
    // reverses are separate products, each priced on its own entry.
    return [
        'id' => 'sv08.5-004',
        'localId' => '004',
        'name' => 'Budew',
        'set' => ['id' => 'sv08.5', 'name' => 'Prismatic Evolutions'],
        'variants' => ['holo' => false, 'normal' => true, 'reverse' => true],
        'pricing' => [
            'cardmarket' => ['unit' => 'EUR', 'avg' => 0.09, 'avg-holo' => 0.15],
            'tcgplayer' => [
                'unit' => 'USD',
                'normal' => ['marketPrice' => 0.21, 'lowPrice' => 0.01],
                'reverse-holofoil' => ['marketPrice' => 0.32, 'lowPrice' => 0.01],
            ],
        ],
        'variants_detailed' => [
            ['type' => 'normal', 'size' => 'standard', 'pricing' => ['tcgplayer' => ['unit' => 'USD', 'normal' => ['marketPrice' => 0.21]]]],
            ['type' => 'reverse', 'size' => 'standard', 'pricing' => ['tcgplayer' => ['unit' => 'USD', 'reverse-holofoil' => ['marketPrice' => 0.32]]]],
            [
                'type' => 'reverse', 'size' => 'standard', 'foil' => 'pokeball',
                'pricing' => [
                    'cardmarket' => ['unit' => 'EUR', 'avg' => null, 'low' => 0.08, 'trend' => 0.25, 'avg-holo' => 0.46, 'low-holo' => 0.08, 'trend-holo' => 0.43],
                    'tcgplayer' => ['unit' => 'USD', 'holofoil' => ['marketPrice' => 0.58, 'lowPrice' => 0.18]],
                ],
            ],
            [
                'type' => 'reverse', 'size' => 'standard', 'foil' => 'masterball',
                'pricing' => [
                    'tcgplayer' => ['unit' => 'USD', 'holofoil' => ['marketPrice' => 3.28, 'lowPrice' => 2.39]],
                ],
            ],
        ],
    ];
}

test('a special-foil print is priced from its own variants_detailed entry, under its own key', function () {
    Http::fake(['api.tcgdex.net/v2/en/cards/sv08.5-004' => Http::response(fakeBudewPayload(), 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('sv08.5-004');

    $priceOf = fn (string $source, string $variant) => $card->prices->toCollection()
        ->first(fn ($p) => $p->source === $source && $p->variant === $variant);

    expect($priceOf('tcgplayer', 'reverse-holofoil:masterball')->marketMinor)->toBe(328);
    expect($priceOf('tcgplayer', 'reverse-holofoil:masterball')->lowMinor)->toBe(239);
    expect($priceOf('tcgplayer', 'reverse-holofoil:pokeball')->marketMinor)->toBe(58);
    expect($priceOf('cardmarket', 'reverse-holofoil:pokeball'))->toBeNull();
    // The plain reverse keeps its own, much lower price.
    expect($priceOf('tcgplayer', 'reverse-holofoil')->marketMinor)->toBe(32);
});

test('base entries in variants_detailed add no duplicate price rows', function () {
    Http::fake(['api.tcgdex.net/v2/en/cards/sv08.5-004' => Http::response(fakeBudewPayload(), 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('sv08.5-004');

    $keys = $card->prices->toCollection()->map(fn ($p) => $p->source.'|'.$p->variant)->all();

    expect($keys)->toHaveCount(4);
    expect(array_unique($keys))->toHaveCount(4);
});

test('a special print with no pricing of its own, or one this app cannot key, adds no price rows', function () {
    $payload = fakeBudewPayload();
    $payload['variants_detailed'] = [
        ['type' => 'normal', 'stamp' => ['staff']],
        ['type' => 'holo', 'size' => 'jumbo', 'foil' => 'cosmos', 'pricing' => ['tcgplayer' => ['unit' => 'USD', 'holofoil' => ['marketPrice' => 9.99]]]],
    ];
    Http::fake(['api.tcgdex.net/v2/en/cards/sv08.5-004' => Http::response($payload, 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('sv08.5-004');

    expect($card->prices->toCollection()->pluck('variant')->unique()->sort()->values()->all())
        ->toBe(['normal', 'reverse-holofoil']);
});

test('a gold-foil entry that is the card\'s own product is priced as the base print, not a second one', function () {
    Http::fake(['api.tcgdex.net/v2/en/cards/sv08.5-180' => Http::response([
        'id' => 'sv08.5-180', 'localId' => '180', 'name' => 'Terapagos ex',
        'set' => ['id' => 'sv08.5', 'name' => 'Prismatic Evolutions'],
        'variants' => ['holo' => true],
        'pricing' => ['tcgplayer' => ['unit' => 'USD', 'holofoil' => ['productId' => 610535, 'marketPrice' => 40.0]]],
        'variants_detailed' => [[
            'type' => 'holo', 'size' => 'standard', 'foil' => 'gold', 'thirdParty' => ['tcgplayer' => 610535],
            'pricing' => ['tcgplayer' => ['unit' => 'USD', 'holofoil' => ['productId' => 610535, 'marketPrice' => 40.0]]],
        ]],
    ], 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('sv08.5-180');

    expect($card->prices->toCollection()->pluck('variant')->all())->toBe(['holofoil']);
});

test('a special print with only cardmarket figures adds no price row', function () {
    $payload = fakeBudewPayload();
    $payload['variants_detailed'][2]['pricing'] = ['cardmarket' => ['unit' => 'EUR', 'avg' => 1.15, 'low' => 0.5, 'trend' => 1.2]];
    Http::fake(['api.tcgdex.net/v2/en/cards/sv08.5-004' => Http::response($payload, 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('sv08.5-004');

    expect($card->prices->toCollection()->pluck('variant')->all())->not->toContain('reverse-holofoil:pokeball');
});

test('base prices come only from tcgplayer, even where cardmarket prices a special print', function () {
    // me02.5-183 Boss's Orders: its cosmos print is priced on cardmarket only.
    Http::fake(['api.tcgdex.net/v2/en/cards/me02.5-183' => Http::response([
        'id' => 'me02.5-183', 'localId' => '183', 'name' => "Boss's Orders",
        'set' => ['id' => 'me02.5', 'name' => 'Ascended Heroes'],
        'variants' => ['normal' => true, 'reverse' => true, 'holo' => true],
        'pricing' => [
            'cardmarket' => ['unit' => 'EUR', 'idProduct' => 869794, 'avg' => 0.25, 'avg-holo' => 0.63],
            'tcgplayer' => ['unit' => 'USD', 'normal' => ['productId' => 675995, 'marketPrice' => 0.24], 'reverse-holofoil' => ['productId' => 675995, 'marketPrice' => 0.57]],
        ],
        'variants_detailed' => [
            ['type' => 'normal', 'size' => 'standard', 'thirdParty' => ['cardmarket' => 869794, 'tcgplayer' => 675995]],
            ['type' => 'reverse', 'size' => 'standard', 'thirdParty' => ['cardmarket' => 869794, 'tcgplayer' => 675995]],
            ['type' => 'holo', 'size' => 'standard', 'foil' => 'cosmos', 'stamp' => ['player-rewards-program'], 'thirdParty' => ['cardmarket' => 894200, 'tcgplayer' => 704399],
                'pricing' => ['cardmarket' => ['unit' => 'EUR', 'avg' => 1.69]]],
        ],
    ], 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('me02.5-183');
    $prices = $card->prices->toCollection()->mapWithKeys(fn ($p) => [$p->source.'|'.$p->variant => $p->marketMinor])->all();

    expect($prices)->toBe(['tcgplayer|normal' => 24, 'tcgplayer|reverse-holofoil' => 57]);
});

test('a card whose only normal entry is a stamped reprint gets its tcgplayer price and no default entry', function () {
    // Lugia ex sv08.5-082: holo is the card; the only normal is the set-logo reprint.
    Http::fake(['api.tcgdex.net/v2/en/cards/sv08.5-082' => Http::response([
        'id' => 'sv08.5-082', 'localId' => '082', 'name' => 'Lugia ex',
        'set' => ['id' => 'sv08.5', 'name' => 'Prismatic Evolutions'],
        'variants' => ['normal' => true, 'holo' => true],
        'pricing' => [
            'cardmarket' => ['unit' => 'EUR', 'idProduct' => 805500, 'avg' => 2.41],
            'tcgplayer' => ['unit' => 'USD', 'holofoil' => ['productId' => 610437, 'marketPrice' => 3.1]],
        ],
        'variants_detailed' => [
            ['type' => 'holo', 'size' => 'standard', 'thirdParty' => ['cardmarket' => 805500, 'tcgplayer' => 610437]],
            ['type' => 'normal', 'size' => 'standard', 'stamp' => ['set-logo'], 'thirdParty' => ['cardmarket' => 841280]],
        ],
    ], 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('sv08.5-082');

    expect($card->prices->toCollection()->map(fn ($p) => $p->source.'|'.$p->variant)->all())->toBe(['tcgplayer|holofoil']);
});

test('a foil price is not filed under a print the card does not have', function () {
    // me02.5-175 Larry's Komala: no plain holo and no plain reverse — only
    // Poké Ball and Energy pattern reverses, each priced on its own entry.
    Http::fake(['api.tcgdex.net/v2/en/cards/me02.5-175' => Http::response([
        'id' => 'me02.5-175', 'localId' => '175', 'name' => "Larry's Komala",
        'set' => ['id' => 'me02.5', 'name' => 'Ascended Heroes'],
        'variants' => ['normal' => true, 'reverse' => true, 'holo' => false],
        'pricing' => ['cardmarket' => ['unit' => 'EUR', 'idProduct' => 869786, 'avg' => 0.05, 'avg-holo' => 0.21]],
        'variants_detailed' => [
            ['type' => 'normal', 'size' => 'standard', 'thirdParty' => ['cardmarket' => 869786]],
            ['type' => 'reverse', 'size' => 'standard', 'foil' => 'pokeball', 'thirdParty' => ['cardmarket' => 870408]],
            ['type' => 'reverse', 'size' => 'standard', 'foil' => 'energy', 'thirdParty' => ['cardmarket' => 870408]],
        ],
    ], 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('me02.5-175');

    expect($card->prices->toCollection()->all())->toBe([]);
});

test('findCard throws CardNotFoundException on a 404', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards/does-not-exist' => Http::response(null, 404),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->findCard('does-not-exist'))
        ->toThrow(CardNotFoundException::class);
});

test('findSet maps a tcgdex set payload into SetSummaryData', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/sets/me05' => Http::response([
            'id' => 'me05',
            'name' => 'Pitch Black',
            'serie' => ['name' => 'Mega Evolution'],
            'cardCount' => ['total' => 120, 'official' => 84],
            'logo' => 'https://assets.tcgdex.net/en/me/me05/logo',
        ], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $set = $provider->findSet('me05');

    expect($set->tcgdexId)->toBe('me05');
    expect($set->name)->toBe('Pitch Black');
    expect($set->series)->toBe('Mega Evolution');
    // 'official' (84) is the set's PRINTED checklist number — every card,
    // secrets included, still prints e.g. "116/084" on itself — but it
    // undercounts what's actually collectible. 'total' (120) includes
    // secret rares (which this app already imports in full via
    // ImportSetJob/listSetCardIds), so completion % must be measured
    // against it, matching how other TCG trackers represent completion.
    expect($set->cardCount)->toBe(120);
    expect($set->logoUrl)->toBe('https://assets.tcgdex.net/en/me/me05/logo.png');
});

test('findSet reads the official collector abbreviation when tcgdex provides one', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/sets/me02.5' => Http::response([
            'id' => 'me02.5',
            'name' => 'Ascended Heroes',
            'cardCount' => ['total' => 295, 'official' => 217],
            'abbreviation' => ['official' => 'ASC'],
        ], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $set = $provider->findSet('me02.5');

    expect($set->abbreviation)->toBe('ASC');
});

test('findSet leaves the abbreviation null for a set tcgdex has none for', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/sets/basep' => Http::response([
            'id' => 'basep',
            'name' => 'Wizards Black Star Promos',
            'cardCount' => ['total' => 53, 'official' => 53],
        ], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $set = $provider->findSet('basep');

    expect($set->abbreviation)->toBeNull();
});

function fakeTcgdexSetWithCounts(array $cardCount): TcgdexCardCatalogProvider
{
    Http::fake([
        'api.tcgdex.net/v2/en/sets/me06' => Http::response([
            'id' => 'me06',
            'name' => 'Delta Reign',
            'cardCount' => $cardCount,
        ], 200),
    ]);

    return new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
}

test('findSet reads the set\'s variant counts', function () {
    $set = fakeTcgdexSetWithCounts([
        'total' => 120, 'official' => 84, 'normal' => 68, 'holo' => 58, 'reverse' => 74, 'firstEd' => 0,
    ])->findSet('me06');

    expect($set->variantCounts)->toEqual(['normal' => 68, 'holo' => 58, 'reverse' => 74, 'firstEd' => 0]);
});

test('findSet records zero counts as zero, never as missing', function () {
    $set = fakeTcgdexSetWithCounts([
        'total' => 141, 'official' => 103, 'normal' => 0, 'holo' => 0, 'reverse' => 0, 'firstEd' => 0,
    ])->findSet('me06');

    expect($set->variantCounts)->toEqual(['normal' => 0, 'holo' => 0, 'reverse' => 0, 'firstEd' => 0]);
});

test('findSet treats an absent firstEd as zero', function () {
    $set = fakeTcgdexSetWithCounts([
        'total' => 141, 'normal' => 3, 'holo' => 2, 'reverse' => 1,
    ])->findSet('me06');

    expect($set->variantCounts)->toEqual(['normal' => 3, 'holo' => 2, 'reverse' => 1, 'firstEd' => 0]);
});

test('findSet stores no counts when a payload lacks any of normal, holo and reverse', function (array $cardCount) {
    expect(fakeTcgdexSetWithCounts($cardCount)->findSet('me06')->variantCounts)->toBeNull();
})->with([
    'none of them' => [['total' => 141, 'official' => 103]],
    'no reverse' => [['total' => 141, 'normal' => 1, 'holo' => 1]],
    'no holo' => [['total' => 141, 'normal' => 1, 'reverse' => 1]],
    'no normal' => [['total' => 141, 'holo' => 1, 'reverse' => 1]],
]);

test('findSet stores no counts when a count is negative or not a number', function (array $cardCount) {
    expect(fakeTcgdexSetWithCounts($cardCount)->findSet('me06')->variantCounts)->toBeNull();
})->with([
    'negative' => [['total' => 141, 'normal' => -1, 'holo' => 0, 'reverse' => 0]],
    'text' => [['total' => 141, 'normal' => 'many', 'holo' => 0, 'reverse' => 0]],
    'float' => [['total' => 141, 'normal' => 1.5, 'holo' => 0, 'reverse' => 0]],
    'null' => [['total' => 141, 'normal' => null, 'holo' => 0, 'reverse' => 0]],
]);

test('findSet drops every key of the payload that is not a known count', function () {
    $set = fakeTcgdexSetWithCounts([
        'total' => 141, 'official' => 103, 'normal' => 1, 'holo' => 2, 'reverse' => 3, 'firstEd' => 4, 'surprise' => 9,
    ])->findSet('me06');

    expect(array_keys($set->variantCounts))->toEqualCanonicalizing(['normal', 'holo', 'reverse', 'firstEd']);
});

test('findSet throws SetNotFoundException on a 404', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/sets/does-not-exist' => Http::response(null, 404),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->findSet('does-not-exist'))
        ->toThrow(SetNotFoundException::class);
});

test('findCard rejects an ID shaped like an absolute URL without making any HTTP call', function () {
    Http::fake();

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->findCard('https://evil.example/x'))
        ->toThrow(InvalidTcgdexIdException::class);

    Http::assertNothingSent();
});

test('findSet rejects an ID shaped like an absolute URL without making any HTTP call', function () {
    Http::fake();

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->findSet('https://evil.example/x'))
        ->toThrow(InvalidTcgdexIdException::class);

    Http::assertNothingSent();
});

test('listSetCardIds rejects an ID shaped like an absolute URL without making any HTTP call', function () {
    Http::fake();

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->listSetCardIds('https://evil.example/x'))
        ->toThrow(InvalidTcgdexIdException::class);

    Http::assertNothingSent();
});

test('findCard accepts a real dotted tcgdex set ID (e.g. a "half set" like sv08.5)', function () {
    $payload = fakeTcgdexCardPayload();
    $payload['id'] = 'sv08.5-048';
    $payload['localId'] = '048';
    $payload['name'] = 'Pupitar';
    $payload['set'] = ['id' => 'sv08.5', 'name' => 'Prismatic Evolutions'];

    Http::fake([
        'api.tcgdex.net/v2/en/cards/sv08.5-048' => Http::response($payload, 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $card = $provider->findCard('sv08.5-048');

    expect($card->tcgdexId)->toBe('sv08.5-048');
    expect($card->setTcgdexId)->toBe('sv08.5');
});

test('findCard still rejects a path-traversal-shaped ID (consecutive dots) without making any HTTP call', function () {
    Http::fake();

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->findCard('..-..'))
        ->toThrow(InvalidTcgdexIdException::class);
    expect(fn () => $provider->findCard('me05-116/../secret'))
        ->toThrow(InvalidTcgdexIdException::class);

    Http::assertNothingSent();
});

test('listSetCardIds returns the zero-padded local card IDs prefixed with the set ID', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/sets/me05' => Http::response([
            'id' => 'me05',
            'name' => 'Pitch Black',
            'cards' => [
                ['id' => 'me05-006', 'localId' => '006', 'name' => 'Sinistcha'],
                ['id' => 'me05-007', 'localId' => '007', 'name' => 'Heatran'],
            ],
        ], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $ids = $provider->listSetCardIds('me05');

    expect($ids)->toBe(['me05-006', 'me05-007']);
});

test('findCard throws MalformedCatalogResponseException when a required field is missing', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards/me05-116' => Http::response([
            // 'id' is missing entirely
            'localId' => '116',
            'name' => 'Mega Darkrai ex',
            'set' => ['id' => 'me05'],
        ], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->findCard('me05-116'))
        ->toThrow(MalformedCatalogResponseException::class);
});

test('findSet throws MalformedCatalogResponseException when a required field is missing', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/sets/me05' => Http::response([
            // 'name' is missing entirely
            'id' => 'me05',
        ], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->findSet('me05'))
        ->toThrow(MalformedCatalogResponseException::class);
});

test('searchCardsByName maps tcgdex brief results into CardSummaryData', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards*' => Http::response([
            ['id' => 'me05-048', 'localId' => '048', 'name' => 'Mega Darkrai ex', 'image' => 'https://assets.tcgdex.net/en/me/me05/048'],
            ['id' => 'me05-101', 'localId' => '101', 'name' => 'Mega Darkrai ex', 'image' => 'https://assets.tcgdex.net/en/me/me05/101'],
        ], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $results = $provider->searchCardsByName('Mega Darkrai');

    expect($results)->toHaveCount(2);
    expect($results[0]->tcgdexId)->toBe('me05-048');
    expect($results[0]->setTcgdexId)->toBe('me05');
    expect($results[0]->localId)->toBe('048');
    expect($results[0]->imageUrl)->toBe('https://assets.tcgdex.net/en/me/me05/048/high.webp');

    Http::assertSent(function ($request) {
        // Guzzle/Laravel's array-form query encoding uses %20 for spaces
        // (RFC 3986), not '+' — verified against this app's HTTP client.
        return $request->url() === 'https://api.tcgdex.net/v2/en/cards?name=Mega%20Darkrai&pagination%3Apage=1&pagination%3AitemsPerPage=24';
    });
});

test('searchCardsByName includes set.id in the request when a set filter is given', function () {
    Http::fake(['api.tcgdex.net/v2/en/cards*' => Http::response([], 200)]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $provider->searchCardsByName('Pikachu', 'sv02');

    Http::assertSent(function ($request) {
        return $request->url() === 'https://api.tcgdex.net/v2/en/cards?name=Pikachu&set.id=sv02&pagination%3Apage=1&pagination%3AitemsPerPage=24';
    });
});

test('searchCardsByName omits set.id from the request when no set filter is given', function () {
    Http::fake(['api.tcgdex.net/v2/en/cards*' => Http::response([], 200)]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $provider->searchCardsByName('Pikachu');

    Http::assertSent(function ($request) {
        return $request->url() === 'https://api.tcgdex.net/v2/en/cards?name=Pikachu&pagination%3Apage=1&pagination%3AitemsPerPage=24';
    });
});

test('searchCardsByName always paginates server-side, so a common name can never return an unbounded wall of results', function () {
    // tcgdex returns every match in one response unless pagination:page /
    // pagination:itemsPerPage are sent (https://tcgdex.dev/rest/filtering-sorting-pagination#pagination)
    // — omitting them was the actual root cause of the "Pikachu" search
    // returning 200+ tiles. Defaulting to page 1 keeps this safe even for
    // an unfiltered search on the very first call.
    Http::fake(['api.tcgdex.net/v2/en/cards*' => Http::response([], 200)]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $provider->searchCardsByName('Pikachu');

    Http::assertSent(function ($request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query['pagination:page'] === '1' && $query['pagination:itemsPerPage'] === '24';
    });
});

test('searchCardsByName requests a later page when asked, for loading more results', function () {
    Http::fake(['api.tcgdex.net/v2/en/cards*' => Http::response([], 200)]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    $provider->searchCardsByName('Pikachu', null, page: 3);

    Http::assertSent(function ($request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query['pagination:page'] === '3' && $query['pagination:itemsPerPage'] === '24';
    });
});

test('MalformedCatalogResponseException::forSearch strips control characters from the query to prevent log injection', function () {
    $exception = MalformedCatalogResponseException::forSearch("Darkrai\r\n[2026-09-14 12:00:00] production.CRITICAL: forged log entry", 'response body is not a JSON array.');

    expect($exception->getMessage())->not->toContain("\r");
    expect($exception->getMessage())->not->toContain("\n");
});

test('searchCardsByName throws MalformedCatalogResponseException when the response is not a list', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards*' => Http::response(['id' => 'not-a-list'], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->searchCardsByName('Mega Darkrai'))
        ->toThrow(MalformedCatalogResponseException::class);
});

test('searchCardsByName throws MalformedCatalogResponseException when a result entry is missing required fields', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards*' => Http::response([
            ['localId' => '048', 'name' => 'Mega Darkrai ex'], // 'id' missing
        ], 200),
    ]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));

    expect(fn () => $provider->searchCardsByName('Mega Darkrai'))
        ->toThrow(MalformedCatalogResponseException::class);
});

test('searchCardsByName sends the query as a URL parameter, never string-interpolated into the path', function () {
    Http::fake(['api.tcgdex.net/v2/en/cards*' => Http::response([], 200)]);

    $provider = new TcgdexCardCatalogProvider(config('tcgdex.base_url'));
    // A query containing "://" must never be able to redirect the request —
    // because this goes through Http::get('cards', ['name' => $query]) as a
    // query-string parameter (Guzzle-encoded), not string interpolation into
    // the path, there is no absolute-URL-override risk here at all.
    $provider->searchCardsByName('https://evil.example/x');

    Http::assertSent(function ($request) {
        return str_starts_with($request->url(), 'https://api.tcgdex.net/v2/en/cards?name=');
    });
});

test('a placeholder card is priced from tcgplayer alone, under the labels tcgplayer carries', function () {
    Http::fake(['api.tcgdex.net/v2/en/cards/me06-001' => Http::response([
        'id' => 'me06-001', 'localId' => '001', 'name' => 'Mega Rayquaza Cap',
        'set' => ['id' => 'me06', 'name' => 'Delta Reign'],
        'variants' => ['normal' => true, 'holo' => false, 'reverse' => false],
        'variants_detailed' => [['type' => 'normal', 'size' => 'standard', 'variantId' => 'generated']],
        'pricing' => [
            'cardmarket' => ['unit' => 'EUR', 'avg' => 0.25, 'avg-holo' => 0.63],
            'tcgplayer' => ['unit' => 'USD', 'normal' => ['marketPrice' => 0.24], 'reverse-holofoil' => ['marketPrice' => 0.57]],
        ],
    ], 200)]);

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('me06-001');

    expect($card->prices->toCollection()->map(fn ($p) => $p->source.'|'.$p->variant)->all())
        ->toBe(['tcgplayer|normal', 'tcgplayer|reverse-holofoil']);
});

function fakeStampedCard(string $id, array $variants, array $detailed, array $tcgplayer): void
{
    Http::fake(["api.tcgdex.net/v2/en/cards/{$id}" => Http::response([
        'id' => $id, 'localId' => substr($id, strrpos($id, '-') + 1), 'name' => 'Stamped card',
        'set' => ['id' => explode('-', $id)[0], 'name' => 'Set'],
        'variants' => $variants,
        'variants_detailed' => $detailed,
        'pricing' => ['tcgplayer' => ['unit' => 'USD', 'updated' => '2026-12-16T10:14:05.838Z', ...$tcgplayer]],
    ], 200)]);
}

test('a lone stamped normal print that tcgplayer sells as Holofoil is priced under normal, with its subtype kept', function () {
    // 30th-001 Exeggcute: tcgdex catalogs a stamped normal; TCGplayer has one product, labelled Holofoil.
    fakeStampedCard('30th-001',
        ['normal' => true, 'holo' => false, 'reverse' => false],
        [['type' => 'normal', 'size' => 'standard', 'stamp' => ['30th-anniversary'], 'thirdParty' => ['tcgplayer' => 716435]]],
        ['holofoil' => ['productId' => 716435, 'marketPrice' => 0.16, 'lowPrice' => 0.01]],
    );

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('30th-001');

    $prices = $card->prices->toCollection();
    expect($prices->map(fn ($p) => $p->source.'|'.$p->variant)->all())->toBe(['tcgplayer|normal'])
        ->and($prices->first()->raw['subType'])->toBe('Holofoil')
        ->and($prices->first()->raw['productId'])->toBe(716435)
        ->and($prices->first()->marketMinor)->toBe(16);
});

test('a stamped holo promo that tcgplayer sells as Normal is priced under holofoil', function () {
    // mep-004: holo is the only print the catalog offers; TCGplayer files the product under Normal.
    fakeStampedCard('mep-004',
        ['normal' => false, 'holo' => true, 'reverse' => false],
        [['type' => 'holo', 'size' => 'standard', 'stamp' => ['staff'], 'thirdParty' => ['tcgplayer' => 650001]]],
        ['normal' => ['productId' => 650001, 'marketPrice' => 4.5]],
    );

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('mep-004');

    $prices = $card->prices->toCollection();
    expect($prices->map(fn ($p) => $p->variant)->all())->toBe(['holofoil'])
        ->and($prices->first()->raw['subType'])->toBe('Normal');
});

test('a price label the card offers keeps its key and gains no subtype', function () {
    fakeStampedCard('mep-002',
        ['normal' => false, 'holo' => true, 'reverse' => false],
        [['type' => 'holo', 'size' => 'standard', 'thirdParty' => ['tcgplayer' => 650002]]],
        ['holofoil' => ['productId' => 650002, 'marketPrice' => 1.0]],
    );

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('mep-002');

    $prices = $card->prices->toCollection();
    expect($prices->map(fn ($p) => $p->variant)->all())->toBe(['holofoil'])
        ->and($prices->first()->raw)->not->toHaveKey('subType');
});

test('a product shared by two labels, or by two entries, is not re-keyed', function (array $detailed, array $tcgplayer) {
    fakeStampedCard('xx01-001',
        ['normal' => true, 'holo' => true, 'reverse' => false],
        $detailed,
        $tcgplayer,
    );

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('xx01-001');

    expect($card->prices->toCollection()->map(fn ($p) => $p->variant)->all())->toBe(array_keys($tcgplayer));
})->with([
    'two entries carry the product' => [
        [
            ['type' => 'normal', 'size' => 'standard', 'stamp' => ['staff'], 'thirdParty' => ['tcgplayer' => 700]],
            ['type' => 'holo', 'size' => 'standard', 'stamp' => ['staff'], 'thirdParty' => ['tcgplayer' => 700]],
        ],
        ['reverse-holofoil' => ['productId' => 700, 'marketPrice' => 2.0]],
    ],
    'two labels carry the product' => [
        [['type' => 'normal', 'size' => 'standard', 'stamp' => ['staff'], 'thirdParty' => ['tcgplayer' => 701]]],
        ['reverse-holofoil' => ['productId' => 701, 'marketPrice' => 2.0], 'unknown' => ['productId' => 701, 'marketPrice' => 2.5]],
    ],
]);

test('a label is not re-keyed onto a print the same block already prices under its own label', function () {
    fakeStampedCard('xx02-001',
        ['normal' => true, 'holo' => false, 'reverse' => false],
        [['type' => 'normal', 'size' => 'standard', 'stamp' => ['staff'], 'thirdParty' => ['tcgplayer' => 716435]]],
        ['normal' => ['productId' => 111111, 'marketPrice' => 0.5], 'holofoil' => ['productId' => 716435, 'marketPrice' => 0.16]],
    );

    $card = (new TcgdexCardCatalogProvider(config('tcgdex.base_url')))->findCard('xx02-001');

    expect($card->prices->toCollection()->map(fn ($p) => $p->variant)->all())->toBe(['normal', 'holofoil']);
});
