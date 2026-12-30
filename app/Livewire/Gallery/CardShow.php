<?php

declare(strict_types=1);

namespace App\Livewire\Gallery;

use App\Livewire\Gallery\Concerns\ResolvesPublicCollection;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Services\PriceDelta;
use App\Modules\Catalog\Services\WeekBaselines;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Support\ChartRange;
use App\Modules\Catalog\Support\PriceChart;
use App\Modules\Catalog\Tcgdex\TcgdexPayload;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Services\CollectionTotal;
use App\Modules\Collection\Services\PublicCollection;
use App\Modules\Collection\Services\PublicWishlist;
use App\Modules\Collection\Services\Valuation;
use App\Modules\Collection\Services\WishlistService;
use App\Modules\Collection\Support\VariantChips;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One card, presented as an object: the official art (with the collector's
 * own photo as a second view), the market read across every source, the copies they
 * hold, and the card's own facts from the catalog payload.
 *
 * Reachable for every synced card in a set the collector shows publicly,
 * owned or not — the set screen links to both, and a "not in the
 * collection" page is honest context, not a dead end.
 */
#[Layout('layouts.revamp')]
final class CardShow extends Component
{
    use ResolvesPublicCollection;

    /** URL value for copies stored without a variant. */
    public const UNSPECIFIED = 'unspecified';

    public Card $card;

    /**
     * The pill the visitor picked. Untrusted (it comes from the URL, where
     * `?variant[]=x` arrives as an array, hence the union): selectedPill()
     * only ever compares a string against this card's own pill keys.
     *
     * @var string|array<array-key, mixed>|null
     */
    #[Url(as: 'variant', except: '', history: true)]
    public string|array|null $variant = '';

    public function selectVariant(mixed $key): void
    {
        if (is_string($key)) {
            $this->variant = $key;
        }
    }

    /**
     * The chart's range, from `?range=`. Untrusted like $variant, hence
     * the union: ChartRange::fromInput() turns anything unknown into one
     * month.
     *
     * @var string|array<array-key, mixed>|null
     */
    #[Url(as: 'range', except: '1m', history: true)]
    public string|array|null $range = '1m';

    /** Whether the set has a page: a wanted card can come from a set this collector shows nothing from. */
    #[Locked]
    public bool $setLinked = true;

    public function selectRange(mixed $key): void
    {
        if (is_string($key)) {
            $this->range = $key;
        }
    }

    public function mount(string $username, string $setTcgdexId, string $localId): void
    {
        $this->resolveTargetUser($username);

        $set = Set::where('tcgdex_id', $setTcgdexId)->first();

        $card = $set?->cards()->where('local_id', $localId)->first();

        if ($set === null || $card === null) {
            throw new NotFoundHttpException;
        }

        $this->authorizeCard($set, $card);
        $this->card = $card;
    }

    /** A Livewire update does not rerun mount, and what opened the page may be gone by then. */
    public function hydrate(): void
    {
        if ($this->targetUser->isSuspended()) {
            throw new NotFoundHttpException;
        }

        $this->authorizeCard($this->card->set()->firstOrFail(), $this->card);
    }

    /**
     * The card opens when the collector shows its set, or wants it and the
     * viewer may see that: the owner, or anyone once the wishlist is published.
     * Every refusal is the same 404.
     */
    private function authorizeCard(Set $set, Card $card): void
    {
        $this->setLinked = $this->publicCollection()->ownsSet($set);

        if (! $this->setLinked && ! $this->isWanted($card)) {
            throw new NotFoundHttpException;
        }
    }

    private function isWanted(Card $card): bool
    {
        if ($this->canKeepWishlist() && app(WishlistService::class)->wants($this->targetUser->id, $card->id)) {
            return true;
        }

        return PublicWishlist::for($this->targetUser)?->shows($card->id) === true;
    }

    public function render(): View
    {
        $public = $this->publicCollection();
        $resolver = new CardPriceResolver;
        $valuation = new Valuation($resolver);

        $card = $this->card->load([
            'set',
            'priceSnapshots' => fn ($q) => $q->recent(),
            // Copies added in one bulk action share a created_at, so the id
            // decides which is "first" (the page opens on its print when
            // none is priced).
            'collectionItems' => fn ($q) => $public->scopeItems($q)->orderBy('created_at')->orderBy('id'),
        ]);

        $items = $card->collectionItems;
        // Prices come from the same recent window the listings load, so
        // this page never shows a different price for the
        // card than its grid tile does. The chart reads its own range.
        $priced = $card;
        // A card with no known prints gets an empty unlabeled chip for loose
        // copies; once an owned print sits beside it, that placeholder is
        // not a choice worth offering.
        $chips = collect(VariantChips::for($card, $items));
        $chips = $chips->count() > 1 ? $chips->reject(fn (array $chip): bool => $chip['variant'] === null && $chip['count'] === 0) : $chips;

        $pills = $chips->map(fn (array $chip): array => [
            'key' => $chip['variant'] ?? self::UNSPECIFIED,
            'variant' => $chip['variant'],
            'label' => $chip['label'] === '' ? 'Unspecified' : $chip['label'],
            'count' => $chip['count'],
            'snapshot' => $resolver->resolveForVariant($priced, $chip['variant']),
        ]);
        $switcher = $pills->count() > 1;
        $selected = $switcher ? $this->selectedPill($pills, $valuation->headlineItem($priced), $items->first()) : null;

        // The collector's own copy, at the price of the variant it
        // actually is — not resolve()'s card-level priority chain, which
        // would never even consider e.g. a reverse-holofoil copy. With a
        // switcher, the selected pill's price instead.
        $snapshot = $selected !== null ? $selected['snapshot'] : $valuation->headlineSnapshot($priced);
        $delta = $resolver->deltaFor($priced, $snapshot);
        // The 7-day move reads the week-baseline read model, which only rows loaded by
        // DecidingPriceRows carry. This page reads the plain window (it needs `raw`), so the
        // headline row alone gets its baseline from one bounded read.
        $weekDelta = $snapshot !== null
            ? $resolver->weekDeltaFor($priced, app(WeekBaselines::class)->attach($snapshot))
            : null;
        $monthDelta = $this->monthDeltaFor($resolver, $snapshot);
        $chartRange = ChartRange::fromInput($this->range);
        $history = $resolver->historyIn($snapshot, $chartRange->start(today()));
        $span = $resolver->historySpan($snapshot);
        $historyStartsAfterRange = $span['since'] !== null && $span['since'] > $chartRange->start(today())->toDateString();
        $ownedTotal = $items->isNotEmpty() ? $valuation->cardTotal($priced) : null;
        $quantity = $items->reduce(fn (int $total, CollectionItem $item): int => $total + $item->quantity, 0);
        $share = $this->shareOfCollection($public, $ownedTotal);

        // Latest reading per source+variant — the full market picture the
        // grid tile only summarises. Sorted so the resolved one leads.
        $marketReads = $priced->priceSnapshots
            ->filter(fn (CardPriceSnapshot $s) => $s->market_minor !== null)
            ->filter(fn (CardPriceSnapshot $s) => $selected === null || $this->readBelongsTo($s, $selected['variant']))
            ->groupBy(fn (CardPriceSnapshot $s) => $s->source.'|'.$s->variant)
            ->map(fn ($group) => $group->sortByDesc(fn (CardPriceSnapshot $s) => $s->capturedOnKey())->first())
            ->filter()
            ->sortBy(fn (CardPriceSnapshot $s) => $snapshot && $s->is($snapshot) ? 0 : 1)
            ->values();
        // Rows older than the window are not "no price yet": the page must not claim the card
        // was never priced.
        $pricedBeforeWindow = $marketReads->isEmpty()
            && $card->priceSnapshots()->whereNotNull('market_minor')->exists();
        // The one answer to "is there a market price to show", read by the market tags and the
        // price history alike, so the chart can never show under a "No market price" sentence.
        $marketEmpty = match (true) {
            $selected !== null && $snapshot?->market_minor === null => "No market price for {$selected['label']} yet.",
            $pricedBeforeWindow => 'No market price in the last '.CardPriceSnapshot::RECENT_DAYS.' days.',
            $marketReads->isEmpty() => 'No market price recorded for this card yet.',
            // One pill, so no switcher names the print: an owned card whose copies have no price
            // of their own must still say so, not list a read its tile does not show.
            // A copy saved with no print names none, so the sentence names the card.
            $items->isNotEmpty() && $snapshot?->market_minor === null => $pills->firstOrFail()['variant'] === null
                ? 'No market price for this card yet.'
                : "No market price for {$pills->firstOrFail()['label']} yet.",
            default => null,
        };

        $shownItems = $selected === null
            ? $items
            : $items->filter(fn ($item) => (string) $item->variant === (string) $selected['variant'])->values();

        // The collector's own words about this card: the selected print's first note, else any copy's.
        $quote = ($shownItems->first(fn ($item) => filled($item->notes)) ?? $items->first(fn ($item) => filled($item->notes)))?->notes;

        $photos = $items
            ->filter(fn ($item) => $item->photo_path !== null)
            ->map(fn ($item) => [
                'url' => Storage::disk('collection-photos')->url((string) $item->photo_path),
                'label' => trim(($item->grade_company ? "{$item->grade_company} {$item->grade_value}" : $item->condition)),
            ])
            ->values();

        // The member photos a visitor may report; the owner gets none.
        $reportPhotos = $this->isOwnerViewing() ? [] : $items
            ->filter(fn ($item) => $item->photo_path !== null)
            ->map(fn ($item) => [
                'id' => (int) $item->id,
                'label' => $item->grade_company ? "{$item->grade_company} {$item->grade_value}" : (string) $item->condition,
            ])
            ->values()
            ->all();

        // The official art leads, because it is the view that can be shown at
        // its printed size; the collector's photos follow as second views and
        // lead only when the card has no official art.
        $images = $card->official_image_url
            ? [['url' => $card->official_image_url, 'label' => 'Official art', 'kind' => 'official']]
            : [];
        foreach ($photos as $photo) {
            $images[] = $photo + ['kind' => 'photo'];
        }

        // Priced like the collection tile for the same card (the collector's own print,
        // Valuation::headlineSnapshot()), from the deciding rows the listings load, which also
        // carry the week baseline the 7-day move reads. Numbered order, so the strip is the same
        // eight cards on every render and shares its cache entry.
        $related = app(DecidingPriceRows::class)
            ->loadOnto($card->set->cards()
                ->whereKeyNot($card->id)
                ->whereHas('collectionItems', fn ($q) => $public->scopeItems($q))
                ->with(['set', 'collectionItems' => fn ($q) => $public->scopeItems($q)])
                ->orderBy('local_id')
                ->take(8)
                ->get())
            ->map(fn (Card $c) => [
                'card' => $c,
                'snapshot' => $tilePrice = $valuation->headlineSnapshot($c),
                'weekDelta' => $resolver->weekDeltaFor($c, $tilePrice),
                'items' => $c->collectionItems,
            ]);

        $raw = $card->raw ?? [];
        $name = $this->collectorName();

        return view('livewire.gallery.card', [
            'items' => $shownItems,
            'gradedItems' => $items,
            'owned' => $items->isNotEmpty(),
            'quantity' => $quantity,
            'pills' => $pills,
            'switcher' => $switcher,
            'selected' => $selected,
            'snapshot' => $snapshot,
            'delta' => $delta,
            'history' => $history,
            'chartRange' => $chartRange,
            'chart' => PriceChart::plot($history
                ->map(fn (CardPriceSnapshot $s): array => ['day' => $s->capturedOnKey(), 'minor' => (int) $s->market_minor])
                ->all(), step: $snapshot?->source === 'manual', to: today()->toDateString()),
            'weekDelta' => $weekDelta,
            'monthDelta' => $monthDelta,
            'hasMarket' => $marketEmpty === null,
            'marketEmpty' => $marketEmpty,
            'canChart' => $span['priced'] >= 2,
            'historySince' => $historyStartsAfterRange ? $history->first()?->captured_on : null,
            'ownedTotal' => $ownedTotal,
            'share' => $share,
            'quote' => $quote,
            'collectorName' => $name,
            'marketReads' => $marketReads,
            'images' => $images,
            'reportPhotos' => $reportPhotos,
            'ownerId' => $this->targetUser->id,
            'related' => $related,
            'facts' => $this->facts($raw),
            // The newest day a marketplace price of this card is from (its
            // market day), for the header; manual prices don't count, since
            // they are entered once and stand.
            'newestMarketDay' => $priced->priceSnapshots
                ->reject(fn (CardPriceSnapshot $s) => $s->source === 'manual' || $s->market_minor === null)
                ->map(fn (CardPriceSnapshot $s) => $resolver->marketDayOf($s))
                ->max(),
            // Each shown read the resolver no longer counts as current, by id, with the
            // market day it is from: its source stopped updating it. Judged as a pick is,
            // against the read's own feed, so a feed a day behind another is not "old".
            'frozenReads' => $marketReads
                ->reject(fn (CardPriceSnapshot $s) => $resolver->isCurrent($s))
                ->mapWithKeys(fn (CardPriceSnapshot $s) => [$s->id => $resolver->marketDayOf($s)])
                ->all(),
            'pricedBeforeWindow' => $pricedBeforeWindow,
            'recentDays' => CardPriceSnapshot::RECENT_DAYS,
        ])->layoutData([
            'title' => "{$card->name} #{$card->local_id} · {$card->set->name}",
            'description' => sprintf(
                '%s #%s from %s%s — %s.',
                $card->name,
                $card->local_id,
                $card->set->name,
                $card->rarity ? ", {$card->rarity}" : '',
                $items->isNotEmpty() ? "in {$name}'s collection" : "not yet in {$name}'s collection",
            ),
            'ogImage' => $images[0]['url'] ?? null,
            'isOwner' => $this->isOwnerViewing(),
        ]);
    }

    /**
     * The card's share of the collection's value, from the cached collection total (no price row of the
     * rest of the collection is read here). Only when the card is part of a larger whole: a card that
     * is all of it, or a figure past it (copies beyond the total's cap), says nothing.
     *
     * @param  int|null  $ownedTotal  the card's copies in US cents
     */
    private function shareOfCollection(PublicCollection $public, ?int $ownedTotal): ?int
    {
        if ($ownedTotal === null || $ownedTotal <= 0) {
            return null;
        }

        $collectionTotal = app(CollectionTotal::class)->for($public);

        if ($collectionTotal <= $ownedTotal) {
            return null;
        }

        return max(1, (int) round($ownedTotal / $collectionTotal * 100));
    }

    /** Days back the 1-month move looks for its comparison price, and the least history that still counts as a month. */
    private const MONTH_DAYS = 30;

    private const MONTH_MIN_DAYS = 28;

    /**
     * The headline's move against the earliest priced day of the last month, independent of the chart's
     * range. One bounded read of this card's own series; null for a hand-entered price or when the series
     * does not reach back about four weeks, so a young card never calls a week a month.
     */
    private function monthDeltaFor(CardPriceResolver $resolver, ?CardPriceSnapshot $latest): ?PriceDelta
    {
        if ($latest === null || $latest->market_minor === null || $latest->source === 'manual') {
            return null;
        }

        $latestDay = CarbonImmutable::parse($latest->capturedOnKey());
        $earliest = $resolver->historyIn($latest, $latestDay->subDays(self::MONTH_DAYS))->first();

        if ($earliest === null || $earliest->market_minor === null
            || CarbonImmutable::parse($earliest->capturedOnKey())->gt($latestDay->subDays(self::MONTH_MIN_DAYS))) {
            return null;
        }

        return new PriceDelta($latest, $earliest, $latest->market_minor - $earliest->market_minor);
    }

    /**
     * The pill to show: the one the URL names if this card has it; else the
     * collector's best priced copy's variant; else, when they own copies but
     * none is priced, the print of their first copy (the tile says "No
     * price" too, never another print's); else (an unowned card) the
     * priciest pill; else the first.
     *
     * @param  Collection<int, array{key: string, variant: ?string, label: string, count: int, snapshot: ?CardPriceSnapshot}>  $pills
     * @return array{key: string, variant: ?string, label: string, count: int, snapshot: ?CardPriceSnapshot}
     */
    private function selectedPill(Collection $pills, ?CollectionItem $best, ?CollectionItem $first): array
    {
        $byKey = $pills->keyBy('key');

        $named = is_string($this->variant) ? $byKey->get($this->variant) : null;

        if ($named !== null) {
            return $named;
        }

        $own = $best ?? $first;

        if ($own !== null) {
            $pill = $byKey->get(($own->variant === null || $own->variant === '') ? self::UNSPECIFIED : $own->variant);

            if ($pill !== null) {
                return $pill;
            }
        }

        $priced = $pills->filter(fn (array $pill) => $pill['snapshot']?->market_minor !== null);

        return $priced->isNotEmpty()
            ? $priced->sortByDesc(fn (array $pill) => $pill['snapshot']->market_minor)->firstOrFail()
            : $pills->firstOrFail();
    }

    /**
     * Whether a market read belongs under a pill: a read of that exact
     * print. Unspecified copies are priced by the card-level chain, which
     * reads every base print.
     */
    private function readBelongsTo(CardPriceSnapshot $read, ?string $variant): bool
    {
        if ($variant === null) {
            return ! CardVariants::isSpecial($read->variant);
        }

        return $read->variant === $variant;
    }

    /**
     * The card's own facts, read straight from the cached tcgdex payload
     * (`cards.raw`) so no schema change is needed to show them. Only
     * keys that are present make it to the page.
     *
     * @param  array<array-key, mixed>  $raw
     * @return array<string, string>
     */
    private function facts(array $raw): array
    {
        $facts = [];
        $types = array_filter(TcgdexPayload::map($raw, 'types'), is_string(...));
        $dexIds = array_filter(TcgdexPayload::map($raw, 'dexId'), is_scalar(...));
        $legal = array_keys(array_filter(TcgdexPayload::map($raw, 'legal')));
        $labels = ['illustrator' => 'Illustrator', 'types' => 'Type', 'hp' => 'HP', 'stage' => 'Stage', 'dexId' => 'Pokédex', 'regulationMark' => 'Regulation mark'];

        foreach ($labels as $key => $label) {
            $value = match ($key) {
                'types' => implode(' / ', $types),
                'dexId' => implode(', ', array_map(fn (int|float|string|bool $n): string => '#'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), $dexIds)),
                default => (string) TcgdexPayload::scalar($raw, $key),
            };

            // '0' counts as nothing, as tcgdex's own empty fields do.
            if (! empty($value)) {
                $facts[$label] = $value;
            }
        }

        if ($legal !== []) {
            $facts['Legal in'] = implode(', ', array_map(fn (int|string $format): string => ucfirst((string) $format), $legal));
        }

        return $facts;
    }
}
