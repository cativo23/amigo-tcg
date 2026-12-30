<?php

declare(strict_types=1);

use App\Modules\Catalog\Providers\TcgdexCardCatalogProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The provider's whole output over payloads captured from the live API. The
 * files in expected/ are what it returned for them; a difference is a change in
 * what a sync stores.
 */
function tcgdexFixture(string $name): mixed
{
    return json_decode((string) file_get_contents(base_path("tests/Fixtures/tcgdex/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
}

function tcgdexFixtureProvider(string $path, string $fixture): TcgdexCardCatalogProvider
{
    Cache::flush();
    Http::fake(["api.tcgdex.net/v2/en/{$path}" => Http::response(tcgdexFixture($fixture), 200)]);

    return new TcgdexCardCatalogProvider('https://api.tcgdex.net/v2/en');
}

/** A value as it reads back from JSON, so types compare the way they are stored. */
function asStored(mixed $value): mixed
{
    return json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);
}

test('a card maps to the same data as before', function (string $id) {
    $card = tcgdexFixtureProvider("cards/{$id}", "card-{$id}")->findCard($id);

    expect(asStored($card->toArray()))->toBe(tcgdexFixture("expected/card-{$id}"))
        ->and($card->raw)->toBe(tcgdexFixture("card-{$id}"));
})->with(['me05-116', 'sv08.5-004', 'sv08.5-180', 'me03-068', 'sv01-001', 'base1-4', '2021swsh-1']);

test('a set maps to the same data as before', function () {
    $set = tcgdexFixtureProvider('sets/sv08.5', 'set-sv08.5')->findSet('sv08.5');

    expect(asStored($set->toArray()))->toBe(tcgdexFixture('expected/set-sv08.5'));
});

test('a set lists the same card ids as before', function () {
    $ids = tcgdexFixtureProvider('sets/sv08.5', 'set-sv08.5')->listSetCardIds('sv08.5');

    expect($ids)->toBe(tcgdexFixture('expected/set-card-ids'));
});

test('the set listing maps to the same data as before', function () {
    $sets = tcgdexFixtureProvider('sets', 'sets-listing')->listSets();

    expect(asStored(array_map(fn ($set) => $set->toArray(), $sets)))->toBe(tcgdexFixture('expected/sets-listing'));
});

test('a search page maps to the same results as before', function () {
    $results = tcgdexFixtureProvider('cards*', 'search-page')->searchCardsByName('Pikachu');

    expect(asStored(array_map(fn ($card) => $card->toArray(), $results)))->toBe(tcgdexFixture('expected/search-page'));
});
