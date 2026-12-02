<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Sends the verification email again within limits: per member per minute
 * and per hour, and per IP address per hour, so neither one account nor one
 * address can use the app to flood an inbox. Every send counts.
 */
final class VerificationResendLimiter
{
    /**
     * @throws ValidationException under the `resend` key when a limit is reached
     */
    public function send(User $user, string $ip): void
    {
        $limits = [
            'verify-resend:minute:'.$user->id => [(int) config('amigotcg.verification.resend_per_minute'), 60],
            'verify-resend:hour:'.$user->id => [(int) config('amigotcg.verification.resend_per_hour'), 3600],
            'verify-resend:ip:'.$ip => [(int) config('amigotcg.verification.resend_per_ip_hour'), 3600],
        ];

        foreach ($limits as $key => [$max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

                throw ValidationException::withMessages([
                    'resend' => trans_choice('Too many emails sent. Try again in :count minute.|Too many emails sent. Try again in :count minutes.', $minutes),
                ]);
            }
        }

        foreach ($limits as $key => [, $decay]) {
            RateLimiter::hit($key, $decay);
        }

        $user->sendEmailVerificationNotification();
    }
}
