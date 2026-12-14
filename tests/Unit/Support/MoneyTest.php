<?php

declare(strict_types=1);

use App\Support\Money;

test('formats US cents as dollars', function () {
    expect(Money::format(19468))->toBe('$194.68')
        ->and(Money::format(5))->toBe('$0.05')
        ->and(Money::format(248190))->toBe('$2,481.90');
});

test('signed format carries the direction of a delta', function () {
    expect(Money::signed(200))->toBe('+$2.00')
        ->and(Money::signed(-15))->toBe('-$0.15')
        ->and(Money::signed(0))->toBe('$0.00');
});

test('a move carries a true minus sign, and a plus-minus when nothing changed', function () {
    expect(Money::move(240))->toBe('+$2.40')
        ->and(Money::move(-100))->toBe("\u{2212}\$1.00")
        ->and(Money::move(0))->toBe("\u{00B1}\$0.00");
});

test('a glyph names the direction of a move, and a flat move has none', function () {
    expect(Money::glyph(240))->toBe("\u{25B2}")
        ->and(Money::glyph(-1))->toBe("\u{25BC}")
        ->and(Money::glyph(0))->toBe('');
});
