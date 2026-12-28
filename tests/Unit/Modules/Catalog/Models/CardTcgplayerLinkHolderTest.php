<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Models\Set;

function holderCard(string $localId): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'mep'], ['name' => 'mep']);

    return Card::create(['tcgdex_id' => "mep-{$localId}", 'set_id' => $set->id, 'local_id' => $localId, 'name' => $localId]);
}

function heldLink(Card $card, string $variant): CardTcgplayerLink
{
    return CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => $variant, 'product_id' => 709969, 'sub_type' => 'Holofoil', 'group_id' => 24451, 'method' => 'admin']);
}

test('holderOf returns the link another card holds on the product and subtype', function () {
    $link = heldLink(holderCard('055'), 'holofoil');
    $other = holderCard('056');

    expect(CardTcgplayerLink::holderOf(709969, 'Holofoil', $other->id, 'holofoil')?->id)->toBe($link->id);
});

test('holderOf returns the link another variant of the same card holds', function () {
    $card = holderCard('055');
    $link = heldLink($card, 'holofoil');

    expect(CardTcgplayerLink::holderOf(709969, 'Holofoil', $card->id, 'normal')?->id)->toBe($link->id);
});

test('holderOf does not count the print\'s own link', function () {
    $card = holderCard('055');
    heldLink($card, 'holofoil');

    expect(CardTcgplayerLink::holderOf(709969, 'Holofoil', $card->id, 'holofoil'))->toBeNull();
});

test('holderOf ignores another subtype of the product', function () {
    heldLink(holderCard('055'), 'holofoil');
    $other = holderCard('056');

    expect(CardTcgplayerLink::holderOf(709969, 'Normal', $other->id, 'normal'))->toBeNull();
});
