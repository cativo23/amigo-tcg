<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Modules\Collection\Models\CollectionSale;

final readonly class SaleResult
{
    /** @param int $remaining copies left in the stack, read under the same lock */
    public function __construct(public CollectionSale $sale, public int $remaining) {}
}
