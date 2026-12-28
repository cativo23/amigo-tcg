<?php

declare(strict_types=1);

use App\Modules\Catalog\Contracts\CardCatalogProvider;
use App\Modules\Catalog\Data\CardDetailData;
use App\Modules\Catalog\Data\PriceEntryData;
use App\Modules\Catalog\Data\SetSummaryData;
use App\Modules\Catalog\Exceptions\CatalogIdentityMismatchException;
use App\Modules\Catalog\Exceptions\DuplicateCardNumberException;
use App\Modules\Catalog\Exceptions\SetNotFoundException;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Providers\TcgdexCardCatalogProvider;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\CatalogSyncService;
use App\Modules\Catalog\Services\TcgdexImageFallback;
use App\Modules\Catalog\Tcgcsv\TcgcsvFallbackPrices;
use App\Modules\Catalog\Tcgcsv\TcgcsvPriceRow;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\LaravelData\DataCollection;
use Tests\Support\ShownPrices;

/** @return array{normal: int, holo: int, reverse: int, firstEd: int} */
function refreshRealCounts(): array
{
    return ['normal' => 80, 'holo' => 60, 'reverse' => 70, 'firstEd' => 0];
}

/** @return array{normal: int, holo: int, reverse: int, firstEd: int} */
function refreshZeroCounts(): array
{
    return ['normal' => 0, 'holo' => 0, 'reverse' => 0, 'firstEd' => 0];
}

function fakeCardDetail(): CardDetailData
{
    return new CardDetailData(
        tcgdexId: 'me05-116',
        setTcgdexId: 'me05',
        localId: '116',
        name: 'Mega Darkrai ex',
        rarity: 'Special Illustration Rare',
        variants: ['holo' => true],
        officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp',
        prices: new DataCollection(PriceEntryData::class, [
            new PriceEntryData(
                source: 'tcgplayer', variant: 'holofoil',
                marketMinor: 19524, lowMinor: 19016,
                sourceUpdatedAt: CarbonImmutable::parse('2026-09-14T17:11:20Z'),
                raw: [],
            ),
        ]),
        raw: ['id' => 'me05-116'],
    );
}

test('syncCard creates the set, the card, and its price snapshots on first sync', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: 'Mega Evolution',
        releasedOn: null, cardCount: 84, logoUrl: 'https://assets.tcgdex.net/en/me/me05/logo.png', variantCounts: refreshRealCounts(),
    ));

    $service = new CatalogSyncService($provider);
    $card = $service->syncCard('me05-116');

    expect(Set::where('tcgdex_id', 'me05')->exists())->toBeTrue();
    expect($card->name)->toBe('Mega Darkrai ex');
    expect($card->local_id)->toBe('116');
    expect($card->priceSnapshots)->toHaveCount(1);

    $snapshot = $card->priceSnapshots->first();
    expect($snapshot->source)->toBe('tcgplayer');
    expect($snapshot->variant)->toBe('holofoil');
    expect($snapshot->market_minor)->toBe(19524);
    expect($snapshot->trend_minor)->toBeNull();
    expect($snapshot->captured_on->toDateString())->toBe(CarbonImmutable::today()->toDateString());
});

test('syncCard persists the sets official abbreviation when tcgdex has one', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: 'Mega Evolution',
        releasedOn: null, cardCount: 84, logoUrl: 'https://assets.tcgdex.net/en/me/me05/logo.png',
        abbreviation: 'PBL', variantCounts: refreshRealCounts(),
    ));

    $service = new CatalogSyncService($provider);
    $service->syncCard('me05-116');

    expect(Set::where('tcgdex_id', 'me05')->first()->abbreviation)->toBe('PBL');
});

test('syncCard throws when the provider returns a card whose ID does not match what was requested', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-999', // mismatched — provider claims a different card than requested
        setTcgdexId: 'me05',
        localId: '999',
        name: 'Some Other Card',
        rarity: null,
        variants: [],
        officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []),
        raw: [],
    ));

    $service = new CatalogSyncService($provider);

    expect(fn () => $service->syncCard('me05-116'))
        ->toThrow(CatalogIdentityMismatchException::class);
});

test('syncing the same card twice on the same day updates the card but does not duplicate the snapshot', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->twice()->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->with('me05')->once()->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null, variantCounts: refreshRealCounts(),
    ));

    $service = new CatalogSyncService($provider);
    $service->syncCard('me05-116');
    $service->syncCard('me05-116');

    expect(Card::where('tcgdex_id', 'me05-116')->count())->toBe(1);
    expect(CardPriceSnapshot::count())->toBe(1);
});

test('a card tcgdex prices only on cardmarket syncs twice on the same day and stores no price row', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/cards/me05-116' => Http::response([
            'id' => 'me05-116', 'localId' => '116', 'name' => 'Mega Darkrai ex',
            'set' => ['id' => 'me05', 'name' => 'Pitch Black'],
            'variants' => ['holo' => true, 'normal' => true, 'reverse' => false],
            'pricing' => ['cardmarket' => ['unit' => 'EUR', 'idProduct' => 123456, 'avg' => 178.4, 'avg-holo' => 190.0]],
        ], 200),
        'api.tcgdex.net/v2/en/sets/me05' => Http::response(['id' => 'me05', 'name' => 'Pitch Black'], 200),
    ]);
    $service = new CatalogSyncService(new TcgdexCardCatalogProvider(config('tcgdex.base_url')));

    $service->syncCard('me05-116');
    $card = $service->syncCard('me05-116');

    expect(Card::where('tcgdex_id', 'me05-116')->count())->toBe(1)
        ->and(CardPriceSnapshot::count())->toBe(0)
        ->and(CardPriceSnapshot::where('source', 'cardmarket')->exists())->toBeFalse()
        ->and($card->raw['pricing']['cardmarket']['idProduct'])->toBe(123456);
});

test('syncCard only fetches the set once across two cards in the same set', function () {
    $secondCardDetail = new CardDetailData(
        tcgdexId: 'me05-117',
        setTcgdexId: 'me05',
        localId: '117',
        name: 'Some Other Card',
        rarity: null,
        variants: [],
        officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []),
        raw: [],
    );

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->once()->andReturn(fakeCardDetail());
    $provider->shouldReceive('findCard')->with('me05-117')->once()->andReturn($secondCardDetail);
    $provider->shouldReceive('findSet')->with('me05')->once()->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null, variantCounts: refreshRealCounts(),
    ));

    $service = new CatalogSyncService($provider);
    $service->syncCard('me05-116');
    $service->syncCard('me05-117');

    expect(Set::where('tcgdex_id', 'me05')->count())->toBe(1);
});

test('re-syncing an already-known card from a FRESH service instance never calls findSet', function () {
    // Regression for the final whole-branch review's finding: each
    // SyncCardPricingJob (Phase 4's daily refresh) resolves its own
    // fresh CatalogSyncService instance, so the existing $syncedSets
    // in-memory memoization (proven above, within ONE instance) never
    // applies across jobs — every refreshed card was re-fetching its
    // set from tcgdex, doubling the daily HTTP-call count the design
    // spec explicitly budgeted for ("refreshing N cards is N HTTP
    // calls") to 2N. A card that's already in the Catalog has a known,
    // valid set_id — findSet() must not be called for it at all,
    // regardless of which service instance handles the refresh.
    $firstInstance = new CatalogSyncService(
        tap(Mockery::mock(CardCatalogProvider::class), function ($provider) {
            $provider->shouldReceive('findCard')->once()->with('me05-116')->andReturn(fakeCardDetail());
            $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(new SetSummaryData(
                tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null, variantCounts: refreshRealCounts(),
            ));
        }),
    );
    $firstInstance->syncCard('me05-116');

    $refreshProvider = Mockery::mock(CardCatalogProvider::class);
    $refreshProvider->shouldReceive('findCard')->once()->with('me05-116')->andReturn(fakeCardDetail());
    $refreshProvider->shouldNotReceive('findSet');

    $freshInstance = new CatalogSyncService($refreshProvider);
    $card = $freshInstance->syncCard('me05-116');

    expect($card->set_id)->toBe(Set::where('tcgdex_id', 'me05')->sole()->id);
});

test('a rolled back card sync does not poison the memoized set for a later card in the same set', function () {
    // First card has a price entry the schema refuses (a source outside
    // the card_price_snapshots_source_check list), so its DB::transaction()
    // rolls back AFTER the
    // Set has already been synced by syncSet(). On the old (buggy)
    // implementation, syncSet() ran inside that same transaction, so the
    // rollback would also undo the Set row while the in-memory
    // $syncedSets cache kept pointing at it — corrupting every subsequent
    // syncCard() call for that set with a foreign-key violation.
    $poisonedCardDetail = new CardDetailData(
        tcgdexId: 'me05-116',
        setTcgdexId: 'me05',
        localId: '116',
        name: 'Mega Darkrai ex',
        rarity: 'Special Illustration Rare',
        variants: ['holo' => true],
        officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, [
            new PriceEntryData(
                source: 'cardmarket', variant: 'holofoil',
                marketMinor: 19524, lowMinor: 19016,
                sourceUpdatedAt: null, raw: [],
            ),
        ]),
        raw: [],
    );

    $healthyCardDetail = new CardDetailData(
        tcgdexId: 'me05-117',
        setTcgdexId: 'me05',
        localId: '117',
        name: 'Some Other Card',
        rarity: null,
        variants: [],
        officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []),
        raw: [],
    );

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->once()->andReturn($poisonedCardDetail);
    $provider->shouldReceive('findCard')->with('me05-117')->once()->andReturn($healthyCardDetail);
    $provider->shouldReceive('findSet')->with('me05')->once()->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null, variantCounts: refreshRealCounts(),
    ));

    $service = new CatalogSyncService($provider);

    expect(fn () => $service->syncCard('me05-116'))->toThrow(QueryException::class);

    // The Set must survive the failed card transaction intact.
    expect(Set::where('tcgdex_id', 'me05')->exists())->toBeTrue();
    expect(Card::where('tcgdex_id', 'me05-116')->exists())->toBeFalse();

    // A later card in the same set must sync cleanly against the
    // genuinely-persisted (not stale) memoized Set — no FK violation.
    $card = $service->syncCard('me05-117');

    expect($card->tcgdex_id)->toBe('me05-117');
    expect($card->set_id)->toBe(Set::where('tcgdex_id', 'me05')->sole()->id);
});

function realImageFallback(): TcgdexImageFallback
{
    return new TcgdexImageFallback('https://api.tcgdex.net/v2/en');
}

/** A provider that returns fakeCardDetail() for me05-116, with the given image. */
function providerReturningImage(?string $image): CardCatalogProvider
{
    $detail = fakeCardDetail();
    $detail->officialImageUrl = $image;
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn($detail);
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null, variantCounts: refreshRealCounts(),
    ));

    return $provider;
}

test('a card tcgdex sends without an image gets one from the asset server when it exists', function () {
    Http::fake([
        'api.tcgdex.net/v2/en/sets/me05' => Http::response(['id' => 'me05', 'serie' => ['id' => 'me']]),
        'assets.tcgdex.net/en/me/me05/116/high.webp' => Http::response('', 200),
    ]);

    $card = (new CatalogSyncService(providerReturningImage(null), realImageFallback()))->syncCard('me05-116');

    expect($card->official_image_url)->toBe('https://assets.tcgdex.net/en/me/me05/116/high.webp');
});

test('a stored image is kept, with no asset check, when tcgdex sends none', function () {
    Http::fake(['*' => Http::response('', 503)]);
    (new CatalogSyncService(providerReturningImage('https://assets.tcgdex.net/en/me/me05/116/high.webp'), realImageFallback()))->syncCard('me05-116');

    $card = (new CatalogSyncService(providerReturningImage(null), realImageFallback()))->syncCard('me05-116');

    expect($card->official_image_url)->toBe('https://assets.tcgdex.net/en/me/me05/116/high.webp');
    Http::assertNothingSent();
});

test('an image tcgdex does send is used without any extra request', function () {
    Http::fake();

    $card = (new CatalogSyncService(providerReturningImage('https://assets.tcgdex.net/en/me/me05/116/high.webp'), realImageFallback()))->syncCard('me05-116');

    expect($card->official_image_url)->toBe('https://assets.tcgdex.net/en/me/me05/116/high.webp');
    Http::assertNothingSent();
});

test('a tcgdex sync marks the prices it writes as from tcgdex, even over a row another origin wrote', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->twice()->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->with('me05')->once()->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $service = new CatalogSyncService($provider);
    $service->syncCard('me05-116');
    CardPriceSnapshot::query()->update(['origin' => 'tcgcsv']);

    $service->syncCard('me05-116');

    expect(CardPriceSnapshot::sole()->origin)->toBe('tcgdex');
});

test('ensureSet creates a missing set from one findSet call', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: 'Mega Evolution',
        releasedOn: null, cardCount: 84, logoUrl: 'https://assets.tcgdex.net/en/me/me05/logo.png',
    ));

    $set = (new CatalogSyncService($provider))->ensureSet('me05');

    expect($set->tcgdex_id)->toBe('me05')
        ->and($set->name)->toBe('Pitch Black')
        ->and($set->card_count)->toBe(84)
        ->and(Set::where('tcgdex_id', 'me05')->count())->toBe(1);
});

test('ensureSet returns an existing set without asking tcgdex', function () {
    $existing = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'card_count' => 84]);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldNotReceive('findSet');

    $set = (new CatalogSyncService($provider))->ensureSet('me05');

    expect($set->is($existing))->toBeTrue();
});

test('ensureSet leaves nothing behind when tcgdex does not know the set', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findSet')->once()->andThrow(SetNotFoundException::forTcgdexId('nope'));

    expect(fn () => (new CatalogSyncService($provider))->ensureSet('nope'))
        ->toThrow(SetNotFoundException::class);
    expect(Set::count())->toBe(0);
});

test('ensureSet refuses a set tcgdex answers for under a different id', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findSet')->once()->andReturn(new SetSummaryData(
        tcgdexId: 'sv08', name: 'Surging Sparks', series: null, releasedOn: null, cardCount: 191, logoUrl: null,
    ));

    expect(fn () => (new CatalogSyncService($provider))->ensureSet('me05'))
        ->toThrow(CatalogIdentityMismatchException::class);
    expect(Set::count())->toBe(0);
});

test('a re-synced tcgdex price is the one the next gallery render shows', function () {
    $priced = fn (int $minor) => new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', rarity: null, variants: ['holo' => true],
        officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp', raw: ['id' => 'me05-116'],
        prices: new DataCollection(PriceEntryData::class, [
            new PriceEntryData(source: 'tcgplayer', variant: 'holofoil', marketMinor: $minor, lowMinor: null, sourceUpdatedAt: null, raw: []),
        ]),
    );
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn($priced(19524), $priced(20100));
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $service = new CatalogSyncService($provider);
    $username = ShownPrices::ownPublicly($service->syncCard('me05-116'), 'holofoil');
    $before = ShownPrices::total($username);

    $service->syncCard('me05-116');

    expect($before)->toBe(19524)
        ->and(ShownPrices::total($username))->toBe(20100);
});

const SYNC_FALLBACK_BUILD = '2026-10-21T20:05:22+00:00';
const SYNC_FALLBACK_NOW = '2026-10-22 00:40';

function linkedDarkrai(): Card
{
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 704873, 'sub_type' => 'Holofoil', 'group_id' => 24688, 'method' => 'tcgdex-price']);

    return $card;
}

/** The evening run's kept price for the card, as the store holds it. */
function keptFor(Card $card, int $market = 14207, int $productId = 704873, string $subType = 'Holofoil'): TcgcsvFallbackPrices
{
    config(['tcgcsv.mode' => 'fill']);
    $store = new TcgcsvFallbackPrices;
    $store->putMany([[$card->id, 'holofoil', new TcgcsvPriceRow(24688, $productId, $subType, $market, 13649)]], SYNC_FALLBACK_BUILD);

    return $store;
}

/** @param  list<PriceEntryData>  $prices */
function syncDarkrai(array $prices, ?TcgcsvFallbackPrices $store): Card
{
    $detail = new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', rarity: null, variants: ['holo' => true],
        officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp', raw: ['id' => 'me05-116'],
        prices: new DataCollection(PriceEntryData::class, $prices),
    );
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn($detail);

    return (new CatalogSyncService($provider, null, $store))->syncCard('me05-116');
}

function tcgplayerEntry(?int $market, ?string $updated, string $variant = 'holofoil'): PriceEntryData
{
    return new PriceEntryData(
        source: 'tcgplayer', variant: $variant, marketMinor: $market, lowMinor: null,
        sourceUpdatedAt: $updated === null ? null : CarbonImmutable::parse($updated), raw: [],
    );
}

/** The row the previous evening's run left for the print. */
function yesterdaysTcgcsvRow(Card $card, string $variant, int $market): void
{
    CardPriceSnapshot::create([
        'card_id' => $card->id, 'source' => 'tcgplayer', 'origin' => 'tcgcsv', 'variant' => $variant,
        'captured_on' => CarbonImmutable::today()->subDay()->toDateString(), 'market_minor' => $market,
        'source_updated_at' => CarbonImmutable::parse(SYNC_FALLBACK_BUILD),
    ]);
}

function todaysTcgplayer(Card $card): ?CardPriceSnapshot
{
    return CardPriceSnapshot::where('card_id', $card->id)->where('source', 'tcgplayer')->where('variant', 'holofoil')
        ->where('captured_on', CarbonImmutable::today()->toDateString())->first();
}

test('a TCGplayer price tcgdex last updated over three days ago is not written when tcgcsv\'s is kept for the evening run', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(636, '2026-10-15T15:01:26Z')], keptFor($card));

    // Neither tcgdex's frozen price nor a copy of last evening's build is
    // dated today: the day's row appears when that day's build is read.
    expect(todaysTcgplayer($card))->toBeNull();
});

test('a linked print tcgdex sends no TCGplayer price for gets no TCGplayer row', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([], keptFor($card));

    expect(todaysTcgplayer($card))->toBeNull();
    expect(CardPriceSnapshot::where('card_id', $card->id)->exists())->toBeFalse();
});

test('a TCGplayer price with a zero market price counts as missing', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(0, '2026-10-21T22:00:00Z')], keptFor($card));

    expect(todaysTcgplayer($card))->toBeNull();
});

test('a TCGplayer price with no market price counts as missing', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(null, '2026-10-21T22:00:00Z')], keptFor($card));

    expect(todaysTcgplayer($card))->toBeNull();
});

test('a stored tcgcsv price for another subtype than the link now points at is ignored', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(636, '2026-10-15T15:01:26Z')], keptFor($card, subType: 'Normal'));

    expect(todaysTcgplayer($card)->only(['origin', 'market_minor']))->toBe(['origin' => 'tcgdex', 'market_minor' => 636]);
});

test('a TCGplayer price updated within three days is kept even with a tcgcsv price stored', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(13623, '2026-10-20T08:00:00Z')], keptFor($card));

    expect(todaysTcgplayer($card)->only(['origin', 'market_minor']))->toBe(['origin' => 'tcgdex', 'market_minor' => 13623]);
});

test('a TCGplayer price with no update date is kept', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(13623, null)], keptFor($card));

    expect(todaysTcgplayer($card)->only(['origin', 'market_minor']))->toBe(['origin' => 'tcgdex', 'market_minor' => 13623]);
});

test('with no tcgcsv price stored a stale TCGplayer price is written as before', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(636, '2026-10-15T15:01:26Z')], new TcgcsvFallbackPrices);

    expect(todaysTcgplayer($card)->only(['origin', 'market_minor']))->toBe(['origin' => 'tcgdex', 'market_minor' => 636]);
});

test('a stored tcgcsv price for another product than the link now points at is ignored', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(636, '2026-10-15T15:01:26Z')], keptFor($card, productId: 999999));

    expect(todaysTcgplayer($card)->only(['origin', 'market_minor']))->toBe(['origin' => 'tcgdex', 'market_minor' => 636]);
});

test('in shadow mode a stale TCGplayer price is written as before', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();
    $store = keptFor($card);
    config(['tcgcsv.mode' => 'shadow']);

    syncDarkrai([tcgplayerEntry(636, '2026-10-15T15:01:26Z')], $store);

    expect(todaysTcgplayer($card)->only(['origin', 'market_minor']))->toBe(['origin' => 'tcgdex', 'market_minor' => 636]);
});

test('the service the container builds holds the day back too, since every caller resolves it that way', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();
    keptFor($card);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex', rarity: null, variants: ['holo' => true],
        officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp', raw: ['id' => 'me05-116'],
        prices: new DataCollection(PriceEntryData::class, [tcgplayerEntry(636, '2026-10-15T15:01:26Z')]),
    ));
    app()->instance(CardCatalogProvider::class, $provider);

    app(CatalogSyncService::class)->syncCard('me05-116');

    expect(todaysTcgplayer($card))->toBeNull();
});

test('after a sync that holds the TCGplayer row back, the collection still shows yesterday\'s tcgcsv USD price', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();
    yesterdaysTcgcsvRow($card, 'holofoil', 14207);
    $synced = syncDarkrai([], keptFor($card));
    $username = ShownPrices::ownPublicly($synced, 'holofoil');

    expect(ShownPrices::total($username))->toBe(14207);
});

test('a deck exclusive normal print tcgdex never prices on TCGplayer gets no row of its own, and the collection shows last evening\'s tcgcsv price', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-062', 'set_id' => $set->id, 'local_id' => '062', 'name' => 'Bastiodon']);
    yesterdaysTcgcsvRow($card, 'normal', 122);
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'normal', 'product_id' => 707025, 'sub_type' => 'Normal', 'group_id' => 1840, 'method' => 'tcgdex-thirdparty', 'verified_at' => now()]);
    config(['tcgcsv.mode' => 'fill']);
    $store = new TcgcsvFallbackPrices;
    $store->putMany([[$card->id, 'normal', new TcgcsvPriceRow(1840, 707025, 'Normal', 122, 90)]], SYNC_FALLBACK_BUILD);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-062')->andReturn(new CardDetailData(
        tcgdexId: 'me05-062', setTcgdexId: 'me05', localId: '062', name: 'Bastiodon', rarity: null, variants: ['normal' => true, 'holo' => true],
        officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/062/high.webp', raw: ['id' => 'me05-062'],
        // tcgdex sends no TCGplayer price for the print.
        prices: new DataCollection(PriceEntryData::class, []),
    ));

    $synced = (new CatalogSyncService($provider, null, $store))->syncCard('me05-062');

    expect(CardPriceSnapshot::where('card_id', $card->id)->where('source', 'tcgplayer')->where('captured_on', CarbonImmutable::today()->toDateString())->count())->toBe(0);
    expect(ShownPrices::total(ShownPrices::ownPublicly($synced, 'normal')))->toBe(122);
});

test('before the evening run the print\'s movement is yesterday\'s real one, not zero', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();
    foreach ([2 => 14000, 1 => 14207] as $daysAgo => $market) {
        CardPriceSnapshot::create([
            'card_id' => $card->id, 'source' => 'tcgplayer', 'origin' => 'tcgcsv', 'variant' => 'holofoil',
            'captured_on' => CarbonImmutable::today()->subDays($daysAgo)->toDateString(), 'market_minor' => $market,
        ]);
    }

    $synced = syncDarkrai([], keptFor($card));
    $delta = app(CardPriceResolver::class)->resolveDelta($synced->fresh());

    expect($delta->latest->market_minor)->toBe(14207)
        ->and($delta->deltaMinor)->toBe(207);
});

test('a current tcgdex TCGplayer price is still written by the midnight sync, with a tcgcsv price kept', function () {
    $this->travelTo(CarbonImmutable::parse(SYNC_FALLBACK_NOW, 'UTC'));
    $card = linkedDarkrai();

    syncDarkrai([tcgplayerEntry(14300, '2026-10-21T22:00:00Z')], keptFor($card));

    expect(todaysTcgplayer($card)->only(['origin', 'market_minor']))->toBe(['origin' => 'tcgdex', 'market_minor' => 14300]);
});

function syncedWithWeekOld(): array
{
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: 'Mega Evolution',
        releasedOn: null, cardCount: 84, logoUrl: 'https://assets.tcgdex.net/en/me/me05/logo.png',
    ));
    $service = new CatalogSyncService($provider);
    $card = $service->syncCard('me05-116');
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today()->subDays(7), 'market_minor' => 19000]);

    return [$service, $card];
}

test('a sync refreshes the card\'s week baselines with the prices it wrote', function () {
    [$service, $card] = syncedWithWeekOld();
    DB::table('card_price_week_baselines')->delete();

    $service->syncCard('me05-116');

    $row = DB::table('card_price_week_baselines')->where('card_id', $card->id)->sole();
    expect([$row->source, $row->variant, $row->anchor_on, $row->baseline_on, (int) $row->baseline_minor])
        ->toBe(['tcgplayer', 'holofoil', today()->toDateString(), today()->subDays(7)->toDateString(), 19000]);
});

test('the baseline refresh runs inside the sync\'s transaction', function () {
    [$service] = syncedWithWeekOld();
    $levels = [];
    DB::listen(function ($query) use (&$levels) {
        if (str_starts_with($query->sql, 'insert into card_price_week_baselines')) {
            $levels[] = DB::transactionLevel();
        }
    });

    $service->syncCard('me05-116');

    // The test's own transaction (1), syncCard's (2), the refresh's (3). Called after syncCard's commit it would be 2.
    expect($levels)->not->toBeEmpty()
        ->and(min($levels))->toBeGreaterThanOrEqual(3);
});

test('a sync whose baseline refresh fails still stores the day\'s prices', function () {
    [$service, $card] = syncedWithWeekOld();
    Schema::drop('card_price_week_baselines'); // rolled back with the test's transaction
    Exceptions::fake();

    $synced = $service->syncCard('me05-116');

    expect($synced->priceSnapshots->firstWhere('captured_on', today())?->market_minor)->toBe(19524);
    Exceptions::assertReported(QueryException::class);
});

/** @param  array{normal: int, holo: int, reverse: int, firstEd: int}|null  $counts */
function refreshStoredDarkrai(?array $counts): Card
{
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'variant_counts' => $counts]);

    return Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
}

/** @param  array{normal: int, holo: int, reverse: int, firstEd: int}|null  $counts */
function refreshPitchBlackSummary(?array $counts): SetSummaryData
{
    return new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
        variantCounts: $counts,
    );
}

test('a new set is stored with the variant counts its payload carries', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(refreshPitchBlackSummary(refreshRealCounts()));

    (new CatalogSyncService($provider))->syncCard('me05-116');

    expect(Set::where('tcgdex_id', 'me05')->sole()->variant_counts)->toEqual(refreshRealCounts());
});

test('a stored card whose set has recorded non-zero counts never asks tcgdex for the set', function () {
    refreshStoredDarkrai(refreshRealCounts());
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldNotReceive('findSet');

    (new CatalogSyncService($provider))->syncCard('me05-116');
});

test('a stored card whose set has no recorded counts triggers one set request that records them', function () {
    refreshStoredDarkrai(null);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(refreshPitchBlackSummary(refreshRealCounts()));

    (new CatalogSyncService($provider))->syncCard('me05-116');

    expect(Set::where('tcgdex_id', 'me05')->sole()->variant_counts)->toEqual(refreshRealCounts());
});

test('a set with all-zero counts is requested once per UTC day, however many syncs and service instances', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'UTC'));
    refreshStoredDarkrai(refreshZeroCounts());
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(refreshPitchBlackSummary(refreshZeroCounts()));

    (new CatalogSyncService($provider))->syncCard('me05-116');
    (new CatalogSyncService($provider))->syncCard('me05-116');
    (new CatalogSyncService($provider))->syncCard('me05-116');
});

test('a set with all-zero counts is requested again on the next UTC day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23 23:30', 'UTC'));
    refreshStoredDarkrai(refreshZeroCounts());
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->twice()->with('me05')->andReturn(refreshPitchBlackSummary(refreshZeroCounts()));

    (new CatalogSyncService($provider))->syncCard('me05-116');
    $this->travelTo(CarbonImmutable::parse('2026-11-24 00:30', 'UTC'));
    (new CatalogSyncService($provider))->syncCard('me05-116');
});

test('a set that stops reporting zero counts is recorded as confirmed by the next refresh', function () {
    refreshStoredDarkrai(refreshZeroCounts());
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(refreshPitchBlackSummary(refreshRealCounts()));

    (new CatalogSyncService($provider))->syncCard('me05-116');

    expect(Set::where('tcgdex_id', 'me05')->sole()->variant_counts)->toEqual(refreshRealCounts());
});

test('a failed set refresh is reported, keeps the stored counts, and the card still syncs its prices', function () {
    Exceptions::fake();
    refreshStoredDarkrai(refreshZeroCounts());
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->once()->with('me05')->andThrow(new RuntimeException('tcgdex is down'));

    $card = (new CatalogSyncService($provider))->syncCard('me05-116');

    Exceptions::assertReported(RuntimeException::class);
    expect(Set::where('tcgdex_id', 'me05')->sole()->variant_counts)->toEqual(refreshZeroCounts())
        ->and($card->priceSnapshots)->toHaveCount(1);
});

test('a set payload without counts keeps the stored counts', function () {
    refreshStoredDarkrai(refreshZeroCounts());
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with('me05-116')->andReturn(fakeCardDetail());
    $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(refreshPitchBlackSummary(null));

    (new CatalogSyncService($provider))->syncCard('me05-116');

    expect(Set::where('tcgdex_id', 'me05')->sole()->variant_counts)->toEqual(refreshZeroCounts());
});

test('recordSetCounts fetches the set, stores its counts, and returns it, even when the set is already stored', function () {
    refreshStoredDarkrai(null);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(refreshPitchBlackSummary(refreshZeroCounts()));

    $set = (new CatalogSyncService($provider))->recordSetCounts('me05');

    expect($set->tcgdex_id)->toBe('me05')
        ->and($set->variant_counts)->toEqual(refreshZeroCounts())
        ->and(Set::where('tcgdex_id', 'me05')->sole()->variant_counts)->toEqual(refreshZeroCounts());
});

/** A stored card holding number 116 of me05, and a provider that answers `$id` with that same number. */
function numberHeldProvider(string $id): CardCatalogProvider
{
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'variant_counts' => refreshRealCounts()]);
    Card::create(['tcgdex_id' => 'me05-001', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Holder']);

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->with($id)->andReturn(new CardDetailData(
        tcgdexId: $id, setTcgdexId: 'me05', localId: '116', name: 'Renumbered', rarity: null, variants: [],
        officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp',
        prices: new DataCollection(PriceEntryData::class, [
            new PriceEntryData(source: 'tcgplayer', variant: 'holofoil', marketMinor: 500, lowMinor: 400, sourceUpdatedAt: null, raw: []),
        ]),
        raw: ['id' => $id],
    ));
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null, variantCounts: refreshRealCounts(),
    ));

    return $provider;
}

test('a stored card keeps its number when tcgdex gives it one another card holds, and everything else is saved', function () {
    Log::spy();
    $provider = numberHeldProvider('me05-002');
    Card::create(['tcgdex_id' => 'me05-002', 'set_id' => Set::where('tcgdex_id', 'me05')->value('id'), 'local_id' => '117', 'name' => 'Before']);

    $card = (new CatalogSyncService($provider))->syncCard('me05-002');

    expect([$card->local_id, $card->name])->toBe(['117', 'Renumbered'])
        ->and($card->priceSnapshots)->toHaveCount(1);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['tcgdex_card_id'] === 'me05-002');
});

test('a new card whose number another card holds is refused and stores nothing', function () {
    Log::spy();
    $service = new CatalogSyncService(numberHeldProvider('me05-002'));

    expect(fn () => $service->syncCard('me05-002'))->toThrow(DuplicateCardNumberException::class)
        ->and(Card::where('tcgdex_id', 'me05-002')->exists())->toBeFalse()
        ->and(CardPriceSnapshot::count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['tcgdex_card_id'] === 'me05-002');
});
