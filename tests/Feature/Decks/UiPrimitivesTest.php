<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

it('renders a field with its label tied to the control and no error region when there is no error', function (): void {
    $html = Blade::render('<x-ui.field label="Deck name" for="deck-name"><input id="deck-name" name="name"></x-ui.field>');

    expect($html)->toContain('<label')
        ->and($html)->toContain('for="deck-name"')
        ->and($html)->toContain('Deck name')
        ->and($html)->toContain('<input id="deck-name"')
        ->and($html)->not->toContain('role="alert"');
});

it('renders a field error as an alert the control points at', function (): void {
    $html = Blade::render('<x-ui.field label="Deck name" for="deck-name" error="Name cannot be empty"><input id="deck-name"></x-ui.field>');

    expect($html)->toContain('id="deck-name-error"')
        ->and($html)->toContain('role="alert"')
        ->and($html)->toContain('Name cannot be empty');
});

it('escapes a field label and error instead of trusting them', function (): void {
    $html = Blade::render('<x-ui.field label="<b>x</b>" for="f" error="<script>1</script>"><input id="f"></x-ui.field>');

    expect($html)->not->toContain('<b>x</b>')
        ->and($html)->not->toContain('<script>1</script>')
        ->and($html)->toContain('&lt;script&gt;');
});

it('renders a danger notice as an alert and a warning or info notice as a polite status', function (string $tone, string $role): void {
    $html = Blade::render('<x-ui.notice tone="'.$tone.'">Something to read</x-ui.notice>');

    expect($html)->toContain('role="'.$role.'"')
        ->and($html)->toContain('ui-notice--'.$tone)
        ->and($html)->toContain('Something to read');
})->with([
    'danger' => ['danger', 'alert'],
    'warning' => ['warning', 'status'],
    'info' => ['info', 'status'],
]);

it('falls back to the info tone when the tone is unknown', function (): void {
    $html = Blade::render('<x-ui.notice tone="sparkle">x</x-ui.notice>');

    expect($html)->toContain('ui-notice--info')->and($html)->not->toContain('sparkle');
});

it('renders a dialog as a native dialog named by its title with a close control', function (): void {
    $html = Blade::render('<x-ui.dialog id="rename" title="Rename deck"><p>body</p></x-ui.dialog>');

    expect($html)->toContain('<dialog')
        ->and($html)->toContain('id="rename"')
        ->and($html)->toContain('aria-labelledby="rename-title"')
        ->and($html)->toContain('id="rename-title"')
        ->and($html)->toContain('Rename deck')
        ->and($html)->toContain('data-dialog-close')
        ->and($html)->toContain('<p>body</p>');
});

it('renders a back control as one link to its destination, with a hidden arrow and the label as text', function (): void {
    $html = Blade::render('<x-ui.back href="/decks" label="All decks" />');

    expect(substr_count($html, '<a '))->toBe(1)
        ->and($html)->toMatch('~<a[^>]*class="ui-back"[^>]*href="/decks"|<a[^>]*href="/decks"[^>]*class="ui-back"~')
        ->and($html)->toMatch('~<svg[^>]*aria-hidden="true"~')
        ->and($html)->toContain('All decks');
});

it('escapes the back control label', function (): void {
    $html = Blade::render('<x-ui.back href="/decks" label="<b>x</b>" />');

    expect($html)->not->toContain('<b>x</b>')
        ->and($html)->toContain('&lt;b&gt;x&lt;/b&gt;');
});
