<?php

declare(strict_types=1);

test('a total renders as one dollar amount', function () {
    $view = $this->blade('<x-value-totals :total="$total" />', ['total' => 38936]);

    $view->assertSee('$389.36');
    $view->assertDontSee('+');
});

test('no total at all falls back to the empty label', function () {
    $view = $this->blade('<x-value-totals :total="$total" empty="No prices yet" />', ['total' => null]);

    $view->assertSee('No prices yet');
});

test('a total of zero falls back to the empty label too', function () {
    $view = $this->blade('<x-value-totals :total="$total" empty="No prices yet" />', ['total' => 0]);

    $view->assertSee('No prices yet');
});
