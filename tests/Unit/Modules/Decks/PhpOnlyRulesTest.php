<?php

declare(strict_types=1);

use App\Modules\Decks\Rules\Fold;
use App\Modules\Decks\Rules\Legality;
use App\Modules\Decks\Rules\TcgLiveParser;

// Cases the shared JSON vectors cannot carry (invalid UTF-8, timing) or that guard a PHP-specific trap.

it('normalizeMark trims by character, not by byte', function (string $mark, ?string $expected) {
    expect(Legality::normalizeMark($mark))->toBe($expected);
})->with([
    'a grave a' => ['à', 'À'],
    'an inverted question mark' => ['¿', '¿'],
    'hiragana' => ['あ', 'あ'],
    'surrounding em spaces' => ["\u{2003}h\u{2003}", 'H'],
    'a NUL is not whitespace' => ["\0H", null],
]);

it('a mark of "0" counts as a mark: a set with no rule is simply not legal, not an unknown', function () {
    $card = ['id' => 'x', 'name' => 'Card', 'setId' => 'zz99', 'text' => 't', 'mark' => '0', 'setRelease' => null];

    expect(Legality::isLegal($card, ['today' => '2026-12-01', 'setRules' => [], 'legalByMark' => []]))->toBeFalse();
});

it('fold scrubs invalid UTF-8 instead of returning an empty name', function () {
    expect(Fold::fold("Poke\xFFPad"))->not->toBe('')->and(Fold::fold("Poke\xFFPad"))->toStartWith('poke');
});

it('the importer takes linear time on a long run of whitespace PCRE does not special-case', function (string $ch) {
    $text = "1 Poké Pad POR 81\n1 A".str_repeat($ch, 99_000).'x';

    $start = microtime(true);
    $preview = TcgLiveParser::parse($text, []);
    $elapsed = microtime(true) - $start;

    expect($preview['lines'])->toHaveCount(2)
        ->and($elapsed)->toBeLessThan(1.0);
})->with(["\x0B", "\u{1680}", "\u{2028}", "\f"]);

it('a huge all-whitespace text is empty, not too large, and is judged without a regex over its length', function () {
    $start = microtime(true);
    $preview = TcgLiveParser::parse(str_repeat("\x0B", 2_000_000), []);

    expect($preview['error'])->toBe('empty')
        ->and(microtime(true) - $start)->toBeLessThan(1.0);
});

it('a long line is cut at 200 UTF-16 units, as the browser cuts it', function () {
    $preview = TcgLiveParser::parse('1 '.str_repeat('😀', 150), []);

    expect($preview['lines'][0]['raw'])->toBe('1 '.str_repeat('😀', 99).'…');
});
