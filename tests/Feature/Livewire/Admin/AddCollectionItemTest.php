<?php

declare(strict_types=1);

use App\Jobs\ImportSetJob;
use App\Livewire\Admin\AddCollectionItem;
use App\Models\User;
use App\Modules\Catalog\Contracts\CardCatalogProvider;
use App\Modules\Catalog\Data\CardDetailData;
use App\Modules\Catalog\Data\CardSummaryData;
use App\Modules\Catalog\Data\PriceEntryData;
use App\Modules\Catalog\Data\SetSummaryData;
use App\Modules\Catalog\Exceptions\CardNotFoundException;
use App\Modules\Catalog\Exceptions\DuplicateCardNumberException;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Providers\TcgdexCardCatalogProvider;
use App\Modules\Catalog\Services\ImportBudget;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\LaravelData\DataCollection;
use Tests\Support\FakePhotoMetadataStripper;

// The test queue connection is 'sync', so a successful save() would
// otherwise dispatch ImportSetJob inline against these tests' provider
// mocks (which never stub listSetCardIds()) — not any of these tests'
// concern; CollectionServiceTest and ImportSetJobTest cover that job.
beforeEach(fn () => Queue::fake());

test('a logged-in admin can search tcgdex and see results', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Darkrai', null)->andReturn([
        new CardSummaryData(tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', imageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp'),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->assertSet('results.0.name', 'Mega Darkrai ex')
        // Swapping the result tiles with no announcement told assistive
        // tech nothing happened when a search actually returned results.
        ->assertSeeHtml('role="status"')
        ->assertSee('1 result');
});

test('the search box shows a loading indicator while a debounced search is in flight', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $html = Livewire::test(AddCollectionItem::class)->html();

    expect($html)->toContain('wire:loading')
        ->toContain('wire:target="search,runSearch"');
});

test('previous results dim instead of sitting unchanged while a new search is in flight', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Darkrai', null)->andReturn([
        new CardSummaryData(tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    $html = Livewire::test(AddCollectionItem::class)
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->html();

    // Without this, retyping/pasting a new query leaves the previous
    // query's tiles looking identical to a fresh, current answer for as
    // long as the request takes — a visible spinner elsewhere on the
    // page isn't enough to connect the two.
    expect($html)->toContain('wire:loading.class="opacity-40"');
    expect($html)->toContain('Mega Darkrai ex');
});

test('a result whose set is already synced locally shows the real set name, not the raw tcgdex code', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    Set::create(['tcgdex_id' => 'sv02', 'name' => 'Paldea Evolved']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->andReturn([
        new CardSummaryData(tcgdexId: 'sv02-062', setTcgdexId: 'sv02', localId: '062', name: 'Pikachu', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->call('runSearch')
        ->assertSee('Paldea Evolved');
});

test('a result whose set is not synced locally falls back to the raw tcgdex set code', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->andReturn([
        new CardSummaryData(tcgdexId: 'swsh4-043', setTcgdexId: 'swsh4', localId: '043', name: 'Pikachu', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->call('runSearch')
        ->assertSee('swsh4');
});

test('a logged-in admin can select a result and save it to the collection', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->andReturn([
        new CardSummaryData(tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', imageUrl: null),
    ]);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM')
        ->set('rows.0.quantity', 1)
        ->call('save')
        ->assertRedirect();

    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->exists())->toBeTrue();
});

test('the save button disables itself while a save is in flight', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->andReturn([
        new CardSummaryData(tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', imageUrl: null),
    ]);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    // A double-click on this button before the constraint from
    // CollectionServiceTest's identity index existed used to split one
    // add into two rows — this is the front-end half of that same fix.
    $html = Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->call('selectCard', 'me05-116')
        ->html();

    // A single toContain() on the whole opening tag, not three separate
    // ones — those could each independently match unrelated elements on
    // the page and pass without the guard actually being on this button.
    expect($html)->toContain('wire:click="save" wire:loading.attr="disabled" wire:target="save"');
});

test('an uploaded photo is stored and its path saved on the item', function () {
    Storage::fake('collection-photos');
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    $component = Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'me05-116')
        ->call('toggleRowDetails', 0);

    // A real file input, not just a bound property with no way to reach
    // it from the UI — this is what makes the assertions below a genuine
    // regression test rather than one exercising dead wiring.
    expect($component->html())->toContain('wire:model="rows.0.photo"')
        ->toContain('type="file"');

    $component
        ->set('rows.0.condition', 'NM')
        ->set('rows.0.photo', UploadedFile::fake()->image('card.jpg'))
        ->call('save');

    $item = CollectionItem::where('card_tcgdex_id', 'me05-116')->firstOrFail();
    expect($item->photo_path)->not->toBeNull();
    Storage::disk('collection-photos')->assertExists(basename($item->photo_path));
});

test('selecting a card narrows the variant dropdown to what that card actually has priced', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, [
            new PriceEntryData(source: 'tcgplayer', variant: 'holofoil', marketMinor: 1000, lowMinor: 800, sourceUpdatedAt: null, raw: []),
        ]),
        raw: [],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me05-116')
        ->assertSet('availableVariants', ['holofoil'])
        ->assertSet('rows.0.variant', 'holofoil');
});

test('selecting a card uses its own print flags, not just synced pricing coverage', function () {
    // A card that is normal + reverse-holofoil with no straight holo
    // print and no synced price must still offer the variants its own
    // flags describe.
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me03-068')->andReturn(new CardDetailData(
        tcgdexId: 'me03-068', setTcgdexId: 'me03', localId: '068', name: 'Antique Jaw Fossil',
        rarity: 'Common',
        variants: ['holo' => false, 'normal' => true, 'wPromo' => false, 'reverse' => true, 'firstEdition' => false],
        officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []),
        raw: [],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me03-068')
        ->assertSet('availableVariants', ['normal', 'reverse-holofoil']);
});

test('a card tcgdex prices only on cardmarket offers every known variant, since no price narrows the list', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    Http::fake([
        'api.tcgdex.net/v2/en/cards/me05-116' => Http::response([
            'id' => 'me05-116', 'localId' => '116', 'name' => 'Mega Darkrai ex',
            'set' => ['id' => 'me05', 'name' => 'Pitch Black'],
            'pricing' => ['cardmarket' => ['unit' => 'EUR', 'idProduct' => 123456, 'avg' => 178.4, 'avg-holo' => 190.0]],
        ], 200),
    ]);
    $this->app->instance(CardCatalogProvider::class, new TcgdexCardCatalogProvider(config('tcgdex.base_url')));

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me05-116')
        ->assertSet('availableVariants', ['normal', 'holofoil', 'reverse-holofoil'])
        ->assertSet('rows.0.variant', null);
});

test('selecting a card falls back to the full known variant list when the catalog lookup fails', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andThrow(
        CardNotFoundException::forTcgdexId('me05-116'),
    );
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me05-116')
        ->assertSet('availableVariants', ['normal', 'holofoil', 'reverse-holofoil'])
        ->assertSet('rows.0.variant', null);
});

test('re-selecting the same already-selected card does not discard rows the user already typed', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me05-116')
        ->set('rows.0.notes', 'a note I typed for this card')
        ->call('addRow')
        ->set('rows.1.notes', 'a second row I also typed')
        ->call('selectCard', 'me05-116')
        ->assertCount('rows', 2)
        ->assertSet('rows.0.notes', 'a note I typed for this card')
        ->assertSet('rows.1.notes', 'a second row I also typed');
});

test('selecting a different card still resets rows typed for the previous one', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findCard')->with('me05-068')->andReturn(new CardDetailData(
        tcgdexId: 'me05-068', setTcgdexId: 'me05', localId: '068', name: 'Toucannon',
        rarity: 'Common', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me05-116')
        ->set('rows.0.notes', 'a note for the first card')
        ->call('addRow')
        ->call('selectCard', 'me05-068')
        ->assertCount('rows', 1)
        ->assertSet('rows.0.notes', null);
});

test('a malformed catalog search response shows a friendly error instead of crashing', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Darkrai', null)->andThrow(
        new MalformedCatalogResponseException('Malformed tcgdex search response for query [Darkrai]: response body is not a JSON array.'),
    );
    $this->app->instance(CardCatalogProvider::class, $provider);

    $html = Livewire::test(AddCollectionItem::class)
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->assertHasErrors('search')
        ->assertSet('results', [])
        ->html();

    // A search failure sets results to [] same as a genuine zero-match
    // search — without suppressing the status line on an error, this
    // would announce "0 results" for what was actually a failure the
    // error message right above it already covers.
    expect($html)->not->toContain('0 result');
});

test('a full page of results signals there might be more, without fetching them yet', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $firstPage = array_map(
        fn (int $i) => new CardSummaryData(tcgdexId: "sv02-{$i}", setTcgdexId: 'sv02', localId: (string) $i, name: 'Pikachu', imageUrl: null),
        range(1, 24),
    );

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn($firstPage);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->call('runSearch')
        ->assertCount('results', 24)
        ->assertSet('hasMoreResults', true);
});

test('a partial page of results means there is nothing more to load', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Darkrai', null)->once()->andReturn([
        new CardSummaryData(tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->assertSet('hasMoreResults', false);
});

test('loading more appends the next page instead of replacing what is already shown', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $firstPage = array_map(
        fn (int $i) => new CardSummaryData(tcgdexId: "sv02-{$i}", setTcgdexId: 'sv02', localId: (string) $i, name: 'Pikachu', imageUrl: null),
        range(1, 24),
    );
    $secondPage = [
        new CardSummaryData(tcgdexId: 'swsh4-043', setTcgdexId: 'swsh4', localId: '043', name: 'Pikachu', imageUrl: null),
    ];

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn($firstPage);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null, 2)->once()->andReturn($secondPage);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->call('runSearch')
        ->assertCount('results', 24)
        ->call('loadMoreResults')
        ->assertCount('results', 25)
        ->assertSet('results.24.tcgdexId', 'swsh4-043')
        ->assertSet('hasMoreResults', false);
});

test('a card only visible after loading more can still be selected', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $firstPage = array_map(
        fn (int $i) => new CardSummaryData(tcgdexId: "sv02-{$i}", setTcgdexId: 'sv02', localId: (string) $i, name: 'Pikachu', imageUrl: null),
        range(1, 24),
    );
    $secondPage = [
        new CardSummaryData(tcgdexId: 'swsh4-043', setTcgdexId: 'swsh4', localId: '043', name: 'Pikachu', imageUrl: null),
    ];

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn($firstPage);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null, 2)->once()->andReturn($secondPage);
    $provider->shouldReceive('findCard')->with('swsh4-043')->andThrow(
        CardNotFoundException::forTcgdexId('swsh4-043'),
    );
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->call('runSearch')
        ->call('loadMoreResults')
        ->call('selectCard', 'swsh4-043')
        ->assertSet('selectedTcgdexId', 'swsh4-043')
        ->assertSet('selectedName', 'Pikachu');
});

test('starting a new search resets back to the first page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $firstPage = array_map(
        fn (int $i) => new CardSummaryData(tcgdexId: "sv02-{$i}", setTcgdexId: 'sv02', localId: (string) $i, name: 'Pikachu', imageUrl: null),
        range(1, 24),
    );

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn($firstPage);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null, 2)->once()->andReturn([
        new CardSummaryData(tcgdexId: 'swsh4-043', setTcgdexId: 'swsh4', localId: '043', name: 'Pikachu', imageUrl: null),
    ]);
    // A brand-new search for a different name must re-query page 1, not
    // resume from whatever page the previous search's "load more" reached.
    $provider->shouldReceive('searchCardsByName')->with('Raichu', null)->once()->andReturn([
        new CardSummaryData(tcgdexId: 'sv02-100', setTcgdexId: 'sv02', localId: '100', name: 'Raichu', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->call('runSearch')
        ->call('loadMoreResults')
        ->assertSet('searchPage', 2)
        ->set('search', 'Raichu')
        ->call('runSearch')
        ->assertSet('searchPage', 1)
        ->assertCount('results', 1);
});

test('loading more does nothing when there is no active search, instead of calling tcgdex with an empty query', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldNotReceive('searchCardsByName');
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('loadMoreResults')
        ->assertSet('results', []);
});

test('loading more does nothing once hasMoreResults is false, even if called directly', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Darkrai', null)->once()->andReturn([
        new CardSummaryData(tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', imageUrl: null),
    ]);
    // Never a second call — the component's own action, not just the UI's
    // "Load more" button being hidden, must be what stops further fetching.
    $provider->shouldNotReceive('searchCardsByName')->with('Darkrai', null, Mockery::any());
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->assertSet('hasMoreResults', false)
        ->call('loadMoreResults')
        ->assertCount('results', 1);
});

test('loading more stops at a hard ceiling even if a client calls it directly, over and over', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $fullPage = fn () => array_map(
        fn (int $i) => new CardSummaryData(tcgdexId: "sv02-{$i}", setTcgdexId: 'sv02', localId: (string) $i, name: 'Pikachu', imageUrl: null),
        range(1, 24),
    );

    $provider = Mockery::mock(CardCatalogProvider::class);
    // First page (runSearch) + enough further pages to reach the ceiling,
    // never beyond it — bounds real outbound calls to tcgdex regardless
    // of how many times a client invokes the action.
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn($fullPage());
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null, Mockery::any())->andReturn($fullPage());
    $this->app->instance(CardCatalogProvider::class, $provider);

    $component = Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->call('runSearch');

    // Calling far past any plausible legitimate "keep scrolling" count.
    for ($i = 0; $i < 30; $i++) {
        $component->call('loadMoreResults');
    }

    expect(count($component->get('results')))->toBeLessThanOrEqual(240);
    $component->assertSet('hasMoreResults', false);
});

test('a stale search error clears once a later search succeeds', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Darkrai', null)->once()->andThrow(
        new MalformedCatalogResponseException('Malformed tcgdex search response for query [Darkrai]: response body is not a JSON array.'),
    );
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn([
        new CardSummaryData(tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    $component = Livewire::test(AddCollectionItem::class)
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->assertHasErrors('search');

    $component->set('search', 'Pikachu')
        ->call('runSearch')
        ->assertHasNoErrors('search');
});

test('the set dropdown lists only locally synced sets, sorted by name', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    Set::create(['tcgdex_id' => 'sv02', 'name' => 'Paldea Evolved']);
    Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);

    Livewire::test(AddCollectionItem::class)
        ->assertSetStrict('availableSets', ['sv02' => 'Paldea Evolved', 'me05' => 'Pitch Black']);
});

test('picking a set narrows the search to that set', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    Set::create(['tcgdex_id' => 'sv02', 'name' => 'Paldea Evolved']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', 'sv02')->once()->andReturn([
        new CardSummaryData(tcgdexId: 'sv02-062', setTcgdexId: 'sv02', localId: '062', name: 'Pikachu', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->set('setFilter', 'sv02')
        ->assertSet('results.0.tcgdexId', 'sv02-062');
});

test('changing the set filter re-runs the current search immediately', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    Set::create(['tcgdex_id' => 'sv02', 'name' => 'Paldea Evolved']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn([
        new CardSummaryData(tcgdexId: 'me05-999', setTcgdexId: 'me05', localId: '999', name: 'Pikachu', imageUrl: null),
    ]);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', 'sv02')->once()->andReturn([
        new CardSummaryData(tcgdexId: 'sv02-062', setTcgdexId: 'sv02', localId: '062', name: 'Pikachu', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->call('runSearch')
        ->assertSet('results.0.tcgdexId', 'me05-999')
        ->set('setFilter', 'sv02')
        ->assertSet('results.0.tcgdexId', 'sv02-062');
});

test('leaving the set filter on "All sets" behaves exactly like today\'s unfiltered search', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn([
        new CardSummaryData(tcgdexId: 'me05-999', setTcgdexId: 'me05', localId: '999', name: 'Pikachu', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->assertSet('setFilter', null)
        ->set('search', 'Pikachu')
        ->call('runSearch')
        ->assertSet('results.0.tcgdexId', 'me05-999');
});

test('picking "All sets" after a real set sends an empty string over the wire, which is normalized back to null', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    Set::create(['tcgdex_id' => 'sv02', 'name' => 'Paldea Evolved']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', 'sv02')->once()->andReturn([
        new CardSummaryData(tcgdexId: 'sv02-062', setTcgdexId: 'sv02', localId: '062', name: 'Pikachu', imageUrl: null),
    ]);
    $provider->shouldReceive('searchCardsByName')->with('Pikachu', null)->once()->andReturn([
        new CardSummaryData(tcgdexId: 'me05-999', setTcgdexId: 'me05', localId: '999', name: 'Pikachu', imageUrl: null),
    ]);
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->set('search', 'Pikachu')
        ->set('setFilter', 'sv02')
        ->assertSet('results.0.tcgdexId', 'sv02-062')
        // A real <select>'s "All sets" option (value="") round-trips as ''
        // over the wire, not null — this is the exact value Livewire sends,
        // not the null a test could set directly and accidentally pass.
        ->set('setFilter', '')
        ->assertSet('setFilter', null)
        ->assertSet('results.0.tcgdexId', 'me05-999');
});

test('a brand-new user with no Collection row can save a card, which creates one on demand', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    // Deliberately no Collection::factory() call here — this is the case
    // that used to hit Collection::firstOrFail() and 404 on first save.

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM')
        ->set('rows.0.quantity', 1)
        ->call('save')
        ->assertRedirect();

    $collection = Collection::where('user_id', $user->id)->where('slug', 'my-collection')->first();
    expect($collection)->not->toBeNull();
    expect($collection->name)->toBe('My Collection');
    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->where('collection_id', $collection->id)->exists())->toBeTrue();
});

test('a user cannot save a card into another users collection by passing its ID (IDOR)', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);
    $otherUsersCollection = Collection::factory()->for($otherUser)->create(['name' => 'Not mine', 'slug' => 'not-mine']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $otherUsersCollection->id])
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM')
        ->set('rows.0.quantity', 1)
        ->call('save')
        ->assertHasErrors('selectedTcgdexId');

    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->exists())->toBeFalse();
});

test('submitting multiple rows for one card syncs the catalog card only once, not once per row', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    // ->twice(), not ->times(4) — one call from selectCard() (narrowing
    // the Variant dropdown) plus exactly ONE call from save()'s catalog
    // sync, no matter how many rows are in this submission. The whole
    // point of this fix: every row is the same card, synced once.
    $provider->shouldReceive('findCard')->with('sv05-050')->twice()->andReturn(new CardDetailData(
        tcgdexId: 'sv05-050', setTcgdexId: 'sv05', localId: '050', name: 'Iron Hands ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->with('sv05')->once()->andReturn(new SetSummaryData(
        tcgdexId: 'sv05', name: 'Temporal Forces', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'sv05-050')
        ->set('rows.0.variant', 'normal')
        ->call('addRow')
        ->set('rows.1.variant', 'holofoil')
        ->call('addRow')
        ->set('rows.2.variant', 'reverse-holofoil')
        ->call('save')
        ->assertRedirect();

    expect(CollectionItem::where('card_tcgdex_id', 'sv05-050')->count())->toBe(3);
});

test('an uploaded photo from an earlier row is cleaned up when a later row fails and the submission rolls back', function () {
    Storage::fake('collection-photos');
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'sv05-050', setTcgdexId: 'sv05', localId: '050', name: 'Iron Hands ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'sv05', name: 'Temporal Forces', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    // Quantity validation (rules()'s max:9999) now catches an overflowing
    // value before it ever reaches the DB, so this test injects a real
    // storage-level failure instead: the disk itself throws while storing
    // the SECOND row's photo, after row 0's photo has already been stored
    // (Storage isn't transactional, so a later failure of any kind must
    // still clean up an earlier row's already-written file).
    // Livewire's TemporaryUploadedFile::storeAs() calls the disk's put(),
    // not the underlying UploadedFile::store()'s putFileAs() — the spy has
    // to match the method Livewire's file-upload wiring actually calls.
    $realDisk = Storage::disk('collection-photos');
    $calls = 0;
    $spy = Mockery::mock($realDisk)->makePartial();
    $spy->shouldReceive('put')->andReturnUsing(function (...$args) use (&$calls, $realDisk) {
        $calls++;
        if ($calls === 2) {
            throw new RuntimeException('Simulated disk failure on the second row');
        }

        return $realDisk->put(...$args);
    });
    Storage::set('collection-photos', $spy);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'sv05-050')
        ->set('rows.0.variant', 'normal')
        ->set('rows.0.photo', UploadedFile::fake()->image('a.jpg'))
        ->call('addRow')
        ->set('rows.1.variant', 'holofoil')
        ->set('rows.1.photo', UploadedFile::fake()->image('b.jpg'))
        ->call('save')
        ->assertHasErrors('selectedTcgdexId');

    expect(CollectionItem::where('card_tcgdex_id', 'sv05-050')->count())->toBe(0);
    expect(Storage::disk('collection-photos')->allFiles())->toBeEmpty();
});

test('a submission cannot carry more rows than the server-side cap allows', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'sv05-050', setTcgdexId: 'sv05', localId: '050', name: 'Iron Hands ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    $component = Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'sv05-050');

    // addRow() itself refuses to grow past the cap — not just the final
    // rules() validation — since it's a public action a client could call
    // directly and repeatedly regardless of what's rendered.
    for ($i = 0; $i < 30; $i++) {
        $component->call('addRow');
    }

    expect($component->get('rows'))->toHaveCount(25);
});

test('the rules() max-rows cap rejects a rows array built without addRow(), independent of the addRow() guard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'sv05-050', setTcgdexId: 'sv05', localId: '050', name: 'Iron Hands ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    $blankRow = [
        'variant' => null, 'condition' => 'NM', 'quantity' => 1,
        'grade_company' => null, 'grade_value' => null, 'notes' => null,
        'photo' => null, 'showDetails' => false,
    ];

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'sv05-050')
        // Bypasses addRow()'s own cap entirely by assigning the array
        // property directly — this is what rules()'s 'rows' => 'array|max:25'
        // has to catch on its own.
        ->set('rows', array_fill(0, 26, $blankRow))
        ->call('save')
        ->assertHasErrors(['rows']);

    expect(CollectionItem::where('card_tcgdex_id', 'sv05-050')->count())->toBe(0);
});

test('submitting 3 rows for one new card creates 3 items in one request', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'sv05-050', setTcgdexId: 'sv05', localId: '050', name: 'Iron Hands ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'sv05', name: 'Temporal Forces', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'sv05-050')
        ->set('rows.0.variant', 'normal')
        ->set('rows.0.quantity', 2)
        ->call('addRow')
        ->set('rows.1.variant', 'holofoil')
        ->set('rows.1.quantity', 1)
        ->call('save')
        ->assertRedirect();

    expect(CollectionItem::where('card_tcgdex_id', 'sv05-050')->count())->toBe(2);
    expect(CollectionItem::where('card_tcgdex_id', 'sv05-050')->where('variant', 'normal')->first()->quantity)->toBe(2);
});

test('two rows with the identical variant/condition in one submission fail validation and save nothing', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'sv05-050', setTcgdexId: 'sv05', localId: '050', name: 'Iron Hands ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'sv05', name: 'Temporal Forces', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    $component = Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'sv05-050')
        ->set('rows.0.variant', 'normal')
        ->call('addRow')
        ->set('rows.1.variant', 'normal')
        ->call('save')
        ->assertHasErrors(['rows.1.variant']);

    expect(CollectionItem::where('card_tcgdex_id', 'sv05-050')->count())->toBe(0);
    // Not just assertHasErrors() — the "Save N variants" button otherwise
    // looks completely dead on failure with no visible reason why.
    expect($component->html())->toContain('This is the same variant/condition/grading as another row above — combine them into one row instead.');
});

test('a row quantity past the sane ceiling is rejected by validation instead of overflowing the DB column', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM')
        ->set('rows.0.quantity', 5000000000)
        ->call('save')
        ->assertHasErrors(['rows.0.quantity']);

    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->exists())->toBeFalse();
});

test('a catalog sync failure during save shows a friendly error and does not create an item', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andThrow(
        CardNotFoundException::forTcgdexId('me05-116'),
    );
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM')
        ->set('rows.0.quantity', 1)
        ->call('save')
        ->assertHasErrors('selectedTcgdexId');

    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->exists())->toBeFalse();
});

/** A signed-in user on the add screen with Mega Darkrai ex selected and ready to save. */
function addScreenWithCardSelected(object $test): Testable
{
    $user = User::factory()->create();
    $test->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    app()->instance(CardCatalogProvider::class, $provider);

    return Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM');
}

test('an uploaded photo has its metadata stripped before it is stored', function () {
    Storage::fake('collection-photos');

    addScreenWithCardSelected($this)
        ->set('rows.0.photo', UploadedFile::fake()->image('card.jpg'))
        ->call('save')
        ->assertHasNoErrors();

    $stored = CollectionItem::where('card_tcgdex_id', 'me05-116')->value('photo_path');

    expect($this->photoStripper->stripped)->toHaveCount(1)
        ->and(Storage::disk('collection-photos')->get($stored))->toEndWith(FakePhotoMetadataStripper::MARKER);
});

test('a photo whose metadata cannot be stripped is refused and nothing is saved', function () {
    Storage::fake('collection-photos');
    $this->photoStripper->fail = true;

    addScreenWithCardSelected($this)
        ->set('rows.0.photo', UploadedFile::fake()->image('card.jpg'))
        ->call('save')
        ->assertHasErrors(['rows.0.photo'])
        ->assertSee('This photo couldn’t be processed. Try a different file.')
        ->assertSet('rows.0.photo', null);

    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->exists())->toBeFalse()
        ->and(Storage::disk('collection-photos')->allFiles())->toBe([]);
});

test('a user over the photo limit is refused without the photo being processed', function () {
    Storage::fake('collection-photos');
    $component = addScreenWithCardSelected($this);
    RateLimiter::increment('photo-strip:'.auth()->id(), amount: AddCollectionItem::PHOTO_LIMIT_PER_MINUTE);

    $component->set('rows.0.photo', UploadedFile::fake()->image('card.jpg'))
        ->call('save')
        ->assertHasErrors(['rows.0.photo'])
        ->assertSee('That’s a lot of photos in a minute. Please wait a moment and try again.')
        // Kept, so the same file can be saved once the limit resets.
        ->assertSet('rows.0.photo', fn ($photo) => $photo !== null);

    expect($this->photoStripper->stripped)->toBe([])
        ->and(CollectionItem::where('card_tcgdex_id', 'me05-116')->exists())->toBeFalse();
});

function budewDetail(): CardDetailData
{
    return new CardDetailData(
        tcgdexId: 'sv08.5-004', setTcgdexId: 'sv08.5', localId: '004', name: 'Budew',
        rarity: 'Common',
        variants: ['holo' => false, 'normal' => true, 'reverse' => true],
        officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []),
        raw: ['variants_detailed' => [
            ['type' => 'normal', 'size' => 'standard'],
            ['type' => 'reverse', 'size' => 'standard'],
            ['type' => 'reverse', 'size' => 'standard', 'foil' => 'pokeball'],
            ['type' => 'reverse', 'size' => 'standard', 'foil' => 'masterball'],
        ]],
    );
}

test('selecting a card also offers its special-foil prints from variants_detailed', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('sv08.5-004')->andReturn(budewDetail());
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'sv08.5-004')
        ->assertSet('availableVariants', ['normal', 'reverse-holofoil', 'reverse-holofoil:pokeball', 'reverse-holofoil:masterball'])
        ->assertSee('Reverse Holofoil · Master Ball');
});

test('a special-foil variant can be saved', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('sv08.5-004')->andReturn(budewDetail());
    $provider->shouldReceive('findSet')->with('sv08.5')->andReturn(new SetSummaryData(
        tcgdexId: 'sv08.5', name: 'Prismatic Evolutions', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'sv08.5-004')
        ->set('rows.0.variant', 'reverse-holofoil:masterball')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    expect(CollectionItem::where('card_tcgdex_id', 'sv08.5-004')->value('variant'))->toBe('reverse-holofoil:masterball');
});

test('a variant outside the key format is rejected on save', function (string $bad) {
    $user = User::factory()->create();
    $this->actingAs($user);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('sv08.5-004')->andReturn(budewDetail());
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'sv08.5-004')
        ->set('rows.0.variant', $bad)
        ->call('save')
        ->assertHasErrors('rows.0.variant');
})->with(['default', 'holofoil:<b>', 'something-else']);

test('a print tcgdex does not list can be added straight away', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('sv08.5-004')->andReturn(budewDetail());
    $provider->shouldReceive('findSet')->with('sv08.5')->andReturn(new SetSummaryData(
        tcgdexId: 'sv08.5', name: 'Prismatic Evolutions', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'sv08.5-004')
        ->assertSee('Other print')
        ->set('customBase', 'holofoil')
        ->set('customFoil', 'cosmos')
        ->set('customStamp', 'player-rewards-program')
        ->call('useCustomVariant', 0)
        ->assertSet('rows.0.variant', 'holofoil:cosmos+player-rewards-program')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    expect(CollectionItem::where('card_tcgdex_id', 'sv08.5-004')->value('variant'))->toBe('holofoil:cosmos+player-rewards-program');
});

test('the add form refuses a hand-entered print outside tcgdex\'s vocabulary', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('sv08.5-004')->andReturn(budewDetail());
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'sv08.5-004')
        ->set('customStamp', 'my-own-stamp')
        ->call('useCustomVariant', 0)
        ->assertHasErrors('customPrint.0')
        ->assertSet('rows.0.variant', null);
});

function fakeDarkraiProviderForAdd(): CardCatalogProvider
{
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('searchCardsByName')->andReturn([
        new CardSummaryData(tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', imageUrl: null),
    ]);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: 84, logoUrl: null,
    ));

    return $provider;
}

test('adding a card from a new set past the daily import budget saves the card without queueing the set import', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    for ($i = 1; $i <= ImportBudget::DAILY_LIMIT; $i++) {
        app(ImportBudget::class)->tryStart($user->id, "x{$i}");
    }

    $this->app->instance(CardCatalogProvider::class, fakeDarkraiProviderForAdd());

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM')
        ->set('rows.0.quantity', 1)
        ->call('save')
        ->assertRedirect();

    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->exists())->toBeTrue();
    Queue::assertNotPushed(ImportSetJob::class);
    expect(session('collection-notice'))->toBe("Card added. Pitch Black wasn't imported (daily limit of 20 sets, resets at midnight UTC).");
});

test('the collection page shows the note left by an add', function () {
    $this->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->withSession(['collection-notice' => "Card added. Pitch Black wasn't imported (daily limit of 20 sets, resets at midnight UTC)."])
        ->get(route('admin.collection.index'))
        ->assertOk()
        ->assertSee('Pitch Black wasn&#039;t imported (daily limit', false);
});

test('a save refused by the rate limit never runs the photo stripper', function () {
    Storage::fake('collection-photos');

    $component = addScreenWithCardSelected($this)
        ->set('rows.0.photo', UploadedFile::fake()->image('card.jpg'));

    for ($i = 0; $i < AddCollectionItem::SAVE_LIMIT_PER_MINUTE; $i++) {
        RateLimiter::hit('add-collection-item:'.auth()->id(), 60);
    }

    $component->call('save')->assertHasErrors('selectedTcgdexId');

    expect($this->photoStripper->stripped)->toBe([]);
});

test('saving too often in a minute is refused before any catalog lookup', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);

    $this->app->instance(CardCatalogProvider::class, fakeDarkraiProviderForAdd());

    $component = Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->set('search', 'Darkrai')
        ->call('runSearch')
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM')
        ->set('rows.0.quantity', 1);

    for ($i = 0; $i < AddCollectionItem::SAVE_LIMIT_PER_MINUTE; $i++) {
        RateLimiter::hit('add-collection-item:'.$user->id, 60);
    }

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldNotReceive('findCard');
    $provider->shouldNotReceive('findSet');
    $this->app->instance(CardCatalogProvider::class, $provider);

    $component->call('save')
        ->assertHasErrors('selectedTcgdexId')
        ->assertNoRedirect();

    expect(CollectionItem::count())->toBe(0);
});

/** @param  list<string>  $tcgplayerLabels */
function unconfirmedDetail(string $id, string $setId, array $tcgplayerLabels = []): CardDetailData
{
    return new CardDetailData(
        tcgdexId: $id, setTcgdexId: $setId, localId: substr($id, -3), name: 'Growlithe',
        rarity: null, variants: ['normal' => true, 'holo' => false, 'reverse' => false], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, array_map(
            fn (string $label) => new PriceEntryData(source: 'tcgplayer', variant: $label, marketMinor: 100, lowMinor: null, sourceUpdatedAt: null, raw: []),
            $tcgplayerLabels,
        )),
        raw: ['variants_detailed' => [['type' => 'normal', 'size' => 'standard', 'variantId' => 'generated']]],
    );
}

function unconfirmedStoredCard(?array $inferred): Card
{
    $set = Set::create(['tcgdex_id' => 'me06', 'name' => 'Delta Reign', 'variant_counts' => ['normal' => 0, 'holo' => 0, 'reverse' => 0, 'firstEd' => 0]]);

    return Card::create([
        'tcgdex_id' => 'me06-106', 'set_id' => $set->id, 'local_id' => '106', 'name' => 'Growlithe',
        'raw' => ['variants_detailed' => [['type' => 'normal', 'size' => 'standard', 'variantId' => 'generated']]],
        'inferred_variants' => $inferred,
    ]);
}

test('a stored unconfirmed card offers its inferred variants and does not pre-select among several', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    unconfirmedStoredCard(['normal', 'reverse-holofoil']);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me06-106')->andReturn(unconfirmedDetail('me06-106', 'me06'));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me06-106')
        ->assertSet('availableVariants', ['normal', 'reverse-holofoil'])
        ->assertSet('rows.0.variant', null);
});

test('a stored unconfirmed card with a single inferred variant offers it and pre-selects it', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    unconfirmedStoredCard(['holofoil']);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me06-106')->andReturn(unconfirmedDetail('me06-106', 'me06'));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me06-106')
        ->assertSet('availableVariants', ['holofoil'])
        ->assertSet('rows.0.variant', 'holofoil');
});

test('an unconfirmed card without prices keeps today\'s list', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    unconfirmedStoredCard(null);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me06-106')->andReturn(unconfirmedDetail('me06-106', 'me06'));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me06-106')
        ->assertSet('availableVariants', ['normal']);
});

test('a card of a set not stored yet records the set counts first and then offers the inferred list', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me06-001')->andReturn(unconfirmedDetail('me06-001', 'me06', ['normal', 'reverse-holofoil']));
    $provider->shouldReceive('findSet')->once()->with('me06')->andReturn(new SetSummaryData(
        tcgdexId: 'me06', name: 'Delta Reign', series: null, releasedOn: null, cardCount: null, logoUrl: null,
        variantCounts: ['normal' => 0, 'holo' => 0, 'reverse' => 0, 'firstEd' => 0],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me06-001')
        ->assertSet('availableVariants', ['normal', 'reverse-holofoil'])
        ->assertSet('rows.0.variant', null);

    expect(Set::where('tcgdex_id', 'me06')->sole()->variant_counts)->toEqual(['normal' => 0, 'holo' => 0, 'reverse' => 0, 'firstEd' => 0]);
});

test('a card of a confirmed set not stored yet keeps the list its own flags give', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me06-001')->andReturn(unconfirmedDetail('me06-001', 'me06', ['holofoil']));
    $provider->shouldReceive('findSet')->once()->with('me06')->andReturn(new SetSummaryData(
        tcgdexId: 'me06', name: 'Delta Reign', series: null, releasedOn: null, cardCount: null, logoUrl: null,
        variantCounts: ['normal' => 80, 'holo' => 60, 'reverse' => 70, 'firstEd' => 0],
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me06-001')
        ->assertSet('availableVariants', ['normal']);
});

test('selecting a placeholder card of a stored set whose payload carries no counts asks tcgdex once a day', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    Set::create(['tcgdex_id' => 'me06', 'name' => 'Delta Reign']);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me06-001')->andReturn(unconfirmedDetail('me06-001', 'me06', ['normal', 'reverse-holofoil']));
    $provider->shouldReceive('findSet')->once()->with('me06')->andReturn(new SetSummaryData(
        tcgdexId: 'me06', name: 'Delta Reign', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me06-001')
        ->call('selectCard', 'me06-001')
        ->assertSet('availableVariants', ['normal']);
});

test('a failed set request for a stored set with unknown counts leaves today\'s list instead of breaking the flow', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    Set::create(['tcgdex_id' => 'me06', 'name' => 'Delta Reign']);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me06-001')->andReturn(unconfirmedDetail('me06-001', 'me06', ['normal', 'reverse-holofoil']));
    $provider->shouldReceive('findSet')->once()->with('me06')->andThrow(new RuntimeException('tcgdex is down'));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class)
        ->call('selectCard', 'me06-001')
        ->assertSet('availableVariants', ['normal']);
});

test('a photo wider or taller than the pixel cap is refused on the add screen and nothing is saved', function (string $name, int $width, int $height) {
    Storage::fake('collection-photos');

    addScreenWithCardSelected($this)
        ->set('rows.0.photo', UploadedFile::fake()->image($name, $width, $height))
        ->call('save')
        ->assertHasErrors(['rows.0.photo'])
        ->assertSee('Photos can be at most 10,000 pixels on each side.');

    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->exists())->toBeFalse()
        ->and(Storage::disk('collection-photos')->allFiles())->toBe([]);
})->with([
    'too wide PNG' => ['wide.png', 10001, 100],
    'too tall WebP' => ['tall.webp', 100, 10001],
]);

test('a photo exactly at the pixel cap is accepted on the add screen', function () {
    Storage::fake('collection-photos');

    addScreenWithCardSelected($this)
        ->set('rows.0.photo', UploadedFile::fake()->image('edge.png', 10000, 100))
        ->call('save')
        ->assertHasNoErrors();

    expect(CollectionItem::where('card_tcgdex_id', 'me05-116')->value('photo_path'))->not->toBeNull();
});

test('adding a card whose number another card holds reports the error and adds nothing', function () {
    Exceptions::fake();
    $user = User::factory()->create();
    $this->actingAs($user);
    $collection = Collection::factory()->for($user)->create(['name' => 'Main', 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'variant_counts' => ['normal' => 1, 'holo' => 1, 'reverse' => 1, 'firstEd' => 0]]);
    Card::create(['tcgdex_id' => 'me05-001', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Holder']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'SIR', variants: [], officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp',
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null));
    $this->app->instance(CardCatalogProvider::class, $provider);

    Livewire::test(AddCollectionItem::class, ['collectionId' => $collection->id])
        ->call('selectCard', 'me05-116')
        ->set('rows.0.condition', 'NM')
        ->call('save')
        ->assertHasErrors('selectedTcgdexId')
        ->assertNoRedirect();

    Exceptions::assertReported(DuplicateCardNumberException::class);
    expect(CollectionItem::count())->toBe(0);
});
