<?php

declare(strict_types=1);

namespace App\Modules\Collection\Models;

use App\Modules\Catalog\Models\Card;
use App\Modules\Collection\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A card a member is looking for. Never a copy they own: nothing that counts a
 * collection reads this table.
 *
 * @property int $id
 * @property int $user_id
 * @property int $card_id
 * @property ?string $variant null means any print
 * @property ?int $target_minor the price the member would pay, in US cents
 * @property-read Card $card
 */
final class WishlistItem extends Model
{
    protected $fillable = ['user_id', 'card_id', 'variant', 'target_minor'];

    protected function casts(): array
    {
        return ['target_minor' => 'integer'];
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
