<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prices are TCGplayer's, in US dollars, or entered by hand in the same unit.
 *
 * up() deletes every snapshot whose source is neither 'tcgplayer' nor
 * 'manual' (the Cardmarket euro rows), empties the week baselines (a read
 * model rebuilt by prices:refresh-week-baselines), drops the now-meaningless
 * currency and trend_minor columns, re-keys the baselines by
 * (card_id, source, variant), and adds a CHECK so a euro source can never be
 * written again. The index serving the per-feed newest-day read is built last,
 * over the rows that remain.
 *
 * Runs inside the migration's transaction, so SET LOCAL scopes the lock
 * timeout to it: the ALTERs give up after 5 seconds instead of queueing
 * behind a long read and blocking every other query on the table.
 *
 * down() restores the columns (currency char(3) default 'USD', trend_minor
 * null), drops the CHECK and the index, and restores the baselines key. It
 * cannot restore the deleted rows, and the restored currency is 'USD' for
 * every row left.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        DB::statement('TRUNCATE card_price_week_baselines');
        DB::statement("DELETE FROM card_price_snapshots WHERE source NOT IN ('tcgplayer', 'manual')");

        DB::statement('ALTER TABLE card_price_snapshots DROP COLUMN trend_minor, DROP COLUMN currency');

        DB::statement('ALTER TABLE card_price_week_baselines DROP CONSTRAINT card_price_week_baselines_pkey');
        DB::statement('ALTER TABLE card_price_week_baselines DROP COLUMN currency');
        DB::statement('ALTER TABLE card_price_week_baselines ADD PRIMARY KEY (card_id, source, variant)');

        DB::statement("ALTER TABLE card_price_snapshots ADD CONSTRAINT card_price_snapshots_source_check CHECK (source IN ('tcgplayer', 'manual'))");

        DB::statement('CREATE INDEX card_price_snapshots_source_origin_captured_on ON card_price_snapshots (source, origin, captured_on)');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        DB::statement('DROP INDEX card_price_snapshots_source_origin_captured_on');
        DB::statement('ALTER TABLE card_price_snapshots DROP CONSTRAINT card_price_snapshots_source_check');

        DB::statement("ALTER TABLE card_price_snapshots ADD COLUMN currency char(3) NOT NULL DEFAULT 'USD'");
        DB::statement('ALTER TABLE card_price_snapshots ADD COLUMN trend_minor bigint NULL');

        DB::statement('ALTER TABLE card_price_week_baselines DROP CONSTRAINT card_price_week_baselines_pkey');
        DB::statement("ALTER TABLE card_price_week_baselines ADD COLUMN currency char(3) NOT NULL DEFAULT 'USD'");
        DB::statement('ALTER TABLE card_price_week_baselines ADD PRIMARY KEY (card_id, source, variant, currency)');
    }
};
