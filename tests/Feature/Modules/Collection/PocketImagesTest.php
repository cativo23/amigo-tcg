<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Collection\Support\PocketImages;

test('a pattern pocket takes its own product picture, other versions keep the card\'s', function () {
    $card = budewCard();
    foreach ([['normal', 610359, 'Normal'], ['reverse-holofoil', 610359, 'Reverse Holofoil'], ['reverse-holofoil:pokeball', 610539, 'Holofoil']] as [$variant, $product, $subType]) {
        CardTcgplayerLink::create([
            'card_id' => $card->id, 'variant' => $variant, 'product_id' => $product,
            'sub_type' => $subType, 'group_id' => 23821, 'method' => 'tcgdex-price',
        ]);
    }

    expect(PocketImages::for([$card->id]))->toBe([
        $card->id => ['reverse-holofoil:pokeball' => 'https://tcgplayer-cdn.tcgplayer.com/product/610539_in_600x600.jpg'],
    ]);
});
