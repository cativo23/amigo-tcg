<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Support\MasterBinder;

/** A four-print Budew at number 004, with the given copies held. */
function binderBudew(array $held, array $prices = []): Card
{
    $card = budewCard();
    $collection = Collection::factory()->create();

    foreach ($held as $variant) {
        CollectionItem::firstOrCreate(
            ['collection_id' => $collection->id, 'card_id' => $card->id, 'variant' => $variant, 'condition' => 'NM'],
            ['card_tcgdex_id' => $card->tcgdex_id, 'quantity' => 1],
        );
    }

    foreach ($prices as $variant => $minor) {
        CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => $variant, 'captured_on' => today(), 'market_minor' => $minor]);
    }

    return $card->load(['collectionItems' => fn ($q) => $q->withoutGlobalScopes(), 'priceSnapshots']);
}

test('each print is a pocket, filled only by its own copy', function () {
    $binder = MasterBinder::of([binderBudew(['normal'])], 1);

    expect(array_column($binder->pockets, 'variant'))->toBe(['normal', 'reverse-holofoil', 'reverse-holofoil:pokeball', 'reverse-holofoil:masterball'])
        ->and(array_column($binder->pockets, 'filled'))->toBe([true, false, false, false])
        ->and(array_column($binder->pockets, 'label'))->toBe(['Normal', 'Reverse', 'Poké Ball', 'Master Ball'])
        ->and($binder->owned)->toBe(1)
        ->and($binder->total)->toBe(4);
});

test('a missing print costs only its own price, and an unpriced one is counted as unpriced', function () {
    $binder = MasterBinder::of([binderBudew(['normal'], [
        'normal' => 500, 'reverse-holofoil' => 40, 'reverse-holofoil:pokeball' => 300,
    ])], 1);

    expect($binder->missingTotal)->toBe(340)
        ->and($binder->missingPriced)->toBe(2)
        ->and($binder->missing())->toBe(3);
});

test('a number the catalogue has not imported is one empty unpriced pocket', function () {
    $binder = MasterBinder::of([binderBudew([])], 5);

    expect($binder->total)->toBe(8)
        ->and($binder->owned)->toBe(0)
        ->and($binder->missingPriced)->toBe(0);
});

test('the strip has one slot per pocket, the unimported numbers grey', function () {
    $set = Set::create(['tcgdex_id' => 'x', 'name' => 'X']);
    $plain = Card::create(['tcgdex_id' => 'x-1', 'set_id' => $set->id, 'local_id' => '1', 'name' => 'A']);
    $plain->load('collectionItems', 'priceSnapshots');

    $binder = MasterBinder::of([$plain, binderBudew(['reverse-holofoil'])], 6);
    $states = array_count_values(array_column($binder->strip, 'state'));

    expect($binder->strip)->toHaveCount($binder->total)
        ->and($binder->total)->toBe(9)
        ->and($states)->toBe(['missing' => 4, 'absent' => 4, 'owned' => 1]);
});

test('lettered numbers past the total keep the strip and the figures equal', function () {
    $set = Set::create(['tcgdex_id' => 'x', 'name' => 'X']);
    $cards = array_map(function (string $number) use ($set): Card {
        $card = Card::create(['tcgdex_id' => "x-{$number}", 'set_id' => $set->id, 'local_id' => $number, 'name' => $number]);

        return $card->load('collectionItems', 'priceSnapshots');
    }, ['1', '3', 'TG1', 'TG2']);

    $binder = MasterBinder::of($cards, 3);

    expect($binder->total)->toBe(4)
        ->and($binder->strip)->toHaveCount(4);
});

test('copies that fill no pocket are reported per card', function () {
    $card = binderBudew(['normal', 'holofoil:cosmos+player-rewards-program', null]);

    expect(MasterBinder::of([$card], 1)->unfilled)->toBe([$card->id => 2]);
});

test('merged copies that fill no pocket are counted one by one', function () {
    $card = binderBudew(['holofoil:cosmos']);
    $card->collectionItems->first()->update(['quantity' => 3]);

    expect(MasterBinder::of([$card], 1)->unfilled)->toBe([$card->id => 3]);
});
