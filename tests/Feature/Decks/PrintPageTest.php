<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\File;

const PRINT_URI = '/decks/abc_123-XYZ/print';

function printPage(): string
{
    return (string) test()->get(PRINT_URI)->assertOk()->getContent();
}

it('serves the print page to a signed-out visitor', function (): void {
    $this->get(PRINT_URI)->assertOk();
});

it('answers 404 for a print id outside [A-Za-z0-9_-]{1,64}', function (string $id): void {
    $this->get('/decks/'.$id.'/print')->assertNotFound();
})->with([
    'a dot' => 'has.dot',
    'a space' => 'has%20space',
    'too long' => str_repeat('a', 65),
    'a symbol' => 'a$b',
]);

it('has the landmarks: a heading per panel, main#main, a skip link and a real title', function (): void {
    $html = printPage();

    // Two headings, the sheet's and the not-found one, each in a hidden panel; only one is ever shown.
    expect(substr_count($html, '<h1'))->toBe(2)
        ->and($html)->toContain('<main id="main">')
        ->and($html)->toMatch('~<a class="skip" href="#main">~')
        ->and($html)->toContain('<title>Print deck · AMIGO TCG</title>');
});

it('is a shell for the print script, with the links it needs and the approved copy', function (): void {
    $html = printPage();

    expect($html)->toContain('data-dk-page="print"')
        ->and($html)->toContain('data-deck-id="abc_123-XYZ"')
        ->and($html)->toContain('data-index-url="'.route('decks.index-file').'"')
        ->and($html)->toContain('data-editor-url="'.route('decks.show', ['id' => 'abc_123-XYZ']).'"')
        ->and($html)->toContain('data-list-url="'.route('decks.index').'"')
        ->and($html)->toContain('<script type="application/json" data-dk-copy>')
        ->and($html)->toMatch('~<noscript>.*The print sheet needs JavaScript\..*</noscript>~s');
});

it('loads the binder, form and paper styles and the print script, never app.css or the editor script', function (): void {
    $html = printPage();

    expect($html)->toMatch('~/build/assets/revamp-[^"\']*\.css~')
        ->and($html)->toMatch('~/build/assets/ui-[^"\']*\.css~')
        ->and($html)->toMatch('~/build/assets/decks-print-[^"\']*\.css~')
        ->and($html)->toMatch('~/build/assets/decks-print-[^"\']*\.js~')
        ->and($html)->not->toMatch('~/build/assets/app-[^"\']*\.css~')
        ->and($html)->not->toMatch('~/build/assets/decks-[a-zA-Z0-9_-]{8}\.js~');
});

it('puts no deck data and no player data in the HTML', function (): void {
    $html = printPage();

    expect($html)->not->toContain('amigo-tcg-decks')
        ->and($html)->not->toContain('"cards"')
        ->and($html)->not->toMatch('~<input[^>]*\svalue="[^"]+"~')
        ->and($html)->not->toMatch('~<textarea[^>]*>[^<]+</textarea>~');
});

it('shows the card data date from the index metadata when the index is built, and none otherwise', function (): void {
    $dataPath = sys_get_temp_dir().'/decks-print-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($dataPath);
    config(['decks.data_path' => $dataPath]);

    try {
        expect(printPage())->not->toContain('data-index-date');

        File::put($dataPath.'/standard-index.json', '[]');
        File::put($dataPath.'/index-meta.json', '{"date":"2026-12-01","hash":"3938342b0a","count":0}');

        expect(printPage())->toContain('data-index-date="2026-12-01"');
    } finally {
        File::deleteDirectory($dataPath);
    }
});

it('has the player fields with their limits, a Clear button and its confirmation, all empty', function (): void {
    $html = printPage();

    expect($html)->toMatch('~<input[^>]*id="dk-p-name"[^>]*maxlength="60"~')
        ->and($html)->toMatch('~<input[^>]*id="dk-p-id"[^>]*maxlength="12"~')
        ->and($html)->toMatch('~<input[^>]*id="dk-p-birthdate"[^>]*maxlength="8"~')
        ->and($html)->toMatch('~<textarea[^>]*id="dk-p-comment"[^>]*maxlength="200"~')
        ->and($html)->toMatch('~<select[^>]*id="dk-p-division".*<option value="">.*<option>Juniors</option>\s*<option>Seniors</option>\s*<option>Masters</option>~s')
        ->and($html)->toContain('data-dk-player-clear')
        ->and($html)->toContain('id="dk-clear-player"');
});

it('says the player details stay in this browser', function (): void {
    expect(printPage())->toContain('Kept only in this browser');
});

it('serves a signed-in user in account mode, with no deck data and no login question', function (): void {
    $user = User::factory()->create();

    $html = (string) $this->actingAs($user)->get(PRINT_URI)->assertOk()->getContent();

    expect($html)->toContain('data-account="'.$user->id.'"')
        ->and($html)->not->toContain('id="dk-ask"')
        ->and($html)->not->toContain('"cards"');
});

it('pins the paper rules in the print stylesheet: page margins and only the sheet on paper', function (): void {
    $css = File::get(resource_path('css/decks-print.css'));

    expect($css)->toMatch('~@page\s*\{[^}]*margin:\s*12mm~')
        ->and($css)->toMatch('~@media print\s*\{.*\.bar.*\.foot.*\[data-dk-print-controls\].*display:\s*none~s');
});

it('asks the browser not to remember the birthdate or the player ID in its own autofill', function (): void {
    $html = printPage();

    expect($html)->toMatch('~<input[^>]*id="dk-p-birthdate"[^>]*autocomplete="off"~')
        ->and($html)->toMatch('~<input[^>]*id="dk-p-id"[^>]*autocomplete="off"~');
});

it('gives the print page the back control to its deck, and its deck-not-found state the one to the deck list', function (): void {
    $html = printPage();

    preg_match_all('~<a class="ui-back" href="([^"]*)">.*?<span>([^<]*)</span></a>~s', $html, $m, PREG_SET_ORDER);

    expect(array_map(fn (array $match): array => [$match[1], $match[2]], $m))->toBe([
        [route('decks.index'), 'All decks'],
        [route('decks.show', ['id' => 'abc_123-XYZ']), 'Back to the deck'],
    ])->and($html)->not->toContain('dk-ed-back');
});

it('takes the birthdate with the date picker, which moves on to the division when the year is done', function (): void {
    $html = printPage();

    expect($html)->toMatch('~<fieldset class="ui-date" data-ui-date data-min-year="'.(now()->year - 99).'"\s+data-next="dk-p-division"~')
        ->and($html)->toMatch('~<legend[^>]*>Birthdate</legend>~')
        ->and($html)->toMatch('~<input type="hidden" id="dk-p-birthdate" name="birthdate" maxlength="8" autocomplete="off"~')
        ->and($html)->not->toMatch('~<input(?![^>]*type="hidden")[^>]*id="dk-p-birthdate"~')
        ->and($html)->not->toContain('bday')
        ->and($html)->not->toContain('badBirthdate');
});
