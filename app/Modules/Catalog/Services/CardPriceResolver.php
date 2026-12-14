<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Support\CardVariants;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use WeakMap;

/**
 * Picks walk a per-card index: each loaded `priceSnapshots` collection is
 * read once (raw attributes, no magic getters), sorted newest-first with
 * sortedRows()'s tie order, and kept with the card's newest priced
 * marketplace day (syncedDay()). A chain step's pick is then the first
 * index row matching the step, which is the newest row of that step's
 * subset under the tie order. resolve() and resolveForVariant() picks are
 * memoized on the same entry.
 *
 * Each index row also carries its market day and origin, read once when
 * the index is built, so judging a pick current (see firstCurrent()) never
 * touches the model. The anchors it is judged against come from
 * TcgplayerDays, read once per resolver (useAnchorDays() sets them instead),
 * and "today" is read once per resolver too: a job that runs across
 * midnight takes a fresh resolver per run.
 *
 * The index reads `id`, `source`, `origin`, `variant`, `currency` and
 * `source_updated_at` straight from getAttributes() and compares them as
 * raw values, so CardPriceSnapshot must not mutate any of them, nor cast
 * any but `source_updated_at` (whose raw value is a timestamp string).
 *
 * A week move (weekDeltaFor()) is memoized on the same entry, by the stored
 * row's id and the baseline attached to it.
 *
 * The index is keyed on the collection object itself, so a reload or
 * setRelation() gets a fresh one. Changing a loaded relation in place
 * (push()/put()/forget() on it, or editing one of its models' attributes)
 * after a pick was made is not supported: the old pick would be served.
 *
 * @phpstan-type IndexRow array{0: string, 1: mixed, 2: mixed, 3: mixed, 4: mixed, 5: mixed, 6: bool, 7: int, 8: CardPriceSnapshot, 9: string, 10: string}
 * @phpstan-type Index array{rows: list<IndexRow>, synced: ?string, card: array{0?: CardPriceSnapshot|null}, variants: array<string, CardPriceSnapshot|null>, weeks: array<string, PriceDelta|null>}
 */
final class CardPriceResolver
{
    /*
     * Index rows are positional lists, not keyed arrays: a gallery page
     * keeps one per loaded price row for the whole request, and a keyed
     * row costs about twice the memory of a list.
     */
    private const DAY = 0;

    private const SOURCE = 1;

    private const VARIANT = 2;

    private const ID = 3;

    private const MINOR = 4;

    private const CURRENCY = 5;

    private const SPECIAL = 6;

    private const POS = 7;

    private const MODEL = 8;

    /** The row's market day: see marketDayOf(). */
    private const MARKET_DAY = 9;

    /** The feed the row came through; a row stored without one counts as tcgdex's. */
    private const ORIGIN = 10;

    /**
     * How many days a marketplace row's market day may trail its feed's
     * newest capture day and still count as current. TCGplayer's update
     * time runs up to two days behind the capture, so one missed day still
     * never flips a price to another source.
     */
    public const STALE_AFTER_DAYS = 3;

    /** The week move compares a price with the one this many days before it. */
    public const WEEK_DAYS = 7;

    /** How much older than WEEK_DAYS the comparison price may be before there is no honest "7-day" move. */
    public const WEEK_SLACK_DAYS = 7;

    /** @var WeakMap<Collection<int, CardPriceSnapshot>, Index> */
    private WeakMap $indexes;

    /** A stored-row model with no attributes, cloned for each baseline row a week move builds. */
    private ?CardPriceSnapshot $rowPrototype = null;

    /** @var array<string, list<string>>|null each origin's TCGplayer capture days, oldest first */
    private ?array $anchorDays = null;

    /** @var array<string, string|null> the earliest current market day per origin and day asked, or null when that origin has no anchor */
    private array $cutoffs = [];

    private ?string $today = null;

    private static ?DateTimeZone $utc = null;

    public function __construct(private readonly ?TcgplayerDays $tcgplayerDays = null)
    {
        $this->indexes = new WeakMap;
    }

    /**
     * Judges staleness against these TCGplayer capture days (per origin,
     * 'Y-m-d', oldest first) instead of reading them through TcgplayerDays:
     * for rows built in memory, which the table knows nothing about.
     *
     * @param  array<string, list<string>>  $daysByOrigin
     */
    public function useAnchorDays(array $daysByOrigin): self
    {
        $this->anchorDays = $daysByOrigin;
        $this->cutoffs = [];

        return $this;
    }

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
        $snapshots = $card->priceSnapshots;
        $index = $this->indexOf($snapshots);

        if (! array_key_exists(0, $index['card'])) {
            $index['card'][0] = $this->pickFrom($index, null);
            $this->indexes[$snapshots] = $index;
        }

        return $index['card'][0];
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
        if ($variant === null) {
            return $this->resolve($card);
        }

        $snapshots = $card->priceSnapshots;
        $index = $this->indexOf($snapshots);

        if (! array_key_exists($variant, $index['variants'])) {
            $index['variants'][$variant] = $this->pickFrom($index, $variant);
            $this->indexes[$snapshots] = $index;
        }

        return $index['variants'][$variant];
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
        return $this->pickFrom($this->indexOf($card->priceSnapshots), $variant, $asOf->toDateString());
    }

    /**
     * resolveForVariantAsOf() for every day in $dayKeys at once, in one
     * pass over the card's index instead of one pass per day — what a
     * value-over-time series needs. Each step of the priority chain is
     * "the newest row of this subset on or before the day", so the chain
     * is resolved per subset and the first current hit on that day wins
     * (see firstCurrent()), exactly as pickFrom() picks it.
     *
     * @param  Collection<int, string>  $dayKeys  'Y-m-d' days
     * @return array<string, CardPriceSnapshot|null> keyed by day
     */
    public function resolveForVariantOnDays(Card $card, ?string $variant, Collection $dayKeys): array
    {
        $byStep = array_fill(0, $variant === null ? 3 : 2, []);

        foreach ($this->indexOf($card->priceSnapshots)['rows'] as $row) {
            foreach ($this->stepsOf($row, $variant) as $step) {
                $byStep[$step][] = $row;
            }
        }

        $newestFirstDays = $dayKeys->sortDesc()->values()->all();
        $picked = array_map(fn (array $rows) => $this->newestOnOrBefore($rows, $newestFirstDays), $byStep);

        $resolved = [];
        foreach ($dayKeys as $day) {
            $resolved[$day] = $this->firstCurrent(array_map(fn (array $step) => $step[$day], $picked), $day);
        }

        return $resolved;
    }

    /**
     * For each day, the first of $rows (index rows, newest first) captured
     * on or before it: the same row stepPicks() takes for that day.
     *
     * @param  list<IndexRow>  $rows
     * @param  array<int, string>  $newestFirstDays
     * @return array<string, IndexRow|null>
     */
    private function newestOnOrBefore(array $rows, array $newestFirstDays): array
    {
        $count = count($rows);
        $i = 0;
        $picked = [];

        foreach ($newestFirstDays as $day) {
            while ($i < $count && $rows[$i][self::DAY] > $day) {
                $i++;
            }
            $picked[$day] = $rows[$i] ?? null;
        }

        return $picked;
    }

    /**
     * The rows of $snapshots as plain arrays, newest day first; rows tying
     * on the day go by source, then variant, then lowest id, so the pick
     * never depends on the order a screen happened to load the relation in
     * (the unique index returns rows by source and variant, which is the
     * order this keeps).
     *
     * Each row's raw attributes are read once, here, before sorting; the
     * comparator and every chain walk then touch only these arrays. Reading
     * model attributes inside the comparator costs a magic __get per read,
     * per comparison, which dominates on a card with a long history.
     * usort() is stable, so rows tying on every key keep their load order,
     * which `pos` records.
     *
     * @param  Collection<int, CardPriceSnapshot>  $snapshots
     * @return list<IndexRow>
     */
    private function sortedRows(Collection $snapshots): array
    {
        $rows = [];
        $pos = 0;

        foreach ($snapshots as $snapshot) {
            $attributes = $snapshot->getAttributes();
            $variant = $attributes['variant'] ?? null;
            $day = $snapshot->capturedOnKey();
            $rows[] = [
                self::DAY => $day,
                self::SOURCE => $attributes['source'] ?? null,
                self::VARIANT => $variant,
                self::ID => $attributes['id'] ?? null,
                self::MINOR => $attributes['market_minor'] ?? null,
                self::CURRENCY => $attributes['currency'] ?? null,
                self::SPECIAL => is_string($variant) && CardVariants::isSpecial($variant),
                self::POS => $pos++,
                self::MODEL => $snapshot,
                self::MARKET_DAY => self::marketDay($attributes['source_updated_at'] ?? null, $day),
                self::ORIGIN => self::originOf($attributes['origin'] ?? null),
            ];
        }

        usort($rows, fn (array $a, array $b) => $b[self::DAY] <=> $a[self::DAY]
            ?: $a[self::SOURCE] <=> $b[self::SOURCE]
            ?: $a[self::VARIANT] <=> $b[self::VARIANT]
            ?: $a[self::ID] <=> $b[self::ID]);

        return $rows;
    }

    /**
     * The index of one loaded relation, built on first use.
     *
     * @param  Collection<int, CardPriceSnapshot>  $snapshots
     * @return Index
     */
    private function indexOf(Collection $snapshots): array
    {
        if (! isset($this->indexes[$snapshots])) {
            $rows = $this->sortedRows($snapshots);
            $synced = null;

            // Newest first, so the first priced marketplace row is the newest.
            foreach ($rows as $row) {
                if ($row[self::SOURCE] !== 'manual' && $row[self::MINOR] !== null) {
                    $synced = $row[self::DAY];
                    break;
                }
            }

            $this->indexes[$snapshots] = ['rows' => $rows, 'synced' => $synced, 'card' => [], 'variants' => [], 'weeks' => []];
        }

        return $this->indexes[$snapshots];
    }

    /**
     * The chain pick for $variant (null: the card-level chain), counting
     * only rows captured on or before $onOrBefore when one is given — the
     * same pick as filtering the relation to those days first.
     *
     * @param  Index  $index
     */
    private function pickFrom(array $index, ?string $variant, ?string $onOrBefore = null): ?CardPriceSnapshot
    {
        return $this->firstCurrent($this->stepPicks($index['rows'], $variant, $onOrBefore), $onOrBefore ?? $this->today());
    }

    /**
     * One pick per chain step (see stepsOf()), in one pass over the index: each
     * step's pick is the first row (newest, under the tie order) that
     * belongs to the step's subset.
     *
     * @param  list<IndexRow>  $rows
     * @return array<int, IndexRow|null>
     */
    private function stepPicks(array $rows, ?string $variant, ?string $onOrBefore): array
    {
        $steps = $variant === null ? 3 : 2;
        $picks = array_fill(0, $steps, null);
        $left = $steps;

        foreach ($rows as $row) {
            if ($onOrBefore !== null && $row[self::DAY] > $onOrBefore) {
                continue;
            }

            foreach ($this->stepsOf($row, $variant) as $step) {
                if ($picks[$step] === null) {
                    $picks[$step] = $row;
                    $left--;
                }
            }

            if ($left === 0) {
                break;
            }
        }

        return $picks;
    }

    /**
     * Which steps of the priority chain a row belongs to, best step first.
     * Only TCGplayer and manual rows take part: a row of any other source
     * is in no step, so it is never picked.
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
     * @param  IndexRow  $row
     * @return list<int>
     */
    private function stepsOf(array $row, ?string $variant): array
    {
        $source = $row[self::SOURCE];

        if ($source !== 'tcgplayer' && $source !== 'manual') {
            return [];
        }

        if ($variant === null) {
            if ($row[self::SPECIAL]) {
                return [];
            }

            return match (true) {
                $source === 'tcgplayer' && $row[self::VARIANT] === 'normal' => [0, 2],
                $source === 'tcgplayer' && $row[self::VARIANT] === 'holofoil' => [1, 2],
                default => [2],
            };
        }

        if ($row[self::VARIANT] !== $variant) {
            return [];
        }

        return $source === 'tcgplayer' ? [0] : [1];
    }

    /**
     * Whether TCGplayer still prices this exact print, judged the way a
     * pick is made: the variant's newest tcgplayer row (priced or not, as
     * stepPicks() takes it), and whether it is priced and current today
     * (see firstCurrent()). A frozen or unpriced row doesn't count, so a
     * manual price can stand in for it; a manual price never counts either,
     * so a print priced only by hand can be re-priced. Callers should pass
     * a card whose snapshots are loaded through the same recent() window
     * the listings use, or a row no screen shows any more would still block.
     */
    public function hasCurrentMarketPrice(Card $card, string $variant): bool
    {
        $tcgplayer = $this->stepPicks($this->indexOf($card->priceSnapshots)['rows'], $variant, null)[0];

        return $tcgplayer !== null && $tcgplayer[self::MINOR] !== null && $this->isCurrentRow($tcgplayer, $this->today());
    }

    /**
     * The newest day on which a marketplace priced this card ('Y-m-d'), or
     * null when none did, read from the index this resolver already built
     * for the card: when the card's prices were last synced, as a cover
     * dates them. It plays no part in staleness, which each row's market
     * day decides against its feed's newest day. A manual price is typed
     * in, not synced, so it never dates a sync.
     */
    public function syncedDay(Card $card): ?string
    {
        return $this->indexOf($card->priceSnapshots)['synced'];
    }

    /**
     * The day a row's price is from ('Y-m-d'): the UTC date of TCGplayer's
     * own update time when the row carries one, else the day it was
     * captured. A feed re-sends a price whose TCGplayer update froze with
     * the old update time, captured anew every day, so only this day shows
     * the price is old.
     */
    public function marketDayOf(CardPriceSnapshot $snapshot): string
    {
        return self::marketDay($snapshot->getAttributes()['source_updated_at'] ?? null, $snapshot->capturedOnKey());
    }

    /**
     * Whether a row counts as current today, as firstCurrent() judges a
     * pick: a manual price always, a marketplace row while its market day
     * is within STALE_AFTER_DAYS of its feed's newest capture day.
     */
    public function isCurrent(CardPriceSnapshot $snapshot): bool
    {
        $attributes = $snapshot->getAttributes();

        return $this->isCurrentOn(
            $attributes['source'] ?? null,
            self::originOf($attributes['origin'] ?? null),
            $this->marketDayOf($snapshot),
            $this->today(),
        );
    }

    /**
     * The first step's pick that is current on $day: a manual price at any
     * age (it is written once and stands until replaced, see
     * CardPriceSnapshot::isRecent()), a marketplace row while its market
     * day is within STALE_AFTER_DAYS of the newest day its own feed
     * (origin) captured TCGplayer prices on, up to $day. Priority alone
     * would keep a price whose TCGplayer update froze ahead of one updated
     * today; the market day sees the freeze even though the feed re-sends
     * the row daily. Measuring against the row's own feed means an outage
     * of one feed never stales the other's rows, and a feed that stopped
     * altogether stops its own anchor with it. A feed with no TCGplayer row
     * at all gives no evidence of staleness, so its rows count as current.
     * A pick with no price never wins.
     *
     * @param  array<int, IndexRow|null>  $picks  one per chain step, best first
     */
    private function firstCurrent(array $picks, string $day): ?CardPriceSnapshot
    {
        foreach ($picks as $pick) {
            if ($pick !== null && $pick[self::MINOR] !== null && $this->isCurrentRow($pick, $day)) {
                return $pick[self::MODEL];
            }
        }

        // Nothing current and priced: keep the old behaviour of returning
        // the best row there is, so callers still tell "synced, no price"
        // or "only an old price" apart from "never synced".
        foreach ($picks as $pick) {
            if ($pick !== null) {
                return $pick[self::MODEL];
            }
        }

        return null;
    }

    /** @param  IndexRow  $row */
    private function isCurrentRow(array $row, string $day): bool
    {
        return $this->isCurrentOn($row[self::SOURCE], $row[self::ORIGIN], $row[self::MARKET_DAY], $day);
    }

    private function isCurrentOn(mixed $source, string $origin, string $marketDay, string $day): bool
    {
        if ($source === 'manual') {
            return true;
        }

        $cutoff = $this->cutoffFor($origin, $day);

        return $cutoff === null || $marketDay >= $cutoff;
    }

    /**
     * The earliest market day still current for a row of $origin on $day:
     * STALE_AFTER_DAYS before the newest day $origin captured TCGplayer
     * prices on, up to $day. Null when $origin has no such day.
     */
    private function cutoffFor(string $origin, string $day): ?string
    {
        $key = $origin.'|'.$day;

        if (! array_key_exists($key, $this->cutoffs)) {
            $this->anchorDays ??= ($this->tcgplayerDays ?? app(TcgplayerDays::class))->all();
            $anchor = TcgplayerDays::newestOnOrBefore($this->anchorDays[$origin] ?? [], $day);
            $this->cutoffs[$key] = $anchor === null
                ? null
                : Carbon::parse($anchor)->subDays(self::STALE_AFTER_DAYS)->toDateString();
        }

        return $this->cutoffs[$key];
    }

    /** Today ('Y-m-d'), read once per resolver so every pick it makes agrees on it. */
    private function today(): string
    {
        return $this->today ??= today()->toDateString();
    }

    /**
     * A row's market day from its raw `source_updated_at` and capture day.
     * The timestamp is converted to UTC from the offset it carries, so the
     * day never depends on the database session's time zone; a value with
     * no offset (a model filled in memory) is in the app's time zone, UTC.
     */
    private static function marketDay(mixed $updatedAt, string $capturedDay): string
    {
        if ($updatedAt === null || $updatedAt === '') {
            return $capturedDay;
        }

        self::$utc ??= new DateTimeZone('UTC');

        if ($updatedAt instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($updatedAt)->setTimezone(self::$utc)->format('Y-m-d');
        }

        $raw = is_scalar($updatedAt) ? (string) $updatedAt : '';
        // Past 'Y-m-d H:i:s' and any fraction of a second: no offset, or a
        // zero one, means the date part already is the UTC date.
        $offset = ltrim(substr($raw, 19), '.0123456789');

        if ($offset === '' || $offset === '+00' || $offset === '+00:00' || $offset === 'Z') {
            return substr($raw, 0, 10);
        }

        return (new DateTimeImmutable($raw))->setTimezone(self::$utc)->format('Y-m-d');
    }

    /** The feed a row came through; one stored without an origin counts as tcgdex's, the original feed. */
    private static function originOf(mixed $origin): string
    {
        return is_string($origin) && $origin !== '' ? $origin : 'tcgdex';
    }

    /**
     * Same priority-order resolution as resolve(), but only considering
     * snapshots captured on or before $asOf — lets a caller ask "what
     * was the price as of THIS date," not just "the latest."
     */
    public function resolveAsOf(Card $card, CarbonInterface $asOf): ?CardPriceSnapshot
    {
        return $this->pickFrom($this->indexOf($card->priceSnapshots), null, $asOf->toDateString());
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
        $wanted = $latest->getAttributes();
        $found = null;

        // The newest matching day wins; within that day, the row loaded
        // first, as a stable sort by day alone would leave it.
        foreach ($this->indexOf($card->priceSnapshots)['rows'] as $row) {
            if ($found !== null && $row[self::DAY] !== $found[self::DAY]) {
                break;
            }

            if ($row[self::DAY] < $latestKey
                && $this->isPricedLike($row, $wanted)
                && ($found === null || $row[self::POS] < $found[self::POS])) {
                $found = $row;
            }
        }

        return $found[self::MODEL] ?? null;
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
     * Whether an indexed row is a priced row of the same source, variant and
     * currency as a snapshot's attributes: the only rows a move may be
     * measured against.
     *
     * @param  array<int, mixed>  $row
     * @param  array<string, mixed>  $wanted
     */
    private function isPricedLike(array $row, array $wanted): bool
    {
        return $row[self::SOURCE] === ($wanted['source'] ?? null)
            && $row[self::VARIANT] === ($wanted['variant'] ?? null)
            && $row[self::CURRENCY] === ($wanted['currency'] ?? null)
            && $row[self::MINOR] !== null;
    }

    /**
     * The movement of a resolver pick against the same print a week
     * earlier: the newest priced row of its source, variant and currency
     * captured WEEK_DAYS to WEEK_DAYS + WEEK_SLACK_DAYS before it, inside
     * the recent window. Null when there is nothing honest to compare: no
     * pick or an unpriced one, a manual price (typed in, not a market
     * movement), a pick that is not current today (its market day over
     * STALE_AFTER_DAYS behind its feed's newest day, see isCurrent()), or
     * no baseline in that span.
     *
     * The baseline is read from the pick's own row: DecidingPriceRows joins
     * the card_price_week_baselines read model (see WeekBaselines). It is
     * used only when its anchor is the pick's day, so a price written since
     * the last refresh, a print never refreshed or a snapshot that is not
     * its print's newest gives null, never a move against the wrong week.
     * The returned `previous` carries the baseline's id, card, source,
     * origin, variant, day, currency and market price, nothing else. No
     * query.
     */
    public function weekDeltaFor(Card $card, ?CardPriceSnapshot $latest): ?PriceDelta
    {
        $attributes = $latest?->getAttributes() ?? [];
        $id = $attributes['id'] ?? null;

        if (! is_int($id)) {
            return $this->buildWeekDelta($latest);
        }

        // Built once per loaded relation, stored row and attached baseline: a page
        // asks for the same card's move from its movers, its shelf and its grid, and
        // a baseline attached to the row afterwards (WeekBaselines::attach()) is a
        // different question from one asked before it.
        $key = $id.'|'.($attributes['week_anchor_on'] ?? '').'|'.($attributes['week_baseline_minor'] ?? '');
        $snapshots = $card->priceSnapshots;
        $index = $this->indexOf($snapshots);

        if (! array_key_exists($key, $index['weeks'])) {
            $index['weeks'][$key] = $this->buildWeekDelta($latest);
            $this->indexes[$snapshots] = $index;
        }

        return $index['weeks'][$key];
    }

    /** What newFromBuilder() returns, minus its per-row constructor and event. */
    private function newRowPrototype(): CardPriceSnapshot
    {
        $prototype = CardPriceSnapshot::query()->newModelInstance();
        $prototype->exists = true;

        return $prototype;
    }

    private function buildWeekDelta(?CardPriceSnapshot $latest): ?PriceDelta
    {
        if ($latest === null || $latest->market_minor === null || $latest->source === 'manual' || ! $this->isCurrent($latest)) {
            return null;
        }

        $latestKey = $latest->capturedOnKey();
        $attributes = $latest->getAttributes();
        $anchor = $attributes['week_anchor_on'] ?? null;
        $minor = $attributes['week_baseline_minor'] ?? null;

        if (! is_string($anchor) || substr($anchor, 0, 10) !== $latestKey || $minor === null) {
            return null;
        }

        $previous = clone ($this->rowPrototype ??= $this->newRowPrototype());
        $previous->setRawAttributes([
            'id' => $attributes['week_baseline_id'] ?? null,
            'card_id' => $attributes['card_id'] ?? null,
            'source' => $attributes['source'] ?? null,
            'origin' => $attributes['week_baseline_origin'] ?? null,
            'variant' => $attributes['variant'] ?? null,
            'captured_on' => $attributes['week_baseline_on'] ?? null,
            'currency' => $attributes['currency'] ?? null,
            'market_minor' => $minor,
        ], true);

        return new PriceDelta($latest, $previous, $latest->market_minor - (int) $minor);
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
}
