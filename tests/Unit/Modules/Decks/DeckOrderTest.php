<?php

declare(strict_types=1);

use App\Modules\Decks\Rules\DeckOrder;
use Tests\Support\DeckVectors as V;

dataset('order vectors', fn () => V::dataset('order.json'));

it('orders every deck exactly as Decklist does', function (array $input, array $expected): void {
    $actual = DeckOrder::sort($input['deck'], V::lookup(V::cardsOf($input)));

    expect(V::canonical($actual))->toBe(V::canonical($expected));
})->with('order vectors');

it('sorts every card name in the same order as the en-US ICU collation the browser uses', function (): void {
    $vector = V::json('collation.json');
    $names = $vector['names'];
    shuffle($names);

    expect(DeckOrder::sortNames($names))->toBe(V::json('collation.json')['names']);
});

it('keeps an entry missing from the index in the unavailable group', function (): void {
    $sorted = DeckOrder::sort([['s' => 'GONE', 'c' => '001', 'q' => 2]], fn () => null);

    expect($sorted)->toBe(['pokemon' => [], 'trainer' => [], 'energy' => [], 'unavailable' => [['s' => 'GONE', 'c' => '001', 'q' => 2]]]);
});
