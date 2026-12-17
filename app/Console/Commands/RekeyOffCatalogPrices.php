<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Services\OffCatalogPriceRekey;
use Illuminate\Console\Command;

/**
 * Shows, or with --apply does, what OffCatalogPriceRekey does: moves the
 * TCGplayer prices and links stored under a variant the card does not offer
 * onto the print their product prices. The migration of the same name runs
 * the apply once; this is for looking first, and for any card tcgdex
 * re-labels later.
 */
final class RekeyOffCatalogPrices extends Command
{
    protected $signature = 'catalog:rekey-off-catalog-prices {--apply : Write the changes; without it nothing is changed}';

    protected $description = 'Move TCGplayer prices and links filed under a variant the card does not offer onto the print they price (dry run by default).';

    public function handle(OffCatalogPriceRekey $rekey): int
    {
        $apply = (bool) $this->option('apply');
        $report = $rekey->run($apply);

        $this->line($apply ? 'Applied.' : 'Dry run: nothing was changed. Pass --apply to write.');
        $this->line('Rows moved to their print: '.$report['rows_rekeyed']);
        $this->line('Rows deleted (the print already has one that day): '.$report['rows_deleted']);
        $this->line('Rows left alone (the product does not say which print): '.$report['rows_unresolved']);
        $this->line('Links moved to their print: '.$report['links_rekeyed']);
        $this->line('Links deleted (the print already has one): '.$report['links_deleted']);
        $this->line('Links left alone: '.$report['links_unresolved']);
        $this->line('Week baselines removed: '.$report['baselines_deleted']);

        if ($apply) {
            $this->warn('Now run prices:bump-version, then prices:refresh-week-baselines: this wrote card_price_snapshots outside the price cache.');
        }

        return self::SUCCESS;
    }
}
