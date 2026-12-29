<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

/** What came of asking to put a card on a wishlist. */
enum WishlistAddResult
{
    case Added;
    case Exists;
    case Owned;
    case Full;
}
