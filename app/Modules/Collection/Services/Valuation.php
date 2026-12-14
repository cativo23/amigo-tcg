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
 * Sums owned-card value in US dollars (minor units are US cents). A card with
 * no priced copy adds nothing to a total and is not counted as priced.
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
     * @return int total minor units
     */
    public function total(iterable $cards): int
    {
        return $this->totalAndPriced($cards)['total'];
    }

    /**
     * total() with how many cards it covers: a card counts once however many
     * of its copies are priced.
     *
     * @param  iterable<int, Card>  $cards  each with `collectionItems` (owned copies) and `priceSnapshots` loaded
     * @return array{total: int, priced: int}
     */
    public function totalAndPriced(iterable $cards): array
    {
        $total = 0;
        $priced = 0;

        foreach ($cards as $card) {
            $cardTotal = $this->itemTotal($card);

            if ($cardTotal !== null) {
                $total += $cardTotal;
                $priced++;
            }
        }

        return ['total' => $total, 'priced' => $priced];
    }

    /**
     * total() as it stood on $asOf — every copy priced from
     * the newest snapshot of ITS OWN variant captured on or before that
     * day. Sharing itemTotal() with the live total is the point: a
     * value-over-time chart whose last point disagreed with the headline
     * figure above it would be describing a different collection.
     *
     * @param  iterable<int, Card>  $cards
     */
    public function totalAsOf(iterable $cards, CarbonInterface $asOf): int
    {
        $total = 0;

        foreach ($cards as $card) {
            $total += $this->itemTotal($card, $asOf) ?? 0;
        }

        return $total;
    }

    /**
     * totalAsOf() for every day in $days, keyed by 'Y-m-d' —
     * the same figures, without walking each card's history once per day.
     *
     * @param  iterable<int, Card>  $cards
     * @param  iterable<int, CarbonInterface>  $days
     * @return array<string, int>
     */
    public function totalOver(iterable $cards, iterable $days): array
    {
        return $this->totalAndPricedOver($cards, $days)['totals'];
    }

    /**
     * totalOver() with, for each day, how many cards were priced: a card
     * counts once however many copies or variants of it are priced that day.
     * The count says how much of the collection a day's total covers.
     *
     * @param  iterable<int, Card>  $cards
     * @param  iterable<int, CarbonInterface>  $days
     * @return array{totals: array<string, int>, priced: array<string, int>} both keyed by 'Y-m-d'
     */
    public function totalAndPricedOver(iterable $cards, iterable $days): array
    {
        $dayKeys = Collection::make($days)->map(fn (CarbonInterface $day) => $day->toDateString())->values();
        $totals = array_fill_keys($dayKeys->all(), 0);
        $priced = array_fill_keys($dayKeys->all(), 0);

        foreach ($cards as $card) {
            $counted = [];

            foreach ($card->collectionItems as $item) {
                $quantity = max((int) $item->quantity, 1);

                foreach ($this->resolver->resolveForVariantOnDays($card, $item->variant, $dayKeys) as $day => $snapshot) {
                    if ($snapshot === null || $snapshot->market_minor === null) {
                        continue;
                    }

                    $totals[$day] += $snapshot->market_minor * $quantity;

                    if (! isset($counted[$day])) {
                        $counted[$day] = true;
                        $priced[$day]++;
                    }
                }
            }
        }

        return ['totals' => $totals, 'priced' => $priced];
    }

    /**
     * Total of one card's owned copies, each copy valued at the price of
     * the variant it ACTUALLY is — not one resolved snapshot times the
     * total quantity. A collector's normal and reverse-holofoil copies
     * of the same card can be worth very different amounts.
     *
     * @return int|null minor units; null if nothing priced
     */
    public function cardTotal(Card $card): ?int
    {
        return $this->itemTotal($card);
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
     * since a ghost card's headlineSnapshot() is resolve(). `priced` says how
     * many cards the total covers. The caller passes the cards the collector
     * does not own; owned copies are not looked at.
     *
     * @param  iterable<int, Card>  $cards  each with its deciding `priceSnapshots` loaded
     * @return array{total: int, priced: int}
     */
    public function missingTotal(iterable $cards): array
    {
        $total = 0;
        $priced = 0;

        foreach ($cards as $card) {
            $snapshot = $this->resolver->resolve($card);

            if ($snapshot === null || $snapshot->market_minor === null) {
                continue;
            }

            $total += $snapshot->market_minor;
            $priced++;
        }

        return ['total' => $total, 'priced' => $priced];
    }

    /**
     * Minor units of one card's owned copies, or null when none is priced.
     */
    private function itemTotal(Card $card, ?CarbonInterface $asOf = null): ?int
    {
        $total = null;

        foreach ($card->collectionItems as $item) {
            $snapshot = $asOf === null
                ? $this->resolver->resolveForVariant($card, $item->variant)
                : $this->resolver->resolveForVariantAsOf($card, $item->variant, $asOf);

            if ($snapshot === null || $snapshot->market_minor === null) {
                continue;
            }

            $quantity = max((int) $item->quantity, 1);
            $total = ($total ?? 0) + $snapshot->market_minor * $quantity;
        }

        return $total;
    }
}
