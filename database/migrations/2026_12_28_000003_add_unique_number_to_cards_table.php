<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A set has one card per number. The unique constraint replaces the plain
 * index on the same columns, so reads by set and number keep their plan.
 * Numbers are compared as stored: zero padding and case count.
 *
 * up() first names stored cards sharing a number, and changes nothing when
 * there are any.
 *
 * Runs inside the migration's transaction, so SET LOCAL scopes the lock
 * timeout to it: the ALTERs give up after 5 seconds instead of queueing
 * behind a long read and blocking every other query on the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        $this->assertExistingRowsFit();

        DB::statement('ALTER TABLE cards ADD CONSTRAINT cards_set_id_local_id_unique UNIQUE (set_id, local_id)');
        DB::statement('DROP INDEX cards_set_id_local_id_index');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        DB::statement('CREATE INDEX cards_set_id_local_id_index ON cards (set_id, local_id)');
        DB::statement('ALTER TABLE cards DROP CONSTRAINT cards_set_id_local_id_unique');
    }

    private function assertExistingRowsFit(): void
    {
        $duplicates = DB::select(<<<'SQL'
            SELECT s.tcgdex_id || ' ' || c.local_id || ' (' || string_agg(c.tcgdex_id, ', ' ORDER BY c.id) || ')' AS row
            FROM cards c JOIN sets s ON s.id = c.set_id
            GROUP BY s.tcgdex_id, c.set_id, c.local_id
            HAVING count(*) > 1
            ORDER BY s.tcgdex_id, c.local_id
            SQL);

        if ($duplicates !== []) {
            throw new RuntimeException('cards has numbers held by more than one card of a set; fix them and migrate again: '.implode('; ', array_column($duplicates, 'row')).'.');
        }
    }
};
