<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Support\ChartRange;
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

test('a TCGplayer price a day or two behind still wins, so one missed sync does not flip the currency', function () {
    $card = staleTcgplayerCard();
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

test('staleness is measured against the card\'s latest sync, not just the variant\'s own rows', function () {
    // Production's 30th-130: cardmarket rows are labelled 'default', the
    // copy is 'normal', and only a frozen TCGplayer row and a manual price
    // carry 'normal'. The frozen row must not count as current just
    // because nothing else of its variant is dated.
    $card = staleTcgplayerCard();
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

    $newestFirst = new ReflectionMethod(CardPriceResolver::class, 'newestFirst');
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

    $precomputed = $best(fn () => $newestFirst->invoke($resolver, $rows));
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

    $indexed = $best(fn () => new CardPriceResolver);
    $perRow = $best(fn () => new LegacyCardPriceResolver);

    expect($indexed * 3)->toBeLessThan($perRow);
});

test('orders a long history newest day first, then source, variant and id', function () {
    $rows = collect(range(1, 60))->map(fn (int $i) => (new CardPriceSnapshot)->forceFill([
        'id' => $i,
        'source' => $i % 2 === 0 ? 'tcgplayer' : 'cardmarket',
        'variant' => $i % 3 === 0 ? 'holofoil' : 'normal',
        'captured_on' => today()->subDays($i % 4)->toDateString(),
    ]))->shuffle();

    $sorted = (new ReflectionMethod(CardPriceResolver::class, 'newestFirst'))
        ->invoke(new CardPriceResolver, $rows);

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

    $sorted = (new ReflectionMethod(CardPriceResolver::class, 'newestFirst'))
        ->invoke(new CardPriceResolver, $rows);

    expect($sorted->pluck('currency')->all())->toBe(['first', 'second', 'third']);

    $withIds = collect([$make('b', 9), $make('a', 3), $make('c', 5)]);
    $sorted = (new ReflectionMethod(CardPriceResolver::class, 'newestFirst'))
        ->invoke(new CardPriceResolver, $withIds);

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
