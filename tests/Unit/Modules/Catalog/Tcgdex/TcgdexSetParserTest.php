<?php

declare(strict_types=1);

use App\Modules\Catalog\Data\SetSummaryData;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Tcgdex\TcgdexSetParser;

/** @param  array<string, mixed>  $changes */
function parsedSet(array $changes = []): SetSummaryData
{
    return (new TcgdexSetParser)->set('me05', [...['id' => 'me05', 'name' => 'Pitch Black'], ...$changes]);
}

test('a set payload becomes a summary', function () {
    $set = parsedSet([
        'serie' => ['name' => 'Mega Evolution'],
        'releaseDate' => '2026-07-17',
        'cardCount' => ['total' => 120, 'official' => 84],
        'logo' => 'https://assets.tcgdex.net/en/me/me05/logo',
        'abbreviation' => ['official' => 'PBL'],
    ]);

    expect([$set->series, $set->releasedOn?->toDateString(), $set->cardCount, $set->logoUrl, $set->abbreviation])
        ->toBe(['Mega Evolution', '2026-07-17', 120, 'https://assets.tcgdex.net/en/me/me05/logo.png', 'PBL']);
});

test('a set without a usable id or name is rejected', function (mixed $json) {
    expect(fn () => (new TcgdexSetParser)->set('me05', $json))->toThrow(MalformedCatalogResponseException::class);
})->with(['text' => ['x'], 'no id' => [['name' => 'n']], 'a numeric name' => [['id' => 'me05', 'name' => 5]]]);

test('a wrongly typed optional set field is left empty', function (array $changes, string $property, mixed $expected) {
    expect(parsedSet($changes)->{$property})->toBe($expected);
})->with([
    'total as text' => [['cardCount' => ['total' => '84']], 'cardCount', null],
    'total as a whole float' => [['cardCount' => ['total' => 84.0]], 'cardCount', 84],
    'total as a fraction' => [['cardCount' => ['total' => 84.5]], 'cardCount', null],
    'only official' => [['cardCount' => ['official' => 84]], 'cardCount', 84],
    'cardCount as a number' => [['cardCount' => 84], 'cardCount', null],
    'series name as a number' => [['serie' => ['name' => 5]], 'series', null],
    'serie as text' => [['serie' => 'S'], 'series', null],
    'abbreviation as text' => [['abbreviation' => 'ABC'], 'abbreviation', null],
    'abbreviation as a number' => [['abbreviation' => ['official' => 5]], 'abbreviation', null],
    'logo as a number' => [['logo' => 5], 'logoUrl', null],
    'logo on a foreign host' => [['logo' => 'https://evil.test/logo'], 'logoUrl', null],
]);

test('a release date that is not a date rejects the set', function (mixed $date) {
    expect(fn () => parsedSet(['releaseDate' => $date]))->toThrow(MalformedCatalogResponseException::class, 'releaseDate');
})->with(['a word' => ['garbage'], 'a number' => [2026], 'empty' => ['']]);

test('the card ids of a set are read, and a set without cards has none', function () {
    $parser = new TcgdexSetParser;

    expect($parser->cardIds('me05', ['cards' => [['id' => 'me05-001'], ['id' => 'me05-002']]]))->toBe(['me05-001', 'me05-002'])
        ->and($parser->cardIds('me05', ['id' => 'me05']))->toBe([]);
});

test('a card list that cannot be read rejects the set', function (mixed $cards) {
    expect(fn () => (new TcgdexSetParser)->cardIds('me05', ['cards' => $cards]))
        ->toThrow(MalformedCatalogResponseException::class, 'me05');
})->with([
    'text' => ['x'],
    'null' => [null],
    'an entry without an id' => [[['name' => 'n']]],
    'a numeric id' => [[['id' => 5]]],
    'an entry that is text' => [['me05-001']],
]);

test('a listing keeps the entries that have an id and a name', function () {
    $rows = (new TcgdexSetParser)->listing([
        ['id' => 'a', 'name' => 'A', 'cardCount' => ['official' => 3]],
        ['id' => 5, 'name' => 'B'],
        'x',
    ]);

    expect($rows)->toBe([['id' => 'a', 'name' => 'A', 'cardCount' => 3, 'logoUrl' => null]]);
});

test('a listing with nothing usable is rejected', function (mixed $json) {
    expect(fn () => (new TcgdexSetParser)->listing($json))->toThrow(MalformedCatalogResponseException::class);
})->with(['text' => ['x'], 'an object' => [['a' => 1]], 'empty' => [[]]]);

test('search results become card summaries', function () {
    $results = (new TcgdexSetParser)->search('pika', [['id' => 'me05-001', 'localId' => '001', 'name' => 'Pikachu']]);

    expect([$results[0]->setTcgdexId, $results[0]->imageUrl])->toBe(['me05', null]);
});

test('a search body or entry that cannot be read is rejected', function (mixed $json) {
    expect(fn () => (new TcgdexSetParser)->search('pika', $json))->toThrow(MalformedCatalogResponseException::class);
})->with([
    'text' => ['x'],
    'an entry that is text' => [['x']],
    'no localId' => [[['id' => 'a-1', 'name' => 'n']]],
    'a numeric image' => [[['id' => 'a-1', 'localId' => '1', 'name' => 'n', 'image' => 5]]],
]);
