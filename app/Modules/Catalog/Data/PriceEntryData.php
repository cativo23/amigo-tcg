<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

final class PriceEntryData extends Data
{
    public function __construct(
        public string $source, // 'tcgplayer' | 'manual'
        public string $variant, // 'default' | 'normal' | 'holofoil' | 'reverse-holofoil' | ...
        public string $currency, // always 'USD'; amounts are US dollars in minor units
        public ?int $marketMinor,
        public ?int $lowMinor,
        public ?int $trendMinor,
        public ?CarbonImmutable $sourceUpdatedAt,
        /** @var array<string, mixed> */
        public array $raw,
    ) {}
}
