<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\WishlistItem;
use App\Modules\Collection\Services\PublicWishlist;

function sharedCard(string $localId = '116'): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'me05'], ['name' => 'Pitch Black']);

    return Card::firstOrCreate(['tcgdex_id' => "me05-{$localId}"], ['set_id' => $set->id, 'local_id' => $localId, 'name' => "Card {$localId}"]);
}

function sharer(bool $published = true, array $attributes = []): User
{
    $user = User::factory()->create(['username' => 'carlos', ...$attributes]);
    $user->forceFill(['wishlist_is_public' => $published])->save();

    return $user;
}

test('a private or suspended member has no public wishlist', function (Closure $make) {
    expect(PublicWishlist::for($make()))->toBeNull();
})->with([
    'private' => [fn () => sharer(published: false)],
    'suspended' => [fn () => sharer(attributes: ['suspended_at' => now()])],
]);

test('a signed-out reader gets the wants still to find, without any target', function () {
    $user = sharer();
    $wanted = sharedCard('1');
    $owned = sharedCard('2');
    WishlistItem::create(['user_id' => $user->id, 'card_id' => $wanted->id, 'target_minor' => 500]);
    WishlistItem::create(['user_id' => $user->id, 'card_id' => $owned->id]);
    // A copy in a private collection hides the want from strangers too.
    $collection = Collection::factory()->for($user)->create(['is_public' => false]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $owned->id, 'card_tcgdex_id' => $owned->tcgdex_id, 'condition' => 'NM', 'quantity' => 1]);

    $public = PublicWishlist::for($user);
    $wants = $public->wants();

    expect($wants->pluck('card_id')->all())->toBe([$wanted->id])
        ->and($wants->first()->getAttributes())->not->toHaveKey('target_minor')
        ->and($public->shows($wanted->id))->toBeTrue()
        ->and($public->shows($owned->id))->toBeFalse();
});
