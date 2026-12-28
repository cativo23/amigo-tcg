<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function numberCard(string $setId, string $tcgdexId, string $localId = '116'): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => $setId], ['name' => $setId]);

    // A savepoint, so a rejected insert doesn't abort the test's transaction.
    return DB::transaction(fn () => Card::create(['tcgdex_id' => $tcgdexId, 'set_id' => $set->id, 'local_id' => $localId, 'name' => $tcgdexId]));
}

function numberMigration(): object
{
    return require database_path('migrations/2026_12_28_000003_add_unique_number_to_cards_table.php');
}

test('the database rejects two cards with the same number in a set, and accepts it in another set', function () {
    numberCard('me05', 'me05-116');
    numberCard('me04', 'me04-116');

    expect(fn () => numberCard('me05', 'me05-116b'))->toThrow(QueryException::class, 'cards_set_id_local_id_unique')
        ->and(Card::count())->toBe(2);
});

test('the unique number replaces the plain index', function () {
    expect(DB::table('pg_indexes')->where('indexname', 'cards_set_id_local_id_unique')->exists())->toBeTrue()
        ->and(DB::table('pg_indexes')->where('indexname', 'cards_set_id_local_id_index')->exists())->toBeFalse();
});

test('the number migration names the cards it cannot constrain', function () {
    $migration = numberMigration();
    $migration->down();
    numberCard('me05', 'me05-116');
    numberCard('me05', 'me05-116b');

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'me05 116 (me05-116, me05-116b)');
});
