<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Collection\Models\CollectionItem;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Sums owned-card value WITHOUT ever adding two currencies together.
 * tcgdex prices the same card in EUR (Cardmarket) and USD (TCGplayer),
 * and the resolver's priority chain can legitimately land on either per
 * card — so a collection total is a small map of currency → minor units,
 * never one number. USD is listed first when present because it is the
 * chain's preferred source; the screens show the first entry big and
 * the rest as a footnote.
 */
final class Valuation
{
    public function __construct(private readonly CardPriceResolver $resolver = new CardPriceResolver) {}

    /**
     * The newest day any of the cards was priced by a marketplace sync, as the
     * start of that day, or null when none was. Read from the resolver's index,
     * which the totals already built, so it walks no price row.
     *
     * @param  iterable<int, Card>  $cards  each with its deciding `priceSnapshots` loaded
     */
    public function latestSyncedDay(iterable $cards): ?CarbonImmutable
    {
        $latest = null;

        foreach ($cards as $card) {
            $day = $this->resolver->syncedDay($card);

            if ($day !== null && ($latest === null || $day > $latest)) {
                $latest = $day;
            }
        }

        return $latest === null ? null : CarbonImmutable::parse($latest)->startOfDay();
    }

    /**
     * @param  iterable<int, Card>  $cards  each with `collectionItems` (owned copies) and `priceSnapshots` loaded
     * @return array<string, int> currency → total minor units, ordered USD first
     */
    public function totalsByCurrency(iterable $cards): array
    {
        return $this->totalsAndPriced($cards)['totals'];
    }

    /**
     * totalsByCurrency() with how many cards each total covers: a card counts
     * once in a currency however many of its copies are priced in it.
     *
     * @param  iterable<int, Card>  $cards  each with `collectionItems` (owned copies) and `priceSnapshots` loaded
     * @return array{totals: array<string, int>, priced: array<string, int>} both keyed by currency, ordered USD first
     */
    public function totalsAndPriced(iterable $cards): array
    {
        $totals = [];
        $priced = [];

        foreach ($cards as $card) {
            foreach ($this->itemTotals($card) as $currency => $minor) {
                $totals[$currency] = ($totals[$currency] ?? 0) + $minor;
                $priced[$currency] = ($priced[$currency] ?? 0) + 1;
            }
        }

        return ['totals' => self::order($totals), 'priced' => self::order($priced)];
    }

    /**
     * totalsByCurrency() as it stood on $asOf — every copy priced from
     * the newest snapshot of ITS OWN variant captured on or before that
     * day. Sharing itemTotals() with the live total is the point: a
     * value-over-time chart whose last point disagreed with the headline
     * figure above it would be describing a different collection.
     *
     * @param  iterable<int, Card>  $cards
     * @return array<string, int>
     */
    public function totalsByCurrencyAsOf(iterable $cards, CarbonInterface $asOf): array
    {
        $totals = [];

        foreach ($cards as $card) {
            foreach ($this->itemTotals($card, $asOf) as $currency => $minor) {
                $totals[$currency] = ($totals[$currency] ?? 0) + $minor;
            }
        }

        return self::order($totals);
    }

    /**
     * totalsByCurrencyAsOf() for every day in $days, keyed by 'Y-m-d' —
     * the same figures, without walking each card's history once per day.
     *
     * @param  iterable<int, Card>  $cards
     * @param  iterable<int, CarbonInterface>  $days
     * @return array<string, array<string, int>>
     */
    public function totalsByCurrencyOver(iterable $cards, iterable $days): array
    {
        return $this->totalsAndPricedOver($cards, $days)['totals'];
    }

    /**
     * totalsByCurrencyOver() with, for each day and currency, how many cards
     * were priced in it: a card counts once however many copies or variants
     * of it are priced that day. The count says how much of the collection a
     * day's total covers.
     *
     * @param  iterable<int, Card>  $cards
     * @param  iterable<int, CarbonInterface>  $days
     * @return array{totals: array<string, array<string, int>>, priced: array<string, array<string, int>>} both keyed by 'Y-m-d', then currency
     */
    public function totalsAndPricedOver(iterable $cards, iterable $days): array
    {
        $dayKeys = Collection::make($days)->map(fn (CarbonInterface $day) => $day->toDateString())->values();
        $totals = array_fill_keys($dayKeys->all(), []);
        $priced = array_fill_keys($dayKeys->all(), []);

        foreach ($cards as $card) {
            $counted = [];

            foreach ($card->collectionItems as $item) {
                $quantity = max((int) $item->quantity, 1);

                foreach ($this->resolver->resolveForVariantOnDays($card, $item->variant, $dayKeys) as $day => $snapshot) {
                    if ($snapshot === null || $snapshot->market_minor === null) {
                        continue;
                    }

                    $totals[$day][$snapshot->currency] = ($totals[$day][$snapshot->currency] ?? 0) + $snapshot->market_minor * $quantity;

                    if (! isset($counted[$day][$snapshot->currency])) {
                        $counted[$day][$snapshot->currency] = true;
                        $priced[$day][$snapshot->currency] = ($priced[$day][$snapshot->currency] ?? 0) + 1;
                    }
                }
            }
        }

        return ['totals' => array_map(self::order(...), $totals), 'priced' => $priced];
    }

    /**
     * Total of one card's owned copies, each copy valued at the price of
     * the variant it ACTUALLY is — not one resolved snapshot times the
     * total quantity. A collector's normal and reverse-holofoil copies
     * of the same card can be worth very different amounts.
     *
     * @return array<string, int>|null currency => minor units, ordered USD first; null if nothing priced
     */
    public function cardTotal(Card $card): ?array
    {
        $totals = $this->itemTotals($card);

        return $totals === [] ? null : self::order($totals);
    }

    /**
     * The owned copy whose own variant prices highest — the collector's
     * best copy. Null for a ghost card (nothing owned) or when no owned
     * copy resolves to a real price. The card page opens on this copy's
     * variant, and headlineSnapshot() prices from it, so the two agree.
     */
    public function headlineItem(Card $card): ?CollectionItem
    {
        $best = null;
        $bestMinor = null;

        foreach ($card->collectionItems as $item) {
            $snapshot = $this->resolver->resolveForVariant($card, $item->variant);

            if ($snapshot?->market_minor !== null && ($bestMinor === null || $snapshot->market_minor > $bestMinor)) {
                $best = $item;
                $bestMinor = $snapshot->market_minor;
            }
        }

        return $best;
    }

    /**
     * The single "headline" price for a card tile: the priciest owned
     * variant's resolved snapshot (what the collector's best copy is
     * actually worth). A ghost card (nothing owned) takes the card-level
     * priority chain. An owned card with no copy priced at its own print
     * has no headline: borrowing the chain would show another print's
     * price (a stamped copy at the plain print's), which the totals skip.
     */
    public function headlineSnapshot(Card $card): ?CardPriceSnapshot
    {
        if ($card->collectionItems->isEmpty()) {
            return $this->resolver->resolve($card);
        }

        $item = $this->headlineItem($card);

        return $item !== null
            ? $this->resolver->resolveForVariant($card, $item->variant)
            : null;
    }

    /**
     * What one copy of each of $cards costs together: each card at its
     * card-level price (resolve()), the price a missing card's pocket shows,
     * since a ghost card's headlineSnapshot() is resolve(). Currencies stay
     * apart, and so do the counts: `priced` says how many cards each total
     * covers, so a figure is never described as covering a card priced in
     * another currency. The caller passes the cards the collector does not
     * own; owned copies are not looked at.
     *
     * @param  iterable<int, Card>  $cards  each with its deciding `priceSnapshots` loaded
     * @return array{totals: array<string, int>, priced: array<string, int>} both keyed by currency, ordered USD first
     */
    public function missingTotals(iterable $cards): array
    {
        $totals = [];
        $priced = [];

        foreach ($cards as $card) {
            $snapshot = $this->resolver->resolve($card);

            if ($snapshot === null || $snapshot->market_minor === null) {
                continue;
            }

            $totals[$snapshot->currency] = ($totals[$snapshot->currency] ?? 0) + $snapshot->market_minor;
            $priced[$snapshot->currency] = ($priced[$snapshot->currency] ?? 0) + 1;
        }

        return ['totals' => self::order($totals), 'priced' => self::order($priced)];
    }

    /**
     * @return array<string, int> currency => minor units, unordered (caller orders)
     */
    private function itemTotals(Card $card, ?CarbonInterface $asOf = null): array
    {
        $totals = [];

        foreach ($card->collectionItems as $item) {
            $snapshot = $asOf === null
                ? $this->resolver->resolveForVariant($card, $item->variant)
                : $this->resolver->resolveForVariantAsOf($card, $item->variant, $asOf);

            if ($snapshot === null || $snapshot->market_minor === null) {
                continue;
            }

            $quantity = max((int) $item->quantity, 1);
            $totals[$snapshot->currency] = ($totals[$snapshot->currency] ?? 0) + $snapshot->market_minor * $quantity;
        }

        return $totals;
    }

    /**
     * @param  array<string, int>  $totals
     * @return array<string, int>
     */
    public static function order(array $totals): array
    {
        return Collection::make($totals)
            ->sortBy(fn (int $minor, string $currency) => $currency === 'USD' ? 0 : 1)
            ->all();
    }
}
