<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\WishlistItem;
use App\Modules\Collection\Scopes\TenantScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function wishlistSchemaCard(string $id = 'me05-116'): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'me05'], ['name' => 'Pitch Black']);

    return Card::firstOrCreate(['tcgdex_id' => $id], ['set_id' => $set->id, 'local_id' => substr($id, 5), 'name' => 'Mega Darkrai ex']);
}

/** @return Closure(): void the insert in a savepoint, so a refused row leaves the test transaction usable */
function wishlistSchemaInsert(User $user, Card $card, ?string $variant): Closure
{
    return fn () => DB::transaction(fn () => WishlistItem::create(['user_id' => $user->id, 'card_id' => $card->id, 'variant' => $variant]));
}

test('a member sees only their own wants', function () {
    [$mine, $theirs] = User::factory()->count(2)->create()->all();
    $card = wishlistSchemaCard();
    wishlistSchemaInsert($mine, $card, null)();
    wishlistSchemaInsert($theirs, $card, null)();

    $this->actingAs($mine);

    expect(WishlistItem::query()->pluck('user_id')->all())->toBe([$mine->id]);
});

test('with nobody signed in no want is visible', function () {
    wishlistSchemaInsert(User::factory()->create(), wishlistSchemaCard(), null)();

    expect(WishlistItem::query()->count())->toBe(0)
        ->and(WishlistItem::withoutGlobalScope(TenantScope::class)->count())->toBe(1);
});

test('the same print cannot be wanted twice, with or without a print chosen', function (?string $variant) {
    $user = User::factory()->create();
    $card = wishlistSchemaCard();
    wishlistSchemaInsert($user, $card, $variant)();

    expect(wishlistSchemaInsert($user, $card, $variant))->toThrow(QueryException::class, 'wishlist_items_identity_unique');
})->with([null, 'normal']);

test('different prints of one card can both be wanted', function () {
    $user = User::factory()->create();
    $card = wishlistSchemaCard();
    wishlistSchemaInsert($user, $card, 'normal')();
    wishlistSchemaInsert($user, $card, 'holofoil')();

    expect(WishlistItem::withoutGlobalScope(TenantScope::class)->count())->toBe(2);
});

test('an empty print key is refused', function () {
    $insert = wishlistSchemaInsert(User::factory()->create(), wishlistSchemaCard(), '');

    expect($insert)->toThrow(QueryException::class, 'wishlist_items_variant_not_empty');
});

test('a wishlist is private and a want has no target until the member says otherwise', function () {
    $user = User::factory()->create();
    wishlistSchemaInsert($user, wishlistSchemaCard(), null)();

    expect($user->fresh()->wishlist_is_public)->toBeFalse()
        ->and(WishlistItem::withoutGlobalScope(TenantScope::class)->sole()->target_minor)->toBeNull();
});

test('a target of nothing or less is refused', function (int $target) {
    $user = User::factory()->create();
    wishlistSchemaInsert($user, wishlistSchemaCard(), null)();

    expect(fn () => DB::transaction(fn () => DB::table('wishlist_items')->update(['target_minor' => $target])))
        ->toThrow(QueryException::class, 'wishlist_items_target_positive');
})->with([0, -100]);
