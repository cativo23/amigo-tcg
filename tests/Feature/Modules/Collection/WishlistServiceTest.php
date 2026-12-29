<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\WishlistItem;
use App\Modules\Collection\Services\CollectionCsvExporter;
use App\Modules\Collection\Services\PublicCollection;
use App\Modules\Collection\Services\WishlistAddResult;
use App\Modules\Collection\Services\WishlistService;

function wishlistCard(string $localId = '116'): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'me05'], ['name' => 'Pitch Black']);

    return Card::firstOrCreate(['tcgdex_id' => "me05-{$localId}"], ['set_id' => $set->id, 'local_id' => $localId, 'name' => "Card {$localId}"]);
}

function wishlistCopy(User $user, Card $card, ?string $variant = null, bool $public = false): CollectionItem
{
    $collection = Collection::withoutGlobalScopes()->firstOrCreate(
        ['user_id' => $user->id, 'slug' => $public ? 'shown' : 'hidden'],
        ['name' => 'C', 'is_public' => $public],
    );

    return CollectionItem::create([
        'collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => $card->tcgdex_id,
        'variant' => $variant, 'condition' => 'NM', 'quantity' => 1,
    ]);
}

function wishlist(): WishlistService
{
    return app(WishlistService::class);
}

/** @return list<string> */
function visibleWants(User $user): array
{
    return wishlist()->visible($user->id)->map(fn (WishlistItem $w) => $w->card->local_id.':'.($w->variant ?? 'any'))->values()->all();
}

beforeEach(function () {
    $this->member = User::factory()->create();
    $this->actingAs($this->member);
});

test('adding a want stores it once', function () {
    $card = wishlistCard();

    expect(wishlist()->add($this->member->id, $card, null))->toBe(WishlistAddResult::Added)
        ->and(wishlist()->add($this->member->id, $card, null))->toBe(WishlistAddResult::Exists)
        ->and(WishlistItem::query()->count())->toBe(1);
});

test('a card or print already owned is not added', function () {
    $card = wishlistCard();
    wishlistCopy($this->member, $card, 'normal');

    expect(wishlist()->add($this->member->id, $card, null))->toBe(WishlistAddResult::Owned)
        ->and(wishlist()->add($this->member->id, $card, 'normal'))->toBe(WishlistAddResult::Owned)
        ->and(wishlist()->add($this->member->id, $card, 'holofoil'))->toBe(WishlistAddResult::Added);
});

test('a full list refuses another want', function () {
    foreach (range(1, WishlistService::MAX_ITEMS) as $n) {
        WishlistItem::create(['user_id' => $this->member->id, 'card_id' => wishlistCard('1')->id, 'variant' => "holofoil:{$n}"]);
    }

    expect(wishlist()->add($this->member->id, wishlistCard('2'), null))->toBe(WishlistAddResult::Full)
        ->and(WishlistItem::query()->count())->toBe(WishlistService::MAX_ITEMS);
});

test('an insert that loses the race reads as already on the list', function () {
    $card = wishlistCard();
    // The other request's row lands between this one's lookup and its insert.
    WishlistItem::creating(function (WishlistItem $want): void {
        WishlistItem::query()->insert(['user_id' => $want->user_id, 'card_id' => $want->card_id]);
    });

    expect(wishlist()->add($this->member->id, $card, null))->toBe(WishlistAddResult::Exists);
});

test('removing takes only the member’s own want', function () {
    $other = User::factory()->create();
    WishlistItem::create(['user_id' => $other->id, 'card_id' => wishlistCard()->id]);
    $theirs = WishlistItem::withoutGlobalScopes()->sole();

    expect(wishlist()->remove($this->member->id, $theirs->id))->toBeFalse()
        ->and(wishlist()->remove($other->id, $theirs->id))->toBeFalse()
        ->and(WishlistItem::withoutGlobalScopes()->count())->toBe(1);
});

test('removing a card takes every print of it and nothing else', function () {
    $card = wishlistCard();
    wishlist()->add($this->member->id, $card, null);
    wishlist()->add($this->member->id, $card, 'holofoil');
    wishlist()->add($this->member->id, wishlistCard('2'), null);

    wishlist()->removeCard($this->member->id, $card->id);

    expect(visibleWants($this->member))->toBe(['2:any']);
});

test('wants list newest first', function () {
    wishlist()->add($this->member->id, wishlistCard('1'), null);
    $this->travel(1)->minutes();
    wishlist()->add($this->member->id, wishlistCard('2'), null);

    expect(visibleWants($this->member))->toBe(['2:any', '1:any']);
});

test('an owned want is hidden until the copy goes, private copies included', function () {
    $card = wishlistCard();
    wishlist()->add($this->member->id, $card, null);
    $copy = wishlistCopy($this->member, $card);

    expect(visibleWants($this->member))->toBe([]);

    $copy->delete();

    expect(visibleWants($this->member))->toBe(['116:any']);
});

test('a want for a print hides only when that print is owned', function (?string $owned, array $expected) {
    $card = wishlistCard();
    wishlist()->add($this->member->id, $card, 'holofoil');
    wishlistCopy($this->member, $card, $owned);

    expect(visibleWants($this->member))->toBe($expected);
})->with([
    'that print' => ['holofoil', []],
    'another print' => ['normal', ['116:holofoil']],
    'print not recorded' => [null, ['116:holofoil']],
]);

test('another member’s copy hides nothing', function () {
    $card = wishlistCard();
    wishlist()->add($this->member->id, $card, null);
    wishlistCopy(User::factory()->create(), $card, null, public: true);

    expect(visibleWants($this->member))->toBe(['116:any']);
});

test('a want never counts as owned', function () {
    $card = wishlistCard();
    wishlist()->add($this->member->id, $card, null);
    Collection::factory()->for($this->member)->create(['is_public' => true]);

    $public = PublicCollection::for($this->member);

    expect($public->ownsSet($card->set))->toBeFalse()
        ->and($public->cardsQuery()->count())->toBe(0)
        ->and(CollectionItem::query()->count())->toBe(0);
});

test('a want that is owned is not reported as wanted, and adding it again says it is owned', function () {
    $card = wishlistCard();
    wishlist()->add($this->member->id, $card, null);
    wishlistCopy($this->member, $card);

    expect(wishlist()->wantedAmong($this->member->id, [$card->id]))->toBe([])
        ->and(wishlist()->add($this->member->id, $card, null))->toBe(WishlistAddResult::Owned);
});

test('a want is not in the CSV export', function () {
    wishlist()->add($this->member->id, wishlistCard(), null);
    $out = fopen('php://memory', 'r+');

    app(CollectionCsvExporter::class)->write($out);
    rewind($out);

    expect(stream_get_contents($out))->not->toContain('Card 116');
});

test('wants hidden because they are owned do not fill the list', function () {
    $owned = wishlistCard('1');
    foreach (range(1, WishlistService::MAX_ITEMS) as $n) {
        WishlistItem::create(['user_id' => $this->member->id, 'card_id' => $owned->id, 'variant' => "holofoil:{$n}"]);
        wishlistCopy($this->member, $owned, "holofoil:{$n}");
    }

    expect(wishlist()->isFull($this->member->id))->toBeFalse()
        ->and(wishlist()->add($this->member->id, wishlistCard('2'), null))->toBe(WishlistAddResult::Added);
});

test('hidden wants cannot pile up without end', function () {
    $owned = wishlistCard('1');
    foreach (range(1, WishlistService::MAX_STORED) as $n) {
        WishlistItem::create(['user_id' => $this->member->id, 'card_id' => $owned->id, 'variant' => "holofoil:{$n}"]);
        wishlistCopy($this->member, $owned, "holofoil:{$n}");
    }

    expect(wishlist()->add($this->member->id, wishlistCard('2'), null))->toBe(WishlistAddResult::Full);
});

test('a target can be set, changed and cleared', function () {
    wishlist()->add($this->member->id, wishlistCard(), null);
    $id = WishlistItem::query()->sole()->id;

    wishlist()->setTarget($this->member->id, $id, 1250);
    expect(WishlistItem::query()->sole()->target_minor)->toBe(1250);

    wishlist()->setTarget($this->member->id, $id, 900);
    expect(WishlistItem::query()->sole()->target_minor)->toBe(900);

    wishlist()->setTarget($this->member->id, $id, null);
    expect(WishlistItem::query()->sole()->target_minor)->toBeNull();
});

test('a target on another member\'s want changes nothing', function () {
    $other = User::factory()->create();
    $theirs = WishlistItem::create(['user_id' => $other->id, 'card_id' => wishlistCard()->id]);

    wishlist()->setTarget($other->id, $theirs->id, 500);
    wishlist()->setTarget($this->member->id, $theirs->id, 500);

    expect(WishlistItem::withoutGlobalScopes()->sole()->target_minor)->toBeNull();
});
