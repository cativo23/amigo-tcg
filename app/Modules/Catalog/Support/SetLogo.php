<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Providers\TcgdexCardCatalogProvider;

/**
 * The logo to show for a set: the one tcgdex announces, on its own asset
 * host, else the one the app knows for a set tcgdex announces none for.
 */
final class SetLogo
{
    /** tcgdex hosts this file but its API does not announce it. */
    private const THIRTIETH = TcgdexCardCatalogProvider::LOGO_URL_PREFIX.'en/me/30th/logo.png';

    public static function url(string $setTcgdexId, ?string $announced): ?string
    {
        if ($announced !== null && str_starts_with($announced, TcgdexCardCatalogProvider::LOGO_URL_PREFIX)) {
            return $announced;
        }

        return match ($setTcgdexId) {
            // The Classic Collection has no logo of its own.
            '30th', '30th-c' => self::THIRTIETH,
            // tcgdex has no file for Delta Reign, so the app ships one.
            'me06' => asset('images/set-logos/me06.png'),
            default => null,
        };
    }
}
