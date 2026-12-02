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

it('renders a date picker as a labelled group: a month list and typed day and year, each with its own label', function (): void {
    $html = Blade::render('<x-ui.date-picker id="bd" name="birthdate" label="Birthdate" next="division" />');

    expect($html)->toMatch('~<fieldset[^>]*class="ui-date"[^>]*data-ui-date~')
        ->and($html)->toMatch('~<legend[^>]*>Birthdate</legend>~')
        ->and($html)->toMatch('~<label[^>]*for="bd-m"[^>]*>Month</label>~')
        ->and($html)->toMatch('~<label[^>]*for="bd-d"[^>]*>Day</label>~')
        ->and($html)->toMatch('~<label[^>]*for="bd-y"[^>]*>Year</label>~')
        ->and($html)->toMatch('~<select[^>]*id="bd-m"~')
        ->and(substr_count($html, '<option'))->toBe(13)
        ->and($html)->toMatch('~<option value="12">12 · December</option>~')
        ->and($html)->toMatch('~<input[^>]*id="bd-d"[^>]*inputmode="numeric"[^>]*maxlength="2"~')
        ->and($html)->toMatch('~<input[^>]*id="bd-y"[^>]*inputmode="numeric"[^>]*maxlength="4"~')
        ->and($html)->toContain('data-next="division"')
        ->and($html)->toContain('data-min-year="'.(now()->year - 99).'"')
        ->and($html)->toContain('data-hint-year="Type the year in four digits, for example 1995."');
});

it('reads a date picker warning out as it appears', function (): void {
    $html = Blade::render('<x-ui.date-picker id="bd" name="birthdate" label="Birthdate" />');

    expect($html)->toMatch('~<p[^>]*id="bd-hint"[^>]*aria-live="polite"~');
});

it('carries the date picker value in one hidden field, named for the form, and describes the boxes with its hint', function (): void {
    $html = Blade::render('<x-ui.date-picker id="bd" name="birthdate" label="Birthdate" />');

    expect($html)->toMatch('~<input type="hidden" id="bd" name="birthdate" maxlength="8"[^>]*>~')
        ->and($html)->toMatch('~<p[^>]*class="ui-field__hint"[^>]*id="bd-hint"~')
        ->and(substr_count($html, 'aria-describedby="bd-hint"'))->toBe(3)
        ->and($html)->not->toMatch('~<(select|input)[^>]*id="bd-[mdy]"[^>]*\bname=~');
});

it('asks the browser not to autofill any part of the date picker', function (): void {
    $html = Blade::render('<x-ui.date-picker id="bd" name="birthdate" label="Birthdate" />');

    preg_match_all('~<(?:select|input)\b[^>]*>~', $html, $controls);

    expect($controls[0])->toHaveCount(4)
        ->and(array_filter($controls[0], fn (string $tag): bool => ! str_contains($tag, 'autocomplete="off"')))->toBe([])
        ->and($html)->not->toContain('bday');
});
