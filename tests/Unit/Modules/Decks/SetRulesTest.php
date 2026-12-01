<?php

declare(strict_types=1);

use App\Modules\Decks\Index\SetRules;

test('the committed set rules load and every rule has a legal-from date', function () {
    $rules = SetRules::load(__DIR__.'/../../../../database/data/decks/set-rules.json');

    expect($rules)->not->toBeEmpty()
        ->and($rules['me06']['legalFrom'])->toBe('2026-11-20');
    foreach ($rules as $rule) {
        expect($rule['legalFrom'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
    }
});

test('a rule without a legal-from date is rejected naming the set', function () {
    $file = sys_get_temp_dir().'/set-rules-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($file, '{"zz99":{"note":"no date"}}');

    expect(fn () => SetRules::load($file))->toThrow(RuntimeException::class, 'zz99');
    unlink($file);
});

test('a missing rules file is an error, not an empty rule set', function () {
    expect(fn () => SetRules::load('/nonexistent/set-rules.json'))->toThrow(RuntimeException::class, 'not found');
});

test('a legal-from date with a trailing newline is rejected', function () {
    $file = sys_get_temp_dir().'/set-rules-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($file, json_encode(['zz99' => ['legalFrom' => "2026-11-20\n"]]));

    expect(fn () => SetRules::load($file))->toThrow(RuntimeException::class, 'zz99');
    unlink($file);
});
