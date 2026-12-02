<?php

declare(strict_types=1);

namespace App\Support\Captcha;

/**
 * Checks the token a signup form's challenge widget produced. Implementations
 * fail closed: anything other than a clear pass is false.
 */
interface CaptchaVerifier
{
    public function verify(?string $token, string $ip): bool;
}
