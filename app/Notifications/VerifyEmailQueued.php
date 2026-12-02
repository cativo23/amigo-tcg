<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The verification email, sent from the queue so a mail provider outage
 * delays the email instead of failing the signup or the profile save. Its
 * content comes from VerifyEmail::toMailUsing in AppServiceProvider.
 */
final class VerifyEmailQueued extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    /** A member who deleted the account before the send needs no email. */
    public bool $deleteWhenMissingModels = true;
}
