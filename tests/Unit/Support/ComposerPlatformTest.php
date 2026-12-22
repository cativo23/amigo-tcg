<?php

declare(strict_types=1);

test('composer.json requires the php the locked packages need', function () {
    $json = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $lock = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);

    expect($json['require']['php'])->toBe('^8.4')
        ->and($lock['platform']['php'])->toBe($json['require']['php']);
});
