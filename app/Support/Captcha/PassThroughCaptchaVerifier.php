<?php

declare(strict_types=1);

namespace App\Support\Captcha;

/**
 * Used when no challenge secret is configured (local, tests, CI): the form
 * shows no widget and every signup passes this check.
 */
final class PassThroughCaptchaVerifier implements CaptchaVerifier
{
    public function verify(?string $token, string $ip): bool
    {
        return true;
    }
}
