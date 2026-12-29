<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Tcgcsv\TcgcsvGroupLookup;
use App\Modules\Catalog\Tcgcsv\TcgcsvPriceRow;
use App\Modules\Catalog\Tcgcsv\TcgplayerLinkDiscovery;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    Http::fake();

    app(TcgcsvGroupLookup::class)->put(24451, '2026-12-27T20:00:00+0000', [
        709969 => ['name' => 'Treecko - 055', 'number' => '055'],
        709970 => ['name' => 'Torchic - 056', 'number' => '056'],
        709999 => ['name' => 'Code Card', 'number' => null],
    ], [
        new TcgcsvPriceRow(24451, 709969, 'Holofoil', 1234, 987),
        new TcgcsvPriceRow(24451, 709969, 'Reverse Holofoil', 55, null),
        new TcgcsvPriceRow(24451, 709970, 'Holofoil', 200, 100),
    ]);
});

function mepCard(string $localId = '055', array $variants = ['holo' => true], array $raw = []): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'mep'], ['name' => 'MEP Promos']);

    return Card::create(['tcgdex_id' => "mep-{$localId}", 'set_id' => $set->id, 'local_id' => $localId, 'name' => 'Treecko', 'variants' => $variants, 'raw' => $raw]);
}

/** @param  array<string, mixed>  $overrides */
function linkOptions(array $overrides = []): array
{
    return array_merge([
        '--card' => 'mep-055', '--variant' => 'holofoil', '--product' => '709969',
        '--subtype' => 'Holofoil', '--group' => '24451',
    ], $overrides);
}

function storedLink(Card $card, array $overrides = []): CardTcgplayerLink
{
    return CardTcgplayerLink::create(array_merge([
        'card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 709969, 'sub_type' => 'Holofoil',
        'group_id' => 24451, 'method' => 'admin', 'verified_at' => now()->subWeek(),
    ], $overrides));
}

/** @return list<array<string, mixed>> */
function storedRows(): array
{
    return DB::table('card_tcgplayer_links')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}

/** Runs $change once, as soon as the command has read the group: after its first checks, before it writes. */
function whileTheCommandRuns(Closure $change): void
{
    $done = false;
    Event::listen(CacheHit::class, function (CacheHit $event) use ($change, &$done) {
        if (! $done && $event->key === 'tcgcsv:link-lookup:24451') {
            $done = true;
            $change();
        }
    });
}

test('a dry run is the default: it shows the product and writes nothing', function () {
    mepCard();

    $this->artisan('catalog:link-tcgplayer', linkOptions())
        ->expectsOutputToContain('Treecko - 055')
        ->expectsOutputToContain('printed number')
        ->expectsOutputToContain('Holofoil')
        ->expectsOutputToContain('12.34')
        ->expectsOutputToContain('9.87')
        ->expectsOutputToContain('2026-12-27T20:00:00+0000')
        ->expectsOutputToContain('create')
        ->expectsOutputToContain('Dry run, nothing written.')
        ->assertSuccessful();

    expect(CardTcgplayerLink::count())->toBe(0);
    Http::assertNothingSent();
});

test('--apply stores an admin link', function () {
    $card = mepCard();

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))->assertSuccessful();

    $link = CardTcgplayerLink::sole();
    expect([$link->card_id, $link->variant, $link->product_id, $link->sub_type, $link->group_id, $link->method])
        ->toBe([$card->id, 'holofoil', 709969, 'Holofoil', 24451, 'admin'])
        ->and($link->verified_at)->not->toBeNull();
    Http::assertNothingSent();
});

test('refuses and writes nothing', function (array $overrides, string $message) {
    mepCard();

    $this->artisan('catalog:link-tcgplayer', linkOptions($overrides + ['--apply' => true]))
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(CardTcgplayerLink::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'missing card' => [['--card' => null], 'Missing option --card'],
    'missing variant' => [['--variant' => null], 'Missing option --variant'],
    'apply without a product' => [['--product' => null, '--subtype' => null], '--apply needs --product'],
    'missing subtype' => [['--subtype' => null], 'Missing option --subtype'],
    'missing group' => [['--group' => null], 'Missing option --group'],
    'product zero' => [['--product' => '0'], '--product must be a positive integer'],
    'product not a number' => [['--product' => '12a'], '--product must be a positive integer'],
    'product past the column' => [['--product' => '2147483648'], '--product must be a positive integer'],
    'group not a number' => [['--group' => '-1'], '--group must be a positive integer'],
    'subtype with markup' => [['--subtype' => 'Holo<b>'], '--subtype must be'],
    'subtype too long' => [['--subtype' => str_repeat('a', 33)], '--subtype must be'],
    'subtype with a newline' => [['--subtype' => "Holofoil\n"], '--subtype must be'],
    'invalid variant' => [['--variant' => 'Holo Foil'], '--variant is not a variant key'],
    'unknown card' => [['--card' => 'mep-999'], 'Unknown card'],
    'group not pulled' => [['--group' => '999'], 'group not in a recent nightly pull'],
    'product not in the group' => [['--product' => '1'], 'is not in group 24451'],
    'subtype the product lacks' => [['--subtype' => 'Normal'], 'offers: Holofoil, Reverse Holofoil'],
    'product without prices' => [['--product' => '709999', '--allow-mismatch' => true], 'offers: none'],
]);

test('refuses a base variant the card does not list unless allowed', function () {
    mepCard();
    $options = linkOptions(['--variant' => 'normal', '--apply' => true]);

    $this->artisan('catalog:link-tcgplayer', $options)->expectsOutputToContain('does not list')->assertFailed();
    expect(CardTcgplayerLink::count())->toBe(0);

    $this->artisan('catalog:link-tcgplayer', $options + ['--allow-unlisted-variant' => true])->assertSuccessful();
    expect(CardTcgplayerLink::sole()->variant)->toBe('normal');
});

test('a stamped key needs no flag', function () {
    mepCard();

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--variant' => 'holofoil+player-rewards-program', '--apply' => true]))->assertSuccessful();

    expect(CardTcgplayerLink::sole()->variant)->toBe('holofoil+player-rewards-program');
});

test('refuses a special key the card does not list and the app would not compose', function (string $variant) {
    mepCard();
    $options = linkOptions(['--variant' => $variant, '--apply' => true]);

    $this->artisan('catalog:link-tcgplayer', $options)->expectsOutputToContain('does not list')->assertFailed();
    expect(CardTcgplayerLink::count())->toBe(0);

    $this->artisan('catalog:link-tcgplayer', $options + ['--allow-unlisted-variant' => true])->assertSuccessful();
    expect(CardTcgplayerLink::sole()->variant)->toBe($variant);
})->with([
    'a misspelled stamp' => 'normal+player-reward-program',
    'a misspelled foil' => 'holofoil:cosmo',
    'stamps out of order' => 'holofoil+staff+set-logo',
    'a repeated stamp' => 'holofoil+staff+staff',
]);

test('a special key the card lists needs no flag, even with a name the app does not know', function () {
    mepCard(raw: ['variants_detailed' => [
        ['type' => 'holo', 'size' => 'standard'],
        ['type' => 'holo', 'size' => 'standard', 'stamp' => ['brand-new-stamp']],
    ]]);

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--variant' => 'holofoil+brand-new-stamp', '--apply' => true]))->assertSuccessful();

    expect(CardTcgplayerLink::sole()->variant)->toBe('holofoil+brand-new-stamp');
});

test('a base variant inferred for a card tcgdex has not filled in counts as listed', function () {
    $card = mepCard(variants: ['normal' => true], raw: ['variants_detailed' => [['type' => 'normal', 'variantId' => 'generated']]]);
    $card->update(['inferred_variants' => ['holofoil']]);

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))->assertSuccessful();

    expect(CardTcgplayerLink::sole()->variant)->toBe('holofoil');
});

test('refuses a product printed with another number unless allowed', function (string $product) {
    mepCard('057');
    $options = linkOptions(['--card' => 'mep-057', '--product' => $product, '--apply' => true]);

    $this->artisan('catalog:link-tcgplayer', $options)->expectsOutputToContain('not the card\'s 057')->assertFailed();
    expect(CardTcgplayerLink::count())->toBe(0);

    $this->artisan('catalog:link-tcgplayer', $options + ['--allow-mismatch' => true])->assertSuccessful();
    expect(CardTcgplayerLink::sole()->product_id)->toBe((int) $product);
})->with(['another number' => '709969', 'another card\'s' => '709970']);

test('refuses a product and subtype another card holds', function () {
    mepCard();
    storedLink(mepCard('056'));
    $before = storedRows();

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))
        ->expectsOutputToContain('already held by mep-056 holofoil')
        ->assertFailed();

    expect(storedRows())->toBe($before);
});

test('refuses a product and subtype another variant of the card holds', function () {
    $card = mepCard(variants: ['holo' => true, 'normal' => true]);
    storedLink($card);
    $before = storedRows();

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--variant' => 'normal', '--apply' => true]))
        ->expectsOutputToContain('already held by mep-055 holofoil')
        ->assertFailed();

    expect(storedRows())->toBe($before);
});

test('an identical admin link is left alone', function () {
    storedLink(mepCard());
    $before = storedRows();
    $this->travel(1)->hours();

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))
        ->expectsOutputToContain('already linked')
        ->assertSuccessful();

    expect(storedRows())->toBe($before);
    Http::assertNothingSent();
});

test('an identical admin link needs no lookup', function () {
    storedLink(mepCard(), ['group_id' => 999]);

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--group' => '999']))
        ->expectsOutputToContain('already linked')
        ->assertSuccessful();
});

test('an identical admin link with no verification is stamped under --apply', function () {
    storedLink(mepCard(), ['verified_at' => null]);

    $this->artisan('catalog:link-tcgplayer', linkOptions())->expectsOutputToContain('stamp verified_at')->assertSuccessful();
    expect(CardTcgplayerLink::sole()->verified_at)->toBeNull();

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))->assertSuccessful();
    expect(CardTcgplayerLink::sole()->verified_at)->not->toBeNull();
});

test('raises the trust of the same link and keeps when it was verified', function () {
    $verified = storedLink(mepCard(), ['method' => 'tcgdex-thirdparty'])->verified_at;

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))
        ->expectsOutputToContain('raise trust')
        ->assertSuccessful();

    $link = CardTcgplayerLink::sole();
    expect($link->method)->toBe('admin')
        ->and($link->verified_at?->timestamp)->toBe($verified?->timestamp);
});

test('a hand link over an identity link keeps none of its evidence', function () {
    storedLink(mepCard(), ['method' => 'tcgcsv-identity', 'evidence' => ['rule' => 'same-print']]);

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))->assertSuccessful();

    expect(CardTcgplayerLink::sole()->only(['method', 'evidence']))->toBe(['method' => 'admin', 'evidence' => null]);
});

test('refuses to change an existing link without --replace', function (array $stored) {
    storedLink(mepCard(), $stored);
    $before = storedRows();

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))
        ->expectsOutputToContain('--replace')
        ->assertFailed();

    expect(storedRows())->toBe($before);
})->with([
    'another product' => [['product_id' => 111]],
    'another subtype' => [['sub_type' => 'Reverse Holofoil']],
    'another group' => [['group_id' => 1840, 'method' => 'tcgdex-thirdparty']],
]);

test('--replace replaces the link and logs the old and the new', function () {
    storedLink(mepCard(), ['product_id' => 111, 'method' => 'tcgdex-price', 'verified_at' => now()->subMonth()]);
    $logger = Mockery::mock(LoggerInterface::class);
    Log::shouldReceive('channel')->with('tcgcsv')->andReturn($logger);
    $logger->shouldReceive('info')->once()->withArgs(fn (string $message, array $context) => $context['card'] === 'mep-055'
        && $context['from'] === [111, 'Holofoil', 24451, 'tcgdex-price']
        && $context['to'] === [709969, 'Holofoil', 24451, 'admin']);

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true, '--replace' => true]))
        ->expectsOutputToContain('replace')
        ->assertSuccessful();

    $link = CardTcgplayerLink::sole();
    expect([$link->product_id, $link->method])->toBe([709969, 'admin'])
        ->and($link->verified_at->isToday())->toBeTrue();
});

test('refuses when the print is linked while it runs', function () {
    $card = mepCard();
    whileTheCommandRuns(fn () => storedLink($card, ['product_id' => 111, 'method' => 'tcgdex-price']));

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))
        ->expectsOutputToContain('changed while running, rerun')
        ->assertFailed();

    expect(CardTcgplayerLink::sole()->product_id)->toBe(111);
});

test('refuses when the link changes while it runs', function () {
    $link = storedLink(mepCard(), ['product_id' => 111, 'method' => 'tcgdex-price']);
    whileTheCommandRuns(fn () => $link->update(['product_id' => 222]));

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true, '--replace' => true]))
        ->expectsOutputToContain('changed while running, rerun')
        ->assertFailed();

    expect(CardTcgplayerLink::sole()->product_id)->toBe(222);
});

test('refuses when another print takes the product while it runs', function () {
    mepCard();
    $other = mepCard('056');
    whileTheCommandRuns(fn () => storedLink($other));

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))
        ->expectsOutputToContain('already held by mep-056 holofoil')
        ->assertFailed();

    expect(CardTcgplayerLink::sole()->card_id)->toBe($other->id);
});

test('refuses when a competing insert wins between the check and the write', function () {
    $card = mepCard();
    CardTcgplayerLink::creating(function () use ($card) {
        DB::table('card_tcgplayer_links')->insert(['card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 111, 'sub_type' => 'Holofoil', 'group_id' => 24451, 'method' => 'tcgdex-price']);
    });

    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))
        ->expectsOutputToContain('changed while running, rerun')
        ->assertFailed();

    // The competing row shares this test's connection, so it rolls back with
    // the refused write: what matters is that nothing was written over it.
    expect(CardTcgplayerLink::where('method', 'admin')->count())->toBe(0);
});

test('discovery does not replace a link the command made', function () {
    $card = mepCard(raw: ['variants_detailed' => [['type' => 'holo', 'size' => 'standard', 'thirdParty' => ['tcgplayer' => 111]]]]);
    DB::table('set_tcgplayer_groups')->insert(['set_id' => $card->set_id, 'group_id' => 24451]);
    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))->assertSuccessful();

    app(TcgplayerLinkDiscovery::class)->discover($card, [24451 => [111 => ['Holofoil' => new TcgcsvPriceRow(24451, 111, 'Holofoil', 100, 50)]]]);

    $link = CardTcgplayerLink::sole();
    expect($link->product_id)->toBe(709969)
        ->and(CardTcgplayerLink::TRUST[$link->method])->toBe(CardTcgplayerLink::TRUST['admin']);
});

/** The listing form: card, variant and group, no product. */
function listingOptions(array $overrides = []): array
{
    return array_merge(['--card' => 'mep-055', '--variant' => 'holofoil', '--group' => '24451'], $overrides);
}

test('without a product it lists the group\'s products printed with the card\'s number', function () {
    mepCard();

    $this->artisan('catalog:link-tcgplayer', listingOptions())
        ->expectsOutputToContain('2026-12-27T20:00:00+0000')
        ->expectsOutputToContain('Treecko - 055')
        ->doesntExpectOutputToContain('Torchic')
        ->doesntExpectOutputToContain('Code Card')
        ->assertSuccessful();

    expect(CardTcgplayerLink::count())->toBe(0);
    Http::assertNothingSent();
});

test('the listing shows the subtypes each product offers', function () {
    mepCard();

    $this->artisan('catalog:link-tcgplayer', listingOptions())
        ->expectsOutputToContain('Holofoil, Reverse Holofoil')
        ->assertSuccessful();
});

test('the listing says when no product has the card\'s number', function () {
    mepCard('057');

    $this->artisan('catalog:link-tcgplayer', listingOptions(['--card' => 'mep-057']))
        ->expectsOutputToContain('No product in group 24451 is numbered 057.')
        ->doesntExpectOutputToContain('Treecko -')
        ->assertSuccessful();

    Http::assertNothingSent();
});

test('the listing refuses what only links', function (array $options, string $message) {
    mepCard();

    $this->artisan('catalog:link-tcgplayer', listingOptions($options))
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(CardTcgplayerLink::count())->toBe(0);
})->with([
    'subtype' => [['--subtype' => 'Holofoil'], '--subtype needs --product'],
    'apply' => [['--apply' => true], '--apply needs --product'],
    'replace' => [['--replace' => true], '--replace needs --product'],
    'allow mismatch' => [['--allow-mismatch' => true], '--allow-mismatch needs --product'],
    'allow unlisted variant' => [['--allow-unlisted-variant' => true], '--allow-unlisted-variant needs --product'],
    'no card' => [['--card' => null], 'Missing option --card'],
    'no variant' => [['--variant' => null], 'Missing option --variant'],
    'no group' => [['--group' => null], 'Missing option --group'],
    'bad variant' => [['--variant' => 'Holo Foil'], '--variant is not a variant key'],
    'bad group' => [['--group' => 'x'], '--group must be a positive integer'],
    'unknown card' => [['--card' => 'mep-999'], 'Unknown card'],
    'group not pulled' => [['--group' => '999'], 'group not in a recent nightly pull'],
]);

/** A group of one product numbered 055, under the given name and printed number. */
function pulledProduct(string $name, string $number): void
{
    app(TcgcsvGroupLookup::class)->put(24451, '2026-12-27T20:00:00+0000', [
        709969 => ['name' => $name, 'number' => $number],
    ], [new TcgcsvPriceRow(24451, 709969, 'Holofoil', 1234, 987)]);
}

test('warns, without refusing, about a product whose total or name is not the card\'s', function (string $name, string $number, string $warning) {
    mepCard(raw: ['set' => ['cardCount' => ['official' => 128]]]);
    pulledProduct($name, $number);

    $this->artisan('catalog:link-tcgplayer', linkOptions())->expectsOutputToContain($warning)->assertSuccessful();
    $this->artisan('catalog:link-tcgplayer', linkOptions(['--apply' => true]))->expectsOutputToContain($warning)->assertSuccessful();

    expect(CardTcgplayerLink::count())->toBe(1);
})->with([
    'another total' => ['Treecko', '055/100', 'Warning: the printed total in 055/100 is not the set\'s 128.'],
    'another name' => ['Torchic', '055/128', 'Warning: the product name Torchic does not match the card\'s Treecko.'],
]);

test('the listing flags a product whose total or name is not the card\'s', function (string $name, string $number, string $warning) {
    mepCard(raw: ['set' => ['cardCount' => ['official' => 128]]]);
    pulledProduct($name, $number);

    $this->artisan('catalog:link-tcgplayer', listingOptions())->expectsOutputToContain($warning)->assertSuccessful();
})->with([
    'another total' => ['Treecko', '055/100', 'total differs'],
    'another name' => ['Torchic', '055/128', 'name differs'],
    'both' => ['Torchic', '055/100', 'total differs, name differs'],
]);

test('a product with the card\'s name and total draws no warning', function (string $number) {
    mepCard(raw: ['set' => ['cardCount' => ['official' => 128]]]);
    pulledProduct('Treecko - 055', $number);

    $this->artisan('catalog:link-tcgplayer', linkOptions())->doesntExpectOutputToContain('Warning')->assertSuccessful();
    $this->artisan('catalog:link-tcgplayer', listingOptions())->doesntExpectOutputToContain('differs')->assertSuccessful();
})->with(['the set\'s total' => '055/128', 'no total' => '055', 'a gallery\'s own total' => '055/TG30']);

test('a refusal carries no control character', function () {
    $this->artisan('catalog:link-tcgplayer', linkOptions(['--card' => "mep-\u{009B}999"]))
        ->expectsOutputToContain('Unknown card mep- 999.')
        ->assertFailed();
});

test('prints no control characters from a product or card name', function (array $options) {
    $card = mepCard();
    $card->update(['name' => "Tree\ecko"]);
    app(TcgcsvGroupLookup::class)->put(24451, '2026-01-01T00:00:00+00:00', [
        709969 => ['name' => "Evil\e[2K\rName", 'number' => '055'],
    ], [new TcgcsvPriceRow(24451, 709969, 'Holofoil', 100, 50)]);

    Artisan::call('catalog:link-tcgplayer', $options);

    $output = Artisan::output();

    expect($output)->toContain('Evil')->and(preg_match('/[^\P{Cc}\n]/u', $output))->toBe(0);
})->with([
    'dry run' => [fn () => linkOptions()],
    'listing' => [fn () => listingOptions()],
]);
