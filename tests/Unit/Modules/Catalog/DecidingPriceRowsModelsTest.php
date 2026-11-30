<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Services\WeekBaselines;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/** Two cards with a week of history on two prints, loaded the way a gallery page loads them. */
function modelsLoaded(): EloquentCollection
{
    $set = Set::create(['tcgdex_id' => 'mdl', 'name' => 'Models']);
    $ids = [];

    foreach (['a', 'b'] as $n => $name) {
        $card = Card::create(['tcgdex_id' => "mdl-{$name}", 'set_id' => $set->id, 'local_id' => (string) $n, 'name' => "Models {$name}"]);
        $ids[] = $card->id;

        foreach ([0, 3, 7, 8] as $daysAgo) {
            foreach (['normal', 'holofoil'] as $variant) {
                CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => $variant, 'captured_on' => today()->subDays($daysAgo), 'currency' => 'USD', 'market_minor' => 1000 + $daysAgo * 10]);
            }
        }
    }

    app(WeekBaselines::class)->refreshCards($ids);
    Cache::flush();

    return Card::whereIn('id', $ids)->get();
}

test('the rows a page loads are, by value, the models a hydrated read of the same values would give', function () {
    $loaded = app(DecidingPriceRows::class)->loadOnto(modelsLoaded());
    $checked = 0;

    foreach ($loaded as $card) {
        foreach ($card->priceSnapshots as $row) {
            $hydrated = CardPriceSnapshot::hydrate([$row->getAttributes()])[0];
            $checked++;

            expect($row->getAttributes())->toEqual($hydrated->getAttributes())
                ->and($row->getOriginal())->toEqual($hydrated->getOriginal())
                ->and($row->exists)->toBeTrue()
                ->and($row->exists)->toBe($hydrated->exists)
                ->and($row->getConnectionName())->toBe($hydrated->getConnectionName())
                ->and($row->isDirty())->toBeFalse()
                ->and($row->capturedOnKey())->toBe($hydrated->capturedOnKey())
                ->and($row->captured_on->equalTo($hydrated->captured_on))->toBeTrue()
                ->and($row->market_minor)->toBe($hydrated->market_minor)
                ->and($row->getKey())->toBe($hydrated->getKey());
        }
    }

    expect($checked)->toBeGreaterThan(4);
});

test('a row is never an alias of another: changing one leaves the others as they were', function () {
    $loaded = app(DecidingPriceRows::class)->loadOnto(modelsLoaded());
    $rows = $loaded->flatMap(fn (Card $card) => $card->priceSnapshots)->values();
    $before = $rows->map(fn (CardPriceSnapshot $row) => $row->market_minor)->all();

    $rows[0]->market_minor = -1;

    expect($rows->slice(1)->map(fn (CardPriceSnapshot $row) => $row->market_minor)->values()->all())->toBe(array_slice($before, 1))
        ->and($rows[0]->isDirty('market_minor'))->toBeTrue()
        ->and($rows[1]->isDirty())->toBeFalse();
});

test('building the rows does not run the per-row model construction and retrieved event', function () {
    $cards = modelsLoaded();
    $retrieved = 0;
    Event::listen('eloquent.retrieved: '.CardPriceSnapshot::class, function () use (&$retrieved): void {
        $retrieved++;
    });

    $loaded = app(DecidingPriceRows::class)->loadOnto($cards);

    expect($loaded->sum(fn (Card $card) => $card->priceSnapshots->count()))->toBeGreaterThan(4)
        ->and($retrieved)->toBe(0);
});
