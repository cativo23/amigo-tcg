<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Services\WeekBaselines;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function deltaCard(): Card
{
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);

    return Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
}

test('delta is the change between the two most recent snapshot days of the same source and variant', function () {
    $card = deltaCard();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1000]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1240]);

    $delta = (new CardPriceResolver)->resolveDelta($card->fresh(['priceSnapshots']));

    expect($delta)->not->toBeNull()
        ->and($delta->deltaMinor)->toBe(240)
        ->and($delta->latest->market_minor)->toBe(1240)
        ->and($delta->isUp())->toBeTrue();
});

test('deltaFor computes the move for a SPECIFIC snapshot (e.g. the headline variant), not whatever resolve() would pick', function () {
    $card = deltaCard();
    // The card-level chain would resolve to 'normal' (tcgplayer's
    // preferred variant) — but the collector's copy is reverse-holofoil,
    // and that's the trend that should show next to its own price.
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 11]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 4000]);
    $reverseHoloToday = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 4500]);

    $card->load('priceSnapshots');
    $resolver = new CardPriceResolver;

    $delta = $resolver->deltaFor($card, $reverseHoloToday);

    expect($delta)->not->toBeNull()
        ->and($delta->deltaMinor)->toBe(500)
        ->and($delta->isUp())->toBeTrue();
});

test('deltaFor returns null for a null snapshot (nothing to compare)', function () {
    $card = deltaCard();

    expect((new CardPriceResolver)->deltaFor($card, null))->toBeNull();
});

test('resolveDelta is deltaFor applied to resolve()\'s own pick, unchanged', function () {
    $card = deltaCard();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1000]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1240]);
    $card->load('priceSnapshots');
    $resolver = new CardPriceResolver;

    expect($resolver->resolveDelta($card)->deltaMinor)->toBe($resolver->deltaFor($card, $resolver->resolve($card))->deltaMinor);
});

test('delta is null with a single snapshot day', function () {
    $card = deltaCard();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1240]);

    expect((new CardPriceResolver)->resolveDelta($card->fresh(['priceSnapshots'])))->toBeNull();
});

test('delta refuses to compare across a source, variant, or currency mismatch', function () {
    $card = deltaCard();
    // yesterday only cardmarket/EUR existed; today tcgplayer/USD wins the priority chain
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today()->subDay(), 'currency' => 'EUR', 'market_minor' => 900]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1240]);

    expect((new CardPriceResolver)->resolveDelta($card->fresh(['priceSnapshots'])))->toBeNull();
});

test('historyIn returns the resolved source/variant series oldest first, one point per day', function () {
    $card = deltaCard();
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDays(2), 'currency' => 'USD', 'market_minor' => 800]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1000]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 1240]);
    // a different variant must not pollute the series
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'reverse-holofoil', 'captured_on' => today(), 'currency' => 'USD', 'market_minor' => 5]);

    $resolver = new CardPriceResolver;
    $history = $resolver->historyIn($resolver->resolve($card->fresh(['priceSnapshots'])), today()->subDays(30));

    expect($history->pluck('market_minor')->all())->toBe([800, 1000, 1240]);
});

test('delta never self-compares when the newest day only has a lower-priority source', function () {
    $card = deltaCard();
    // yesterday: tcgplayer (preferred); today: cardmarket only → resolve() still lands on yesterday's row
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today()->subDay(), 'currency' => 'USD', 'market_minor' => 1000]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'cardmarket', 'variant' => 'default', 'captured_on' => today(), 'currency' => 'EUR', 'market_minor' => 900]);

    expect((new CardPriceResolver)->resolveDelta($card->fresh(['priceSnapshots'])))->toBeNull();
});

function deltaCard2(): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'me05'], ['name' => 'Pitch Black']);

    return Card::create(['tcgdex_id' => 'me05-117', 'set_id' => $set->id, 'local_id' => '117', 'name' => 'Mega Darkrai ex 2']);
}

function weekPrice(Card $card, int $daysAgo, ?int $minor, string $variant = 'normal', string $currency = 'USD', string $source = 'tcgplayer'): CardPriceSnapshot
{
    return CardPriceSnapshot::create(['card_id' => $card->id, 'source' => $source, 'variant' => $variant, 'captured_on' => today()->subDays($daysAgo), 'currency' => $currency, 'market_minor' => $minor]);
}

/** The card as the gallery loads it: its baselines refreshed, then its deciding rows with the read model joined. */
function weekLoaded(Card $card, bool $refresh = true): Card
{
    if ($refresh) {
        app(WeekBaselines::class)->refreshCards([$card->id]);
    }

    return (new DecidingPriceRows)->loadOnto(new EloquentCollection([Card::findOrFail($card->id)]))->sole();
}

test('the week move compares the latest price with the one seven days earlier on the same print', function () {
    $card = deltaCard();
    foreach ([0 => 1240, 1 => 1230, 3 => 1100, 7 => 1000, 9 => 900] as $days => $minor) {
        weekPrice($card, $days, $minor);
    }
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;

    $week = $resolver->weekDeltaFor($card, $resolver->resolve($card));

    expect($week)->not->toBeNull()
        ->and($week->deltaMinor)->toBe(240)
        ->and($week->previous->market_minor)->toBe(1000)
        ->and($week->isUp())->toBeTrue()
        ->and($resolver->resolveDelta($card)->deltaMinor)->toBe(10); // the previous-day delta is untouched
});

test('a gap on the exact day falls back to the newest earlier price, up to a further week', function () {
    $card = deltaCard();
    weekPrice($card, 0, 500);
    weekPrice($card, 8, 400);
    weekPrice($card, 14, 350);
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;

    expect($resolver->weekDeltaFor($card, $resolver->resolve($card))->previous->market_minor)->toBe(400);

    $onlyOld = deltaCard2();
    weekPrice($onlyOld, 0, 500);
    weekPrice($onlyOld, 15, 300); // 15 days: older than 7 + 7
    $onlyOld = weekLoaded($onlyOld);

    expect($resolver->weekDeltaFor($onlyOld, $resolver->resolve($onlyOld)))->toBeNull();
});

test('a card priced for less than a week has no week move', function () {
    $card = deltaCard();
    weekPrice($card, 0, 500);
    weekPrice($card, 3, 480);
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;

    expect($resolver->weekDeltaFor($card, $resolver->resolve($card)))->toBeNull();
});

test('the week move never compares across currency or variant, and skips an unpriced day', function () {
    $card = deltaCard();
    weekPrice($card, 0, 1000);
    weekPrice($card, 7, 900, currency: 'EUR');          // same print, other currency
    weekPrice($card, 7, 800, variant: 'holofoil');      // other variant
    weekPrice($card, 8, null);                          // same basis but unpriced
    weekPrice($card, 9, 700);                           // the newest priced same-basis row at or before day 7
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;

    $week = $resolver->weekDeltaFor($card, $resolver->resolve($card));

    // (The unique index allows one row per card, source, variant and day, hence the different days.)
    expect($week)->not->toBeNull()
        ->and($week->previous->market_minor)->toBe(700)
        ->and($week->deltaMinor)->toBe(300);
});

test('a manual price has no week move, however old its history', function () {
    $card = deltaCard();
    weekPrice($card, 0, 500, source: 'manual');
    weekPrice($card, 7, 400, source: 'manual', variant: 'normal', currency: 'USD');
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;

    expect($resolver->weekDeltaFor($card, $resolver->resolve($card)))->toBeNull();
});

test('a price its marketplace stopped updating has no week move', function () {
    $card = deltaCard();
    $frozen = weekPrice($card, 10, 1000);
    weekPrice($card, 17, 900);
    weekPrice($card, 0, 400, variant: 'default', currency: 'EUR', source: 'cardmarket');
    weekPrice(deltaCard2(), 0, 400); // tcgdex synced another card today
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;

    expect($resolver->weekDeltaFor($card, $card->priceSnapshots->firstWhere('id', $frozen->id)))->toBeNull();
});

test('a price re-sent daily with a frozen TCGplayer update time has no week move, though a baseline a week back exists', function () {
    $card = deltaCard();
    foreach (range(14, 0) as $ago) {
        weekPrice($card, $ago, 1000 + $ago)->update(['source_updated_at' => today()->subDays(14)]);
    }
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;
    $pick = $card->priceSnapshots->firstWhere(fn (CardPriceSnapshot $s) => $s->capturedOnKey() === today()->toDateString());

    expect($pick->getAttributes()['week_baseline_minor'])->not->toBeNull()
        ->and($resolver->weekDeltaFor($card, $pick))->toBeNull();
});

test('no snapshot or an unpriced one means no week move, and the lookup reads no database rows', function () {
    $card = deltaCard();
    weekPrice($card, 0, null);
    weekPrice($card, 8, 500);
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    expect($resolver->weekDeltaFor($card, null))->toBeNull()
        ->and($resolver->weekDeltaFor($card, $resolver->resolve($card)))->toBeNull()
        ->and($queries)->toBe(0);
});

test('a card whose baselines were never computed has no week move, and no error', function () {
    $card = deltaCard();
    weekPrice($card, 0, 1240);
    weekPrice($card, 7, 1000);
    $card = weekLoaded($card, refresh: false);
    $resolver = new CardPriceResolver;

    expect($resolver->weekDeltaFor($card, $resolver->resolve($card)))->toBeNull();
});

test('a price written after the baselines were refreshed has no week move until the next refresh', function () {
    $card = deltaCard();
    weekPrice($card, 1, 1230);
    weekPrice($card, 7, 1000);
    weekPrice($card, 8, 990);
    app(WeekBaselines::class)->refreshCards([$card->id]); // anchored on day 1: baseline day 8
    weekPrice($card, 0, 1240);                              // today's price, not yet refreshed
    $resolver = new CardPriceResolver;

    $stale = weekLoaded($card, refresh: false);
    $fresh = weekLoaded($card);

    expect($resolver->weekDeltaFor($stale, $resolver->resolve($stale)))->toBeNull()
        ->and($resolver->weekDeltaFor($fresh, $resolver->resolve($fresh))?->previous->market_minor)->toBe(1000)
        ->and($resolver->weekDeltaFor($fresh, $resolver->resolve($fresh))?->deltaMinor)->toBe(240);
});

test('a baseline that fell out of the 30-day window is never used', function () {
    $card = deltaCard();
    // Every marketplace stopped 20 days ago, so the day-20 price is still the card's current one;
    // its only priced row a week earlier is 32 days back, outside the window the page loads.
    weekPrice($card, 20, 500);
    weekPrice($card, 32, 400);
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;

    expect($resolver->weekDeltaFor($card, $resolver->resolve($card)))->toBeNull();
});

test('the week move\'s comparison price carries the print, day, origin and value it was measured against', function () {
    $card = deltaCard();
    weekPrice($card, 0, 1240);
    $base = CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'origin' => 'tcgcsv', 'variant' => 'normal', 'captured_on' => today()->subDays(7), 'currency' => 'USD', 'market_minor' => 1000]);
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;

    $previous = $resolver->weekDeltaFor($card, $resolver->resolve($card))->previous;

    expect([$previous->id, $previous->source, $previous->origin, $previous->variant, $previous->currency, $previous->capturedOnKey(), $previous->market_minor])
        ->toBe([$base->id, 'tcgplayer', 'tcgcsv', 'normal', 'USD', today()->subDays(7)->toDateString(), 1000]);
});

test('the week move of a pick is built once, and the same one is returned on every later ask', function () {
    $card = deltaCard();
    foreach ([0 => 1240, 7 => 1000] as $days => $minor) {
        weekPrice($card, $days, $minor);
    }
    $card = weekLoaded($card);
    $resolver = new CardPriceResolver;
    $pick = $resolver->resolve($card);

    $first = $resolver->weekDeltaFor($card, $pick);

    expect($first)->not->toBeNull()
        ->and($resolver->weekDeltaFor($card, $pick))->toBe($first)
        ->and($resolver->weekDeltaFor($card, $resolver->resolve($card)))->toBe($first);
});

test('a reloaded relation gets a fresh week move, never the memo of the earlier load', function () {
    $card = deltaCard();
    foreach ([0 => 1240, 7 => 1000] as $days => $minor) {
        weekPrice($card, $days, $minor);
    }
    $resolver = new CardPriceResolver;
    $loaded = weekLoaded($card);
    $first = $resolver->weekDeltaFor($loaded, $resolver->resolve($loaded));

    $reloaded = weekLoaded($card);
    $second = $resolver->weekDeltaFor($reloaded, $resolver->resolve($reloaded));

    expect($second)->not->toBe($first)
        ->and($second->deltaMinor)->toBe($first->deltaMinor);
});

test('a week move asked for before the row\'s baseline is attached does not stick once it is', function () {
    $card = deltaCard();
    foreach ([0 => 1240, 7 => 1000] as $days => $minor) {
        weekPrice($card, $days, $minor);
    }
    app(WeekBaselines::class)->refreshCards([$card->id]);
    // The plain window, as the card page reads it: no baseline columns on the rows.
    $plain = Card::with('priceSnapshots')->findOrFail($card->id);
    $resolver = new CardPriceResolver;
    $pick = $resolver->resolve($plain);

    expect($resolver->weekDeltaFor($plain, $pick))->toBeNull();

    app(WeekBaselines::class)->attach($pick);

    expect($resolver->weekDeltaFor($plain, $pick)?->deltaMinor)->toBe(240);
});

test('a week move builds its baseline row without the per-row model construction and retrieved event', function () {
    $card = deltaCard();
    foreach ([0 => 1240, 7 => 1000] as $days => $minor) {
        weekPrice($card, $days, $minor);
    }
    $loaded = weekLoaded($card);
    $resolver = new CardPriceResolver;
    $pick = $resolver->resolve($loaded);
    $retrieved = 0;
    Event::listen('eloquent.retrieved: '.CardPriceSnapshot::class, function () use (&$retrieved): void {
        $retrieved++;
    });

    $week = $resolver->weekDeltaFor($loaded, $pick);

    expect($week?->previous->market_minor)->toBe(1000)
        ->and($week->previous->exists)->toBeTrue()
        ->and($week->previous->isDirty())->toBeFalse()
        ->and($retrieved)->toBe(0);
});
