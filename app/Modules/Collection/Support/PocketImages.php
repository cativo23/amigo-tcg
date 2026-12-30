<?php

declare(strict_types=1);

namespace App\Modules\Collection\Support;

use App\Modules\Catalog\Models\CardTcgplayerLink;

/**
 * The picture of each pattern reverse, from the TCGplayer product that prices
 * it. A pattern is a product of its own, so its picture shows the pattern;
 * the plain prints share one product and are left to the card's image. The
 * address is built from the integer product id alone.
 */
final class PocketImages
{
    private const URL = 'https://tcgplayer-cdn.tcgplayer.com/product/%d_in_600x600.jpg';

    /**
     * @param  array<int, int>  $cardIds
     * @return array<int, array<string, string>> card id => print key => image URL
     */
    public static function for(array $cardIds): array
    {
        $images = [];

        $links = CardTcgplayerLink::query()
            ->whereIn('card_id', $cardIds)
            // A pattern key: a foil and no stamp.
            ->where('variant', 'like', 'reverse-holofoil:%')
            ->where('variant', 'not like', '%+%')
            ->get(['card_id', 'variant', 'product_id']);

        foreach ($links as $link) {
            $images[$link->card_id][$link->variant] = sprintf(self::URL, $link->product_id);
        }

        return $images;
    }
}
