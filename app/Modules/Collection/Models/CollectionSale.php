<?php

declare(strict_types=1);

namespace App\Modules\Collection\Models;

use App\Modules\Catalog\Models\Card;
use App\Modules\Collection\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One sale or trade. It stands alone: the copy it came from no longer exists.
 *
 * @property int $quantity
 * @property int|null $price_minor
 * @property Carbon $occurred_on
 * @property-read Card $card
 */
final class CollectionSale extends Model
{
    public const KINDS = ['sold', 'traded'];

    public const CONDITION_NAMES = ['NM' => 'Near Mint', 'LP' => 'Lightly Played', 'MP' => 'Moderately Played', 'HP' => 'Heavily Played', 'DMG' => 'Damaged'];

    protected $fillable = [
        'user_id', 'submission_id', 'collection_id', 'card_id', 'card_tcgdex_id', 'variant', 'condition',
        'grade_company', 'grade_value', 'quantity', 'kind', 'price_minor', 'occurred_on',
        'counterparty', 'notes',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'price_minor' => 'integer', 'occurred_on' => 'date'];
    }

    protected static function booted(): void
    {
        self::addGlobalScope(new TenantScope);
    }

    /** @return BelongsTo<Card, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }
}
