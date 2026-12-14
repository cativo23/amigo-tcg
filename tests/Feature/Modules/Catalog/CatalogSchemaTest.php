<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('a set can have many cards, and a card belongs to a set', function () {
    $set = Set::create([
        'tcgdex_id' => 'me05',
        'name' => 'Pitch Black',
        'series' => 'Mega Evolution',
        'card_count' => 84,
    ]);

    $card = Card::create([
        'tcgdex_id' => 'me05-116',
        'set_id' => $set->id,
        'local_id' => '116',
        'name' => 'Mega Darkrai ex',
        'rarity' => 'Special Illustration Rare',
    ]);

    expect($set->cards)->toHaveCount(1);
    expect($card->set->tcgdex_id)->toBe('me05');
});

test('a card can have many price snapshots, unique per source+variant+day', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create([
        'tcgdex_id' => 'me05-116',
        'set_id' => $set->id,
        'local_id' => '116',
        'name' => 'Mega Darkrai ex',
    ]);

    CardPriceSnapshot::create([
        'card_id' => $card->id,
        'source' => 'tcgplayer',
        'variant' => 'holofoil',
        'captured_on' => '2026-09-14',
        'currency' => 'USD',
        'market_minor' => 19524,
    ]);

    expect($card->priceSnapshots)->toHaveCount(1);
    expect($card->priceSnapshots->first()->market_minor)->toBe(19524);
});

test('duplicate snapshot for the same card+source+variant+day is rejected', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create([
        'tcgdex_id' => 'me05-116',
        'set_id' => $set->id,
        'local_id' => '116',
        'name' => 'Mega Darkrai ex',
    ]);

    CardPriceSnapshot::create([
        'card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil',
        'captured_on' => '2026-09-14', 'currency' => 'USD', 'market_minor' => 19524,
    ]);

    expect(fn () => CardPriceSnapshot::create([
        'card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil',
        'captured_on' => '2026-09-14', 'currency' => 'USD', 'market_minor' => 20000,
    ]))->toThrow(QueryException::class);
});

test('price snapshots carry no currency and no trend column', function () {
    expect(Schema::hasColumn('card_price_snapshots', 'currency'))->toBeFalse()
        ->and(Schema::hasColumn('card_price_snapshots', 'trend_minor'))->toBeFalse();
});

test('week baselines carry no currency and are keyed by card, source and variant', function () {
    $primary = collect(Schema::getIndexes('card_price_week_baselines'))->firstWhere('primary', true);

    expect(Schema::hasColumn('card_price_week_baselines', 'currency'))->toBeFalse()
        ->and($primary['columns'])->toBe(['card_id', 'source', 'variant']);
});

test('a price snapshot from any source but tcgplayer or manual is rejected by the schema', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    $row = fn (string $source) => [
        'card_id' => $card->id, 'source' => $source, 'variant' => 'holofoil', 'captured_on' => '2026-09-14',
        'market_minor' => 100, 'created_at' => now(), 'updated_at' => now(),
    ];

    DB::table('card_price_snapshots')->insert($row('tcgplayer'));
    DB::table('card_price_snapshots')->insert($row('manual'));

    expect(fn () => DB::table('card_price_snapshots')->insert($row('cardmarket')))
        ->toThrow(QueryException::class, 'card_price_snapshots_source_check');
});

test('price snapshots are indexed by source, origin and capture day', function () {
    $index = collect(Schema::getIndexes('card_price_snapshots'))->firstWhere('name', 'card_price_snapshots_source_origin_captured_on');

    expect($index)->not->toBeNull()
        ->and($index['columns'])->toBe(['source', 'origin', 'captured_on']);
});
