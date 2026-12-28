<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What the database guarantees about a TCGplayer link: its method is one the
 * app knows, one product and subtype prices one print, and it names its
 * group. The unique constraint replaces the plain index on the same columns.
 *
 * up() first names any stored row that breaks one of these, and changes
 * nothing when there is one.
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

        DB::statement("ALTER TABLE card_tcgplayer_links ADD CONSTRAINT card_tcgplayer_links_method_check CHECK (method IN ('tcgdex-thirdparty', 'tcgdex-price', 'admin', 'tcgcsv-identity'))");
        DB::statement('ALTER TABLE card_tcgplayer_links ALTER COLUMN group_id SET NOT NULL');
        DB::statement('ALTER TABLE card_tcgplayer_links ADD CONSTRAINT card_tcgplayer_links_product_id_sub_type_unique UNIQUE (product_id, sub_type)');
        DB::statement('DROP INDEX card_tcgplayer_links_product_id_sub_type_index');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        DB::statement('CREATE INDEX card_tcgplayer_links_product_id_sub_type_index ON card_tcgplayer_links (product_id, sub_type)');
        DB::statement('ALTER TABLE card_tcgplayer_links DROP CONSTRAINT card_tcgplayer_links_product_id_sub_type_unique');
        DB::statement('ALTER TABLE card_tcgplayer_links ALTER COLUMN group_id DROP NOT NULL');
        DB::statement('ALTER TABLE card_tcgplayer_links DROP CONSTRAINT card_tcgplayer_links_method_check');
    }

    private function assertExistingRowsFit(): void
    {
        $bad = DB::select(<<<'SQL'
            SELECT c.tcgdex_id || ' ' || l.variant AS row
            FROM card_tcgplayer_links l JOIN cards c ON c.id = l.card_id
            WHERE l.group_id IS NULL OR l.method NOT IN ('tcgdex-thirdparty', 'tcgdex-price', 'admin', 'tcgcsv-identity')
            ORDER BY l.id
            SQL);

        $duplicates = DB::select(<<<'SQL'
            SELECT l.product_id || ' ' || l.sub_type || ' (' || string_agg(c.tcgdex_id || ' ' || l.variant, ', ' ORDER BY l.id) || ')' AS row
            FROM card_tcgplayer_links l JOIN cards c ON c.id = l.card_id
            GROUP BY l.product_id, l.sub_type
            HAVING count(*) > 1
            SQL);

        if ($bad === [] && $duplicates === []) {
            return;
        }

        throw new RuntimeException(implode(' ', array_filter([
            'card_tcgplayer_links has rows the constraints reject; fix them and migrate again.',
            $bad === [] ? null : 'Unknown method or no group: '.implode('; ', array_column($bad, 'row')).'.',
            $duplicates === [] ? null : 'Shared product and subtype: '.implode('; ', array_column($duplicates, 'row')).'.',
        ])));
    }
};
