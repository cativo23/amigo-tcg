<?php

declare(strict_types=1);

use App\Livewire\Actions\Logout;
use App\Models\User;
use Illuminate\Support\Facades\Route;

it('serves the deck list and an editor shell to a signed-out visitor with no deck setting at all', function (string $uri): void {
    $this->get($uri)->assertOk();
})->with(['list' => '/decks', 'editor' => '/decks/abc_123-XYZ']);

it('serves the card index', function (): void {
    $this->get('/decks/index.json')->assertOk();
});

it('answers 404 for an editor id outside [A-Za-z0-9_-]{1,64}', function (string $id): void {
    $this->get('/decks/'.$id)->assertNotFound();
})->with([
    'a dot' => 'has.dot',
    'a space' => 'has%20space',
    'too long' => str_repeat('a', 65),
    'a symbol' => 'a$b',
]);

it('puts no deck data in the HTML and loads no app.css', function (string $uri): void {
    $html = (string) $this->get($uri)->getContent();

    expect($html)->not->toMatch('~/build/assets/app-[^"\']*\.css~')
        ->and($html)->toMatch('~/build/assets/revamp-[^"\']*\.css~')
        ->and($html)->not->toContain('amigo-tcg-decks')
        ->and($html)->not->toContain('"cards"');
})->with(['list' => '/decks', 'editor' => '/decks/abc_123-XYZ']);

it('has no write route under /decks except the account ones, and each of those needs a session and a throttle', function (): void {
    $writes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'decks'))
        ->filter(fn ($route): bool => array_diff($route->methods(), ['GET', 'HEAD']) !== []);

    expect($writes->map(fn ($route): string => implode('|', $route->methods()).' '.$route->uri())->sort()->values()->all())
        ->toBe(['DELETE decks/{id}.json', 'POST decks/sync.json', 'PUT decks/{id}.json']);

    foreach ($writes as $route) {
        expect($route->gatherMiddleware())->toContain('auth')->toContain('throttle:deck-sync');
    }
});

it('registers the deck routes before the collector catch-alls', function (): void {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri())->values();

    expect($uris->search('decks'))->toBeLessThan($uris->search('{username}/sets'))
        ->and($uris->search('decks/{id}'))->toBeLessThan($uris->search('{username}/{setTcgdexId}'))
        // A card page has three segments too: it would read /decks/x/print as collector "decks", set "x", card "print".
        ->and($uris->search('decks/{id}/print'))->toBeInt()->toBeLessThan($uris->search('{username}/{setTcgdexId}/{localId}'));
});

it('links the editor to the deck\'s print page', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toMatch('~<a class="dk-print" href="'.preg_quote(route('decks.print', ['id' => 'abc_123-XYZ']), '~').'">\s*<svg[^>]*aria-hidden="true".*?</svg>\s*<span>Print</span>\s*</a>~s');
});

it('has the landmarks: one visible h1, main#main, a skip link and a real title', function (string $uri, string $title, int $headings): void {
    $html = (string) $this->get($uri)->getContent();

    // The editor shell holds two headings, the deck's and the not-found one, each in a hidden panel; only one is ever shown.
    expect(substr_count($html, '<h1'))->toBe($headings)
        ->and($html)->toContain('<main id="main">')
        ->and($html)->toMatch('~<a class="skip" href="#main">~')
        ->and($html)->toContain('<title>'.$title.' · AMIGO TCG</title>');
})->with([
    'list' => ['/decks', 'Decks', 1],
    'editor' => ['/decks/abc_123-XYZ', 'Deck builder', 2],
]);

it('announces saves in a polite live region and explains the page needs JavaScript', function (string $uri): void {
    $html = (string) $this->get($uri)->getContent();

    expect($html)->toContain('role="status" aria-live="polite" data-dk-live')
        ->and($html)->toMatch('~<noscript>.*The deck builder needs JavaScript\..*</noscript>~s');
})->with(['list' => '/decks', 'editor' => '/decks/abc_123-XYZ']);

it('serves both deck pages to a signed-in user in account mode, with the login question and no deck data', function (string $uri): void {
    $user = User::factory()->create();

    $html = (string) $this->actingAs($user)->get($uri)->assertOk()->getContent();

    expect($html)->toContain('data-account="'.$user->id.'"')
        ->and($html)->toContain('id="dk-ask"')
        ->and($html)->toContain('data-dk-account-copy')
        ->and($html)->not->toContain('data-signed-out');
})->with(['list' => '/decks', 'editor' => '/decks/abc_123-XYZ']);

it('marks only the page right after a logout, so an expired session never clears unsent edits', function (): void {
    $user = User::factory()->create();

    expect((string) $this->get('/decks')->getContent())->not->toContain('data-signed-out');

    $this->actingAs($user);
    app(Logout::class)();
    // The end of the (Livewire) request that logged out, which moves the flash to the next request.
    session()->ageFlashData();

    // The logout response set a fresh session cookie, so the browser sends it next.
    $this->withCookie(config('session.cookie'), session()->getId());
    $html = (string) $this->get('/decks')->assertOk()->getContent();
    expect($html)->toContain('data-signed-out')
        ->and($html)->not->toContain('data-account=');

    expect((string) $this->get('/decks')->getContent())->not->toContain('data-signed-out');
});

it('marks the login page a suspended account is sent to', function (): void {
    expect((string) $this->get('/login?suspended=1')->getContent())->toContain('data-signed-out');
});

function backControls(string $html): array
{
    preg_match_all('~<a class="ui-back" href="([^"]*)">.*?<span>([^<]*)</span></a>~s', $html, $m, PREG_SET_ORDER);

    return array_map(fn (array $match): array => [$match[1], $match[2]], $m);
}

it('gives the editor, and its deck-not-found state, the back control to the deck list', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect(backControls($html))->toBe([
        [route('decks.index'), 'All decks'],
        [route('decks.index'), 'All decks'],
    ])->and($html)->not->toContain('dk-ed-back');
});

it('gives the deck list a back control home for a visitor', function (): void {
    $html = (string) $this->get('/decks')->getContent();

    expect(backControls($html))->toBe([[route('home'), 'Home']]);
});

it('gives the deck list a back control to the signed-in user\'s own collection', function (): void {
    $user = User::factory()->create();

    $html = (string) $this->actingAs($user)->get('/decks')->getContent();

    expect(backControls($html))->toBe([[route('gallery.index', ['username' => $user->username]), 'Your collection']]);
});

it('lets the editor import Pokémon TCG Live text to replace the deck, with no name to give', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toMatch('~<button type="button" class="dk-menu-item" data-dk-import>Import from Pokémon TCG Live</button>~')
        ->and($html)->toMatch('~<dialog[^>]*id="dk-import"~')
        ->and($html)->toContain('id="dk-import-text"')
        ->and($html)->toMatch('~data-dk-import-confirm[^>]*>Replace deck</button>~')
        ->and($html)->not->toContain('id="dk-import-name"');
});

it('keeps the deck list import creating a new, named deck', function (): void {
    $html = (string) $this->get('/decks')->getContent();

    expect($html)->toMatch('~<dialog[^>]*id="dk-import"~')
        ->and($html)->toContain('id="dk-import-name"')
        ->and($html)->toMatch('~data-dk-import-confirm[^>]*>Create deck</button>~');
});

it('gives each deck section a header button that collapses it, with its name, count and state', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toMatch('~<template data-dk-group>\s*<section class="dk-ed-group">\s*<h3[^>]*>\s*<button type="button" class="dk-ed-sec" aria-expanded="true" data-dk-group-toggle>~')
        ->and($html)->toMatch('~data-dk-group-toggle>.*?<span data-dk-group-name></span>.*?<span class="dk-mono" data-dk-group-count></span>.*?<svg[^>]*aria-hidden="true"~s')
        ->and($html)->toMatch('~<ul class="dk-ed-results" data-dk-group-list></ul>~');
});

function editorShell(string $html): string
{
    $start = strpos($html, 'data-dk-editor');
    $end = strpos($html, 'data-dk-copy');
    expect($start)->toBeInt()->and($end)->toBeInt()->toBeGreaterThan($start);

    return substr($html, $start, $end - $start);
}

it('lays the editor out as a search column and a deck panel, with no head band and no check box', function (): void {
    $editor = editorShell((string) $this->get('/decks/abc_123-XYZ')->getContent());

    expect($editor)->not->toContain('dk-ed-head')
        ->and($editor)->not->toContain('data-dk-check')
        // The back control, the search box and the kind filter share the search column's first row.
        ->and($editor)->toMatch('~<section class="dk-ed-search" id="dk-panel-search" aria-label="Search cards">\s*<div class="dk-ed-searchbar">\s*<a class="ui-back" href="'.preg_quote(route('decks.index'), '~').'">.*?id="dk-q".*?role="group" aria-label="Card kind"~s')
        // The deck panel comes after the search column and holds the page's h1.
        ->and($editor)->toMatch('~id="dk-panel-search".*<section class="dk-panel" id="dk-panel-deck" aria-labelledby="dk-title">\s*<div class="dk-panel-head">.*?<h1 class="dk-title dk-ed-name" id="dk-title" data-dk-title></h1>~s');
});

it('gives the deck panel an icon rename and a deck actions disclosure holding import and export', function (): void {
    $editor = editorShell((string) $this->get('/decks/abc_123-XYZ')->getContent());

    expect($editor)->toMatch('~<button type="button" class="dk-icon-btn" aria-label="Rename deck" data-dk-rename>\s*<svg[^>]*aria-hidden="true"~')
        ->and($editor)->toMatch('~<button type="button" class="dk-icon-btn" aria-label="Deck actions" aria-expanded="false" aria-controls="dk-actions" data-dk-actions>~')
        ->and($editor)->toMatch('~<div class="dk-menu-list" id="dk-actions" data-dk-actions-list hidden>\s*<button type="button" class="dk-menu-item" data-dk-import>Import from Pokémon TCG Live</button>\s*<button type="button" class="dk-menu-item" data-dk-export>Export for Pokémon TCG Live</button>\s*</div>~');
});

it('shows the count, Print, a status line with a disclosure for more issues, and a progress strip in the panel', function (): void {
    $editor = editorShell((string) $this->get('/decks/abc_123-XYZ')->getContent());

    expect($editor)->toMatch('~<p class="dk-total"><strong data-dk-count></strong> <span class="dk-total-of">/ 60</span><span class="sr-only"> cards</span></p>~')
        // dk-ed-status, not dk-status: that one is the deck list's per-row status, with its own warning colour.
        ->and($editor)->toMatch('~<p class="dk-ed-status" data-dk-status hidden>.*?<span data-dk-status-text></span>\s*<button type="button" class="dk-ed-status-more" aria-expanded="false" aria-controls="dk-issues" data-dk-status-more hidden></button>\s*</p>\s*<ul class="dk-ed-issues" id="dk-issues" data-dk-issues hidden></ul>~s')
        ->and($editor)->not->toMatch('~class="dk-status[" ]~')
        ->and($editor)->toMatch('~<div class="dk-strip" aria-hidden="true"><i data-dk-strip></i></div>~');
});

it('filters the search by kind with four toggle buttons, neutral shapes and no colour per kind', function (): void {
    $editor = editorShell((string) $this->get('/decks/abc_123-XYZ')->getContent());

    preg_match_all('~<button type="button" class="dk-chip" aria-pressed="(true|false)" data-dk-kind="([PTE]?)">(?:\s*<svg[^>]*aria-hidden="true".*?</svg>)?\s*([^<]+?)\s*</button>~s', $editor, $m, PREG_SET_ORDER);

    expect(array_map(fn (array $chip): array => [$chip[1], $chip[2], $chip[3]], $m))->toBe([
        ['true', '', 'All'],
        ['false', 'P', 'Pokémon'],
        ['false', 'T', 'Trainer'],
        ['false', 'E', 'Energy'],
    ]);
});

it('draws a search result as a tile: the art with a count badge, then the name, code and its own add and remove', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toMatch('~<template data-dk-tile>\s*<li class="dk-tile">\s*<div class="dk-tile-card">\s*<button type="button" class="dk-tile-art" data-dk-thumb data-dk-zoom></button>\s*<span class="dk-tile-badge" data-dk-badge hidden></span>\s*</div>~')
        ->and($html)->toMatch('~<div class="dk-tile-cap">.*?data-dk-card-name.*?data-dk-code.*?data-dk-mark hidden.*?<button type="button" class="dk-tile-btn" data-dk-sub hidden>−</button>\s*<button type="button" class="dk-tile-btn dk-tile-btn--add" data-dk-add>\+</button>~s')
        ->and($html)->not->toContain('data-dk-result-row');
});

it('puts the phone view switch in a bottom bar with the count, outside the tablist', function (): void {
    $editor = editorShell((string) $this->get('/decks/abc_123-XYZ')->getContent());

    expect($editor)->toMatch('~<div class="dk-ed-dock">\s*<p class="dk-dock-count"><strong data-dk-tab-count></strong><span>/60</span></p>\s*<span class="dk-dock-status" aria-hidden="true" data-dk-dock-status>\s*<svg class="dk-ed-status-ok".*?</svg>\s*<svg class="dk-ed-status-warn".*?</svg>\s*</span>\s*<div class="dk-ed-tabs" role="tablist" aria-label="Builder view">\s*<button type="button" class="dk-ed-tab" role="tab" id="dk-tab-search" aria-selected="true" aria-controls="dk-panel-search" data-dk-tab="search">Search</button>\s*<button type="button" class="dk-ed-tab" role="tab" id="dk-tab-deck" aria-selected="false" aria-controls="dk-panel-deck" data-dk-tab="deck">Deck</button>\s*</div>\s*</div>~s');
});

it('keeps the "cannot add" note outside both views, so a phone shows it on the Deck view too', function (): void {
    $editor = editorShell((string) $this->get('/decks/abc_123-XYZ')->getContent());

    expect(substr_count($editor, 'data-dk-flash'))->toBe(1)
        ->and($editor)->toMatch('~id="dk-panel-deck".*?</section>\s*</div>\s*<div class="dk-ed-flash" data-dk-flash></div>~s');
});

it('styles every dk- class the deck views use, so a rule removed from one page cannot orphan another', function (): void {
    $css = file_get_contents(resource_path('css/decks.css')).file_get_contents(resource_path('css/decks-print.css'));
    $used = [];
    foreach (glob(resource_path('views/livewire/decks/{,partials/}*.blade.php'), GLOB_BRACE) as $view) {
        preg_match_all('~class="([^"]*)"~', (string) file_get_contents($view), $m);
        foreach ($m[1] as $list) {
            foreach (preg_split('~\s+~', trim($list)) as $class) {
                if (str_starts_with($class, 'dk-')) {
                    $used[$class][] = basename($view);
                }
            }
        }
    }

    // Section names on the print page that only name a region; no rule has ever styled them.
    $nameOnly = ['dk-pr-player', 'dk-pr-preview'];
    $unstyled = array_values(array_filter(
        array_keys($used),
        fn (string $class): bool => ! in_array($class, $nameOnly, true) && ! preg_match('~\.'.preg_quote($class, '~').'(?![\w-])~', $css),
    ));

    expect($used)->not->toBeEmpty()
        ->and($unstyled)->toBe([]);
});

it('keeps the place of a zoom arrow at the end of the list, hiding it with visibility', function (): void {
    // Tailwind's preflight makes [hidden] display:none !important, which would take the arrow out of the grid.
    $css = (string) file_get_contents(resource_path('css/decks.css'));
    $js = (string) file_get_contents(resource_path('js/decks.js'));

    expect($css)->toContain('.dk-zoom-nav[data-dk-end] { visibility: hidden; }')
        ->and($css)->not->toContain('.dk-zoom-nav[hidden]')
        ->and($js)->not->toMatch('~zoom(Prev|Next)\.hidden~');
});

it('gives the editor a card zoom dialog with its title, close, previous and next, and the copies control', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toMatch('~<dialog class="dk-zoom" id="dk-zoom" aria-labelledby="dk-zoom-title">~')
        ->and($html)->toMatch('~<button type="button" class="dk-zoom-nav" aria-label="Previous card" data-dk-zoom-prev>~')
        ->and($html)->toMatch('~<button type="button" class="dk-zoom-nav" aria-label="Next card" data-dk-zoom-next>~')
        ->and($html)->toMatch('~<div class="dk-zoom-card" data-dk-zoom-card></div>~')
        // The arrows flank the card and the panel comes after them, so the focus order follows what is on screen.
        ->and($html)->toMatch('~data-dk-zoom-prev>.*?</button>\s*<div class="dk-zoom-card" data-dk-zoom-card></div>\s*<button type="button" class="dk-zoom-nav" aria-label="Next card" data-dk-zoom-next>.*?</button>\s*<div class="dk-zoom-side">~s')
        ->and($html)->toMatch('~<h2 class="dk-zoom-title" id="dk-zoom-title" data-dk-zoom-title></h2>\s*<button type="button" class="dk-icon-btn" aria-label="Close" data-dialog-close>~')
        ->and($html)->toMatch('~<span class="dk-ed-qty">\s*<button type="button" class="dk-ed-step" data-dk-zoom-minus>−</button>\s*<output class="dk-zoom-count" data-dk-zoom-count></output>\s*<button type="button" class="dk-ed-step" data-dk-zoom-plus>\+</button>\s*</span>~')
        // A modal makes the page behind it inert, so the zoom says "cannot add" in its own live region.
        ->and($html)->toMatch('~<p class="dk-zoom-note" role="status" aria-live="polite" data-dk-zoom-note></p>~');
});

it('makes the art of a deck row a button that opens the zoom', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toMatch('~<template data-dk-deck-row>\s*<li class="dk-ed-row">\s*<button type="button" class="dk-ed-thumb" data-dk-thumb data-dk-zoom></button>~');
});

it('carries the copy the new editor needs', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toContain('"zoomLabel":"View {name}, {set} {number}, large"')
        ->and($html)->toContain('"zoomRemove":"Remove one {name}"')
        ->and($html)->toContain('"zoomAdd":"Add one {name}"');

    expect($html)->toContain('"inDeck":"{n} in the deck"')
        ->and($html)->toContain('"statusMore":"+{n}"')
        ->and($html)->toContain('"moreIssues":"Show {n} more issues"')
        ->and($html)->toContain('"suggest":["Boss\u2019s Orders","Ultra Ball","Rare Candy"]')
        ->and($html)->not->toContain('"count":"{n} of 60 cards"');
});

it('lets the search draw more results with a button that says how many are left', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toContain('"showMore":"Show more ({n} left)"')
        ->and($html)->toContain('"found":"{n} cards found"');
});
