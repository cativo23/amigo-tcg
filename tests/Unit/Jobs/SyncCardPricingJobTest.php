<?php

declare(strict_types=1);

use App\Jobs\Middleware\WaitForRateLimit;
use App\Jobs\SyncCardPricingJob;
use App\Modules\Catalog\Contracts\CardCatalogProvider;
use App\Modules\Catalog\Data\CardDetailData;
use App\Modules\Catalog\Data\PriceEntryData;
use App\Modules\Catalog\Data\SetSummaryData;
use App\Modules\Catalog\Exceptions\CardNotFoundException;
use App\Modules\Catalog\Exceptions\SetNotFoundException;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CatalogSyncService;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Spatie\LaravelData\DataCollection;

test('a rate-limit release cannot exhaust the job\'s retries before it ever actually runs', function () {
    // Attempts are counted when a worker takes the job, before any
    // middleware runs. The job waits in place for its rate-limit slot, but
    // a job still blocked after the wait's cap is released, and so is one
    // tcgdex answered with a 5xx or 429. With only $tries=3 those releases
    // could mark the job failed without handle() ever reaching tcgdex.
    // retryUntil() (a wall-clock deadline) supersedes $tries-based
    // exhaustion in Laravel, so releases alone cannot fail the job.
    $job = new SyncCardPricingJob('me05-116');

    expect($job->retryUntil())->toBeInstanceOf(DateTimeInterface::class);
    expect($job->retryUntil())->toBeGreaterThan(now()->addMinutes(30));
});

test('the deadline covers a slow nightly drain, not just the rate-limit floor', function () {
    // The whole catalog:refresh-prices fan-out shares one retryUntil()
    // deadline set at dispatch time, and the drain runs at the 2-a-second
    // limit at best, longer when
    // a set import or a tcgdex outage holds it up. 3 hours covers that
    // slack and catalog growth.
    $job = new SyncCardPricingJob('me05-116');

    expect($job->retryUntil())->toBeGreaterThan(now()->addHours(2)->addMinutes(55));
});

test('the job waits on tcgdex-imports on the imports queue and on tcgdex-default anywhere else', function () {
    // The nightly refresh runs on 'refresh' and member-facing work on
    // 'default'; both share the 2-a-second bucket. A set import's per-card
    // syncs run on 'imports' with their own smaller bucket, so an import
    // backlog cannot use up the whole tcgdex budget.
    $cases = [[null, 'tcgdex-default'], ['default', 'tcgdex-default'], ['refresh', 'tcgdex-default'], ['imports', 'tcgdex-imports']];

    foreach ($cases as [$queue, $limiter]) {
        $job = new SyncCardPricingJob('me05-116');
        $job->queue = $queue;

        $middleware = $job->middleware();

        expect($middleware)->toHaveCount(1);
        expect($middleware[0])->toBeInstanceOf(WaitForRateLimit::class);
        expect($middleware[0]->limiterName)->toBe($limiter);
    }
});

// CatalogSyncService is `final` and this environment has no uopz/runkit
// extension, so Mockery cannot mock it directly. Instead we mock the
// CardCatalogProvider it depends on (same pattern as
// tests/Unit/Modules/Collection/CollectionServiceTest.php) and let a REAL
// CatalogSyncService run against that fake provider.

test('the job calls CatalogSyncService::syncCard with the given tcgdex id', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->once()->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'Special Illustration Rare', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: ['id' => 'me05-116'],
    ));
    $provider->shouldReceive('findSet')->once()->with('me05')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    $syncService = app(CatalogSyncService::class);
    (new SyncCardPricingJob('me05-116'))->handle($syncService);

    expect(Card::where('tcgdex_id', 'me05-116')->exists())->toBeTrue();
});

test('the job does not rethrow when the card sync fails — it logs and lets the queue retry mechanism handle it', function () {
    Log::spy();

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')
        ->with('me05-116')
        ->once()
        ->andThrow(new CardNotFoundException('gone'));
    $this->app->instance(CardCatalogProvider::class, $provider);

    // A genuinely-gone card should fail immediately (not retry 3 times
    // uselessly against an ID that will never resolve) — handle() must
    // catch CardNotFoundException/CatalogIdentityMismatchException
    // specifically and just log, while letting any OTHER exception
    // (a transient HTTP failure) propagate so the queue's own retry
    // mechanism (`$tries`) kicks in.
    $syncService = app(CatalogSyncService::class);
    (new SyncCardPricingJob('me05-116'))->handle($syncService);

    // If handle() let the CardNotFoundException propagate instead of
    // catching it, PHPUnit would fail this test right here — no separate
    // ->throwsNoExceptions() needed (and it conflicts with Pest treating
    // real assertions below as unexpected on a "no exceptions" test).
    expect(Card::where('tcgdex_id', 'me05-116')->exists())->toBeFalse();
    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => $message === 'SyncCardPricingJob: card sync failed permanently, not retrying'
            && $context['tcgdex_card_id'] === 'me05-116',
    );
});

test('the job also treats a SetNotFoundException as permanent, not just CardNotFoundException', function () {
    // Regression for the final whole-branch review's finding: the
    // original catch list only named CardNotFoundException and
    // CatalogIdentityMismatchException, so a card whose SET can't be
    // found on tcgdex (the card itself resolves fine) would have burned
    // all 3 retries with backoff before failing — pointlessly, since
    // retrying the exact same set ID would never succeed either.
    Log::spy();

    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->once()->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: 'Special Illustration Rare', variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: ['id' => 'me05-116'],
    ));
    $provider->shouldReceive('findSet')->once()->with('me05')->andThrow(SetNotFoundException::forTcgdexId('me05'));
    $this->app->instance(CardCatalogProvider::class, $provider);

    $syncService = app(CatalogSyncService::class);
    (new SyncCardPricingJob('me05-116'))->handle($syncService);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => $message === 'SyncCardPricingJob: card sync failed permanently, not retrying'
            && $context['tcgdex_card_id'] === 'me05-116',
    );
});

// tcgdex's load balancer answers 503 "no available server" for a few
// seconds on some nights, mid-sync. The retry that follows succeeds, so
// these are not errors worth reporting — only a card that is still failing
// when retryUntil() runs out is.

function providerThrowing(Throwable $e): void
{
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->once()->with('me05-116')->andThrow($e);
    app()->instance(CardCatalogProvider::class, $provider);
}

function tcgdexStatus(int $status): RequestException
{
    return new RequestException(new Response(new Psr7Response($status, [], 'no available server')));
}

test('a transient tcgdex status puts the job back on the queue instead of failing it', function (int $status) {
    providerThrowing(tcgdexStatus($status));

    $job = (new SyncCardPricingJob('me05-116'))->withFakeQueueInteractions();
    $job->handle(app(CatalogSyncService::class));

    $job->assertReleased(delay: 10);
})->with([429, 500, 502, 503, 504]);

test('each transient retry is logged with the card and the status, so an outage still leaves a trace', function () {
    Log::spy();
    providerThrowing(tcgdexStatus(429));

    $job = (new SyncCardPricingJob('me05-116'))->withFakeQueueInteractions();
    $job->handle(app(CatalogSyncService::class));

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => $message === 'SyncCardPricingJob: tcgdex unavailable, retrying'
            && $context['tcgdex_card_id'] === 'me05-116'
            && $context['status'] === 429
            && $context['queue_attempt'] === 1,
    );
});

test('a connection failure to tcgdex is retried the same way, logged with no status', function () {
    Log::spy();
    providerThrowing(new ConnectionException('cURL error 28: Operation timed out'));

    $job = (new SyncCardPricingJob('me05-116'))->withFakeQueueInteractions();
    $job->handle(app(CatalogSyncService::class));

    $job->assertReleased(delay: 10);
    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => $message === 'SyncCardPricingJob: tcgdex unavailable, retrying'
            && $context['status'] === null
            && $context['retry_in_seconds'] === 10,
    );
});

test('each later retry waits longer, up to a minute', function (int $attempt, int $delay) {
    providerThrowing(tcgdexStatus(503));

    $job = (new SyncCardPricingJob('me05-116'))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle(app(CatalogSyncService::class));

    $job->assertReleased(delay: $delay);
})->with([[2, 30], [3, 60], [9, 60]]);

test('a client error from tcgdex is not mistaken for a transient one', function () {
    providerThrowing(tcgdexStatus(400));

    $job = (new SyncCardPricingJob('me05-116'))->withFakeQueueInteractions();

    expect(fn () => $job->handle(app(CatalogSyncService::class)))->toThrow(RequestException::class);
    $job->assertNotReleased();
});

test('a failed job is logged by its card id', function () {
    Log::spy();

    (new SyncCardPricingJob('me05-116'))->failed(new RuntimeException('has been attempted too many times'));

    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => $message === 'SyncCardPricingJob: card did not sync before the job failed'
            && $context['tcgdex_card_id'] === 'me05-116',
    );
});

test('a second dispatch for a card that is still queued is a no-op', function () {
    Queue::fake();

    SyncCardPricingJob::dispatch('me05-001')->onQueue('imports');
    SyncCardPricingJob::dispatch('me05-001');

    Queue::assertPushed(SyncCardPricingJob::class, 1);
});

test('different cards never block each other', function () {
    Queue::fake();

    SyncCardPricingJob::dispatch('me05-001');
    SyncCardPricingJob::dispatch('me05-002');

    Queue::assertPushed(SyncCardPricingJob::class, 2);
});

test('the uniqueness ceiling outlasts the retry window, so a card still retrying stays locked', function () {
    $job = new SyncCardPricingJob('me05-001');

    $retryWindow = $job->retryUntil()->getTimestamp() - now()->getTimestamp();

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueId())->toBe('me05-001')
        ->and($job->uniqueFor())->toBeGreaterThan($retryWindow);
});

function syncableCard(string $id = 'me05-116'): CardDetailData
{
    return new CardDetailData(
        tcgdexId: $id, setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: null, variants: [], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []), raw: ['id' => $id],
    );
}

test('a finished sync frees the card, so the next scheduled run syncs it again', function () {
    // QUEUE_CONNECTION is sync: each dispatch runs through the real queue
    // handler, which releases the unique lock when the job completes.
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->twice()->with('me05-116')->andReturn(syncableCard());
    $provider->shouldReceive('findSet')->andReturn(new SetSummaryData(
        tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null,
    ));
    $this->app->instance(CardCatalogProvider::class, $provider);

    SyncCardPricingJob::dispatch('me05-116');
    SyncCardPricingJob::dispatch('me05-116');
});

test('a job released after a tcgdex 503 keeps its lock, so a second dispatch is skipped until it finishes', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->once()->with('me05-116')->andThrow(tcgdexStatus(503));
    $this->app->instance(CardCatalogProvider::class, $provider);

    SyncCardPricingJob::dispatch('me05-116');
    SyncCardPricingJob::dispatch('me05-116');
});

test('the job still writes the card\'s prices, and neither fails nor retries, when the set refresh throws', function () {
    Exceptions::fake();
    Queue::fake();
    $set = Set::create([
        'tcgdex_id' => 'me05', 'name' => 'Pitch Black',
        'variant_counts' => ['normal' => 0, 'holo' => 0, 'reverse' => 0, 'firstEd' => 0],
    ]);
    Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->once()->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: null, variants: [], officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp',
        prices: new DataCollection(PriceEntryData::class, [
            new PriceEntryData(source: 'tcgplayer', variant: 'holofoil', marketMinor: 19524, lowMinor: null, sourceUpdatedAt: null, raw: []),
        ]),
        raw: ['id' => 'me05-116'],
    ));
    $provider->shouldReceive('findSet')->once()->with('me05')->andThrow(new RuntimeException('tcgdex is down'));
    $this->app->instance(CardCatalogProvider::class, $provider);

    $job = new SyncCardPricingJob('me05-116');
    $job->handle(app(CatalogSyncService::class));

    expect(CardPriceSnapshot::where('source', 'tcgplayer')->where('variant', 'holofoil')->value('market_minor'))->toBe(19524);
    Queue::assertNothingPushed();
});

test('a card number another card holds fails permanently, without a retry', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'variant_counts' => ['normal' => 1, 'holo' => 1, 'reverse' => 1, 'firstEd' => 0]]);
    Card::create(['tcgdex_id' => 'me05-001', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Holder']);
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->once()->with('me05-116')->andReturn(new CardDetailData(
        tcgdexId: 'me05-116', setTcgdexId: 'me05', localId: '116', name: 'Mega Darkrai ex',
        rarity: null, variants: [], officialImageUrl: 'https://assets.tcgdex.net/en/me/me05/116/high.webp',
        prices: new DataCollection(PriceEntryData::class, []), raw: [],
    ));
    $provider->shouldReceive('findSet')->with('me05')->andReturn(new SetSummaryData(tcgdexId: 'me05', name: 'Pitch Black', series: null, releasedOn: null, cardCount: null, logoUrl: null));
    app()->instance(CardCatalogProvider::class, $provider);
    Log::spy();

    $job = (new SyncCardPricingJob('me05-116'))->withFakeQueueInteractions();
    $job->handle(app(CatalogSyncService::class));

    $job->assertNotReleased();
    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context) => $message === 'SyncCardPricingJob: card sync failed permanently, not retrying'
            && $context['tcgdex_card_id'] === 'me05-116',
    );
});
