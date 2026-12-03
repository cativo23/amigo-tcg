<?php

declare(strict_types=1);

namespace App\Modules\Collection\Models;

use App\Modules\Catalog\Models\Card;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The foreign keys behind these are NOT NULL and constrained, so the
 * related row always exists.
 *
 * @property-read Card $card
 * @property-read Collection $collection
 */
final class CollectionItem extends Model
{
    protected $fillable = [
        'collection_id',
        'card_id',
        'card_tcgdex_id',
        'variant',
        'condition',
        'grade_company',
        'grade_value',
        'quantity',
        'notes',
        'photo_path',
        'needs_variant_review',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'needs_variant_review' => 'boolean',
        ];
    }

    /** @return BelongsTo<Collection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /** @return BelongsTo<Card, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }

    /** @return HasMany<PhotoReport, $this> */
    public function photoReports(): HasMany
    {
        return $this->hasMany(PhotoReport::class);
    }
}
