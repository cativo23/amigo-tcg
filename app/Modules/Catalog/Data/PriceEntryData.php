<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

final class PriceEntryData extends Data
{
    public function __construct(
        public string $source, // 'tcgplayer'
        public string $variant, // 'normal' | 'holofoil' | 'reverse-holofoil' | a special print key
        public ?int $marketMinor,
        public ?int $lowMinor,
        public ?CarbonImmutable $sourceUpdatedAt,
        /** @var array<string, mixed> */
        public array $raw,
    ) {}
}
