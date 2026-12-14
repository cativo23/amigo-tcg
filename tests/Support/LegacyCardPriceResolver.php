<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Services\PriceDelta;
use App\Modules\Catalog\Support\CardVariants;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CardPriceResolver's chain rules written the readable way: plain
 * collection filters instead of the per-card array index. The parity tests
 * compare the live resolver against it on the same cards, so any changed
 * pick fails a test. Not used by the app.
 *
 * Its staleness anchors are found on their own, never through TcgplayerDays,
 * so an anchor bug there cannot pass both sides: a plain per-origin
 * max(captured_on) over the TCGplayer rows in the database, or over the
 * capture days it was given.
 */
final class LegacyCardPriceResolver
{
    /** How many days a marketplace row's market day may trail its feed's newest capture day and still count as current. */
    public const STALE_AFTER_DAYS = 3;

    /** @var array<string, ?string> anchor per origin and day asked */
    private array $anchors = [];

    /**
     * @param  array<string, list<string>>|null  $captureDays  each origin's TCGplayer capture days, instead of the database's
     */
    public function __construct(private readonly ?array $captureDays = null) {}

    public function resolve(Card $card): ?CardPriceSnapshot
    {
        // Read the relation as a PROPERTY, not a method call. A property
        // access reuses an already-eager-loaded collection (zero extra
        // queries); a method call (`$card->priceSnapshots()->get()`)
        // always re-queries the DB regardless of what the caller already
        // loaded. Gallery screens call resolve() once per card in a set
        // (up to a few hundred), so this is the difference between one
        // query total (with `Card::with('priceSnapshots')`) and one query
        // PER card. Sorting happens here in PHP instead of via
        // `orderByDesc()` in SQL, since the property access can't carry
        // query constraints.
        return $this->resolveFrom($card->priceSnapshots, today()->toDateString());
    }

    /**
     * The price for the SPECIFIC variant a collector's copy actually is
     * (normal / holofoil / reverse-holofoil), not resolve()'s card-level
     * priority chain — which prefers tcgplayer normal/holofoil first and
     * would never even consider a reverse-holofoil row, no matter how
     * much more it's worth. A $variant of null (item not yet assigned
     * one — `needs_variant_review`) falls back to resolve() since there
     * is nothing more specific to match against.
     */
    public function resolveForVariant(Card $card, ?string $variant): ?CardPriceSnapshot
    {
        return $this->variantFrom($card->priceSnapshots, $variant, today()->toDateString());
    }

    /**
     * resolveForVariant() restricted to snapshots captured on or before
     * $asOf — what a specific copy was worth on a given day, which is
     * what a collection-value-over-time series needs. resolveAsOf() is
     * the card-level equivalent and cannot answer this: its chain never
     * considers a reverse-holofoil row, so charting with it prices every
     * copy as the normal print.
     */
    public function resolveForVariantAsOf(Card $card, ?string $variant, CarbonInterface $asOf): ?CardPriceSnapshot
    {
        $asOfKey = $asOf->toDateString();

        return $this->variantFrom(
            $card->priceSnapshots->filter(fn (CardPriceSnapshot $s) => $s->capturedOnKey() <= $asOfKey),
            $variant,
            $asOfKey,
        );
    }

    /**
     * resolveForVariantAsOf() for every day in $dayKeys at once, in one
     * pass over the card's history instead of one pass per day — what a
     * value-over-time series needs. Each step of the priority chain is
     * "the newest row of this subset on or before the day", so the chain
     * is resolved per subset and the first current hit wins (see
     * firstCurrent()), exactly as variantFrom() and resolveFrom() pick it.
     *
     * @param  Collection<int, string>  $dayKeys  'Y-m-d' days
     * @return array<string, CardPriceSnapshot|null> keyed by day
     */
    public function resolveForVariantOnDays(Card $card, ?string $variant, Collection $dayKeys): array
    {
        $chain = $this->chainFor($card->priceSnapshots, $variant);
        $byStep = array_map(fn (Collection $subset) => $this->newestOnOrBefore($subset, $dayKeys), $chain);

        $resolved = [];
        foreach ($dayKeys as $day) {
            $resolved[$day] = $this->firstCurrent(array_map(fn (array $step) => $step[$day], $byStep), $day);
        }

        return $resolved;
    }

    /**
     * For each day, the newest of $snapshots captured on or before it.
     * Same pick as filtering to the day and taking the first of
     * newestFirst(): a tie on the day goes by source, variant and id, whatever
     * order $snapshots was loaded in.
     *
     * @param  Collection<int, CardPriceSnapshot>  $snapshots
     * @param  Collection<int, string>  $dayKeys
     * @return array<string, CardPriceSnapshot|null>
     */
    private function newestOnOrBefore(Collection $snapshots, Collection $dayKeys): array
    {
        $newestFirst = $this->newestFirst($snapshots)->all();
        $count = count($newestFirst);
        $i = 0;
        $picked = [];

        foreach ($dayKeys->sortDesc() as $day) {
            while ($i < $count && $newestFirst[$i]->capturedOnKey() > $day) {
                $i++;
            }
            $picked[$day] = $newestFirst[$i] ?? null;
        }

        return $picked;
    }

    /**
     * Newest day first; rows tying on the day go by source, then variant,
     * then lowest id, so the pick never depends on the order a screen
     * happened to load the relation in (the unique index returns rows
     * by source and variant, which is the order this keeps).
     *
     * Each row's sort key is read once, from its raw attributes, before
     * sorting, and the comparator only touches plain arrays. Reading
     * model attributes inside the comparator costs a magic __get per
     * read, per comparison, which dominates on a card with a long history.
     *
     * @param  Collection<int, CardPriceSnapshot>  $snapshots
     * @return Collection<int, CardPriceSnapshot>
     */
    private function newestFirst(Collection $snapshots): Collection
    {
        $rows = [];

        foreach ($snapshots as $snapshot) {
            $attributes = $snapshot->getAttributes();
            $rows[] = [
                $snapshot->capturedOnKey(),
                $attributes['source'] ?? null,
                $attributes['variant'] ?? null,
                $attributes['id'] ?? null,
                $snapshot,
            ];
        }

        usort($rows, fn (array $a, array $b) => $b[0] <=> $a[0]
            ?: $a[1] <=> $b[1]
            ?: $a[2] <=> $b[2]
            ?: $a[3] <=> $b[3]);

        return new Collection(array_column($rows, 4));
    }

    /**
     * @param  Collection<int, CardPriceSnapshot>  $snapshots
     */
    private function variantFrom(Collection $snapshots, ?string $variant, string $day): ?CardPriceSnapshot
    {
        return $this->firstCurrent(
            array_map(
                fn (Collection $step) => $this->newestFirst($step)->first(),
                $this->chainFor($snapshots, $variant),
            ),
            $day,
        );
    }

    /**
     * The priority chain a price is picked from, best first. Only TCGplayer
     * and manual rows take part: a row of any other source is in no step.
     *
     * Card-level (no variant): tcgplayer normal, then tcgplayer holofoil (a
     * stale or unpriced normal falls through to a current holofoil, but two
     * current prints resolve to the normal one), then any base-print
     * TCGplayer or manual row. A special print (a Master Ball reverse, a
     * stamped promo) is a separate product; pricing the card as a whole
     * from one would show a plain copy at a price it doesn't fetch.
     *
     * For a variant: that exact variant on tcgplayer, then a manual price
     * for it (entered for a print nothing prices — current market data
     * still beats it). Never another print's row: a variant with no price
     * of its own resolves to nothing rather than to a different print's
     * value.
     *
     * @param  Collection<int, CardPriceSnapshot>  $snapshots
     * @return array<int, Collection<int, CardPriceSnapshot>>
     */
    private function chainFor(Collection $snapshots, ?string $variant): array
    {
        if ($variant === null) {
            $base = $snapshots->reject(fn (CardPriceSnapshot $s) => CardVariants::isSpecial($s->variant));

            return [
                $base->filter(fn (CardPriceSnapshot $s) => $s->source === 'tcgplayer' && $s->variant === 'normal'),
                $base->filter(fn (CardPriceSnapshot $s) => $s->source === 'tcgplayer' && $s->variant === 'holofoil'),
                $base->filter(fn (CardPriceSnapshot $s) => in_array($s->source, ['tcgplayer', 'manual'], true)),
            ];
        }

        $matching = $snapshots->filter(fn (CardPriceSnapshot $s) => $s->variant === $variant);

        return [
            $matching->filter(fn (CardPriceSnapshot $s) => $s->source === 'tcgplayer'),
            $matching->filter(fn (CardPriceSnapshot $s) => $s->source === 'manual'),
        ];
    }

    /**
     * Whether TCGplayer still prices this exact print, judged the way a
     * pick is made: the variant's newest tcgplayer row (priced or not, as
     * chainFor() picks it), and whether it is priced and current today. A
     * frozen or unpriced row doesn't count, so a manual price can stand in
     * for it; a manual price never counts either, so a print priced only by
     * hand can be re-priced.
     */
    public function hasCurrentMarketPrice(Card $card, string $variant): bool
    {
        $pick = $this->newestFirst($this->chainFor($card->priceSnapshots, $variant)[0])->first();

        return $pick !== null && $pick->market_minor !== null && $this->isCurrent($pick, today()->toDateString());
    }

    /**
     * Whether a row counts as current on $day: a manual price at any age; a
     * marketplace row while its market day (the UTC date of its TCGplayer
     * update time, else its capture day) is at most STALE_AFTER_DAYS behind
     * the newest day its own feed captured TCGplayer prices on, up to $day.
     * A feed with no such day leaves its rows current.
     */
    public function isCurrent(CardPriceSnapshot $row, string $day): bool
    {
        if ($row->source === 'manual') {
            return true;
        }

        $anchor = $this->anchorFor($row->origin ?? 'tcgdex', $day);

        if ($anchor === null) {
            return true;
        }

        $marketDay = $row->source_updated_at === null
            ? $row->capturedOnKey()
            : $row->source_updated_at->copy()->utc()->toDateString();

        return $marketDay >= Carbon::parse($anchor)->subDays(self::STALE_AFTER_DAYS)->toDateString();
    }

    /** The newest day $origin captured TCGplayer prices on, on or before $day. */
    private function anchorFor(string $origin, string $day): ?string
    {
        $key = $origin.'|'.$day;

        if (! array_key_exists($key, $this->anchors)) {
            if ($this->captureDays !== null) {
                $onOrBefore = array_filter($this->captureDays[$origin] ?? [], fn (string $d) => $d <= $day);
                $this->anchors[$key] = $onOrBefore === [] ? null : max($onOrBefore);
            } else {
                $newest = DB::table('card_price_snapshots')
                    ->where('source', 'tcgplayer')
                    ->where('origin', $origin)
                    ->where('captured_on', '<=', $day)
                    ->max('captured_on');
                $this->anchors[$key] = $newest === null ? null : substr((string) $newest, 0, 10);
            }
        }

        return $this->anchors[$key];
    }

    /**
     * The first step's pick that is priced and current on $day (see
     * isCurrent()). A pick with no price never wins.
     *
     * @param  array<int, CardPriceSnapshot|null>  $picks  one per chain step, best first
     */
    private function firstCurrent(array $picks, string $day): ?CardPriceSnapshot
    {
        foreach ($picks as $pick) {
            if ($pick !== null && $pick->market_minor !== null && $this->isCurrent($pick, $day)) {
                return $pick;
            }
        }

        // Nothing current and priced: keep the old behaviour of returning
        // the best row there is, so callers still tell "synced, no price"
        // or "only an old price" apart from "never synced".
        return array_values(array_filter($picks))[0] ?? null;
    }

    /**
     * Same priority-order resolution as resolve(), but only considering
     * snapshots captured on or before $asOf — lets a caller ask "what
     * was the price as of THIS date," not just "the latest."
     */
    public function resolveAsOf(Card $card, CarbonInterface $asOf): ?CardPriceSnapshot
    {
        $asOfKey = $asOf->toDateString();

        $eligible = $card->priceSnapshots->filter(
            fn (CardPriceSnapshot $s) => $s->capturedOnKey() <= $asOfKey,
        );

        return $this->resolveFrom($eligible, $asOfKey);
    }

    /**
     * The distinct dates this card has ANY snapshot for, most recent
     * first. A card synced only once has exactly one date (no prior day
     * to compare against for a delta); a card synced on 2+ different
     * days has one entry per day regardless of how many source/variant
     * rows exist on each day.
     *
     * @return Collection<int, Carbon>
     */
    public function distinctSnapshotDates(Card $card): Collection
    {
        return $card->priceSnapshots
            ->unique(fn (CardPriceSnapshot $s) => $s->capturedOnKey())
            ->sortByDesc(fn (CardPriceSnapshot $s) => $s->capturedOnKey())
            ->map(fn (CardPriceSnapshot $s) => $s->captured_on)
            ->values();
    }

    /**
     * The comparison point for a price delta against $latest: the most
     * recent snapshot strictly BEFORE $latest's captured_on, matching
     * $latest's exact source/variant/currency, with a real (non-null)
     * market_minor. Two things this deliberately guards against:
     *
     * 1. Self-comparison — resolveAsOf() reapplies the whole priority
     *    chain per date, so asking "what's the price as of today" and
     *    "as of yesterday" can independently land on the SAME row (e.g.
     *    today only has a reverse-holofoil row, yesterday had the normal
     *    print — both calls land on yesterday's normal row). Requiring
     *    captured_on strictly before $latest's makes that impossible.
     * 2. Mixed-basis deltas — subtracting across a different source,
     *    variant, or currency (or a null market_minor tcgdex sometimes
     *    omits) produces a number that looks like a real price move but
     *    isn't one. No eligible predecessor means no delta, not zero.
     */
    public function previousComparable(Card $card, CardPriceSnapshot $latest): ?CardPriceSnapshot
    {
        $latestKey = $latest->capturedOnKey();

        return $card->priceSnapshots
            ->filter(fn (CardPriceSnapshot $s) => $s->capturedOnKey() < $latestKey
                && $s->source === $latest->source
                && $s->variant === $latest->variant
                && $s->currency === $latest->currency
                && $s->market_minor !== null)
            ->sortByDesc(fn (CardPriceSnapshot $s) => $s->capturedOnKey())
            ->first();
    }

    /**
     * The price movement between this card's two most recent snapshot
     * days, or null when there is nothing honest to compare: fewer than
     * two days, or the two days resolve to different sources/variants/
     * currencies (each day walks the priority chain independently, so
     * "latest" can be the normal print while "previous" only had a
     * holofoil row).
     */
    public function resolveDelta(Card $card): ?PriceDelta
    {
        return $this->deltaFor($card, $this->resolve($card));
    }

    /**
     * The price movement for a SPECIFIC snapshot — e.g. the headline
     * variant a collector's copy resolves to (`Valuation::headlineSnapshot()`),
     * which resolve()'s own card-level chain might not have picked. Showing
     * the trend for a different variant than the one priced on screen would
     * be a lie, so any caller with its own resolved snapshot should go
     * through here instead of resolveDelta().
     */
    public function deltaFor(Card $card, ?CardPriceSnapshot $latest): ?PriceDelta
    {
        if ($latest === null || $latest->market_minor === null) {
            return null;
        }

        // previousComparable() owns every guard (strictly earlier day, same
        // source/variant/currency, non-null price) — including the
        // self-comparison trap where two resolveAsOf() calls land on the
        // same row and would fabricate a 0.00 move.
        $previous = $this->previousComparable($card, $latest);

        if ($previous === null) {
            return null;
        }

        return new PriceDelta($latest, $previous, $latest->market_minor - $previous->market_minor);
    }

    /**
     * The daily series for a SPECIFIC snapshot's own source+variant over a
     * date range — e.g. the headline variant a collector's copy resolves
     * to, which resolve()'s card-level chain might not have picked — read
     * from the database rather than the loaded relation: screens load only
     * the recent window, and a chart can reach back further than that.
     *
     * @return Collection<int, CardPriceSnapshot>
     */
    public function historyIn(?CardPriceSnapshot $resolved, CarbonInterface $from): Collection
    {
        if ($resolved === null) {
            return collect();
        }

        return $this->seriesOf($resolved)
            ->select(CardPriceSnapshot::CHART_COLUMNS)
            ->where('captured_on', '>=', $from->toDateString())
            ->orderBy('captured_on')
            ->get()
            ->toBase();
    }

    /**
     * How much priced history a snapshot's own series has, over all time:
     * the number of priced days and the first of them. A series with fewer
     * than two can never be charted, whatever the range.
     *
     * @return array{priced: int, since: ?string}
     */
    public function historySpan(?CardPriceSnapshot $resolved): array
    {
        if ($resolved === null) {
            return ['priced' => 0, 'since' => null];
        }

        $row = $this->seriesOf($resolved)
            ->toBase()
            ->selectRaw('count(*) as priced, min(captured_on) as since')
            ->first();

        // An aggregate always returns one row; the null-safe reads only
        // satisfy the type.
        return [
            'priced' => (int) ($row->priced ?? 0),
            'since' => isset($row->since) ? Carbon::parse($row->since)->toDateString() : null,
        ];
    }

    /**
     * The priced rows of one snapshot's source and variant, unordered.
     *
     * @return Builder<CardPriceSnapshot>
     */
    private function seriesOf(CardPriceSnapshot $resolved): Builder
    {
        return CardPriceSnapshot::query()
            ->where('card_id', $resolved->card_id)
            ->where('source', $resolved->source)
            ->where('variant', $resolved->variant)
            ->whereNotNull('market_minor');
    }

    /**
     * @param  Collection<int, CardPriceSnapshot>  $snapshots
     */
    private function resolveFrom(Collection $snapshots, string $day): ?CardPriceSnapshot
    {
        return $this->variantFrom($snapshots, null, $day);
    }
}
