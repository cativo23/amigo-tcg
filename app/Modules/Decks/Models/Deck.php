<?php

declare(strict_types=1);

namespace App\Modules\Decks\Models;

use App\Models\User;
use App\Modules\Collection\Scopes\TenantScope;
use Database\Factories\DeckFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A user's deck. Private by default and scoped to its owner, like the
 * collection: with nobody signed in the scope matches no rows.
 *
 * @property-read User $user
 * @property string $client_id
 * @property string $name
 * @property Carbon $updated_at
 */
final class Deck extends Model
{
    /** @use HasFactory<DeckFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'client_id', 'name', 'format', 'visibility'];

    protected static function booted(): void
    {
        self::addGlobalScope(new TenantScope);
    }

    protected static function newFactory(): DeckFactory
    {
        return DeckFactory::new();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<DeckCard, $this> */
    public function cards(): HasMany
    {
        return $this->hasMany(DeckCard::class);
    }
}
