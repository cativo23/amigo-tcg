<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\WishlistItem;
use App\Modules\Collection\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The signed-in member's own wishlist: every query of wants goes through
 * TenantScope, so a call for anyone else finds nothing. A want for something the member already
 * owns is hidden when the list is read, never deleted, so no add path has to
 * know about wishlists.
 */
final class WishlistService
{
    public const MAX_ITEMS = 500;

    /** Rows kept, the hidden ones included: owned wants free a place on the list, not unlimited storage. */
    public const MAX_STORED = 2000;

    public function add(int $userId, Card $card, ?string $variant): WishlistAddResult
    {
        try {
            return DB::transaction(function () use ($userId, $card, $variant): WishlistAddResult {
                // Serializes one member's adds, so two at once cannot pass the cap.
                User::query()->whereKey($userId)->lockForUpdate()->first();

                // Owned first: an owned want is hidden, so "already on your list" would point at nothing.
                if (self::isOwned($this->ownedPrints($userId, [$card->id]), $card->id, $variant)) {
                    return WishlistAddResult::Owned;
                }

                if ($this->query($userId)->where('card_id', $card->id)->where('variant', $variant)->exists()) {
                    return WishlistAddResult::Exists;
                }

                if ($this->isFull($userId) || $this->query($userId)->count() >= self::MAX_STORED) {
                    return WishlistAddResult::Full;
                }

                WishlistItem::create(['user_id' => $userId, 'card_id' => $card->id, 'variant' => $variant]);

                return WishlistAddResult::Added;
            });
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), 'wishlist_items_identity_unique')) {
                throw $exception;
            }

            return WishlistAddResult::Exists;
        }
    }

    /** Counts the wants the member can see: an owned one is hidden, so it could never be removed to make room. */
    public function isFull(int $userId): bool
    {
        return $this->stillWanted($userId, $this->query($userId)->get())->count() >= self::MAX_ITEMS;
    }

    public function remove(int $userId, int $itemId): bool
    {
        return $this->query($userId)->whereKey($itemId)->delete() > 0;
    }

    /** A null target clears it. */
    public function setTarget(int $userId, int $itemId, ?int $targetMinor): void
    {
        $this->query($userId)->whereKey($itemId)->update(['target_minor' => $targetMinor]);
    }

    /** Every print of the card. */
    public function removeCard(int $userId, int $cardId): void
    {
        $this->query($userId)->where('card_id', $cardId)->delete();
    }

    public function wants(int $userId, int $cardId): bool
    {
        return $this->query($userId)->where('card_id', $cardId)->exists();
    }

    /**
     * @param  array<int, int>  $cardIds
     * @return array<int, bool> true under each id among them with a want still to find
     */
    public function wantedAmong(int $userId, array $cardIds): array
    {
        $wants = $this->query($userId)->whereIn('card_id', $cardIds)->get();

        return $this->stillWanted($userId, $wants)
            ->mapWithKeys(fn (WishlistItem $want): array => [$want->card_id => true])->all();
    }

    /**
     * The wants still to find, newest first, with each card and its set.
     *
     * @return EloquentCollection<int, WishlistItem>
     */
    public function visible(int $userId): EloquentCollection
    {
        return $this->stillWanted($userId, $this->query($userId)->with('card.set')->orderByDesc('created_at')->orderByDesc('id')->get());
    }

    /**
     * @param  EloquentCollection<int, WishlistItem>  $wants
     * @return EloquentCollection<int, WishlistItem> those not already owned
     */
    public function stillWanted(int $userId, EloquentCollection $wants): EloquentCollection
    {
        $owned = $this->ownedPrints($userId, $wants->map(fn (WishlistItem $want): int => $want->card_id)->all());

        return $wants->reject(fn (WishlistItem $want): bool => self::isOwned($owned, $want->card_id, $want->variant))->values();
    }

    /** @return Builder<WishlistItem> */
    private function query(int $userId): Builder
    {
        return WishlistItem::query()->where('wishlist_items.user_id', $userId);
    }

    /**
     * @param  array<int, int>  $cardIds
     * @return array<int, array<string, true>> per owned card id, the print keys held ('' when not recorded)
     */
    private function ownedPrints(int $userId, array $cardIds): array
    {
        $owned = [];

        CollectionItem::query()
            // Every collection of the member, whoever is reading: a public wishlist hides owned wants from strangers too.
            ->whereIn('collection_id', Collection::withoutGlobalScope(TenantScope::class)->where('user_id', $userId)->select('id'))
            ->whereIn('card_id', $cardIds)
            ->get(['card_id', 'variant'])
            ->each(function (CollectionItem $item) use (&$owned): void {
                $owned[(int) $item->card_id][(string) $item->variant] = true;
            });

        return $owned;
    }

    /** @param  array<int, array<string, true>>  $owned */
    private static function isOwned(array $owned, int $cardId, ?string $variant): bool
    {
        return $variant === null ? isset($owned[$cardId]) : isset($owned[$cardId][$variant]);
    }
}
