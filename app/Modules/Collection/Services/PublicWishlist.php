<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Models\User;
use App\Modules\Collection\Models\WishlistItem;
use App\Modules\Collection\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * What a stranger may read of a published wishlist, and the one place that
 * reads wants without TenantScope. Targets are never selected, so no page
 * built on this can show one.
 */
final class PublicWishlist
{
    private function __construct(private readonly User $user) {}

    /** Null when there is nothing a stranger may open. */
    public static function for(User $user): ?self
    {
        return $user->wishlist_is_public && ! $user->isSuspended() ? new self($user) : null;
    }

    /**
     * The wants still to find, newest first, with each card and its set.
     *
     * @return EloquentCollection<int, WishlistItem>
     */
    public function wants(): EloquentCollection
    {
        // The cards are loaded for the survivors only: a stranger's request never reads hidden ones.
        return $this->stillWanted($this->query()->orderByDesc('created_at')->orderByDesc('id')->get())->load('card.set');
    }

    public function shows(int $cardId): bool
    {
        return $this->stillWanted($this->query()->where('card_id', $cardId)->get())->isNotEmpty();
    }

    /**
     * @param  EloquentCollection<int, WishlistItem>  $wants
     * @return EloquentCollection<int, WishlistItem>
     */
    private function stillWanted(EloquentCollection $wants): EloquentCollection
    {
        return app(WishlistService::class)->stillWanted($this->user->id, $wants);
    }

    /** @return Builder<WishlistItem> */
    private function query(): Builder
    {
        return WishlistItem::withoutGlobalScope(TenantScope::class)
            ->where('wishlist_items.user_id', $this->user->id)
            ->select(['id', 'user_id', 'card_id', 'variant', 'created_at']);
    }
}
