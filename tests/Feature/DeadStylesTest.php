<?php

declare(strict_types=1);

test('the app stylesheet carries none of the styles no view uses', function (string $selector) {
    expect((string) file_get_contents(resource_path('css/app.css')))->not->toContain($selector);
})->with(['.nw-panel', '.nw-feed', '.nw-section-head', '.nw-condensed', '.nw-type-dot']);

test('the unused .nw-tag selector is gone but the rarity pill rule it shared stays', function () {
    $css = (string) file_get_contents(resource_path('css/app.css'));

    expect($css)->not->toMatch('/\.nw-tag\b/')
        ->and($css)->toMatch('/\.nw-tile \.rar\s*\{[^}]*border-radius: 3px/');
});

test('the plastic tokens nothing reads are gone', function (string $token) {
    expect((string) file_get_contents(resource_path('css/revamp.css')))->not->toContain($token);
})->with(['--color-loader-edge', '--color-loader-fill', 'top-loaders']);
