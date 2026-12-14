<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Services\PublicCollection;
use App\Modules\Collection\Services\Valuation;

test('totals are multiplied by owned quantity, and a card priced only by Cardmarket adds nothing', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);

    $usd = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    $eur = Card::create(['tcgdex_id' => 'me05-003', 'set_id' => $set->id, 'local_id' => '003', 'name' => 'Fomantis']);
    $unpriced = Card::create(['tcgdex_id' => 'me05-004', 'set_id' => $set->id, 'local_id' => '004', 'name' => 'Lurantis']);

    CardPriceSnapshot::create(['card_id' => $eur->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 900]);
    CardPriceSnapshot::create(['card_id' => $usd->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1000]);

    // two copies of the USD card across two rows (NM ×2, LP ×1) → 3 × $10.00
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $usd->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 2]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $usd->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'LP', 'quantity' => 1]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $eur->id, 'card_tcgdex_id' => 'me05-003', 'condition' => 'NM', 'quantity' => 1]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $unpriced->id, 'card_tcgdex_id' => 'me05-004', 'condition' => 'NM', 'quantity' => 1]);

    $cards = (new DecidingPriceRows)->loadOnto(PublicCollection::for($user)->cardsInIdOrder()->get());

    $valuation = new Valuation;

    expect($valuation->total($cards))->toBe(3000)
        ->and($valuation->totalAndPriced($cards))->toBe(['total' => 3000, 'priced' => 1]);
});

test('cardTotal values each owned copy at its OWN variant\'s price, not one blanket card price times total quantity', function () {
    // A card with 2 normal copies + 1 reverse-holofoil copy must value
    // each copy at its own variant's price — resolving a single snapshot
    // for the whole card (the card-level priority chain, which would
    // never even look at reverse-holofoil) and multiplying by total
    // quantity would under- or over-value the holo copy.
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $inkay = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);
    CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 45]);

    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 2]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'reverse-holofoil', 'condition' => 'NM', 'quantity' => 1]);

    $inkay->load('priceSnapshots', 'collectionItems');

    $total = (new Valuation)->cardTotal($inkay);

    // 2 × $0.11 (normal) + 1 × $0.45 (reverse-holofoil) = $0.67, never 3 × either single price.
    expect($total)->toBe(67);
});

test('cardTotal falls back to the default priority chain for items with no assigned variant', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1000]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 2]);

    $card->load('priceSnapshots', 'collectionItems');

    expect((new Valuation)->cardTotal($card))->toBe(2000);
});

test('headlineSnapshot shows the priciest owned variant, not whichever the default chain would pick', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $inkay = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);
    $reverseHolo = CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 45]);

    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 2]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'reverse-holofoil', 'condition' => 'NM', 'quantity' => 1]);

    $inkay->load('priceSnapshots', 'collectionItems');

    $headline = (new Valuation)->headlineSnapshot($inkay);

    expect($headline->id)->toBe($reverseHolo->id);
});

test('headlineSnapshot falls back to the default priority chain for a ghost card (nothing owned)', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1000]);

    $card->load('priceSnapshots', 'collectionItems');

    expect((new Valuation)->headlineSnapshot($card)->id)->toBe($tcgplayer->id);
});

test('headlineSnapshot is null when the collector owns the card but no copy has a price of its own print', function () {
    // A stamped copy with no row of its own must not borrow the plain
    // print's price through the card-level chain: the collection total
    // already skips it, and the tile must agree.
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 177]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'variant' => 'holofoil:masterball', 'condition' => 'NM', 'quantity' => 1]);

    $card->load('priceSnapshots', 'collectionItems');

    expect((new Valuation)->headlineSnapshot($card))->toBeNull();
});

test('headlineSnapshot still prices an owned copy saved with no print from the card-level chain', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    $normal = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 177]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'variant' => null, 'condition' => 'NM', 'quantity' => 1]);

    $card->load('priceSnapshots', 'collectionItems');

    expect((new Valuation)->headlineSnapshot($card)?->id)->toBe($normal->id);
});

test('headlineItem is the owned copy whose variant prices highest', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $inkay = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);
    CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 45]);

    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 2]);
    $reverse = CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'reverse-holofoil', 'condition' => 'NM', 'quantity' => 1]);

    $inkay->load('priceSnapshots', 'collectionItems');

    expect((new Valuation)->headlineItem($inkay)?->id)->toBe($reverse->id);
});

test('headlineItem passes over an owned copy with no price, and is null when no copy is priced', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $inkay = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);
    $normal = CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'holofoil:masterball', 'condition' => 'NM', 'quantity' => 1]);

    $inkay->load('priceSnapshots', 'collectionItems');
    expect((new Valuation)->headlineItem($inkay)?->id)->toBe($normal->id);

    $normal->delete();
    $inkay->load('collectionItems');
    expect((new Valuation)->headlineItem($inkay))->toBeNull();
});

test('headlineItem keeps the first copy when two variants price the same', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $inkay = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 45]);
    CardPriceSnapshot::create(['card_id' => $inkay->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 45]);

    $first = CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1]);
    $second = CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $inkay->id, 'card_tcgdex_id' => 'me05-051', 'variant' => 'reverse-holofoil', 'condition' => 'NM', 'quantity' => 1]);
    $first->forceFill(['created_at' => now()->subHour()])->save();
    $second->forceFill(['created_at' => now()])->save();

    $inkay->load(['priceSnapshots', 'collectionItems' => fn ($q) => $q->orderBy('created_at')]);

    expect((new Valuation)->headlineItem($inkay)?->id)->toBe($first->id);
});

test('a private collection contributes nothing to the public read model', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $private = Collection::factory()->for($user)->create(['is_public' => false, 'slug' => 'private']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    CollectionItem::create(['collection_id' => $private->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 1]);

    $public = PublicCollection::for($user);

    expect($public->isEmpty())->toBeTrue()
        ->and($public->cardsQuery()->count())->toBe(0)
        ->and($public->setsQuery()->count())->toBe(0)
        ->and($public->ownsSet($set))->toBeFalse();
});

test('sets are annotated with distinct owned cards, not item rows', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'card_count' => 120]);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 1]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'LP', 'quantity' => 1]);

    $annotated = PublicCollection::for($user)->setsQuery()->first();

    expect($annotated->owned_card_count)->toBe(1)
        ->and($annotated->real_card_count)->toBe(1);
});

test('totals over a run of days match totalAsOf day by day, on any price history', function () {
    // Randomised but seeded: gaps between days, several sources and
    // variants on one day (the tie-breaking case), missing market prices,
    // copies with no variant yet. The many-days method exists only to be
    // faster; any difference from asking day by day is a bug.
    mt_srand(20261005);
    $variants = [null, 'normal', 'holofoil', 'reverse-holofoil', 'default'];
    $sources = ['tcgplayer', 'manual'];

    $cards = collect(range(1, 40))->map(function (int $id) use ($variants, $sources) {
        $card = (new Card)->forceFill(['id' => $id]);

        $snapshots = collect();
        foreach (range(0, 20) as $daysAgo) {
            if (mt_rand(0, 3) === 0) {
                continue;
            }
            foreach (range(1, mt_rand(1, 4)) as $_) {
                $source = $sources[mt_rand(0, 1)];
                $snapshots->push(new CardPriceSnapshot([
                    'source' => $source,
                    'variant' => $variants[mt_rand(1, 4)],
                    'captured_on' => today()->subDays($daysAgo),
                    'market_minor' => mt_rand(0, 5) === 0 ? null : mt_rand(1, 50000),
                ]));
            }
        }

        $items = collect(range(1, mt_rand(1, 3)))->map(fn () => new CollectionItem([
            'variant' => $variants[mt_rand(0, 4)],
            'quantity' => mt_rand(0, 3),
        ]));

        return $card->setRelation('priceSnapshots', $snapshots->shuffle())->setRelation('collectionItems', $items);
    });

    $days = collect(range(25, 0))->map(fn (int $daysAgo) => today()->subDays($daysAgo));
    $valuation = new Valuation;

    $expected = $days->mapWithKeys(fn ($day) => [$day->toDateString() => $valuation->totalAsOf($cards, $day)])->all();

    expect($valuation->totalOver($cards, $days))->toBe($expected);

    $priced = $valuation->totalAndPricedOver($cards, $days);
    expect($priced['totals'])->toBe($expected)
        ->and(array_keys($priced['priced']))->toBe(array_keys($expected));
});

test('missingTotal sums one copy of each card at its card-level price, and counts the priced cards', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = fn (string $n, string $name) => Card::create(['tcgdex_id' => "me05-$n", 'set_id' => $set->id, 'local_id' => $n, 'name' => $name]);
    $eur = $card('003', 'Fomantis');
    $usd = $card('051', 'Inkay');
    $special = $card('056', 'Mega Gengar ex');
    $unpriced = $card('004', 'Lurantis');
    $holo = $card('116', 'Mega Darkrai ex');

    CardPriceSnapshot::create(['card_id' => $eur->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 900]);
    CardPriceSnapshot::create(['card_id' => $usd->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);
    // A special print never prices the card: only its plain row counts.
    CardPriceSnapshot::create(['card_id' => $special->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 177]);
    CardPriceSnapshot::create(['card_id' => $special->id, 'source' => 'tcgplayer', 'variant' => 'holofoil:masterball', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 9999]);
    CardPriceSnapshot::create(['card_id' => $holo->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 5000]);

    $cards = (new DecidingPriceRows)->loadOnto(Card::with('collectionItems')->orderBy('local_id')->get());

    // Fomantis has only a Cardmarket row: it is neither summed nor counted as priced.
    expect((new Valuation)->missingTotal($cards))->toBe(['total' => 5188, 'priced' => 3])
        ->and((new Valuation)->missingTotal([]))->toBe(['total' => 0, 'priced' => 0]);
});
