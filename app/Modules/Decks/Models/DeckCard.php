<?php

declare(strict_types=1);

namespace App\Modules\Decks\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One printing of a deck, keyed by official set code and collector number.
 * There is deliberately no link to the catalogue or the collection.
 *
 * @property string $set_code
 * @property string $number
 * @property int $quantity
 */
final class DeckCard extends Model
{
    protected $fillable = ['deck_id', 'set_code', 'number', 'quantity'];

    /** @return BelongsTo<Deck, $this> */
    public function deck(): BelongsTo
    {
        return $this->belongsTo(Deck::class);
    }
}
