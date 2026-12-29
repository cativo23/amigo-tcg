<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Which TCGplayer product and price subtype a print is.
 *
 * @property int $card_id
 * @property string $variant
 * @property int $product_id
 * @property string $sub_type
 * @property int $group_id
 * @property string $method
 * @property Carbon|null $verified_at
 * @property array<string, mixed>|null $evidence how the identity matcher matched it; null for other methods
 */
final class CardTcgplayerLink extends Model
{
    /** The identity matcher's method: matched on the product's printed number and name. */
    public const IDENTITY = 'tcgcsv-identity';

    /** Higher wins: a link is only replaced by a method at least this trusted. */
    public const TRUST = [
        'tcgdex-thirdparty' => 1,
        self::IDENTITY => 2,
        'tcgdex-price' => 3,
        'admin' => 4,
    ];

    protected $fillable = ['card_id', 'variant', 'product_id', 'sub_type', 'group_id', 'method', 'verified_at', 'evidence'];

    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'group_id' => 'integer',
            'verified_at' => 'datetime',
            'evidence' => 'array',
        ];
    }

    /**
     * Another print's link on this product and subtype, if any: every other
     * card and every other variant of the excepted card.
     */
    public static function holderOf(int $productId, string $subType, int $exceptCardId, string $exceptVariant): ?self
    {
        return self::query()
            ->where('product_id', $productId)
            ->where('sub_type', $subType)
            ->where(fn (Builder $query) => $query->where('card_id', '!=', $exceptCardId)->orWhere('variant', '!=', $exceptVariant))
            ->orderBy('id')
            ->first();
    }

    /** @return BelongsTo<Card, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }
}
