<?php

declare(strict_types=1);

namespace App\Support\Captcha;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cloudflare Turnstile's server-side check. A token is single-use, valid for
 * five minutes and at most 2048 characters. Only a JSON `success` that is
 * exactly true passes; an error status, a timeout or an unreadable answer
 * is a refusal, so an outage blocks signup rather than opening it.
 */
final class TurnstileVerifier implements CaptchaVerifier
{
    private const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private const MAX_TOKEN_LENGTH = 2048;

    public function __construct(
        #[\SensitiveParameter] private readonly string $secret,
    ) {}

    public function verify(?string $token, string $ip): bool
    {
        if ($token === null || $token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post(self::ENDPOINT, [
                    'secret' => $this->secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ]);
        } catch (Throwable) {
            return false;
        }

        if (! $response->successful()) {
            return false;
        }

        $body = $response->json();

        return is_array($body) && ($body['success'] ?? null) === true;
    }
}
