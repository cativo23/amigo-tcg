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

    expect($html)->toMatch('~<a class="dk-act" href="'.preg_quote(route('decks.print', ['id' => 'abc_123-XYZ']), '~').'"[^>]*>Print</a>~');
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

    expect($html)->toMatch('~<button type="button" class="dk-act" data-dk-import>Import from Pokémon TCG Live</button>~')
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

it('lets the search draw more results with a button that says how many are left', function (): void {
    $html = (string) $this->get('/decks/abc_123-XYZ')->getContent();

    expect($html)->toContain('"showMore":"Show more ({n} left)"')
        ->and($html)->toContain('"found":"{n} cards found"');
});
