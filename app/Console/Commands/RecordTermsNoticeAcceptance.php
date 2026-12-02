<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Records acceptance by notice for members who joined before the terms in
 * force took effect: they were emailed the change and kept using the
 * service, which the terms count as acceptance. Members who already
 * accepted (at signup or by an earlier run) are left as they are, so the
 * command can run any number of times. Prints counts only, never names.
 */
final class RecordTermsNoticeAcceptance extends Command
{
    protected $signature = 'terms:record-notice-acceptance {--dry-run : Report how many members would be changed, without writing}';

    protected $description = 'Record acceptance by notice of the terms in force for members with no recorded acceptance.';

    public function handle(): int
    {
        $configured = config('amigotcg.terms.effective_at');

        if (! is_string($configured) || $configured === '') {
            $this->error('No effective date is set in amigotcg.terms.effective_at.');

            return self::FAILURE;
        }

        $effectiveAt = Carbon::parse($configured)->startOfDay();

        if (now()->lt($effectiveAt)) {
            $this->error("These terms take effect on {$effectiveAt->toDateString()}; run this on or after that day.");

            return self::FAILURE;
        }

        $pending = User::query()
            ->whereNull('terms_version')
            ->where('created_at', '<', $effectiveAt);

        if ($this->option('dry-run')) {
            $this->info("Members who would be recorded as accepting by notice: {$pending->count()}");

            return self::SUCCESS;
        }

        $changed = $pending->update([
            'terms_version' => config('amigotcg.terms.version'),
            'terms_accepted_at' => $effectiveAt,
            'terms_accepted_via' => 'notice',
        ]);

        $this->info("Members recorded as accepting by notice: {$changed}");

        return self::SUCCESS;
    }
}
