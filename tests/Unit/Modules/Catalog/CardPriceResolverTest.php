<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Support\ChartRange;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\LegacyCardPriceResolver;

test('prefers tcgplayer normal over everything else', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 500]);
    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1000]);

    $resolved = (new CardPriceResolver)->resolve($card);

    expect($resolved->id)->toBe($tcgplayer->id);
});

test('falls back to another base TCGplayer print, not Cardmarket, when no tcgplayer normal or holofoil exists', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 500]);
    $reverse = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1500]);

    $resolved = (new CardPriceResolver)->resolve($card);

    expect($resolved->id)->toBe($reverse->id);
});

test('falls back to any remaining snapshot, most recent first', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1000]);
    $newest = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1200]);

    $resolved = (new CardPriceResolver)->resolve($card);

    expect($resolved->id)->toBe($newest->id);
});

test('returns null when the card has no snapshot at all', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    expect((new CardPriceResolver)->resolve($card))->toBeNull();
});

test('resolveAsOf ignores snapshots captured after the given date', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(2), 'currency' => 'USD', 'market_minor' => 1000]);
    $newer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1200]);

    $resolved = (new CardPriceResolver)->resolveAsOf($card, today()->subDays(2));

    expect($resolved->market_minor)->toBe(1000);
    expect($resolved->id)->not->toBe($newer->id);
});

test('previousComparable returns null rather than the same row when there is no earlier same-source snapshot', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    // Day 1: only tcgplayer. Day 2 (today): only cardmarket — so
    // resolve() on "today" falls back to yesterday's tcgplayer row (the
    // priority chain always prefers tcgplayer when any exists). Without
    // requiring captured_on strictly-before $latest, asking "what's the
    // previous comparable price" would return that SAME tcgplayer row,
    // producing a fabricated zero delta instead of "no comparable point".
    $day1Tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1000]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 900]);

    $resolver = new CardPriceResolver;
    $latest = $resolver->resolve($card);

    expect($latest->id)->toBe($day1Tcgplayer->id);
    expect($resolver->previousComparable($card, $latest))->toBeNull();
});

test('previousComparable finds a real same-source predecessor across a 3-day history with a mixed-source middle day', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    $day1 = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(2), 'currency' => 'USD', 'market_minor' => 1000]);
    $day2 = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1200]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 850]);

    $resolver = new CardPriceResolver;
    // resolve() on "today" still falls back to day2's tcgplayer row
    // (today only has cardmarket) — previousComparable must then find
    // day1's tcgplayer row (not day2 itself, not null), the real
    // +2.00 move this phase's spec asks for.
    $latest = $resolver->resolve($card);
    expect($latest->id)->toBe($day2->id);

    $previous = $resolver->previousComparable($card, $latest);
    expect($previous->id)->toBe($day1->id);
});

test('previousComparable ignores a same-day/source predecessor with a null market_minor', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => null]);
    $latestRow = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1200]);

    $resolver = new CardPriceResolver;
    expect($resolver->previousComparable($card, $latestRow))->toBeNull();
});

test('resolveForVariant picks the snapshot matching that exact variant, even when a different variant would outrank it in the default chain', function () {
    // Reverse-holofoil isn't in resolve()'s preferred set (['normal',
    // 'holofoil']), so the card-level default would skip right past it —
    // but it's real money the collector's copy is actually worth.
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);
    $reverseHolo = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 45]);

    $resolved = (new CardPriceResolver)->resolveForVariant($card, 'reverse-holofoil');

    expect($resolved->id)->toBe($reverseHolo->id);
});

test('resolveForVariant prefers tcgplayer over cardmarket when both cover the requested variant', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 200]);
    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 250]);

    $resolved = (new CardPriceResolver)->resolveForVariant($card, 'holofoil');

    expect($resolved->id)->toBe($tcgplayer->id);
});

test('resolveForVariant falls back to the default priority chain when the item has no assigned variant', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1000]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 500]);

    $resolved = (new CardPriceResolver)->resolveForVariant($card, null);

    expect($resolved->id)->toBe($tcgplayer->id);
});

test('resolveForVariant returns null when the card has no snapshot for that variant', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);

    $resolved = (new CardPriceResolver)->resolveForVariant($card, 'reverse-holofoil');

    expect($resolved)->toBeNull();
});

test('distinctSnapshotDates returns one entry per day, most recent first, regardless of how many source rows exist per day', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1000]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today()->subDay(), 'currency' => 'EUR', 'market_minor' => 900]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1100]);

    $dates = (new CardPriceResolver)->distinctSnapshotDates($card);

    expect($dates)->toHaveCount(2);
    expect($dates->first()->toDateString())->toBe(today()->toDateString());
});

test('the card-level fallback never lands on a special print\'s price', function () {
    // A professor-program stamped print beside a base reverse, captured the
    // same day; the stamped key sorts first among the base-step rows.
    $set = Set::create(['tcgdex_id' => 'svp', 'name' => 'SV Promos']);
    $card = Card::create(['tcgdex_id' => 'svp-223', 'set_id' => $set->id, 'local_id' => '223', 'name' => 'Professor\'s Research']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal+professor-program', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 477]);
    $base = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 115]);

    expect((new CardPriceResolver)->resolve($card)->id)->toBe($base->id);
    expect((new CardPriceResolver)->resolveForVariant($card, null)->id)->toBe($base->id);
});

test('a card priced only through special prints has no card-level price', function () {
    $set = Set::create(['tcgdex_id' => 'svp', 'name' => 'SV Promos']);
    $card = Card::create(['tcgdex_id' => 'svp-224', 'set_id' => $set->id, 'local_id' => '224', 'name' => 'Some Worlds Promo']);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal+worlds-2025', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 900]);

    expect((new CardPriceResolver)->resolve($card))->toBeNull();
    expect((new CardPriceResolver)->resolveForVariantOnDays($card->fresh(), null, collect([today()->toDateString()]))[today()->toDateString()])->toBeNull();
});

test('a special print is still priced when asked for by its own key', function () {
    $set = Set::create(['tcgdex_id' => 'svp', 'name' => 'SV Promos']);
    $card = Card::create(['tcgdex_id' => 'svp-224', 'set_id' => $set->id, 'local_id' => '224', 'name' => 'Some Worlds Promo']);
    $stamped = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal+worlds-2025', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 900]);

    expect((new CardPriceResolver)->resolveForVariant($card, 'normal+worlds-2025')->id)->toBe($stamped->id);
});

function staleTcgplayerCard(): Card
{
    // 30th-130 Moltres: tcgdex stopped sending TCGplayer prices for the set,
    // so its last TCGplayer row is 12 days old while cardmarket is current.
    $set = Set::create(['tcgdex_id' => '30th', 'name' => '30th Celebration']);

    return Card::create(['tcgdex_id' => '30th-130', 'set_id' => $set->id, 'local_id' => '130', 'name' => 'Moltres']);
}

/**
 * A TCGplayer row tcgdex captured today for another card: the feed ran
 * tonight, so a row of the card under test that is days old is behind it.
 */
function tcgdexRanToday(): void
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'heartbeat'], ['name' => 'Heartbeat']);
    $card = Card::create(['tcgdex_id' => 'heartbeat-1', 'set_id' => $set->id, 'local_id' => '1', 'name' => 'Heartbeat']);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'origin' => 'tcgdex', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 100]);
}

/**
 * The resolver's own order of $rows (its private sortedRows()), as the models.
 *
 * @param  Collection<int, CardPriceSnapshot>  $rows
 * @return Collection<int, CardPriceSnapshot>
 */
function resolverOrder(CardPriceResolver $resolver, Collection $rows): Collection
{
    $model = (new ReflectionClassConstant(CardPriceResolver::class, 'MODEL'))->getValue();

    return collect(array_column((new ReflectionMethod(CardPriceResolver::class, 'sortedRows'))->invoke($resolver, $rows), $model));
}

test('a TCGplayer price a day or two behind still wins, so one missed sync does not flip the currency', function () {
    $card = staleTcgplayerCard();
    tcgdexRanToday();
    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(2), 'currency' => 'USD', 'market_minor' => 1231]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 1522]);

    expect((new CardPriceResolver)->resolve($card)->id)->toBe($tcgplayer->id);
});

test('a variant with no row of its own, or a special print, is never priced from the card-wide row', function () {
    $card = staleTcgplayerCard();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 1522]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil:cosmos', 'captured_on' => today()->subDays(12), 'currency' => 'USD', 'market_minor' => 900]);

    expect((new CardPriceResolver)->resolveForVariant($card, 'reverse-holofoil'))->toBeNull();
    expect((new CardPriceResolver)->resolveForVariant($card, 'holofoil:cosmos')->market_minor)->toBe(900);
});

test('a manual price stays the pick at any age, ahead of a frozen TCGplayer row', function () {
    $card = staleTcgplayerCard();
    tcgdexRanToday();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(20), 'currency' => 'USD', 'market_minor' => 1231]);
    $manual = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'manual', 'variant' => 'normal', 'captured_on' => today()->subDays(10), 'currency' => 'USD', 'market_minor' => 571]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 1522]);

    expect((new CardPriceResolver)->resolveForVariant($card, 'normal')->id)->toBe($manual->id);
});

test('a current TCGplayer price for the same special print beats a manual one', function () {
    $card = staleTcgplayerCard();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'manual', 'variant' => 'normal+player-rewards-program', 'captured_on' => today()->subDays(10), 'currency' => 'USD', 'market_minor' => 25]);
    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal+player-rewards-program', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 52]);

    expect((new CardPriceResolver)->resolveForVariant($card, 'normal+player-rewards-program')->id)->toBe($tcgplayer->id);
});

test('a newer row with no price does not push out an older priced one', function () {
    $card = staleTcgplayerCard();
    $priced = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(5), 'currency' => 'USD', 'market_minor' => 1231]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => null]);

    expect((new CardPriceResolver)->resolve($card)->id)->toBe($priced->id);
});

test('exactly three days behind is still current; four is stale', function () {
    $card = staleTcgplayerCard();
    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(3), 'currency' => 'USD', 'market_minor' => 1231]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1522]);
    $manual = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'manual', 'variant' => 'normal', 'captured_on' => today()->subDays(10), 'currency' => 'USD', 'market_minor' => 571]);

    expect((new CardPriceResolver)->resolveForVariant($card, 'normal')->id)->toBe($tcgplayer->id);

    $tcgplayer->update(['captured_on' => today()->subDays(4)]);
    expect((new CardPriceResolver)->resolveForVariant($card->fresh(), 'normal')->id)->toBe($manual->id);
});

test('a stale TCGplayer price for a variant never yields to that variant\'s current Cardmarket price', function () {
    $card = staleTcgplayerCard();
    $stale = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today()->subDays(12), 'currency' => 'USD', 'market_minor' => 300]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 250]);

    expect((new CardPriceResolver)->resolveForVariant($card, 'reverse-holofoil')->id)->toBe($stale->id);
});

test('the per-day series applies the same staleness rule as the single-day pick', function () {
    $card = staleTcgplayerCard();
    $old = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(12), 'currency' => 'USD', 'market_minor' => 1231]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1900]);
    $fresh = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'manual', 'variant' => 'normal', 'captured_on' => today()->subDays(5), 'currency' => 'USD', 'market_minor' => 1522]);

    $days = collect([today()->subDays(12)->toDateString(), today()->toDateString()]);
    $series = (new CardPriceResolver)->resolveForVariantOnDays($card->fresh(), 'normal', $days);

    expect($series[today()->subDays(12)->toDateString()]->id)->toBe($old->id);
    expect($series[today()->toDateString()]->id)->toBe($fresh->id);
    expect((new CardPriceResolver)->resolveForVariant($card->fresh(), 'normal')->id)->toBe($fresh->id);
});

test('a current TCGplayer price still beats a manual one', function () {
    $card = staleTcgplayerCard();
    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 600]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'manual', 'variant' => 'normal', 'captured_on' => today()->subDays(2), 'currency' => 'USD', 'market_minor' => 571]);

    expect((new CardPriceResolver)->resolveForVariant($card, 'normal')->id)->toBe($tcgplayer->id);
});

test('staleness is measured against the feed\'s newest day, not just the card\'s own rows', function () {
    // Production's 30th-130: only a frozen TCGplayer row and a manual price
    // carry 'normal', and the card's other row is Cardmarket's. The frozen
    // row must not count as current just because nothing else of the card
    // is a dated TCGplayer row: tcgdex ran today for other cards.
    $card = staleTcgplayerCard();
    tcgdexRanToday();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(12), 'currency' => 'USD', 'market_minor' => 1231]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 1522]);
    $manual = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'manual', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 571]);

    $resolver = new CardPriceResolver;
    expect($resolver->resolveForVariant($card, 'normal')->id)->toBe($manual->id);

    $today = today()->toDateString();
    expect($resolver->resolveForVariantOnDays($card->fresh(), 'normal', collect([$today]))[$today]->id)->toBe($manual->id);
});

test('a frozen reverse holo never borrows the card-wide price of the primary print', function () {
    $card = staleTcgplayerCard();
    $own = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today()->subDays(12), 'currency' => 'USD', 'market_minor' => 300]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 1522]);

    expect((new CardPriceResolver)->resolveForVariant($card, 'reverse-holofoil')->id)->toBe($own->id);
});

test('hasCurrentMarketPrice is true only for a marketplace price that is still current', function () {
    $card = staleTcgplayerCard();
    $resolver = new CardPriceResolver;

    expect($resolver->hasCurrentMarketPrice($card, 'normal'))->toBeFalse();

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'manual', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 571]);
    expect($resolver->hasCurrentMarketPrice($card->fresh(), 'normal'))->toBeFalse();

    // Frozen: 12 days behind the card's latest sync.
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(12), 'currency' => 'USD', 'market_minor' => 1231]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1522]);
    expect($resolver->hasCurrentMarketPrice($card->fresh(), 'normal'))->toBeFalse();

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1500]);
    expect($resolver->hasCurrentMarketPrice($card->fresh(), 'normal'))->toBeTrue();
});

test('hasCurrentMarketPrice follows the resolver: an unpriced newest row is no current price', function () {
    $card = staleTcgplayerCard();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(2), 'currency' => 'USD', 'market_minor' => 1231]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => null]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 1522]);

    expect((new CardPriceResolver)->hasCurrentMarketPrice($card, 'normal'))->toBeFalse();
});

test('hasCurrentMarketPrice treats exactly three days behind as current', function () {
    $card = staleTcgplayerCard();
    tcgdexRanToday();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(3), 'currency' => 'USD', 'market_minor' => 1231]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 1522]);

    expect((new CardPriceResolver)->hasCurrentMarketPrice($card, 'normal'))->toBeTrue();
});

test('historyIn returns the snapshot\'s own source and variant from the given day on, oldest first, without raw', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    foreach ([40, 20, 0] as $ago) {
        CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today()->subDays($ago), 'currency' => 'USD', 'market_minor' => 1000 - $ago, 'raw' => ['x' => 1]]);
    }
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 5]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today()->subDays(10), 'currency' => 'USD', 'market_minor' => null]);
    $resolved = CardPriceSnapshot::where('variant', 'holofoil')->whereDate('captured_on', today())->firstOrFail();

    $history = (new CardPriceResolver)->historyIn($resolved, today()->subDays(30));

    expect($history->pluck('market_minor')->all())->toBe([980, 1000])
        ->and(array_key_exists('raw', $history->first()->getAttributes()))->toBeFalse();
});

test('historyIn is empty for a null snapshot', function () {
    expect((new CardPriceResolver)->historyIn(null, today()))->toBeEmpty();
});

test('historyIn follows the snapshot it is given, not whatever resolve() would pick', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-051', 'set_id' => $set->id, 'local_id' => '051', 'name' => 'Inkay']);

    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);
    $holoYesterday = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 18]);
    $holoToday = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 20]);

    $history = (new CardPriceResolver)->historyIn($holoToday, today()->subDays(30));

    expect($history->pluck('id')->all())->toBe([$holoYesterday->id, $holoToday->id]);
});

test('historySpan counts the priced rows of the snapshot\'s own series and says where they start', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    foreach ([400, 20, 0] as $ago) {
        CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today()->subDays($ago), 'currency' => 'USD', 'market_minor' => 1000 + $ago]);
    }
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today()->subDays(500), 'currency' => 'USD', 'market_minor' => null]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(900), 'currency' => 'USD', 'market_minor' => 5]);
    $resolved = CardPriceSnapshot::where('variant', 'holofoil')->whereDate('captured_on', today())->firstOrFail();

    $span = (new CardPriceResolver)->historySpan($resolved);

    expect($span)->toBe(['priced' => 3, 'since' => today()->subDays(400)->toDateString()]);
});

test('historySpan is empty for a null snapshot', function () {
    expect((new CardPriceResolver)->historySpan(null))->toBe(['priced' => 0, 'since' => null]);
});

test('historyIn includes the range\'s first day and excludes the day before it', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    foreach ([31, 30, 0] as $ago) {
        CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays($ago), 'currency' => 'USD', 'market_minor' => 1000 + $ago]);
    }
    $resolved = CardPriceSnapshot::whereDate('captured_on', today())->firstOrFail();

    $history = (new CardPriceResolver)->historyIn($resolved, ChartRange::OneMonth->start(today()));

    expect($history->pluck('market_minor')->all())->toBe([1030, 1000]);
});

test('CHART_COLUMNS is every column of the table but raw', function () {
    $expected = array_values(array_diff(Schema::getColumnListing('card_price_snapshots'), ['raw']));

    expect(CardPriceSnapshot::CHART_COLUMNS)->toEqualCanonicalizing($expected);
});

test('two rows tying on the day in one chain step resolve to the same row however the relation was loaded', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    // Both rows are in the card-level base step. The source that sorts first ('manual') has the
    // HIGHER id, so an id-first order would pick the other row.
    $tcgplayer = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 200]);
    $manual = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'manual', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 100]);
    $resolver = new CardPriceResolver;
    $day = collect([today()->toDateString()]);

    foreach ([[$tcgplayer, $manual], [$manual, $tcgplayer]] as $order) {
        $card->setRelation('priceSnapshots', collect($order));

        expect($resolver->resolve($card)->id)->toBe($manual->id)
            ->and($resolver->resolveForVariantOnDays($card, null, $day)[today()->toDateString()]->id)->toBe($manual->id);
    }
});

test('a card-level price prefers tcgplayer normal over holofoil when both are current, in any load order', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    $holo = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 900]);
    $normal = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 100]);

    foreach ([[$holo, $normal], [$normal, $holo]] as $order) {
        $card->setRelation('priceSnapshots', collect($order));

        expect((new CardPriceResolver)->resolve($card)->id)->toBe($normal->id);
    }
});

test('a card-level price falls through a stale tcgplayer normal to a current holofoil', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(CardPriceResolver::STALE_AFTER_DAYS + 2), 'currency' => 'USD', 'market_minor' => 100]);
    $holo = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 900]);

    expect((new CardPriceResolver)->resolve($card)->id)->toBe($holo->id);
});

test('a card-level price uses tcgplayer holofoil when it is the only tcgplayer print', function () {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    $holo = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 900]);

    expect((new CardPriceResolver)->resolve($card)->id)->toBe($holo->id);
});

test('sorts a long history far faster than a comparator that reads model attributes', function () {
    // Reading attributes through the model's magic getters inside a sort
    // comparator costs per comparison, so it grows with n log n. The
    // resolver reads each row's key once before sorting. Both are timed
    // on the same rows in the same process, so the ratio does not depend
    // on how fast the machine is. Each side gets a warm-up run and keeps
    // its best of three, so one scheduler stall can't decide the result;
    // a regression to per-comparison reads brings the ratio near 1.
    mt_srand(1);
    $rows = collect(range(1, 400))->map(fn (int $i) => (new CardPriceSnapshot)->forceFill([
        'id' => $i,
        'source' => $i % 2 === 0 ? 'tcgplayer' : 'cardmarket',
        'variant' => $i % 3 === 0 ? 'holofoil' : 'normal',
        'captured_on' => today()->subDays($i % 7)->toDateString(),
    ]))->shuffle();

    $sortedRows = new ReflectionMethod(CardPriceResolver::class, 'sortedRows');
    $resolver = new CardPriceResolver;
    $best = function (callable $run): int {
        $run();
        $times = [];
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $run();
            $times[] = hrtime(true) - $start;
        }

        return min($times);
    };

    $precomputed = $best(fn () => $sortedRows->invoke($resolver, $rows));
    $perComparison = $best(fn () => $rows->sort(fn (CardPriceSnapshot $a, CardPriceSnapshot $b) => [$b->capturedOnKey(), $a->source, $a->variant, $a->id]
        <=> [$a->capturedOnKey(), $b->source, $b->variant, $b->id])->values());

    expect($precomputed * 3)->toBeLessThan($perComparison);
});

test('walks a long history far faster than a chain that reads model attributes per row', function () {
    // The resolver reads each row's attributes once, into a per-card index,
    // and every chain walk after that touches only plain arrays. The legacy
    // resolver filters the loaded models through magic getters on every
    // pick. Both resolve the same 50 variants of one 400-row card in the
    // same process, so the ratio does not depend on the machine; distinct
    // variants keep the memo out of it. Each side gets a warm-up run and
    // keeps its best of three. Per-row attribute reads in the walk bring
    // the ratio near 1.
    mt_srand(2);
    $card = new Card;
    $card->setRelation('priceSnapshots', collect(range(1, 400))->map(fn (int $i) => (new CardPriceSnapshot)->forceFill([
        'id' => $i,
        'source' => ['tcgplayer', 'cardmarket', 'manual'][$i % 3],
        'variant' => $i % 5 === 0 ? 'holofoil' : 'normal',
        'captured_on' => today()->subDays($i % 30)->toDateString(),
        'currency' => 'USD',
        'market_minor' => $i % 4 === 0 ? null : $i * 10,
    ]))->shuffle());
    $variants = array_merge(['normal', 'holofoil'], array_map(fn (int $i) => "print-{$i}", range(1, 48)));

    $best = function (callable $makeResolver) use ($card, $variants): int {
        $run = function () use ($makeResolver, $card, $variants): void {
            $resolver = $makeResolver();
            foreach ($variants as $variant) {
                $resolver->resolveForVariant($card, $variant);
            }
        };
        $run();
        $times = [];
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $run();
            $times[] = hrtime(true) - $start;
        }

        return min($times);
    };

    // Both sides get the anchors, so neither reads the database inside the timing.
    $anchors = feedDays(range(0, 30));
    $indexed = $best(fn () => (new CardPriceResolver)->useAnchorDays($anchors));
    $perRow = $best(fn () => new LegacyCardPriceResolver($anchors));

    expect($indexed * 3)->toBeLessThan($perRow);
});

test('orders a long history newest day first, then source, variant and id', function () {
    $rows = collect(range(1, 60))->map(fn (int $i) => (new CardPriceSnapshot)->forceFill([
        'id' => $i,
        'source' => $i % 2 === 0 ? 'tcgplayer' : 'cardmarket',
        'variant' => $i % 3 === 0 ? 'holofoil' : 'normal',
        'captured_on' => today()->subDays($i % 4)->toDateString(),
    ]))->shuffle();

    $sorted = resolverOrder(new CardPriceResolver, $rows);

    $expected = $rows->all();
    usort($expected, fn ($a, $b) => [$b->capturedOnKey(), $a->source, $a->variant, $a->id]
        <=> [$a->capturedOnKey(), $b->source, $b->variant, $b->id]);

    expect($sorted->keys()->all())->toBe(range(0, 59))
        ->and($sorted->pluck('id')->all())->toBe(array_map(fn ($m) => $m->id, $expected));
});

test('keeps input order for unsaved rows that tie on day, source and variant', function () {
    // In-memory models have no id; rows identical on every key keep the
    // order they came in, and an id still breaks a tie where one exists.
    $make = fn (string $tag, ?int $id) => (new CardPriceSnapshot)->forceFill([
        'id' => $id,
        'source' => 'tcgplayer',
        'variant' => 'normal',
        'captured_on' => today()->toDateString(),
        'currency' => $tag,
    ]);

    $rows = collect([$make('first', null), $make('second', null), $make('third', null)]);

    $sorted = resolverOrder(new CardPriceResolver, $rows);

    expect($sorted->pluck('currency')->all())->toBe(['first', 'second', 'third']);

    $withIds = collect([$make('b', 9), $make('a', 3), $make('c', 5)]);
    $sorted = resolverOrder(new CardPriceResolver, $withIds);

    expect($sorted->pluck('currency')->all())->toBe(['a', 'c', 'b']);
});

/**
 * A row of $card's price history, captured $daysAgo days ago.
 *
 * @param  array<string, mixed>  $extra
 */
function priceRow(Card $card, string $source, string $variant, int $daysAgo, ?int $minor, array $extra = []): CardPriceSnapshot
{
    return CardPriceSnapshot::create([
        'card_id' => $card->id,
        'source' => $source,
        'variant' => $variant,
        'captured_on' => today()->subDays($daysAgo),
        'currency' => $source === 'cardmarket' ? 'EUR' : 'USD',
        'market_minor' => $minor,
        ...$extra,
    ]);
}

test('a current Cardmarket row never beats a stale TCGplayer one at card level', function (string $cardmarketVariant) {
    $card = staleTcgplayerCard();
    tcgdexRanToday();
    $stale = priceRow($card, 'tcgplayer', 'normal', 12, 1231);
    priceRow($card, 'cardmarket', $cardmarketVariant, 0, 1522);
    $today = today()->toDateString();

    $resolver = new CardPriceResolver;
    expect($resolver->resolve($card)->id)->toBe($stale->id)
        ->and($resolver->resolveForVariant($card, null)->id)->toBe($stale->id)
        ->and($resolver->resolveAsOf($card, today())->id)->toBe($stale->id)
        ->and($resolver->resolveForVariantOnDays($card, null, collect([$today]))[$today]->id)->toBe($stale->id);
})->with(['default', 'normal', 'reverse-holofoil']);

test('a print priced only by Cardmarket has no price', function () {
    $card = staleTcgplayerCard();
    priceRow($card, 'cardmarket', 'default', 0, 1522);
    priceRow($card, 'cardmarket', 'normal', 0, 1500);
    priceRow($card, 'cardmarket', 'reverse-holofoil', 0, 250);
    $today = today()->toDateString();

    $resolver = new CardPriceResolver;
    expect($resolver->resolveForVariant($card, 'normal'))->toBeNull()
        ->and($resolver->resolveForVariant($card, 'holofoil'))->toBeNull()
        ->and($resolver->resolveForVariant($card, 'reverse-holofoil'))->toBeNull()
        ->and($resolver->resolveForVariantAsOf($card, 'normal', today()))->toBeNull()
        ->and($resolver->resolveForVariantOnDays($card, 'normal', collect([$today]))[$today])->toBeNull()
        ->and($resolver->resolve($card))->toBeNull();
});

test('the card-level chain is TCGplayer normal, then TCGplayer holofoil, then any base TCGplayer or manual row', function () {
    $card = staleTcgplayerCard();
    priceRow($card, 'cardmarket', 'normal', 0, 1500);
    priceRow($card, 'tcgplayer', 'reverse-holofoil', 1, 300);
    priceRow($card, 'manual', 'holofoil:cosmos', 0, 999);
    $manual = priceRow($card, 'manual', 'reverse-holofoil', 0, 310);

    expect((new CardPriceResolver)->resolve($card->fresh())->id)->toBe($manual->id);

    $holofoil = priceRow($card, 'tcgplayer', 'holofoil', 1, 800);
    expect((new CardPriceResolver)->resolve($card->fresh())->id)->toBe($holofoil->id);

    $normal = priceRow($card, 'tcgplayer', 'normal', 1, 700);
    expect((new CardPriceResolver)->resolve($card->fresh())->id)->toBe($normal->id);
});

test('a variant is priced by its TCGplayer row, then by its manual price, and by nothing else', function () {
    $card = staleTcgplayerCard();
    priceRow($card, 'tcgplayer', 'normal', 0, 700);
    priceRow($card, 'cardmarket', 'reverse-holofoil', 0, 250);
    priceRow($card, 'ebay', 'reverse-holofoil', 0, 260);
    $manual = priceRow($card, 'manual', 'reverse-holofoil', 5, 310);

    expect((new CardPriceResolver)->resolveForVariant($card->fresh(), 'reverse-holofoil')->id)->toBe($manual->id);

    $tcgplayer = priceRow($card, 'tcgplayer', 'reverse-holofoil', 1, 300);
    expect((new CardPriceResolver)->resolveForVariant($card->fresh(), 'reverse-holofoil')->id)->toBe($tcgplayer->id);
});

test('a print whose own price froze shows that price, never the card-wide row', function () {
    $card = staleTcgplayerCard();
    tcgdexRanToday();
    $frozen = priceRow($card, 'tcgplayer', 'normal', 12, 1231);
    priceRow($card, 'cardmarket', 'default', 0, 1522);
    $today = today()->toDateString();

    $resolver = new CardPriceResolver;
    expect($resolver->resolveForVariant($card, 'normal')->id)->toBe($frozen->id)
        ->and($resolver->resolveForVariantOnDays($card, 'normal', collect([$today]))[$today]->id)->toBe($frozen->id);
});

test('hasCurrentMarketPrice is false for a print priced only by hand, so it can be re-priced', function () {
    $card = staleTcgplayerCard();
    priceRow($card, 'tcgplayer', 'normal', 0, 700);
    priceRow($card, 'manual', 'reverse-holofoil', 0, 310);

    expect((new CardPriceResolver)->hasCurrentMarketPrice($card, 'reverse-holofoil'))->toBeFalse();

    priceRow($card, 'cardmarket', 'reverse-holofoil', 0, 250);
    expect((new CardPriceResolver)->hasCurrentMarketPrice($card->fresh(), 'reverse-holofoil'))->toBeFalse();

    priceRow($card, 'tcgplayer', 'reverse-holofoil', 1, 300);
    expect((new CardPriceResolver)->hasCurrentMarketPrice($card->fresh(), 'reverse-holofoil'))->toBeTrue();
});

/**
 * The TCGplayer capture days per origin, $n days ago each, oldest first: the
 * anchors a resolver is given instead of reading them from the table.
 *
 * @param  list<int>  $tcgdex
 * @param  list<int>  $tcgcsv
 * @return array{tcgdex: list<string>, tcgcsv: list<string>}
 */
function feedDays(array $tcgdex, array $tcgcsv = []): array
{
    $days = fn (array $ago): array => collect($ago)->unique()->sortDesc()->map(fn (int $d) => today()->subDays($d)->toDateString())->values()->all();

    return ['tcgdex' => $days($tcgdex), 'tcgcsv' => $days($tcgcsv)];
}

/**
 * A normal print tcgdex re-sends every day from $span days ago to today with
 * the same TCGplayer update time, $span days old: a price that froze.
 *
 * @return array{0: Card, 1: array<int, CardPriceSnapshot>} the card and its rows by days ago
 */
function frozenTcgdexCard(int $span = 10, string $tcgdexId = '30th-130'): array
{
    $set = Set::firstOrCreate(['tcgdex_id' => '30th'], ['name' => '30th Celebration']);
    $card = Card::create(['tcgdex_id' => $tcgdexId, 'set_id' => $set->id, 'local_id' => explode('-', $tcgdexId)[1], 'name' => 'Moltres']);
    $rows = [];

    foreach (range($span, 0) as $ago) {
        $rows[$ago] = priceRow($card, 'tcgplayer', 'normal', $ago, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDays($span)]);
    }

    return [$card, $rows];
}

/** The week-baseline columns DecidingPriceRows joins onto a row, anchored on the row's own day. */
function withWeekBaseline(CardPriceSnapshot $row, int $baselineMinor): CardPriceSnapshot
{
    foreach ([
        'week_anchor_on' => $row->capturedOnKey(),
        'week_baseline_id' => 999_999,
        'week_baseline_on' => today()->subDays(CardPriceResolver::WEEK_DAYS)->toDateString(),
        'week_baseline_origin' => 'tcgdex',
        'week_baseline_minor' => $baselineMinor,
    ] as $key => $value) {
        $row->setAttribute($key, $value);
    }

    return $row;
}

test('a tcgdex price re-sent daily with a frozen update day goes stale once its market day is over three days behind the tcgdex anchor, and a manual price wins', function () {
    [$card, $frozen] = frozenTcgdexCard(10);
    $manual = priceRow($card, 'manual', 'normal', 30, 450, ['origin' => 'hand']);
    $resolver = (new CardPriceResolver)->useAnchorDays(feedDays(range(0, 10)));

    // Captured today, so a capture-day rule would call it current.
    expect($resolver->resolveForVariant($card, 'normal')->id)->toBe($manual->id)
        ->and($resolver->hasCurrentMarketPrice($card, 'normal'))->toBeFalse()
        // Three days behind the feed on the day asked is still current; four is not.
        ->and($resolver->resolveForVariantAsOf($card, 'normal', today()->subDays(7))->id)->toBe($frozen[7]->id)
        ->and($resolver->resolveForVariantAsOf($card, 'normal', today()->subDays(6))->id)->toBe($manual->id);
});

test('a frozen pick has no 7-day move, while a current one with the same baseline has', function () {
    [$card, $frozen] = frozenTcgdexCard(10);
    $set = Set::where('tcgdex_id', '30th')->sole();
    $live = Card::create(['tcgdex_id' => '30th-131', 'set_id' => $set->id, 'local_id' => '131', 'name' => 'Zapdos']);
    $current = priceRow($live, 'tcgplayer', 'normal', 0, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()]);
    $resolver = (new CardPriceResolver)->useAnchorDays(feedDays(range(0, 10)));

    expect($resolver->weekDeltaFor($card, withWeekBaseline($frozen[0], 900)))->toBeNull()
        ->and($resolver->weekDeltaFor($live, withWeekBaseline($current, 900))?->deltaMinor)->toBe(100);
});

test('a tcgdex outage alone never stales tcgdex rows while tcgcsv keeps writing', function () {
    $card = staleTcgplayerCard();
    $tcgdex = priceRow($card, 'tcgplayer', 'normal', 4, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDays(4)]);
    priceRow($card, 'tcgplayer', 'holofoil', 0, 2000, ['origin' => 'tcgcsv', 'source_updated_at' => today()]);
    priceRow($card, 'manual', 'normal', 20, 450, ['origin' => 'hand']);
    // tcgdex silent for the last four nights, tcgcsv every night.
    $resolver = (new CardPriceResolver)->useAnchorDays(feedDays(range(4, 10), range(0, 10)));

    expect($resolver->resolveForVariant($card, 'normal')->id)->toBe($tcgdex->id)
        ->and($resolver->resolve($card)->id)->toBe($tcgdex->id)
        ->and($resolver->hasCurrentMarketPrice($card, 'normal'))->toBeTrue();
});

test('a tcgcsv outage alone never stales tcgcsv rows while tcgdex keeps writing', function () {
    $card = staleTcgplayerCard();
    $tcgcsv = priceRow($card, 'tcgplayer', 'reverse-holofoil', 4, 300, ['origin' => 'tcgcsv', 'source_updated_at' => today()->subDays(4)]);
    priceRow($card, 'tcgplayer', 'normal', 0, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDay()]);
    priceRow($card, 'manual', 'reverse-holofoil', 20, 250, ['origin' => 'hand']);
    $resolver = (new CardPriceResolver)->useAnchorDays(feedDays(range(0, 10), range(4, 10)));

    expect($resolver->resolveForVariant($card, 'reverse-holofoil')->id)->toBe($tcgcsv->id)
        ->and($resolver->hasCurrentMarketPrice($card, 'reverse-holofoil'))->toBeTrue();
});

test('each row is judged against its own feed\'s newest day in the table: an outage stales nothing, a frozen print still goes stale', function () {
    $set = Set::create(['tcgdex_id' => 'feed', 'name' => 'Feeds']);
    $card = fn (string $n) => Card::create(['tcgdex_id' => "feed-{$n}", 'set_id' => $set->id, 'local_id' => $n, 'name' => "Feed {$n}"]);
    [$silent, $frozenCard, $csv] = [$card('1'), $card('2'), $card('3')];
    // tcgdex last ran four nights ago; tcgcsv ran tonight.
    $tcgdex = priceRow($silent, 'tcgplayer', 'normal', 4, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDays(4)]);
    priceRow($silent, 'manual', 'normal', 20, 450, ['origin' => 'hand']);
    priceRow($frozenCard, 'tcgplayer', 'normal', 4, 800, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDays(8)]);
    $manual = priceRow($frozenCard, 'manual', 'normal', 20, 700, ['origin' => 'hand']);
    priceRow($csv, 'tcgplayer', 'normal', 0, 500, ['origin' => 'tcgcsv', 'source_updated_at' => today()]);

    $resolver = new CardPriceResolver;

    expect($resolver->resolveForVariant($silent, 'normal')->id)->toBe($tcgdex->id)
        ->and($resolver->resolveForVariant($frozenCard, 'normal')->id)->toBe($manual->id);
});

test('a TCGplayer update two days before the capture is current', function () {
    $card = staleTcgplayerCard();
    $lagging = priceRow($card, 'tcgplayer', 'normal', 0, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDays(2)]);
    priceRow($card, 'manual', 'normal', 20, 450, ['origin' => 'hand']);

    expect((new CardPriceResolver)->useAnchorDays(feedDays(range(0, 5)))->resolveForVariant($card, 'normal')->id)->toBe($lagging->id);
});

test('a market day exactly three days behind its feed\'s newest day is current; four is stale', function () {
    $card = staleTcgplayerCard();
    $edge = priceRow($card, 'tcgplayer', 'normal', 1, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDays(3)]);
    $manual = priceRow($card, 'manual', 'normal', 20, 450, ['origin' => 'hand']);
    $anchors = feedDays(range(0, 5));

    expect((new CardPriceResolver)->useAnchorDays($anchors)->resolveForVariant($card, 'normal')->id)->toBe($edge->id);

    priceRow($card, 'tcgplayer', 'normal', 0, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDays(4)]);

    expect((new CardPriceResolver)->useAnchorDays($anchors)->resolveForVariant($card->fresh(), 'normal')->id)->toBe($manual->id);
});

test('a row with no TCGplayer update time is judged by its capture day', function () {
    $card = staleTcgplayerCard();
    $old = priceRow($card, 'tcgplayer', 'normal', 4, 1000, ['origin' => 'tcgdex']);
    $manual = priceRow($card, 'manual', 'normal', 20, 450, ['origin' => 'hand']);

    expect((new CardPriceResolver)->useAnchorDays(feedDays(range(0, 5)))->resolveForVariant($card, 'normal')->id)->toBe($manual->id)
        ->and((new CardPriceResolver)->useAnchorDays(feedDays(range(4, 5)))->resolveForVariant($card, 'normal')->id)->toBe($old->id);
});

test('a manual price is current at any age, ahead of a frozen TCGplayer row', function () {
    [$card] = frozenTcgdexCard(10);
    $manual = priceRow($card, 'manual', 'normal', 400, 450, ['origin' => 'hand']);

    expect((new CardPriceResolver)->useAnchorDays(feedDays(range(0, 10)))->resolveForVariant($card, 'normal')->id)->toBe($manual->id);
});

test('as-of picks and the per-day series judge each day against that day\'s anchor, and agree with each other', function () {
    [$card, $frozen] = frozenTcgdexCard(10);
    $manual = priceRow($card, 'manual', 'normal', 30, 450, ['origin' => 'hand']);
    $resolver = (new CardPriceResolver)->useAnchorDays(feedDays(range(0, 10)));
    $days = collect(range(0, 10))->map(fn (int $d) => today()->subDays($d)->toDateString());
    $variantSeries = $resolver->resolveForVariantOnDays($card, 'normal', $days);
    $cardSeries = $resolver->resolveForVariantOnDays($card, null, $days);

    foreach (range(0, 10) as $ago) {
        $day = today()->subDays($ago);
        // Up to three days after the freeze the frozen price is still current on that day.
        $expected = $ago >= 7 ? $frozen[$ago]->id : $manual->id;

        expect($resolver->resolveForVariantAsOf($card, 'normal', $day)->id)->toBe($expected, "variant as of {$ago} days ago")
            ->and($variantSeries[$day->toDateString()]->id)->toBe($expected, "variant series {$ago} days ago")
            // Card level: the frozen normal row is the newest base row, so with nothing current it is the best there is.
            ->and($resolver->resolveAsOf($card, $day)->id)->toBe($frozen[$ago]->id, "card as of {$ago} days ago")
            ->and($cardSeries[$day->toDateString()]->id)->toBe($frozen[$ago]->id, "card series {$ago} days ago");
    }
});

test('the market day is the UTC date of the TCGplayer update time, whatever the database session time zone', function () {
    $card = staleTcgplayerCard();
    // Half past midnight UTC three days back: the evening before in El Salvador (UTC-6).
    $row = priceRow($card, 'tcgplayer', 'normal', 0, 1000, ['origin' => 'tcgdex', 'source_updated_at' => today()->subDays(3)->setTime(0, 30)]);
    priceRow($card, 'manual', 'normal', 20, 450, ['origin' => 'hand']);

    DB::statement("SET TIME ZONE 'America/El_Salvador'");
    $card->load('priceSnapshots');
    $loaded = $card->priceSnapshots->firstWhere('id', $row->id);
    $resolver = (new CardPriceResolver)->useAnchorDays(feedDays(range(0, 5)));

    expect($loaded->getAttributes()['source_updated_at'])->toEndWith('-06')
        ->and($resolver->marketDayOf($loaded))->toBe(today()->subDays(3)->toDateString())
        ->and($resolver->resolveForVariant($card, 'normal')->id)->toBe($row->id);
});

test('a resolver given its anchor days reads nothing from the database', function () {
    $card = new Card;
    $card->setRelation('priceSnapshots', collect([
        (new CardPriceSnapshot)->forceFill(['id' => 1, 'source' => 'tcgplayer', 'origin' => 'tcgdex', 'variant' => 'normal', 'captured_on' => today()->toDateString(), 'currency' => 'USD', 'market_minor' => 100, 'source_updated_at' => today()->subDays(9)->toDateTimeString()]),
        (new CardPriceSnapshot)->forceFill(['id' => 2, 'source' => 'manual', 'origin' => 'hand', 'variant' => 'normal', 'captured_on' => today()->subDays(40)->toDateString(), 'currency' => 'USD', 'market_minor' => 50]),
    ]));
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $resolver = (new CardPriceResolver)->useAnchorDays(feedDays([0, 1]));

    expect($resolver->resolveForVariant($card, 'normal')->id)->toBe(2)
        ->and($resolver->hasCurrentMarketPrice($card, 'normal'))->toBeFalse()
        ->and($queries)->toBe(0);
});
