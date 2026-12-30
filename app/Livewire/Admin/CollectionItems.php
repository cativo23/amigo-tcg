<?php

declare(strict_types=1);

namespace App\Livewire\Admin;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Support\CardKind;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Support\Cast;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection as SupportCollection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
final class CollectionItems extends Component
{
    use WithPagination;

    private const VALUE_SORT_ROW_LIMIT = 1000;

    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'condition', except: '')]
    public string $conditionFilter = '';

    #[Url(as: 'variant', except: '')]
    public string $variantFilter = '';

    #[Url(as: 'type', except: '')]
    public string $typeFilter = '';

    #[Url(as: 'review', except: false)]
    public bool $needsReviewOnly = false;

    #[Url(except: 'value')]
    public string $sort = 'value';

    private const SORTS = ['value', 'name', 'newest'];

    /**
     * Whether the collector's page is visible to anyone but themselves.
     * Every creation path (this component's own save(), Import, the
     * seeder) defaults a brand-new Collection to false — there was never
     * a way to change it afterward anywhere in the app until this.
     */
    public bool $isPublic = false;

    public function mount(): void
    {
        $this->isPublic = $this->resolveCollection()->is_public;
    }

    /**
     * Same firstOrCreate identity (user_id + 'my-collection' slug) every
     * other collection-touching component uses — AddCollectionItem,
     * Import. A user with no items yet still gets a real row here so
     * the toggle has something to persist to before they've added
     * anything.
     */
    private function resolveCollection(): Collection
    {
        return Collection::firstOrCreate(
            ['user_id' => auth()->id(), 'slug' => 'my-collection'],
            ['name' => 'My Collection', 'is_public' => false],
        );
    }

    /**
     * One parameterless action per option rather than a toggle or a
     * setVisibility($bool): a double-click on "Public" can never land the
     * collection back on private, and there is no client-supplied value
     * for PHP's loose bool coercion to misread (the string "false" is
     * truthy).
     */
    public function makePublic(): void
    {
        $this->applyVisibility(true);
    }

    public function makePrivate(): void
    {
        $this->applyVisibility(false);
    }

    private function applyVisibility(bool $public): void
    {
        $this->isPublic = $public;
        $this->resolveCollection()->update(['is_public' => $public]);

        $this->dispatch('visibility-saved');
    }

    /**
     * Receiving the editor's event is the whole job: Livewire re-renders
     * the list after any action, so the counts and totals reflect the edit.
     */
    #[On('card-copies-changed')]
    public function refreshAfterCardChange(): void {}

    public function sortBy(string $sort): void
    {
        if (in_array($sort, self::SORTS, true)) {
            $this->sort = $sort;
            $this->resetPage();
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedConditionFilter(): void
    {
        $this->resetPage();
    }

    public function updatedVariantFilter(): void
    {
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
    {
        $this->resetPage();
    }

    public function updatedNeedsReviewOnly(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        // Card-editor actions run in the CardEditor child and never reach
        // this method. It re-runs for list changes (search, filters, sort,
        // paging) and when the editor reports a changed card, which is what
        // keeps the counts and totals current.

        // Reached only through Collection::items(), which is scoped via
        // Collection's TenantScope — never query CollectionItem::query()
        // directly here, that would bypass the tenant filter entirely.
        $collectionIds = Collection::query()->pluck('id');

        $itemsQuery = CollectionItem::query()
            ->whereIn('collection_id', $collectionIds);

        if ($this->search !== '') {
            $term = '%'.trim($this->search).'%';
            $itemsQuery->where(function ($q) use ($term) {
                $q->whereHas('card', fn ($cq) => $cq->where('name', 'ilike', $term))
                    ->orWhereHas('card.set', fn ($sq) => $sq->where('name', 'ilike', $term))
                    ->orWhere('notes', 'ilike', $term);
            });
        }

        if ($this->conditionFilter !== '') {
            $itemsQuery->where('condition', $this->conditionFilter);
        }

        if ($this->variantFilter === '__none__') {
            $itemsQuery->whereNull('variant');
        } elseif ($this->variantFilter !== '') {
            $itemsQuery->where('variant', $this->variantFilter);
        }

        // Offered from every card the owner holds, not from the filtered list,
        // and only an offered kind narrows it.
        $kinds = $this->ownedKinds($collectionIds);
        if (! CardKind::offers($kinds, $this->typeFilter)) {
            $this->typeFilter = '';
        }
        if ($this->typeFilter !== '') {
            $itemsQuery->whereHas('card', fn ($q) => CardKind::apply($q, $this->typeFilter));
        }

        if ($this->needsReviewOnly) {
            $itemsQuery->where('needs_variant_review', true);
        }

        $resolver = new CardPriceResolver;

        // Bounded by a real personal collection's size (dozens–low
        // hundreds) — same ceiling the old single-item 'value' sort
        // already assumed. Grouping-then-paginating can't be expressed as
        // a single SQL query here: market_minor lives on a separate
        // priceSnapshots relation CardPriceResolver walks in PHP, so the
        // aggregate a card-row sorts/pages by can only be computed after
        // every matching item is loaded.
        $allItems = $itemsQuery->orderBy('card_id')->orderBy('id')->limit(self::VALUE_SORT_ROW_LIMIT)->get();
        $this->attachPricedCards($allItems, $collectionIds);

        // A count exactly at the ceiling means the query was almost
        // certainly cut off mid-result (rather than the collection
        // coincidentally having precisely this many matching rows) — the
        // view uses this to surface an honest notice instead of silently
        // dropping items, undercounting totals, or splitting a card's own
        // item set mid-group.
        $possiblyTruncated = $allItems->count() === self::VALUE_SORT_ROW_LIMIT;

        $groups = $allItems->groupBy('card_id')->map(function ($items) use ($resolver) {
            $valued = $items->map(function (CollectionItem $item) use ($resolver) {
                // resolveForVariant, not resolve(): each item IS a
                // specific variant — the card-level chain would price
                // every item for this card identically regardless of
                // which variant it actually is.
                $snapshot = $resolver->resolveForVariant($item->card, $item->variant);
                // Transient, view-only attributes on a real Eloquent model —
                // never pass this item to save()/update() after this point,
                // it would try to persist these as real columns.
                $item->setAttribute('_valueMinor', $snapshot?->market_minor);

                return $item;
            });

            $pricedItems = $valued->filter(fn (CollectionItem $i) => $i->getAttribute('_valueMinor') !== null);
            $totalValueMinor = $pricedItems->isNotEmpty()
                ? Cast::int($pricedItems->sum(fn (CollectionItem $i): int => Cast::int($i->getAttribute('_valueMinor')) * $i->quantity))
                : null;

            return (object) [
                'card' => $valued->firstOrFail()->card,
                'items' => $valued->sortBy('variant')->values(),
                'totalQuantity' => Cast::int($valued->sum('quantity')),
                'totalValueMinor' => $totalValueMinor,
                'needsReview' => $valued->contains(fn (CollectionItem $i) => $i->needs_variant_review),
                'newestAt' => $valued->max('created_at'),
            ];
        })->values();

        $groups = (match ($this->sort) {
            'name' => $groups->sortBy(fn ($g) => $g->card->name),
            'newest' => $groups->sortByDesc('newestAt'),
            // By value, highest first; a group with nothing priced has no
            // number to rank by and goes last.
            default => $groups->sort(fn ($a, $b) => ($b->totalValueMinor ?? -1) <=> ($a->totalValueMinor ?? -1)),
        })->values();

        $perPage = 24;
        $page = $this->getPage();
        $paged = $groups->slice(($page - 1) * $perPage, $perPage)->values();

        $cardGroups = new LengthAwarePaginator(
            $paged,
            $groups->count(),
            $perPage,
            $page,
            // This route only ever renders this one component — hardcode
            // it rather than trust the paginator's default path
            // inference, which resolved to "/" instead of "/admin" here.
            ['path' => route('admin.collection.index')],
        );

        return view('livewire.admin.collection-items', [
            'cardGroups' => $cardGroups,
            'kinds' => $kinds,
            // The base prints are always offered; a special print only
            // once this user's own collections hold one.
            'specialVariantOptions' => CollectionItem::query()
                ->whereIn('collection_id', $collectionIds)
                ->whereNotNull('variant')
                ->whereNotIn('variant', CardEditor::KNOWN_VARIANTS)
                ->distinct()
                ->orderBy('variant')
                ->pluck('variant')
                ->filter(fn (mixed $v): bool => is_string($v) && CardVariants::isValid($v))
                ->values(),
            'totalCards' => $groups->count(),
            'totalCopies' => Cast::int($groups->sum('totalQuantity')),
            'possiblyTruncated' => $possiblyTruncated,
        ]);
    }

    /**
     * The card kinds these collections hold, read as the few distinct
     * combinations of payload fields rather than every card's payload.
     *
     * @param  SupportCollection<int, mixed>  $collectionIds
     * @return array<string, array<string, string>>
     */
    private function ownedKinds(SupportCollection $collectionIds): array
    {
        $rows = Card::query()
            ->whereIn('id', CollectionItem::query()->whereIn('collection_id', $collectionIds)->select('card_id'))
            ->toBase()
            ->selectRaw(<<<'SQL'
                distinct raw->>'category' as "category", raw->>'stage' as "stage",
                raw->>'trainerType' as "trainerType", raw->>'energyType' as "energyType"
                SQL)
            ->get();

        return CardKind::options($rows->map(fn (object $row) => (array) $row));
    }

    /**
     * Gives each item its card, priced from the rows that decide a current
     * price (DecidingPriceRows). The rows are loaded for every card the
     * owner holds, up to the row ceiling, not for the cards a search or a
     * filter matched: the cache entry is keyed on the exact card set, so
     * one set per owner means one entry however the list is narrowed. A
     * matched card past that ceiling (only in a collection of more than
     * VALUE_SORT_ROW_LIMIT distinct cards) is loaded on its own.
     *
     * @param  EloquentCollection<int, CollectionItem>  $items
     * @param  SupportCollection<int, mixed>  $collectionIds
     */
    private function attachPricedCards(EloquentCollection $items, SupportCollection $collectionIds): void
    {
        if ($items->isEmpty()) {
            return;
        }

        $loader = app(DecidingPriceRows::class);
        $ownedIds = CollectionItem::query()
            ->whereIn('collection_id', $collectionIds)
            ->distinct()
            ->orderBy('card_id')
            ->limit(self::VALUE_SORT_ROW_LIMIT)
            ->pluck('card_id');
        $cards = $loader->loadOnto(Card::query()->with('set')->whereKey($ownedIds)->get())->keyBy('id');
        $missing = $items->pluck('card_id')->unique()->diff($cards->keys())->values();

        if ($missing->isNotEmpty()) {
            $cards = $cards->union($loader->loadOnto(Card::query()->with('set')->whereKey($missing)->get())->keyBy('id'));
        }

        $items->each(fn (CollectionItem $item) => $item->setRelation('card', $cards->get($item->card_id)));
    }
}
