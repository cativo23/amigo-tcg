<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function usdOnlyMigration(): object
{
    return require database_path('migrations/2026_12_14_000001_usd_only_card_prices.php');
}

/** The schema as it stood before the migration, with one card to hang rows on. */
function priorSchemaCard(): Card
{
    usdOnlyMigration()->down();

    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);

    return Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
}

function priorSnapshot(Card $card, string $source, string $variant, string $currency): void
{
    DB::table('card_price_snapshots')->insert([
        'card_id' => $card->id, 'source' => $source, 'variant' => $variant, 'captured_on' => '2026-12-01',
        'currency' => $currency, 'market_minor' => 500, 'trend_minor' => 450, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

test('down restores the dropped columns and lifts the source constraint', function () {
    $card = priorSchemaCard();

    expect(Schema::hasColumn('card_price_snapshots', 'currency'))->toBeTrue()
        ->and(Schema::hasColumn('card_price_snapshots', 'trend_minor'))->toBeTrue()
        ->and(Schema::hasColumn('card_price_week_baselines', 'currency'))->toBeTrue();

    priorSnapshot($card, 'cardmarket', 'holofoil', 'EUR');

    expect(DB::table('card_price_snapshots')->value('currency'))->toBe('EUR');
});

test('up keeps tcgplayer and manual snapshots and removes every other source', function () {
    $card = priorSchemaCard();
    priorSnapshot($card, 'cardmarket', 'holofoil', 'EUR');
    priorSnapshot($card, 'cardmarket', 'default', 'EUR');
    priorSnapshot($card, 'tcgplayer', 'holofoil', 'USD');
    priorSnapshot($card, 'manual', 'holofoil:cosmos', 'USD');

    usdOnlyMigration()->up();

    expect(DB::table('card_price_snapshots')->orderBy('source')->pluck('source')->all())->toBe(['manual', 'tcgplayer']);
});

test('up empties the week baselines and re-keys them without currency', function () {
    $card = priorSchemaCard();
    foreach (['EUR', 'USD'] as $currency) {
        DB::table('card_price_week_baselines')->insert([
            'card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'currency' => $currency,
            'anchor_on' => '2026-12-08', 'baseline_id' => 1, 'baseline_on' => '2026-12-01',
            'baseline_origin' => 'tcgdex', 'baseline_minor' => 500,
        ]);
    }

    usdOnlyMigration()->up();

    $primary = collect(Schema::getIndexes('card_price_week_baselines'))->firstWhere('primary', true);
    expect(DB::table('card_price_week_baselines')->count())->toBe(0)
        ->and(Schema::hasColumn('card_price_week_baselines', 'currency'))->toBeFalse()
        ->and($primary['columns'])->toBe(['card_id', 'source', 'variant']);
});

test('up drops the currency and trend columns and adds the constraint and the index', function () {
    priorSchemaCard();

    usdOnlyMigration()->up();

    $indexes = collect(Schema::getIndexes('card_price_snapshots'))->pluck('name');
    expect(Schema::hasColumn('card_price_snapshots', 'currency'))->toBeFalse()
        ->and(Schema::hasColumn('card_price_snapshots', 'trend_minor'))->toBeFalse()
        ->and($indexes)->toContain('card_price_snapshots_source_origin_captured_on')
        ->and(DB::selectOne("select 1 as present from pg_constraint where conname = 'card_price_snapshots_source_check'"))->not->toBeNull();
});
