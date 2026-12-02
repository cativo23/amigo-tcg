<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The password reset email, sent from the queue. Mailing inside the
 * request made a known address answer measurably slower than an unknown
 * one, which told anyone timing the form which addresses have accounts.
 * Its content comes from ResetPassword::toMailUsing in AppServiceProvider.
 */
final class ResetPasswordQueued extends ResetPassword implements ShouldQueue
{
    use Queueable;

    /** A member who deleted the account before the send needs no email. */
    public bool $deleteWhenMissingModels = true;
}
