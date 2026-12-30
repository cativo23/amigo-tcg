<?php

declare(strict_types=1);

use App\Livewire\Gallery\Wishlist;
use App\Models\User;
use App\Modules\Catalog\Contracts\CardCatalogProvider;
use App\Modules\Catalog\Data\CardDetailData;
use App\Modules\Catalog\Data\CardSummaryData;
use App\Modules\Catalog\Data\PriceEntryData;
use App\Modules\Catalog\Data\SetSummaryData;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\WishlistItem;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\LaravelData\DataCollection;
use Tests\Support\PriceRowReads;

function wishOwner(array $attributes = []): User
{
    test()->seed(PermissionSeeder::class);
    $user = User::factory()->create(['username' => 'carlos', ...$attributes]);
    $user->assignRole('user');

    return $user;
}

function wishCard(string $localId = '116', ?int $priceMinor = null, array $attributes = []): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'me05'], ['name' => 'Pitch Black', 'card_count' => 120]);
    $card = Card::firstOrCreate(['tcgdex_id' => "me05-{$localId}"], ['set_id' => $set->id, 'local_id' => $localId, 'name' => "Card {$localId}", ...$attributes]);

    if ($priceMinor !== null) {
        CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'market_minor' => $priceMinor]);
    }

    return $card;
}

function want(User $user, Card $card, ?string $variant = null): WishlistItem
{
    return WishlistItem::create(['user_id' => $user->id, 'card_id' => $card->id, 'variant' => $variant]);
}

/** @param  list<Card>  $cards */
function fakeSearch(array $cards, string $query = 'Card'): MockInterface
{
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with($query, null)->andReturn(array_map(
        fn (Card $card) => new CardSummaryData($card->tcgdex_id, $card->set->tcgdex_id, $card->local_id, $card->name, null),
        $cards,
    ));
    app()->instance(CardCatalogProvider::class, $provider);

    return $provider;
}

test('only the owner can open a wishlist', function () {
    $owner = wishOwner();
    $other = User::factory()->create(['username' => 'other']);

    $this->get('/carlos/wishlist')->assertNotFound();
    $this->actingAs($other)->get('/carlos/wishlist')->assertNotFound();
    $this->actingAs($owner)->get('/carlos/wishlist')->assertOk();
    $this->actingAs($owner)->get('/nobody/wishlist')->assertNotFound();
});

test('an owner who may not keep a collection, or has not verified their email, gets not found', function (Closure $make) {
    $this->actingAs($make())->get('/carlos/wishlist')->assertNotFound();
})->with([
    'no use-collection' => [fn () => User::factory()->create(['username' => 'carlos'])],
    'unverified' => [fn () => wishOwner(['email_verified_at' => null])],
]);

test('the list shows each want with its print and price and totals the priced ones', function () {
    $owner = wishOwner();
    want($owner, wishCard('1', 5000));
    want($owner, wishCard('2', 1000), 'holofoil');

    $response = $this->actingAs($owner)->get('/carlos/wishlist')->assertOk();

    $response->assertSee('Card 1')->assertSee('Card 2')->assertSee('Any print')->assertSee('Holofoil');
    $response->assertSee('Approx. TCGplayer market prices.');
    // The holofoil want has no holofoil price and never borrows the normal one.
    $response->assertSee('No price')->assertDontSee('$10.00');
    expect(preg_replace('/\s+/', ' ', strip_tags($response->getContent())))->toContain('2 cards · $50.00 for 1 of them. 1 has no price.');
});

test('a fully priced list says the total is for one of each', function () {
    $owner = wishOwner();
    want($owner, wishCard('1', 5000));
    want($owner, wishCard('2', 1000));

    $text = preg_replace('/\s+/', ' ', strip_tags($this->actingAs($owner)->get('/carlos/wishlist')->getContent()));

    expect($text)->toContain('2 cards · $60.00 for one of each.');
});

test('the filter narrows the tiles and leaves the total alone', function () {
    $owner = wishOwner();
    want($owner, wishCard('1', 5000, ['name' => 'Fomantis']));
    want($owner, wishCard('2', 1000, ['name' => 'Gastly']));

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('search', 'fom')
        ->assertSee('Fomantis')->assertDontSee('Gastly')->assertSee('$60.00');
});

test('an empty list and a fully owned list say different things', function () {
    $owner = wishOwner();
    $this->actingAs($owner)->get('/carlos/wishlist')->assertSee('Nothing on your wishlist yet.');

    $card = wishCard();
    want($owner, $card);
    $collection = Collection::factory()->for($owner)->create(['is_public' => false]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => $card->tcgdex_id, 'condition' => 'NM', 'quantity' => 1]);

    $this->get('/carlos/wishlist')->assertSee('You have every card on your list.')->assertDontSee('Nothing on your wishlist yet.');
});

test('the page reads price rows once through the deciding query, and filtering does not read again', function () {
    $owner = wishOwner();
    want($owner, wishCard('1', 5000));
    want($owner, wishCard('2', 1000));
    Cache::flush();
    $this->actingAs($owner);

    $first = PriceRowReads::during(fn () => Livewire::test(Wishlist::class, ['username' => 'carlos']));
    $again = PriceRowReads::during(fn () => Livewire::test(Wishlist::class, ['username' => 'carlos'])->set('search', 'Card 1'));

    expect($first->stray)->toBe([])->and($first->deciding)->toHaveCount(1)
        ->and($again->stray)->toBe([])->and($again->deciding)->toHaveCount(0);
});

test('adding by search saves the picked card', function () {
    $owner = wishOwner();
    $card = wishCard('1', 500, ['variants' => ['normal' => true, 'reverse' => true]]);
    fakeSearch([$card]);

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')
        ->call('pick', 'me05-1')
        ->assertSet('printOptions', ['normal', 'reverse-holofoil'])
        ->set('variant', 'reverse-holofoil')->call('addWant')
        ->assertSee('Added to your wishlist.')
        ->call('pick', 'me05-1')->set('variant', 'reverse-holofoil')->call('addWant')
        ->assertSee('Already on your wishlist.');

    expect(WishlistItem::withoutGlobalScopes()->pluck('variant')->all())->toBe(['reverse-holofoil']);
});

test('adding says when the card or print is already owned or the list is full', function () {
    $owner = wishOwner();
    $card = wishCard('1', 500, ['variants' => ['normal' => true]]);
    $collection = Collection::factory()->for($owner)->create();
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => $card->tcgdex_id, 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1]);
    fakeSearch([$card]);

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')->call('pick', 'me05-1')
        ->call('addWant')->assertSee('You already have this card.')
        ->call('pick', 'me05-1')->set('variant', 'normal')->call('addWant')->assertSee('You already have this print.');

    expect(WishlistItem::withoutGlobalScopes()->count())->toBe(0);
});

test('only a listed result can be picked, and only one of its prints added', function () {
    $owner = wishOwner();
    $card = wishCard('1', null, ['variants' => ['normal' => true]]);
    wishCard('2');
    fakeSearch([$card])->shouldNotReceive('findCard');

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')
        ->call('pick', 'me05-2')->assertSet('pickedCardId', null)
        ->call('pick', 'me05-1')->set('variant', 'holofoil')->call('addWant');

    expect(WishlistItem::withoutGlobalScopes()->count())->toBe(0);
});

test('a card the catalogue does not hold is synced when picked', function () {
    $owner = wishOwner();
    wishCard('1');
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->andReturn([new CardSummaryData('me05-9', 'me05', '9', 'Card 9', null)]);
    $provider->shouldReceive('findCard')->once()->with('me05-9')->andReturn(new CardDetailData(
        tcgdexId: 'me05-9', setTcgdexId: 'me05', localId: '9', name: 'Card 9',
        rarity: 'Common', variants: ['normal' => true], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: 120, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);
    Http::fake();

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')->call('pick', 'me05-9')->call('addWant');

    expect(WishlistItem::withoutGlobalScopes()->sole()->card->local_id)->toBe('9');
});

test('a catalogue failure says to retry and saves nothing', function () {
    $owner = wishOwner();
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->andThrow(new RuntimeException('down'));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')
        ->assertSee('Could not search right now. Please try again.');
});

test('searches and adds are rate limited', function () {
    $owner = wishOwner();
    $card = wishCard('1', 500);
    fakeSearch([$card]);
    foreach (range(1, Wishlist::ADD_LIMIT_PER_MINUTE) as $i) {
        RateLimiter::hit("wishlist-add:{$owner->id}", 60);
    }

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')->call('pick', 'me05-1')->call('addWant')
        ->assertSee('Too many cards added in a minute.');

    foreach (range(1, Wishlist::SEARCH_LIMIT_PER_MINUTE) as $i) {
        RateLimiter::hit("wishlist-search:{$owner->id}", 60);
    }
    Livewire::test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')->assertSet('results', []);

    expect(WishlistItem::withoutGlobalScopes()->count())->toBe(0);
});

test('every action is refused once the viewer is no longer the owner', function (string $action, array $arguments) {
    $owner = wishOwner();
    $item = want($owner, wishCard());
    $page = Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos']);

    $this->actingAs(User::factory()->create());

    $page->call($action, ...($action === 'remove' ? [$item->id] : $arguments))->assertStatus(404);
    expect(WishlistItem::withoutGlobalScopes()->count())->toBe(1);
})->with([['remove', []], ['addWant', []], ['runSearch', []], ['pick', ['me05-116']]]);

test('removing a want drops it and its price from the total', function () {
    $owner = wishOwner();
    $gone = want($owner, wishCard('1', 5000));
    want($owner, wishCard('2', 1000));

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->call('remove', $gone->id)->assertDontSee('Card 1')->assertSee('$10.00');
});

test('removing another member’s want does nothing', function () {
    $owner = wishOwner();
    $theirs = want(User::factory()->create(), wishCard());

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->call('remove', $theirs->id)->assertOk();

    expect(WishlistItem::withoutGlobalScopes()->count())->toBe(1);
});

test('the add dialog opens on its search box, not on its close button', function () {
    $html = $this->actingAs(wishOwner())->get('/carlos/wishlist')->getContent();

    expect($html)->toMatch('/<input type="search" wire:model="cardSearch"[^>]*\bautofocus\b/');
});

test('a full list renders every want', function () {
    $owner = wishOwner();
    $card = wishCard('1');
    foreach (range(1, 500) as $n) {
        want($owner, $card, "holofoil:{$n}");
    }

    $html = $this->actingAs($owner)->get('/carlos/wishlist')->assertOk()->getContent();

    expect(substr_count($html, 'wire:click="remove('))->toBe(500);
});

/** A catalogue that lists one card it can sync, `me05-9`. */
function fakeNewCard(): void
{
    wishCard('1');
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->andReturn([new CardSummaryData('me05-9', 'me05', '9', 'Card 9', null)]);
    $provider->shouldNotReceive('findCard');
    app()->instance(CardCatalogProvider::class, $provider);
}

test('new cards are brought into the catalogue at most a set number of times a day', function () {
    $owner = wishOwner();
    fakeNewCard();
    foreach (range(1, Wishlist::SYNC_LIMIT_PER_DAY) as $i) {
        RateLimiter::hit("wishlist-sync:{$owner->id}", 86400);
    }

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')->call('pick', 'me05-9')
        ->assertSet('pickedCardId', null)->assertSee('You’ve added the most new cards allowed for today.');
});

test('a full list brings no new card into the catalogue', function () {
    $owner = wishOwner();
    fakeNewCard();
    foreach (range(1, 500) as $n) {
        want($owner, wishCard('1'), "holofoil:{$n}");
    }

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')->call('pick', 'me05-9')
        ->assertSet('pickedCardId', null)->assertSee('Your wishlist is full');
});

test('more results load page by page', function () {
    $owner = wishOwner();
    $page = fn (int $from, int $count) => array_map(fn (int $n) => new CardSummaryData("me05-{$n}", 'me05', (string) $n, "Card {$n}", null), range($from, $from + $count - 1));
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Card', null)->andReturn($page(1, 24));
    $provider->shouldReceive('searchCardsByName')->with('Card', null, 2)->once()->andReturn($page(25, 3));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')->assertSee('Load more')
        ->set('cardSearch', 'typed but not searched')->call('loadMore')
        ->assertCount('results', 27)->assertDontSee('Load more')
        ->call('loadMore')->assertCount('results', 27);
});

test('removing clears what the dialog last said', function () {
    $owner = wishOwner();
    $card = wishCard('1', 500);
    fakeSearch([$card]);

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('cardSearch', 'Card')->call('runSearch')->call('pick', 'me05-1')->call('addWant')
        ->call('remove', WishlistItem::withoutGlobalScopes()->sole()->id)
        ->assertSet('notice', '')->assertSet('pickedCardId', null);
});

test('a filter that matches nothing says so, and does not outlive the list', function () {
    $owner = wishOwner();
    $item = want($owner, wishCard('1'));

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->set('search', 'zzz')->assertSee('No cards match that name.')
        ->call('remove', $item->id)->assertSet('search', '');
});

test('the list is not shown again once the viewer stops having a wishlist', function () {
    $owner = wishOwner();
    want($owner, wishCard('1'));
    $page = Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos']);

    $owner->forceFill(['email_verified_at' => null])->save();

    $page->set('search', 'Card')->assertStatus(404);
});

test('closing the dialog forgets what it last said', function () {
    $owner = wishOwner();
    $card = wishCard('1', 500);
    fakeSearch([$card]);

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->assertSeeHtml('x-on:close="$wire.resetDialog()"')
        ->set('cardSearch', 'Card')->call('runSearch')->call('pick', 'me05-1')->call('addWant')
        ->call('resetDialog')
        ->assertSet('notice', '')->assertSet('pickedCardId', null)->assertCount('results', 1);
});

function publish(User $user): User
{
    $user->forceFill(['wishlist_is_public' => true])->save();

    return $user;
}

/** The page's own words, without markup. */
function wishText(string $html): string
{
    return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));
}

test('a target is saved in cents, shown on the tile, and can be removed', function () {
    $owner = wishOwner();
    $id = want($owner, wishCard('1', 5000))->id;

    $page = Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->assertSee('Set target')
        ->call('editTarget', $id)->set('targetInput', '40.5')->call('saveTarget')
        ->assertHasNoErrors()->assertDispatched('target-saved');

    expect(WishlistItem::query()->sole()->target_minor)->toBe(4050)
        ->and(wishText($page->html()))->toContain('Target $40.50');

    $page->call('editTarget', $id)->assertSet('targetInput', '40.50')->call('removeTarget')->assertSee('Set target');

    expect(WishlistItem::query()->sole()->target_minor)->toBeNull();
});

test('a target that is not a positive dollar amount is refused', function (string $input) {
    $owner = wishOwner();
    $id = want($owner, wishCard('1', 5000))->id;

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->call('editTarget', $id)->set('targetInput', $input)->call('saveTarget')
        ->assertHasErrors('targetInput')->assertNotDispatched('target-saved');

    expect(WishlistItem::query()->sole()->target_minor)->toBeNull();
})->with(['', '0', '-5', 'abc', '1.234', '1e3', '1000000.01']);

test('a want is marked only when its price is at or below the target', function (?int $price, int $target, bool $marked) {
    $owner = wishOwner();
    want($owner, wishCard('1', $price))->update(['target_minor' => $target]);

    $page = $this->actingAs($owner)->get('/carlos/wishlist')->assertOk();

    $marked ? $page->assertSee('At your target') : $page->assertDontSee('At your target');
})->with([
    'below' => [3000, 4000, true],
    'equal' => [4000, 4000, true],
    'above' => [5000, 4000, false],
    'no price' => [null, 4000, false],
]);

test('the owner publishes and unpublishes the list', function () {
    $owner = wishOwner();

    $page = Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->assertSee('Only you can see this list.')
        ->call('setPublic', true)->assertSee('Anyone with the link can see this list. Your targets stay private.');

    expect($owner->fresh()->wishlist_is_public)->toBeTrue();

    $page->call('setPublic', false)->assertSee('Only you can see this list.');

    expect($owner->fresh()->wishlist_is_public)->toBeFalse();
});

test('a visitor reads a published list without targets or controls', function () {
    $owner = publish(wishOwner(['name' => 'Carlos']));
    want($owner, wishCard('1', 3000))->update(['target_minor' => 4000]);

    $html = $this->get('/carlos/wishlist')->assertOk()->getContent();

    expect(wishText($html))->toContain('Carlos’s wishlist')->toContain('Card 1')->toContain('$30.00 for one of each.');
    expect(wishText($html))->not->toContain('At your target')->not->toContain('Target')->not->toContain('$40.00')
        ->not->toContain('Remove')->not->toContain('Add a card')->not->toContain('Make private')->not->toContain('Only you can see');
    expect($html)->not->toContain('wl-target')->not->toContain('wl-add');
});

test('a visitor can filter a published list and can change nothing', function (string $action, array $arguments) {
    $owner = publish(wishOwner());
    $id = want($owner, wishCard('1', 3000, ['name' => 'Fomantis']))->id;
    want($owner, wishCard('2', 1000, ['name' => 'Gastly']));

    $page = Livewire::test(Wishlist::class, ['username' => 'carlos'])
        ->set('search', 'fom')->assertSee('Fomantis')->assertDontSee('Gastly');

    $page->call($action, ...($action === 'remove' || $action === 'editTarget' ? [$id] : $arguments))->assertNotFound();

    expect(WishlistItem::withoutGlobalScopes()->count())->toBe(2)
        ->and($owner->fresh()->wishlist_is_public)->toBeTrue();
})->with([
    ['runSearch', []], ['loadMore', []], ['pick', ['me05-1']], ['addWant', []], ['remove', []],
    ['resetDialog', []], ['editTarget', []], ['saveTarget', []], ['removeTarget', []], ['setPublic', [false]],
]);

test('a published list is gone for visitors once it is made private', function () {
    $owner = publish(wishOwner());
    $this->get('/carlos/wishlist')->assertOk();

    $owner->forceFill(['wishlist_is_public' => false])->save();

    $this->get('/carlos/wishlist')->assertNotFound();
});

test('a published list with nothing left to find says so without saying why', function () {
    $owner = publish(wishOwner());

    $this->get('/carlos/wishlist')->assertOk()->assertSee('Nothing on this wishlist right now.')
        ->assertDontSee('You have every card on your list.')->assertDontSee('Add the cards');
});

test('a visitor\'s page reads price rows through the deciding query only', function () {
    $owner = publish(wishOwner());
    want($owner, wishCard('1', 5000));
    Cache::flush();

    $read = PriceRowReads::during(fn () => Livewire::test(Wishlist::class, ['username' => 'carlos']));

    expect($read->stray)->toBe([])->and($read->deciding)->toHaveCount(1);
});

test('an owner who can no longer keep a wishlist can still make a published one private', function () {
    $owner = publish(wishOwner(['email_verified_at' => null]));

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->assertSee('Make private')->assertDontSee('Add a card')
        ->call('setPublic', false)->assertRedirect(route('gallery.index', ['username' => 'carlos']));

    expect($owner->fresh()->wishlist_is_public)->toBeFalse();
});

test('a target keeps every cent, up to both limits', function (string $input, int $minor) {
    $owner = wishOwner();
    $id = want($owner, wishCard('1'))->id;

    Livewire::actingAs($owner)->test(Wishlist::class, ['username' => 'carlos'])
        ->call('editTarget', $id)->set('targetInput', $input)->call('saveTarget')->assertHasNoErrors();

    expect(WishlistItem::query()->sole()->target_minor)->toBe($minor);
})->with([['0.29', 29], ['0.01', 1], ['1000000', 100000000]]);
