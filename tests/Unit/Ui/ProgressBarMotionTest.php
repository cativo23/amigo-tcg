<?php

it('moves the progress bar with a transform, never its width', function (string $view) {
    $root = dirname(__DIR__, 3);
    $markup = file_get_contents("$root/resources/views/$view");
    $css = file_get_contents("$root/resources/css/app.css");
    preg_match('/^\.nw-bar i \{.*\}$/m', $css, $rule);

    expect($markup)->toContain('transform: translateX({{ $pct - 100 }}%)')
        ->and($rule[0])->toContain('transition: transform')->not->toContain('transition: width');
})->with(['components/set-card.blade.php', 'livewire/admin/set-grid.blade.php']);
