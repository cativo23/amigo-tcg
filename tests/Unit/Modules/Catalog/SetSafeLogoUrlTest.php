<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Set;

test('safeLogoUrl returns a logo on the tcgdex assets host', function () {
    $set = new Set(['logo_url' => 'https://assets.tcgdex.net/en/base/base1/logo.png']);

    expect($set->safe_logo_url)->toBe('https://assets.tcgdex.net/en/base/base1/logo.png');
});

test('safeLogoUrl is null for a logo stored from another host', function (?string $stored) {
    $set = new Set(['logo_url' => $stored]);

    expect($set->safe_logo_url)->toBeNull();
})->with([
    'foreign host' => 'https://evil.example/logo.png',
    'lookalike host' => 'https://assets.tcgdex.net.evil.example/logo.png',
    'plain http' => 'http://assets.tcgdex.net/logo.png',
    'no logo' => null,
]);

test('a set tcgdex announces no logo for gets the one the app knows', function (string $setId, string $expected) {
    $set = new Set(['tcgdex_id' => $setId, 'logo_url' => null]);

    expect($set->safe_logo_url)->toEndWith($expected);
})->with([
    '30th, hosted by tcgdex but not announced' => ['30th', 'assets.tcgdex.net/en/me/30th/logo.png'],
    'classic collection shares the 30th logo' => ['30th-c', 'assets.tcgdex.net/en/me/30th/logo.png'],
    'Delta Reign, shipped with the app' => ['me06', '/images/set-logos/me06.png'],
]);

test('a logo tcgdex does announce wins over the known one', function () {
    $set = new Set(['tcgdex_id' => 'me06', 'logo_url' => 'https://assets.tcgdex.net/en/me/me06/logo.png']);

    expect($set->safe_logo_url)->toBe('https://assets.tcgdex.net/en/me/me06/logo.png');
});

test('every logo shipped with the app is on disk', function () {
    expect(public_path('images/set-logos/me06.png'))->toBeFile();
});
