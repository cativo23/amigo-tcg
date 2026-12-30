<?php

declare(strict_types=1);

use App\Modules\Catalog\Data\CardDetailData;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Tcgdex\TcgdexCardParser;

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function cardPayload(array $changes = []): array
{
    return [...[
        'id' => 'me05-001',
        'localId' => '001',
        'name' => 'Some Card',
        'set' => ['id' => 'me05'],
        'rarity' => 'Common',
        'image' => 'https://assets.tcgdex.net/en/me/me05/001',
        'variants' => ['normal' => true],
        'pricing' => ['tcgplayer' => ['normal' => ['marketPrice' => 1]]],
    ], ...$changes];
}

function parsedCard(mixed $json): CardDetailData
{
    return (new TcgdexCardParser)->parse('me05-001', $json);
}

test('a payload becomes a card with its prices, keeping the payload untouched', function () {
    $payload = cardPayload(['extra' => ['kept' => true]]);
    $card = parsedCard($payload);

    expect($card->tcgdexId)->toBe('me05-001')
        ->and($card->setTcgdexId)->toBe('me05')
        ->and($card->localId)->toBe('001')
        ->and($card->rarity)->toBe('Common')
        ->and($card->officialImageUrl)->toBe('https://assets.tcgdex.net/en/me/me05/001/high.webp')
        ->and($card->prices->count())->toBe(1)
        ->and($card->raw)->toBe($payload);
});

test('a body that is not an object rejects the card', function (mixed $json) {
    expect(fn () => parsedCard($json))->toThrow(MalformedCatalogResponseException::class, 'not a JSON object');
})->with(['text' => ['x'], 'null' => [null], 'a number' => [5]]);

test('a missing or wrongly typed required field rejects the card', function (array $changes, string $field) {
    expect(fn () => parsedCard(cardPayload($changes)))->toThrow(MalformedCatalogResponseException::class, $field);
})->with([
    'id' => [['id' => 5], '"id"'],
    'name' => [['name' => null], '"name"'],
    'localId' => [['localId' => 1], '"localId"'],
    'set' => [['set' => 'me05'], '"set.id"'],
    'set.id' => [['set' => ['id' => 5]], '"set.id"'],
]);

test('a wrongly typed optional field is left empty and the card still parses', function (array $changes, string $property, mixed $expected) {
    expect(parsedCard(cardPayload($changes))->{$property})->toBe($expected);
})->with([
    'rarity as a number' => [['rarity' => 123], 'rarity', null],
    'variants as text' => [['variants' => 'x'], 'variants', []],
    'variants as a list' => [['variants' => ['normal']], 'variants', ['normal']],
    'image as a number' => [['image' => 123], 'officialImageUrl', null],
    'image as a list' => [['image' => ['x']], 'officialImageUrl', null],
]);

test('pricing that is not an object gives a card with no prices', function () {
    expect(parsedCard(cardPayload(['pricing' => 'x']))->prices->count())->toBe(0);
});
