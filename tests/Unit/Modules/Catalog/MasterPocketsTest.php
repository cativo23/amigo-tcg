<?php

declare(strict_types=1);

use App\Modules\Catalog\Support\MasterPockets;

/** @param  list<array<string, mixed>>  $entries */
function pocketRaw(array $entries): array
{
    return ['variants_detailed' => array_map(fn (array $e) => ['size' => 'standard', ...$e], $entries)];
}

const POCKET_FLAGS = ['normal' => true, 'holo' => false, 'reverse' => true];

test('a card has one pocket per base print and pattern reverse', function () {
    $keys = MasterPockets::keys(POCKET_FLAGS, pocketRaw([
        ['type' => 'normal'],
        ['type' => 'reverse'],
        ['type' => 'reverse', 'foil' => 'pokeball'],
        ['type' => 'reverse', 'foil' => 'masterball'],
    ]));

    expect($keys)->toBe(['normal', 'reverse-holofoil', 'reverse-holofoil:pokeball', 'reverse-holofoil:masterball']);
});

test('every pack-pulled pattern reverse adds a pocket', function (string $foil) {
    $keys = MasterPockets::keys(POCKET_FLAGS, pocketRaw([
        ['type' => 'normal'], ['type' => 'reverse'], ['type' => 'reverse', 'foil' => $foil],
    ]));

    expect($keys)->toContain("reverse-holofoil:{$foil}");
})->with(['pokeball', 'greatball', 'ultraball', 'masterball', 'loveball', 'friendball', 'quickball', 'duskball', 'energy', 'team-rocket']);

test('cosmos, stamped, promo and unapproved foil prints add no pocket', function (array $entry) {
    $keys = MasterPockets::keys(['normal' => true, 'holo' => true, 'reverse' => true], pocketRaw([
        ['type' => 'normal'], ['type' => 'holo'], ['type' => 'reverse'], $entry,
    ]));

    expect($keys)->toBe(['normal', 'holofoil', 'reverse-holofoil']);
})->with([
    'cosmos holo' => [['type' => 'holo', 'foil' => 'cosmos']],
    'cosmos reverse' => [['type' => 'reverse', 'foil' => 'cosmos']],
    'player reward reverse' => [['type' => 'reverse', 'foil' => 'player-reward']],
    'league reverse' => [['type' => 'reverse', 'foil' => 'league']],
    'stamped normal' => [['type' => 'normal', 'stamp' => ['set-logo']]],
    'stamped pattern' => [['type' => 'reverse', 'foil' => 'pokeball', 'stamp' => ['staff']]],
    'a foil added later' => [['type' => 'reverse', 'foil' => 'sunburst']],
]);

test('a card without prints or with only an excluded one has one pocket that any copy fills', function (array $flags, array $raw) {
    $keys = MasterPockets::keys($flags, $raw);

    expect(MasterPockets::filled($keys, [null]))->toBe([true])
        ->and(MasterPockets::filled($keys, []))->toBe([false]);
})->with([
    'no print information' => [[], []],
    'only a stamped print' => [[], pocketRaw([['type' => 'holo', 'stamp' => ['set-logo']]])],
]);

test('a pocket is filled only by a copy of exactly that print', function () {
    $keys = ['normal', 'reverse-holofoil', 'reverse-holofoil:pokeball'];

    expect(MasterPockets::filled($keys, ['reverse-holofoil:pokeball', 'reverse-holofoil:pokeball']))
        ->toBe([false, false, true]);
});

test('a copy with no print or an excluded print fills nothing on a card with several pockets', function () {
    expect(MasterPockets::filled(['normal', 'reverse-holofoil'], [null, '', 'holofoil:cosmos', 'normal+staff']))
        ->toBe([false, false]);
});

test('any copy fills the pocket of a one-print card', function () {
    expect(MasterPockets::filled(['holofoil'], ['holofoil:cosmos']))->toBe([true]);
});

test('inferred prints are pockets while the set is unconfirmed', function () {
    $raw = ['variants_detailed' => [['type' => 'normal', 'variantId' => 'generated']]];

    expect(MasterPockets::keys([], $raw, ['normal', 'reverse-holofoil']))->toBe(['normal', 'reverse-holofoil']);
});

test('a base print that exists only as a stamped or non-pack foil adds no pocket', function (array $entry) {
    $keys = MasterPockets::keys(['normal' => true, 'holo' => true, 'reverse' => true], pocketRaw([
        ['type' => 'normal'], ['type' => 'reverse'], ['type' => 'holo', ...$entry],
    ]));

    expect($keys)->toBe(['normal', 'reverse-holofoil']);
})->with([
    'lone cosmos' => [['foil' => 'cosmos']],
    'lone tinsel' => [['foil' => 'tinsel']],
    'lone stamped' => [['stamp' => ['pre-release']]],
]);

test('a gold or rainbow holo comes out of packs and keeps its pocket', function (string $foil) {
    $keys = MasterPockets::keys(['normal' => true, 'holo' => true], pocketRaw([
        ['type' => 'normal'], ['type' => 'holo', 'foil' => $foil],
    ]));

    expect($keys)->toBe(['normal', 'holofoil']);
})->with(['gold', 'rainbow']);

test('a pattern reverse keeps a reverse pocket when it is the only reverse listed', function () {
    $keys = MasterPockets::keys(['normal' => true, 'reverse' => true], pocketRaw([
        ['type' => 'normal'], ['type' => 'reverse', 'foil' => 'energy'],
    ]));

    expect($keys)->toBe(['normal', 'reverse-holofoil']);
});
