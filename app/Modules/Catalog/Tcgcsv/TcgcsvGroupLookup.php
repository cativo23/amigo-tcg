<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Tcgcsv;

use Illuminate\Support\Facades\Cache;

/**
 * A tcgcsv group's products and the subtypes it prices, kept from the nightly
 * pull so they can be read without asking tcgcsv again (it wants one request
 * per file per build). Cached as plain arrays under its own prefix, apart
 * from the markers that tell the nightly job what it has already pulled. The
 * cache may evict it, and only groups pulled with their products have one, so
 * a reader has to handle a miss.
 */
final class TcgcsvGroupLookup
{
    private const PREFIX = 'tcgcsv:link-lookup:';

    private const TTL_DAYS = 2;

    /**
     * @param  array<int, array{name: string, number: ?string}>  $products
     * @param  list<TcgcsvPriceRow>  $priceRows
     */
    public function put(int $groupId, string $build, array $products, array $priceRows): void
    {
        $subTypes = [];
        foreach ($priceRows as $row) {
            $subTypes[$row->productId][$row->subType] = ['market' => $row->marketMinor, 'low' => $row->lowMinor];
        }

        Cache::put(self::PREFIX.$groupId, ['build' => $build, 'products' => $products, 'subTypes' => $subTypes], now()->addDays(self::TTL_DAYS));
    }

    /**
     * @return array{
     *     build: string,
     *     products: array<int, array{name: string, number: ?string}>,
     *     subTypes: array<int, array<string, array{market: ?int, low: ?int}>>
     * }|null
     */
    public function get(int $groupId): ?array
    {
        $lookup = Cache::get(self::PREFIX.$groupId);

        if (! is_array($lookup) || ! is_string($lookup['build'] ?? null)
            || ! is_array($lookup['products'] ?? null) || ! is_array($lookup['subTypes'] ?? null)) {
            return null;
        }

        /** @var array{build: string, products: array<int, array{name: string, number: ?string}>, subTypes: array<int, array<string, array{market: ?int, low: ?int}>>} $lookup only put() writes this key */
        return $lookup;
    }
}
