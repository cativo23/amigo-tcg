<?php

use App\Jobs\SyncTcgcsvPricesJob;
use App\Models\ModerationAction;
use App\Modules\Collection\Models\PhotoReport;
use App\Modules\Invites\Models\Invite;
use App\Support\DiscordAlerter;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// onFailure() only catches the dispatch command itself erroring out (an
// OOM kill, an exception) — it says nothing about whether the jobs it
// dispatched actually ran. catalog:check-pricing-freshness below is the
// one that catches a silent stall of the kind that went unnoticed for
// 30 hours on 2026-09-24/25.
Schedule::command('catalog:refresh-prices')
    ->daily()
    ->onFailure(fn () => app(DiscordAlerter::class)->send(
        '⚠️ '.config('brand.name').': catalog:refresh-prices itself errored — the daily pricing sync did not even dispatch.'
    ));

// Runs 4 hours after the dispatch above, well past how long a normal
// day's worth of jobs takes to drain — see CheckPricingFreshness's own
// docblock for the staleness threshold and why it exists.
Schedule::command('catalog:check-pricing-freshness')->dailyAt('04:00');

// Every price write refreshes its cards' week baselines (see WeekBaselines). This
// full rebuild runs once the daily sync's jobs have had their retry window, and
// heals any card a write path missed; a missed card shows no 7-day move until then.
Schedule::command('prices:refresh-week-baselines')
    ->dailyAt('04:15')
    ->withoutOverlapping(30)
    ->onFailure(fn () => app(DiscordAlerter::class)->send(
        '⚠️ '.config('brand.name').': prices:refresh-week-baselines errored — 7-day moves are not being healed.'
    ));

// tcgcsv rebuilds around 20:00 UTC; its TCGplayer prices are compared with
// tcgdex's and, in fill mode, written for the prints tcgdex doesn't price.
Schedule::job(new SyncTcgcsvPricesJob)->dailyAt('20:30');

// After the tcgcsv run above has linked and priced what it could: names what
// is still unlinked or priced from a stale feed, so it is not found by a
// collector seeing a missing or stale price. See ReportPriceCoverage.
Schedule::command('catalog:report-price-coverage')->dailyAt('21:45');

// The Activity value chart's cache is keyed on the day and on what each public
// collection holds, so price writes don't rebuild it; the day's key changes at
// midnight UTC, and a holdings change queues a warm of its own. This hourly run
// fills what is still missing (the new day's key above all, but also changes
// the holdings observers cannot see), so a visitor rarely pays a rebuild of many
// seconds. One queued job per public user (the scheduler container is too small
// to compute them itself). The lock expires in 50 minutes, so a container
// stopped mid-run cannot hold it for the default day.
Schedule::command('gallery:warm-value-series')
    ->hourly()
    ->withoutOverlapping(50)
    ->onFailure(fn () => app(DiscordAlerter::class)->send(
        '⚠️ '.config('brand.name').': gallery:warm-value-series itself errored — the Activity charts are not being warmed.'
    ));

// The `backup` container writes its nightly dump at 03:00 UTC (see
// docker/prod/backup/backup.sh); this runs three hours later so a slow night
// still has room to finish.
Schedule::command('backups:check-freshness')->dailyAt('06:00');

// After the 20:30 tcgcsv run has stored its fallback prices and before the
// 00:00 price sync reads them: the one moment a missing one means eviction.
Schedule::command('redis:check-memory')
    ->dailyAt('23:50')
    ->onFailure(fn () => app(DiscordAlerter::class)->send(
        '⚠️ '.config('brand.name').': redis:check-memory itself errored — Redis memory and evictions are not being watched.'
    ));

// Report only: it never rebuilds the deck index. A failure means tcgdex has a
// set the index has not seen (or tcgdex could not be reached); run
// decks:check-index by hand to see which, then rebuild on a dev machine.
Schedule::command('decks:check-index')
    ->dailyAt('06:30')
    ->onFailure(fn () => app(DiscordAlerter::class)->send(
        '⚠️ '.config('brand.name').': decks:check-index failed — tcgdex has a set the deck index has not seen, or could not be reached. Run it by hand to see which.'
    ));

// Telescope's storage driver is `database` with no retention of its own —
// the table grows until the disk does not. 48h matches this project's
// other short-lived operational data (Horizon's failed-job retention).
Schedule::command('telescope:prune --hours=48')->daily();

// Reset tokens expire after an hour but stay in the table until cleared.
Schedule::command('auth:clear-resets')->daily();

// model:prune only discovers models under app/Models, so module models
// are listed here.
Schedule::command('model:prune', ['--model' => [Invite::class, ModerationAction::class, PhotoReport::class]])->daily();
