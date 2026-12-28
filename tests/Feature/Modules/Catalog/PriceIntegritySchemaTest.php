<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function integrityCard(string $tcgdexId = 'me05-116'): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'me05'], ['name' => 'Pitch Black']);

    return Card::create(['tcgdex_id' => $tcgdexId, 'set_id' => $set->id, 'local_id' => explode('-', $tcgdexId)[1], 'name' => $tcgdexId]);
}

/** @param  array<string, mixed>  $overrides */
function integrityLink(Card $card, array $overrides = []): void
{
    // A savepoint, so a rejected insert doesn't abort the test's transaction.
    DB::transaction(fn () => DB::table('card_tcgplayer_links')->insert($overrides + [
        'card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 704873, 'sub_type' => 'Holofoil',
        'group_id' => 24688, 'method' => 'admin', 'created_at' => now(), 'updated_at' => now(),
    ]));
}

function integrityConstraint(string $name): ?object
{
    return DB::selectOne('SELECT convalidated FROM pg_constraint WHERE conname = ?', [$name]);
}

function integrityLinksMigration(): object
{
    return require database_path('migrations/2026_12_28_000001_add_integrity_constraints_to_card_tcgplayer_links_table.php');
}

test('the database rejects a link method outside the four and accepts each of them', function () {
    $card = integrityCard();

    foreach (['tcgdex-thirdparty', 'tcgdex-price', 'admin', 'tcgcsv-identity'] as $i => $method) {
        integrityLink($card, ['variant' => "v{$i}", 'product_id' => $i + 1, 'method' => $method]);
    }

    expect(fn () => integrityLink($card, ['method' => 'something-else']))
        ->toThrow(QueryException::class, 'card_tcgplayer_links_method_check')
        ->and(DB::table('card_tcgplayer_links')->count())->toBe(4);
});

test('the database rejects a second link on a product and subtype, and accepts the product on another subtype', function () {
    integrityLink(integrityCard());
    $other = integrityCard('me05-117');

    integrityLink($other, ['variant' => 'reverse-holofoil', 'sub_type' => 'Reverse Holofoil']);

    expect(fn () => integrityLink($other))
        ->toThrow(QueryException::class, 'card_tcgplayer_links_product_id_sub_type_unique');
});

test('the database rejects a link without a group', function () {
    expect(fn () => integrityLink(integrityCard(), ['group_id' => null]))
        ->toThrow(QueryException::class, 'group_id');
});

test('variant keys like default and 1st-edition-holofoil are still accepted', function () {
    $card = integrityCard();

    integrityLink($card, ['variant' => 'default', 'product_id' => 1]);
    integrityLink($card, ['variant' => '1st-edition-holofoil', 'product_id' => 2]);

    expect(DB::table('card_tcgplayer_links')->count())->toBe(2);
});

test('the link constraints are validated, and the unique pair replaces the plain index', function () {
    expect(integrityConstraint('card_tcgplayer_links_method_check')?->convalidated)->toBeTrue()
        ->and(integrityConstraint('card_tcgplayer_links_product_id_sub_type_unique')?->convalidated)->toBeTrue()
        ->and(DB::table('pg_indexes')->where('indexname', 'card_tcgplayer_links_product_id_sub_type_index')->exists())->toBeFalse();
});

test('the links migration names the rows it cannot constrain', function () {
    $migration = integrityLinksMigration();
    $migration->down();
    $card = integrityCard();
    integrityLink($card);
    integrityLink($card, ['variant' => 'normal']);
    integrityLink($card, ['variant' => 'reverse-holofoil', 'product_id' => 2, 'method' => 'x', 'group_id' => null]);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, '704873 Holofoil')
        ->and(fn () => $migration->up())->toThrow(RuntimeException::class, 'me05-116 reverse-holofoil');
});

function integrityOriginMigration(): object
{
    return require database_path('migrations/2026_12_28_000002_add_origin_check_to_card_price_snapshots_table.php');
}

function integritySnapshot(Card $card, string $origin, string $variant): void
{
    DB::transaction(fn () => DB::table('card_price_snapshots')->insert([
        'card_id' => $card->id, 'source' => 'tcgplayer', 'origin' => $origin, 'variant' => $variant,
        'captured_on' => today(), 'created_at' => now(), 'updated_at' => now(),
    ]));
}

test('the database rejects a price origin outside tcgdex, tcgcsv and hand', function () {
    $card = integrityCard();

    foreach (['tcgdex', 'tcgcsv', 'hand'] as $origin) {
        integritySnapshot($card, $origin, $origin);
    }

    expect(fn () => integritySnapshot($card, 'x', 'x'))->toThrow(QueryException::class, 'card_price_snapshots_origin_check');
});

test('the origin check is validated and its migration can run again', function () {
    $migration = integrityOriginMigration();
    $migration->up();
    $migration->up();

    expect(integrityConstraint('card_price_snapshots_origin_check')?->convalidated)->toBeTrue()
        ->and($migration->withinTransaction)->toBeFalse();
});

test('the origin migration names the rows it cannot constrain', function () {
    $migration = integrityOriginMigration();
    $migration->down();
    integritySnapshot(integrityCard(), 'x', 'holofoil');

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'me05-116 holofoil');
});
