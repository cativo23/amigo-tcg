<?php

declare(strict_types=1);

namespace App\Livewire\Gallery;

use App\Livewire\Gallery\Concerns\ResolvesPublicCollection;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Support\CardKind;
use App\Modules\Catalog\Support\ChartRange;
use App\Modules\Catalog\Support\PriceChart;
use App\Modules\Catalog\Support\Rarity;
use App\Modules\Collection\Services\CollectionCover;
use App\Modules\Collection\Services\CollectionMovers;
use App\Modules\Collection\Services\CollectionValueSeries;
use App\Modules\Collection\Services\PublicCollection;
use App\Modules\Collection\Services\Valuation;
use App\Support\Cast;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The collection itself — every card the collector shows publicly, in one binder sheet behind set divider tabs.
 * This is the front door of a gallery; sets are a way to slice it.
 */
#[Layout('layouts.revamp')]
final class Index extends Component
{
    use ResolvesPublicCollection;

    /** How many cards load at a time; the gallery uses infinite scroll
     * (load more on scroll), not page-number pagination.
     */
    private const PER_PAGE = 24;

    private const SORTS = ['value', 'newest', 'number', 'name'];

    /** How many of the priciest cards the Top cards shelf shows. */
    private const SHELF = 6;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'value')]
    public string $sort = 'value';

    #[Url(as: 'set', except: '')]
    public string $setFilter = '';

    #[Url(as: 'rarity', except: '')]
    public string $rarityFilter = '';

    #[Url(as: 'type', except: '')]
    public string $typeFilter = '';

    /** How many of the filtered/sorted cards are currently loaded. */
    public int $take = self::PER_PAGE;

    public function mount(string $username): void
    {
        $this->resolveTargetUser($username);
    }

    public function loadMore(): void
    {
        $this->take += self::PER_PAGE;
    }

    public function sortBy(string $sort): void
    {
        if (in_array($sort, self::SORTS, true)) {
            $this->sort = $sort;
            $this->take = self::PER_PAGE;
        }
    }

    /** A divider tab: '' is All. */
    public function selectSet(string $set): void
    {
        $this->setFilter = $set;
        $this->take = self::PER_PAGE;
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'setFilter', 'rarityFilter', 'typeFilter');
        $this->take = self::PER_PAGE;
    }

    public function updatedSearch(): void
    {
        $this->take = self::PER_PAGE;
    }

    public function updatedSetFilter(): void
    {
        $this->take = self::PER_PAGE;
    }

    public function updatedRarityFilter(): void
    {
        $this->take = self::PER_PAGE;
    }

    public function updatedTypeFilter(): void
    {
        $this->take = self::PER_PAGE;
    }

    public function render(): View
    {
        $public = $this->publicCollection();
        $resolver = new CardPriceResolver;
        $valuation = new Valuation($resolver);

        // Collection-wide stats (value, rarities, most valuable
        // card) reflect the WHOLE collection, never the grid's current
        // filter/scroll position — same "stats vs grid" split Show.php
        // already uses. Bounded by the cap.
        //
        // The cover loads the cards once, and the grid below reuses them
        // (keyed by id) instead of loading them again. Their price rows are
        // the ones that decide current prices (see DecidingPriceRows), which
        // every figure on this page is.
        $prices = app(DecidingPriceRows::class);
        $cover = (new CollectionCover(new CollectionValueSeries($valuation)))->for($public, ChartRange::OneMonth);
        $allCards = $cover->cards->keyBy('id');
        // Distinct cards, unfiltered. $allCards stops at the cap, so a collection that fills it is counted.
        $collectionTotal = $allCards->count() < PublicCollection::MAX_CARDS ? $allCards->count() : $public->cardsQuery()->count();
        $headlines = $allCards->map(fn (Card $card) => $valuation->headlineSnapshot($card));
        // The biggest sets lead the divider tabs, the newest release among equals.
        $sets = $public->setsQuery()->orderByDesc('released_on')->get()->sortByDesc('owned_card_count')->values();

        $movers = (new CollectionMovers($valuation, $resolver))->rank($cover->cards, $headlines);
        $chart = $cover->totalMinor === null ? null : PriceChart::plot($cover->points(), maxStep: ChartRange::OneMonth->stride());

        // The priciest cards, at their single-copy price: the price each tile shows.
        $shelf = $cover->totalMinor === null ? collect() : $allCards
            ->map(fn (Card $card) => ['card' => $card, 'snapshot' => $headlines->get($card->id)])
            ->filter(fn (array $e) => $e['snapshot']?->market_minor !== null)
            ->sort(fn (array $a, array $b) => [$b['snapshot']->market_minor, $a['card']->id] <=> [$a['snapshot']->market_minor, $b['card']->id])
            ->take(self::SHELF)->values()
            ->map(fn (array $e) => $e + ['weekDelta' => $resolver->weekDeltaFor($e['card'], $e['snapshot']), 'items' => $e['card']->collectionItems]);
        // A shelf that holds the whole collection says nothing the grid does not.
        $shelf = $shelf->count() < $collectionTotal ? $shelf : collect();
        $topEntry = $allCards
            ->map(fn (Card $card) => ['card' => $card, 'valueMinor' => $headlines->get($card->id)?->market_minor])
            ->sortByDesc(fn ($e) => $e['valueMinor'] ?? -1)
            ->first();
        // tcgdex emits the literal string "None" for promos and other
        // unrated prints — plain ->filter() only strips null/'', so
        // "None" survived as a selectable-but-blank-labeled filter
        // option (Rarity::label() already renders it as '', which is
        // what made the dropdown option look empty) and, worse, filtering
        // by it matched only cards with that literal string, hiding
        // every properly-rated card. Use the same "is this a real
        // rarity" definition Rarity::label() already encodes.
        $rarities = $allCards->pluck('rarity')->unique()
            ->map(fn (mixed $rarity): string => Cast::string($rarity))
            ->filter(fn (string $rarity) => Rarity::label($rarity) !== '')
            ->sort(fn (string $a, string $b) => Rarity::rank($a) <=> Rarity::rank($b) ?: strcmp($a, $b))->values();

        // Only a kind the collection offers narrows the grid: any other
        // value from the address would leave a filter with no control.
        $kinds = CardKind::options($allCards->map(fn (Card $card) => $card->raw));
        $type = CardKind::offers($kinds, $this->typeFilter) ? $this->typeFilter : '';

        // The grid itself: filters and (for name/newest/number) the sort
        // order are pushed into SQL, which only picks card ids — the
        // cards come from $allCards above, so their deciding price rows are
        // loaded once per render, and only the loaded window ($this->take
        // of them) is priced for its delta.
        $gridQuery = $public->cardsQuery()->select('cards.id');

        // Columns are table-qualified: the 'number' sort joins sets, which
        // has its own name column.
        if ($this->search !== '') {
            // Postgres' LIKE is case-sensitive; ILIKE is the case-insensitive form.
            $gridQuery->where('cards.name', 'ilike', '%'.trim($this->search).'%');
        }
        if ($this->setFilter !== '') {
            $gridQuery->whereHas('set', fn ($q) => $q->where('tcgdex_id', $this->setFilter));
        }
        if ($this->rarityFilter !== '') {
            $gridQuery->where('cards.rarity', $this->rarityFilter);
        }
        if ($type !== '') {
            CardKind::apply($gridQuery, $type);
        }

        // Unfiltered, the grid holds the whole collection: the cover's cards (or its count past the cap) already say how many.
        $isFiltered = $this->search !== '' || $this->setFilter !== '' || $this->rarityFilter !== '' || $type !== '';
        $totalEntries = $isFiltered ? (clone $gridQuery)->count() : $collectionTotal;
        match ($this->sort) {
            'newest' => $gridQuery
                ->withMax(['collectionItems as added_at' => fn ($q) => $public->scopeItems($q)], 'created_at')
                ->orderByDesc('added_at'),
            'number' => $gridQuery
                ->join('sets', 'sets.id', '=', 'cards.set_id')
                ->orderBy('sets.tcgdex_id')
                ->orderBy('cards.local_id'),
            // CardPriceResolver's variant-aware chain can't be expressed
            // as a SQL ORDER BY — take a bounded candidate set (a real
            // personal collection is nowhere near the cap) and sort it
            // in memory below. In id order, so the cap keeps the same
            // cards and equal values keep the same order on every render.
            'value' => $gridQuery->orderBy('cards.id'),
            default => $gridQuery->orderBy('cards.name'), // 'name'
        };

        // toBase()->get(), not pluck(): pluck() swaps the select list for
        // its one column, which would drop the 'newest' sort's added_at.
        //
        // Unfiltered and sorted by value, the candidates are the first MAX_CARDS
        // cards in id order, which is exactly what the cover loaded.
        $gridIds = ! $isFiltered && $this->sort === 'value'
            ? $allCards->keys()
            : $gridQuery
                ->take($this->sort === 'value' ? PublicCollection::MAX_CARDS : $this->take)
                ->toBase()->get()->map(fn (object $row) => $row->id);

        // Only a collection past the cap can match cards the stat band
        // did not load.
        $missingIds = $gridIds->diff($allCards->keys());
        $pool = $missingIds->isEmpty()
            ? $allCards
            : $allCards->union($prices->loadOnto($public->cardsQuery()->whereKey($missingIds)->get())->keyBy('id'));
        $headlineOf = fn (Card $card) => $headlines->has($card->id) ? $headlines->get($card->id) : $valuation->headlineSnapshot($card);

        $gridCards = $gridIds->map(fn ($id) => $pool->get($id))->filter();

        if ($this->sort === 'value') {
            $gridCards = $gridCards->sortByDesc(fn (Card $card) => $headlineOf($card)->market_minor ?? -1)
                ->take($this->take);
        }

        $entries = $gridCards->values()->map(fn (Card $card) => [
            'card' => $card,
            'snapshot' => $snapshot = $headlineOf($card),
            'weekDelta' => $resolver->weekDeltaFor($card, $snapshot),
            'items' => $card->collectionItems,
            'valueMinor' => $snapshot?->market_minor,
        ]);

        $name = $this->collectorName();

        return view('livewire.gallery.index', [
            'entries' => $entries,
            'totalEntries' => $totalEntries,
            'collectionTotal' => $collectionTotal,
            'perPage' => self::PER_PAGE,
            'hasMore' => $entries->count() < $totalEntries,
            'sets' => $sets,
            'cover' => $cover,
            'updatedAt' => $cover->asOf,
            'chart' => $chart,
            'movers' => $movers,
            'shelf' => $shelf,
            'topEntry' => $topEntry,
            'rarities' => $rarities,
            'kinds' => $kinds,
            'isFiltered' => $isFiltered,
            // Deliberately NOT $totalEntries === 0 — that reflects the
            // current search/set/rarity/type filter, so a search matching
            // nothing collapsed into the exact same "this collection has
            // no public cards at all" empty state as a genuinely empty
            // collection, dropping the whole toolbar (search box, Clear
            // button) along with it and leaving no way to undo the search
            // short of editing the URL by hand. $allCards is unfiltered.
            'collectionIsEmpty' => $allCards->isEmpty(),
            // The empty state's copy and CTA must branch on this — a
            // visitor and the collector looking at the exact same "no
            // public cards" state need different messages (the collector
            // has somewhere to go; a visitor doesn't).
            'isOwner' => $this->isOwnerViewing(),
        ])->layoutData([
            'title' => "{$name}'s collection",
            'description' => sprintf(
                '%s Pokémon TCG cards across %s sets, catalogued with live market value.',
                $collectionTotal,
                $sets->count(),
            ),
            'ogImage' => $topEntry['card']->official_image_url ?? null,
            'isOwner' => $this->isOwnerViewing(),
        ]);
    }
}
