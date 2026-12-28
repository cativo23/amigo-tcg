<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

/**
 * The size of a card image a tile asks for. tcgdex serves every card in two
 * sizes side by side (.../high.webp and .../low.webp) and the catalog stores
 * the high one, which is far more than a 245px tile needs.
 */
final class CardImage
{
    /** How wide a grid tile shows: two to a row on a phone, else around the grid's `--col-w` track. */
    public const TILE_SIZES = '(max-width: 679px) 45vw, clamp(150px, 11.2vw, 224px)';

    private const TCGDEX_ASSETS = 'https://assets.tcgdex.net/';

    public static function tile(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        return self::hasBothSizes($url) ? substr($url, 0, -strlen('high.webp')).'low.webp' : $url;
    }

    /** Both sizes by their pixel width, so a dense screen can take the large one; null when there is only one. */
    public static function srcset(?string $url): ?string
    {
        if ($url === null || ! self::hasBothSizes($url)) {
            return null;
        }

        return self::tile($url).' 245w, '.$url.' 600w';
    }

    private static function hasBothSizes(string $url): bool
    {
        return str_starts_with($url, self::TCGDEX_ASSETS) && str_ends_with($url, '/high.webp');
    }
}
