<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A price comes from tcgdex, from tcgcsv or from a person; the database
 * rejects any other origin.
 *
 * The table holds the whole price history, so the CHECK is added NOT VALID
 * and validated as a second statement: adding it takes its exclusive lock
 * without reading the rows, and validating reads them under a lock that
 * lets prices keep being written. That needs each statement to commit on its
 * own, so this runs outside a transaction and up() can be run again after a
 * failure part way. The lock timeout is the session's, and is reset.
 *
 * up() first names stored rows with another origin, and changes nothing
 * when there is one.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->assertExistingRowsFit();

        DB::statement("SET lock_timeout = '5s'");

        try {
            if (DB::selectOne("SELECT 1 AS found FROM pg_constraint WHERE conname = 'card_price_snapshots_origin_check' AND conrelid = 'card_price_snapshots'::regclass") === null) {
                DB::statement("ALTER TABLE card_price_snapshots ADD CONSTRAINT card_price_snapshots_origin_check CHECK (origin IN ('tcgdex', 'tcgcsv', 'hand')) NOT VALID");
            }

            DB::statement('ALTER TABLE card_price_snapshots VALIDATE CONSTRAINT card_price_snapshots_origin_check');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        DB::statement("SET lock_timeout = '5s'");

        try {
            DB::statement('ALTER TABLE card_price_snapshots DROP CONSTRAINT IF EXISTS card_price_snapshots_origin_check');
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    private function assertExistingRowsFit(): void
    {
        $bad = DB::select(<<<'SQL'
            SELECT c.tcgdex_id || ' ' || s.variant || ' ' || s.captured_on || ' (' || s.origin || ')' AS row
            FROM card_price_snapshots s JOIN cards c ON c.id = s.card_id
            WHERE s.origin NOT IN ('tcgdex', 'tcgcsv', 'hand')
            ORDER BY s.id
            LIMIT 20
            SQL);

        if ($bad !== []) {
            throw new RuntimeException('card_price_snapshots has rows with an unknown origin; fix them and migrate again (first 20): '.implode('; ', array_column($bad, 'row')).'.');
        }
    }
};
