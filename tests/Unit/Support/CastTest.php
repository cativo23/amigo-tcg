<?php

declare(strict_types=1);

use App\Support\Cast;

test('int reads a number or numeric text, and gives the default for anything else', function (mixed $value, int $expected) {
    expect(Cast::int($value, 9))->toBe($expected);
})->with([
    'an int' => [3, 3],
    'numeric text, as phpredis returns a counter' => ['3', 3],
    'a float' => [3.7, 3],
    'zero' => ['0', 0],
    'a word' => ['abc', 9],
    'null' => [null, 9],
    'a bool' => [true, 9],
    'an array' => [[1], 9],
]);

test('string reads a single value, and gives the default for anything else', function (mixed $value, string $expected) {
    expect(Cast::string($value, 'none'))->toBe($expected);
})->with([
    'text' => ['x', 'x'],
    'an int' => [7, '7'],
    'null' => [null, 'none'],
    'an array' => [[1], 'none'],
]);
