<?php

declare(strict_types=1);

use App\Modules\Catalog\Services\OffCatalogPriceRekey;
use Illuminate\Database\Migrations\Migration;

/**
 * Moves the TCGplayer prices and links stored under a variant the card does
 * not offer onto the print their product prices (see OffCatalogPriceRekey):
 * the 30th stamped normals tcgdex priced as "holofoil", and the mep stamped
 * holo promos it priced as "normal". Rows the print already has for the same
 * day, and links it already has, make the stray one a delete.
 *
 * Writes card_price_snapshots outside the price cache: after migrating, run
 * prices:bump-version and then prices:refresh-week-baselines.
 *
 * down() does nothing: the stray rows duplicated a value the print already
 * had, and the moved ones keep the subtype they came from in raw.subType.
 * Take a backup before migrating; the deletes cannot be undone from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(OffCatalogPriceRekey::class)->run(apply: true);
    }

    public function down(): void {}
};
