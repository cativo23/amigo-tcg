<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Support\DiscordAlerter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends a Discord alert from the queue, for alerts raised inside a
 * visitor's request: the webhook call then never adds to that request's
 * time. DiscordAlerter logs a failed send and never throws.
 */
final class SendDiscordAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly string $message) {}

    public function handle(DiscordAlerter $alerter): void
    {
        $alerter->send($this->message);
    }
}
