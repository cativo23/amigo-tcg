<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Captcha\CaptchaVerifier;

/**
 * A captcha check with a fixed answer that records what it was asked.
 */
final class FakeCaptchaVerifier implements CaptchaVerifier
{
    /** @var list<array{?string, string}> */
    public array $calls = [];

    public function __construct(private readonly bool $pass) {}

    public function verify(?string $token, string $ip): bool
    {
        $this->calls[] = [$token, $ip];

        return $this->pass;
    }
}
