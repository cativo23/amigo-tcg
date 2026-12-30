<?php

declare(strict_types=1);

use App\Modules\Catalog\Tcgdex\TcgdexPayload;

test('string reads only a string', function (mixed $data, ?string $expected) {
    expect(TcgdexPayload::string($data, 'k'))->toBe($expected);
})->with([
    'a string' => [['k' => 'x'], 'x'],
    'an empty string' => [['k' => ''], ''],
    'an int' => [['k' => 5], null],
    'an array' => [['k' => ['x']], null],
    'null' => [['k' => null], null],
    'missing' => [[], null],
    'data that is not an array' => ['x', null],
]);

test('int reads only an integer', function (mixed $data, ?int $expected) {
    expect(TcgdexPayload::int($data, 'k'))->toBe($expected);
})->with([
    'an int' => [['k' => 0], 0],
    'a numeric string' => [['k' => '5'], null],
    'a float' => [['k' => 5.0], null],
    'a bool' => [['k' => true], null],
    'missing' => [[], null],
    'data that is not an array' => [null, null],
]);

test('number reads an int, a float or a numeric string as it came', function (mixed $data, int|float|string|null $expected) {
    expect(TcgdexPayload::number($data, 'k'))->toBe($expected);
})->with([
    'an int' => [['k' => 0], 0],
    'a float' => [['k' => 1.5], 1.5],
    'a numeric string' => [['k' => '1.5'], '1.5'],
    'another string' => [['k' => 'abc'], null],
    'a bool' => [['k' => true], null],
    'an array' => [['k' => [1]], null],
    'missing' => [[], null],
]);

test('map reads an array and nothing else', function (mixed $data, array $expected) {
    expect(TcgdexPayload::map($data, 'k'))->toBe($expected);
})->with([
    'an object' => [['k' => ['a' => 1]], ['a' => 1]],
    'a list' => [['k' => ['a']], [0 => 'a']],
    'a string' => [['k' => 'x'], []],
    'missing' => [[], []],
    'data that is not an array' => [5, []],
]);

test('timestamp reads an ISO string, and a missing one as null', function () {
    expect(TcgdexPayload::timestamp(['k' => '2026-09-14T17:11:20.936Z'], 'k')?->toIso8601String())->toBe('2026-09-14T17:11:20+00:00')
        ->and(TcgdexPayload::timestamp(['k' => null], 'k'))->toBeNull()
        ->and(TcgdexPayload::timestamp([], 'k'))->toBeNull()
        ->and(TcgdexPayload::timestamp('x', 'k'))->toBeNull();
});

test('timestamp refuses a value that is not a date', function (mixed $value) {
    expect(fn () => TcgdexPayload::timestamp(['k' => $value], 'k'))->toThrow(InvalidArgumentException::class);
})->with(['a word' => ['garbage'], 'a number' => [5], 'an array' => [['x']], 'an empty string' => ['']]);

test('scalar reads any single value', function (mixed $data, int|float|string|bool|null $expected) {
    expect(TcgdexPayload::scalar($data, 'k'))->toBe($expected);
})->with([
    'text' => [['k' => 'x'], 'x'],
    'an int' => [['k' => 70], 70],
    'a bool' => [['k' => false], false],
    'an array' => [['k' => [1]], null],
    'missing' => [[], null],
]);

test('required reads a single value as text', function () {
    expect(TcgdexPayload::required(['k' => 7], 'k'))->toBe('7')
        ->and(TcgdexPayload::required(['k' => '007'], 'k'))->toBe('007');
});

test('required refuses a missing or compound value, naming the field', function (mixed $data) {
    expect(fn () => TcgdexPayload::required($data, 'k'))->toThrow(RuntimeException::class, 'tcgdex sent no "k"');
})->with(['missing' => [[]], 'an array' => [['k' => [1]]], 'not an object' => ['x']]);
