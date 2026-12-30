<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Captcha\CaptchaVerifier;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * The checks an open signup passes before its fields are even validated:
 * a per-IP attempt limit (every attempt counts, valid or not), a hidden
 * field only scripts fill, a minimum time to fill the form, and the
 * challenge. The hidden-field and timing refusals share one neutral message
 * so a script learns nothing about which check caught it. Nothing here
 * locks an account.
 */
final class SignupGuard
{
    public function __construct(private readonly CaptchaVerifier $captcha) {}

    /**
     * @throws ValidationException under `form` or `captcha`
     */
    public function check(string $ip, string $honeypot, int $formStartedAt, ?string $captchaToken): void
    {
        $key = 'signup:ip:'.$ip;

        // Counted before compared, which the cache store does atomically, so
        // parallel requests cannot pass the limit together.
        if (RateLimiter::hit($key, 3600) > config()->integer('amigotcg.signup.attempts_per_ip_hour')) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

            throw ValidationException::withMessages([
                'form' => trans_choice('Too many signup attempts from this network. Try again in :count minute.|Too many signup attempts from this network. Try again in :count minutes.', $minutes),
            ]);
        }

        $tooFast = now()->getTimestamp() - $formStartedAt < config()->integer('amigotcg.signup.min_fill_seconds');

        if ($honeypot !== '' || $tooFast) {
            throw ValidationException::withMessages([
                'form' => 'We couldn’t create the account. Please check the form and try again.',
            ]);
        }

        if (! $this->captcha->verify($captchaToken, $ip)) {
            throw ValidationException::withMessages([
                'captcha' => 'The check that you’re a person didn’t pass. Please complete it and try again.',
            ]);
        }
    }
}
