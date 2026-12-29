<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Tcgcsv\IdentityOutcome;
use App\Modules\Catalog\Tcgcsv\TcgplayerLinkDiscovery;

/** @param  array<string, mixed>  $raw */
function identityLinkCard(string $tcgdexId = 'mep-055', array $raw = []): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'mep'], ['name' => 'MEP']);

    return Card::create(['tcgdex_id' => $tcgdexId, 'set_id' => $set->id, 'local_id' => explode('-', $tcgdexId)[1], 'name' => 'Treecko', 'raw' => $raw]);
}

function identityMatch(string $status = IdentityOutcome::NEW, bool $loneStamped = false): IdentityOutcome
{
    return new IdentityOutcome('mep-055', 'holofoil', $status, null, 709969, 'Holofoil', 24451, ['rule' => 'same-print', 'lone_stamped' => $loneStamped]);
}

test('an identity link stores its method, group, verification and evidence', function () {
    $card = identityLinkCard();

    expect(app(TcgplayerLinkDiscovery::class)->linkByIdentity($card, identityMatch()))->toBeTrue();

    $link = CardTcgplayerLink::sole();
    expect($link->only(['card_id', 'variant', 'product_id', 'sub_type', 'group_id', 'method', 'evidence']))->toBe([
        'card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 709969, 'sub_type' => 'Holofoil', 'group_id' => 24451,
        'method' => 'tcgcsv-identity', 'evidence' => ['rule' => 'same-print', 'lone_stamped' => false],
    ])->and($link->verified_at)->not->toBeNull();
});

test('an identity link never touches a print that already has a link', function (string $method) {
    $card = identityLinkCard();
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 111, 'sub_type' => 'Holofoil', 'group_id' => 24451, 'method' => $method]);

    expect(app(TcgplayerLinkDiscovery::class)->linkByIdentity($card, identityMatch()))->toBeFalse()
        ->and(CardTcgplayerLink::sole()->only(['product_id', 'method']))->toBe(['product_id' => 111, 'method' => $method]);
})->with(['tcgdex-thirdparty', 'tcgdex-price', 'admin', 'tcgcsv-identity']);

test('a match on a product another print holds is refused', function () {
    $holder = identityLinkCard('mep-099');
    CardTcgplayerLink::create(['card_id' => $holder->id, 'variant' => 'holofoil', 'product_id' => 709969, 'sub_type' => 'Holofoil', 'group_id' => 24451, 'method' => 'admin']);
    $card = identityLinkCard();
    $discovery = app(TcgplayerLinkDiscovery::class);

    expect($discovery->identityRefusal($card, identityMatch()))->toBe('held-by-another-print')
        ->and($discovery->linkByIdentity($card, identityMatch()))->toBeFalse()
        ->and(CardTcgplayerLink::count())->toBe(1);
});

test('a stamped-only card whose stamped match nothing confirms is refused', function (array $entry) {
    $card = identityLinkCard(raw: ['variants_detailed' => [['type' => 'holo', 'size' => 'standard', ...$entry]]]);
    $discovery = app(TcgplayerLinkDiscovery::class);

    expect($discovery->identityRefusal($card, identityMatch()))->toBe('stamped-unconfirmed')
        ->and($discovery->linkByIdentity($card, identityMatch()))->toBeFalse()
        ->and($discovery->identityRefusal($card, identityMatch(loneStamped: true)))->toBeNull();
})->with(['stamped' => [['stamp' => ['staff']]], 'foiled' => [['foil' => 'cosmos']]]);

test('only an identity link has its verification refreshed', function (string $method, bool $refreshed) {
    $card = identityLinkCard();
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 709969, 'sub_type' => 'Holofoil', 'group_id' => 24451, 'method' => $method, 'verified_at' => now()->subWeek()]);

    app(TcgplayerLinkDiscovery::class)->confirmIdentity($card, identityMatch(IdentityOutcome::AGREE));

    expect(CardTcgplayerLink::sole()->verified_at->isToday())->toBe($refreshed);
})->with([['tcgcsv-identity', true], ['admin', false], ['tcgdex-price', false]]);

// The stamped print stands as the base one when it is on the card's own Cardmarket product.
test('a base print that is itself stamped is refused on a card with more prints', function (array $entries) {
    $card = identityLinkCard(raw: [
        'pricing' => ['cardmarket' => ['idProduct' => 692227]],
        'variants_detailed' => array_map(fn (array $e) => ['size' => 'standard', ...$e], $entries),
    ]);
    expect(CardVariants::available(['holo' => true], $card->raw))->toContain('holofoil');

    expect(app(TcgplayerLinkDiscovery::class)->identityRefusal($card, identityMatch()))->toBe('stamped-unconfirmed');
})->with([
    'beside a staff stamp' => [[
        ['type' => 'holo', 'stamp' => ['set-logo'], 'thirdParty' => ['cardmarket' => 692227]],
        ['type' => 'holo', 'stamp' => ['set-logo', 'staff'], 'thirdParty' => ['cardmarket' => 761119]],
    ]],
    'beside a plain normal' => [[
        ['type' => 'normal', 'thirdParty' => ['cardmarket' => 111]],
        ['type' => 'holo', 'stamp' => ['set-logo'], 'thirdParty' => ['cardmarket' => 692227]],
    ]],
]);

test('a plain base print beside stamped ones is not refused', function () {
    $card = identityLinkCard(raw: ['variants_detailed' => [
        ['type' => 'holo', 'size' => 'standard'],
        ['type' => 'holo', 'size' => 'standard', 'stamp' => ['staff']],
    ]]);

    expect(app(TcgplayerLinkDiscovery::class)->identityRefusal($card, identityMatch()))->toBeNull();
});
