<?php

declare(strict_types=1);

/*
 * The app reads these with config()->integer(), which throws on a string, and
 * an environment variable is always a string: each file must cast it.
 */
test('a limit set from the environment reaches the app as an integer', function (string $variable, string $file, string $key) {
    $before = $_SERVER[$variable] ?? null;
    $_SERVER[$variable] = '7';

    try {
        expect(data_get(require config_path("{$file}.php"), $key))->toBe(7);
    } finally {
        if ($before === null) {
            unset($_SERVER[$variable]);
        } else {
            $_SERVER[$variable] = $before;
        }
    }
})->with([
    ['TCGVAULT_VERIFY_RESEND_PER_MINUTE', 'amigotcg', 'verification.resend_per_minute'],
    ['TCGVAULT_VERIFY_RESEND_PER_HOUR', 'amigotcg', 'verification.resend_per_hour'],
    ['TCGVAULT_VERIFY_RESEND_PER_IP_HOUR', 'amigotcg', 'verification.resend_per_ip_hour'],
    ['TCGVAULT_SIGNUP_PER_IP_HOUR', 'amigotcg', 'signup.attempts_per_ip_hour'],
    ['TCGVAULT_FORGOT_PER_IP_HOUR', 'amigotcg', 'signup.forgot_per_ip_hour'],
    ['TCGVAULT_SIGNUP_MIN_FILL_SECONDS', 'amigotcg', 'signup.min_fill_seconds'],
    ['TCGVAULT_PHOTO_REPORTS_PER_IP_HOUR', 'amigotcg', 'moderation.reports_per_ip_hour'],
    ['TCGVAULT_PHOTO_MAX_SIDE_PX', 'amigotcg', 'photos.max_side_px'],
]);
