<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Limits verification emails, whether resent or caused by an email change:
 * per member per minute and per hour, and per IP address per hour, so
 * neither one account nor one address can use the app to flood inboxes.
 * Every attempt counts, refused ones included. Each counter is incremented
 * before it is compared, which the cache store does atomically, so parallel
 * requests cannot slip past a limit together.
 */
final class VerificationResendLimiter
{
    /**
     * Counts one email against every limit.
     *
     * @throws ValidationException under $errorKey when any limit is over, with the longest wait
     */
    public function consume(User $user, string $ip, string $errorKey = 'resend'): void
    {
        $limits = [
            'verify-resend:minute:'.$user->id => [config()->integer('amigotcg.verification.resend_per_minute'), 60],
            'verify-resend:hour:'.$user->id => [config()->integer('amigotcg.verification.resend_per_hour'), 3600],
            'verify-resend:ip:'.$ip => [config()->integer('amigotcg.verification.resend_per_ip_hour'), 3600],
        ];

        $waitSeconds = 0;

        foreach ($limits as $key => [$max, $decay]) {
            if (RateLimiter::hit($key, $decay) > $max) {
                $waitSeconds = max($waitSeconds, RateLimiter::availableIn($key));
            }
        }

        if ($waitSeconds > 0) {
            $minutes = max(1, (int) ceil($waitSeconds / 60));

            throw ValidationException::withMessages([
                $errorKey => trans_choice('Too many emails sent. Try again in :count minute.|Too many emails sent. Try again in :count minutes.', $minutes),
            ]);
        }
    }

    /**
     * @throws ValidationException under `resend` when a limit is reached
     */
    public function send(User $user, string $ip): void
    {
        $this->consume($user, $ip);

        $user->sendEmailVerificationNotification();
    }
}
