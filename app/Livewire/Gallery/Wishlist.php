<?php

declare(strict_types=1);

namespace App\Livewire\Gallery;

use App\Livewire\Gallery\Concerns\ResolvesPublicCollection;
use App\Modules\Catalog\Contracts\CardCatalogProvider;
use App\Modules\Catalog\Data\CardSummaryData;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\CatalogSyncService;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Collection\Models\WishlistItem;
use App\Modules\Collection\Services\PublicWishlist;
use App\Modules\Collection\Services\WishlistAddResult;
use App\Modules\Collection\Services\WishlistService;
use App\Support\Cast;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * A collector's list of cards to find, each at its current price. The owner
 * also adds, removes, sets target prices and publishes it. Anyone else reads a
 * published list without targets or controls, and otherwise gets the same 404
 * as a page that does not exist.
 */
#[Layout('layouts.revamp')]
final class Wishlist extends Component
{
    use ResolvesPublicCollection;

    public const ADD_LIMIT_PER_MINUTE = 60;

    public const SEARCH_LIMIT_PER_MINUTE = 30;

    /** Cards one member may bring into the shared catalogue in a day; each one joins the nightly price refresh. */
    public const SYNC_LIMIT_PER_DAY = 100;

    /** The catalogue provider's page size: a full page means there may be another. */
    private const RESULTS_PER_PAGE = 24;

    private const MAX_RESULTS = self::RESULTS_PER_PAGE * 10;

    public const FULL = 'Your wishlist is full (500 cards). Remove one to add another.';

    public const TOO_MANY = 'Too many cards added in a minute. Wait a moment, then try again.';

    private const ADD_FAILED = 'Could not add this card right now. Please try again.';

    private const SYNC_LIMIT_REACHED = 'You’ve added the most new cards allowed for today. Cards already in the catalogue can still be added.';

    private const SEARCH_FAILED = 'Could not search right now. Please try again.';

    /** Filters the list by card name. */
    public string $search = '';

    /** What the add dialog searches the catalogue for. */
    public string $cardSearch = '';

    /** @var array<int, CardSummaryData> */
    #[Locked]
    public array $results = [];

    /** @var array<string, string> set names of the results, by tcgdex set id */
    #[Locked]
    public array $resultSetNames = [];

    #[Locked]
    public ?int $pickedCardId = null;

    #[Locked]
    public ?string $pickedTcgdexId = null;

    /** @var list<string> the picked card's print keys */
    #[Locked]
    public array $printOptions = [];

    /** A print key, or '' for any print. */
    public string $variant = '';

    public bool $searched = false;

    /** The name behind the listed results, so later pages match them whatever the box says now. */
    #[Locked]
    public string $resultsQuery = '';

    #[Locked]
    public int $resultsPage = 1;

    #[Locked]
    public bool $hasMoreResults = false;

    public string $notice = '';

    #[Locked]
    public ?int $targetWantId = null;

    /** The target being typed, in dollars. */
    public string $targetInput = '';

    public function mount(string $username): void
    {
        $this->resolveTargetUser($username);
        $this->guardView();
    }

    public function runSearch(CardCatalogProvider $provider): void
    {
        $this->guard();
        $this->reset('results', 'resultSetNames', 'pickedCardId', 'pickedTcgdexId', 'printOptions', 'variant', 'searched', 'notice', 'resultsQuery', 'resultsPage', 'hasMoreResults');

        $query = trim($this->cardSearch);

        if ($query === '' || mb_strlen($query) > 100) {
            return;
        }

        if (! $this->attempt('search', self::SEARCH_LIMIT_PER_MINUTE)) {
            $this->notice = self::SEARCH_FAILED;

            return;
        }

        try {
            $this->results = $provider->searchCardsByName($query, null);
        } catch (Throwable $e) {
            report($e);
            $this->notice = self::SEARCH_FAILED;

            return;
        }

        $this->searched = true;
        $this->resultsQuery = $query;
        $this->hasMoreResults = count($this->results) >= self::RESULTS_PER_PAGE;
        $this->resultSetNames = self::setNamesFor($this->results);
    }

    public function loadMore(CardCatalogProvider $provider): void
    {
        $this->guard();

        if (! $this->hasMoreResults) {
            return;
        }

        $this->notice = '';

        if (! $this->attempt('search', self::SEARCH_LIMIT_PER_MINUTE)) {
            $this->notice = self::SEARCH_FAILED;

            return;
        }

        try {
            $page = $provider->searchCardsByName($this->resultsQuery, null, $this->resultsPage + 1);
        } catch (Throwable $e) {
            report($e);
            $this->notice = self::SEARCH_FAILED;

            return;
        }

        $this->resultsPage++;
        $this->results = [...$this->results, ...$page];
        $this->resultSetNames = [...$this->resultSetNames, ...self::setNamesFor($page)];
        $this->hasMoreResults = count($page) >= self::RESULTS_PER_PAGE && count($this->results) < self::MAX_RESULTS;
    }

    /** Only a listed result can be picked; one the catalogue does not hold yet is synced here. */
    public function pick(string $tcgdexId, CatalogSyncService $sync, WishlistService $wishlist): void
    {
        $this->guard();
        $this->reset('pickedCardId', 'pickedTcgdexId', 'printOptions', 'variant', 'notice');

        if (collect($this->results)->doesntContain(fn (CardSummaryData $r) => $r->tcgdexId === $tcgdexId)) {
            return;
        }

        $card = Card::where('tcgdex_id', $tcgdexId)->first();

        if ($card === null) {
            if ($wishlist->isFull($this->targetUser->id)) {
                $this->notice = self::FULL;

                return;
            }

            if (! $this->attempt('sync', self::SYNC_LIMIT_PER_DAY, 86400)) {
                $this->notice = self::SYNC_LIMIT_REACHED;

                return;
            }

            try {
                $card = $sync->syncCard($tcgdexId);
            } catch (Throwable $e) {
                report($e);
                $this->notice = self::ADD_FAILED;

                return;
            }
        }

        $this->pickedCardId = $card->id;
        $this->pickedTcgdexId = $tcgdexId;
        $this->printOptions = self::printsOf($card);
    }

    public function addWant(WishlistService $wishlist): void
    {
        $this->guard();
        $this->notice = '';
        $card = $this->pickedCardId === null ? null : Card::find($this->pickedCardId);
        $variant = $this->variant === '' ? null : $this->variant;

        if ($card === null || ($variant !== null && ! in_array($variant, self::printsOf($card), true))) {
            return;
        }

        if (! $this->attempt('add', self::ADD_LIMIT_PER_MINUTE)) {
            $this->notice = self::TOO_MANY;

            return;
        }

        $this->notice = match ($wishlist->add($this->targetUser->id, $card, $variant)) {
            WishlistAddResult::Added => 'Added to your wishlist.',
            WishlistAddResult::Exists => 'Already on your wishlist.',
            WishlistAddResult::Owned => $variant === null ? 'You already have this card.' : 'You already have this print.',
            WishlistAddResult::Full => self::FULL,
        };
    }

    public function remove(int $itemId, WishlistService $wishlist): void
    {
        $this->guard();

        // An id that is gone, or never this member's, matches nothing: the list just redraws.
        $wishlist->remove($this->targetUser->id, $itemId);
        $this->resetDialog();
    }

    /** Drops what the add dialog last did; the search and its results stay. */
    public function resetDialog(): void
    {
        $this->guard();
        $this->reset('pickedCardId', 'pickedTcgdexId', 'printOptions', 'variant', 'notice');
    }

    public function editTarget(int $itemId): void
    {
        $this->guard();
        $this->resetErrorBag();
        $want = WishlistItem::query()->where('user_id', $this->targetUser->id)->find($itemId);
        $this->targetWantId = $want?->id;
        $this->targetInput = $want?->target_minor === null ? '' : number_format($want->target_minor / 100, 2, '.', '');
    }

    public function saveTarget(WishlistService $wishlist): void
    {
        $this->guard();

        if ($this->targetWantId === null) {
            return;
        }

        $this->validate(
            ['targetInput' => 'required|numeric|decimal:0,2|min:0.01|max:1000000'],
            ['targetInput.*' => 'Enter a price from $0.01 to $1,000,000, with at most two decimals.'],
        );

        $wishlist->setTarget($this->targetUser->id, $this->targetWantId, (int) round((float) $this->targetInput * 100));
        $this->dispatch('target-saved');
    }

    public function removeTarget(WishlistService $wishlist): void
    {
        $this->guard();

        if ($this->targetWantId === null) {
            return;
        }

        $wishlist->setTarget($this->targetUser->id, $this->targetWantId, null);
        $this->dispatch('target-saved');
    }

    /**
     * Publishing needs a wishlist. Taking a list back needs only being its
     * owner, so losing that right never leaves it published for good.
     */
    public function setPublic(bool $public): void
    {
        if ($public || ! $this->isOwnerViewing()) {
            $this->guard();
        }

        $this->targetUser->forceFill(['wishlist_is_public' => $public])->save();

        if (! $public && ! $this->canKeepWishlist()) {
            $this->redirectRoute('gallery.index', ['username' => $this->targetUser->username]);
        }
    }

    public function render(WishlistService $wishlist): View
    {
        // A filter keystroke updates the page without calling any action.
        $public = $this->guardView();
        $owner = $this->canKeepWishlist();
        $wants = $public === null || $owner ? $wishlist->visible($this->targetUser->id) : $public->wants();
        $published = PublicWishlist::for($this->targetUser) !== null;
        $resolver = new CardPriceResolver;

        // One read for every wanted card, whatever the filter shows.
        app(DecidingPriceRows::class)->loadOnto(new EloquentCollection($wants->map->card->unique('id')->values()->all()));

        $entries = $wants->map(function (WishlistItem $want) use ($resolver, $owner): array {
            $snapshot = $resolver->resolveForVariant($want->card, $want->variant);

            return [
                'id' => $want->id,
                'card' => $want->card,
                'print' => $want->variant === null ? 'Any print' : CardVariants::label($want->variant),
                'snapshot' => $snapshot,
                'weekDelta' => $resolver->weekDeltaFor($want->card, $snapshot),
                'target' => $owner ? $want->target_minor : null,
                'atTarget' => $owner && $want->target_minor !== null && $snapshot?->market_minor !== null
                    && $snapshot->market_minor <= $want->target_minor,
            ];
        });
        $prices = $entries->map(fn (array $e) => $e['snapshot']?->market_minor)->filter(fn (?int $minor) => $minor !== null);
        // With nothing left to filter the box is gone, and its text must not filter what is added next.
        if ($entries->isEmpty()) {
            $this->search = '';
        }

        $query = Str::lower(trim($this->search));

        return view('livewire.gallery.wishlist', [
            'entries' => $query === '' ? $entries : $entries->filter(fn (array $e) => str_contains(Str::lower($e['card']->name), $query)),
            'count' => $entries->count(),
            'priced' => $prices->count(),
            'total' => Cast::int($prices->sum()),
            // Told apart so an all-found list does not read as one never started.
            'hasHidden' => $owner && $entries->isEmpty() && WishlistItem::query()->where('user_id', $this->targetUser->id)->exists(),
            'owner' => $owner,
            'published' => $published,
            'canShare' => $owner || ($published && $this->isOwnerViewing()),
            'heading' => $owner ? 'Wishlist' : $this->collectorName().'’s wishlist',
        ])->layoutData([
            'title' => $owner ? 'Wishlist' : $this->collectorName().'’s wishlist',
            'isOwner' => $this->isOwnerViewing(),
        ]);
    }

    /** The owner, or anyone while the list is published. Returns the public read model when there is one. */
    private function guardView(): ?PublicWishlist
    {
        $public = PublicWishlist::for($this->targetUser);

        if ($public === null) {
            $this->guard();
        }

        return $public;
    }

    /** Owner only: every action asks, since a Livewire update does not rerun mount. */
    private function guard(): void
    {
        if (! $this->canKeepWishlist()) {
            throw new NotFoundHttpException;
        }
    }

    /** Counted and checked in one step, so parallel requests cannot all pass. */
    private function attempt(string $what, int $limit, int $seconds = 60): bool
    {
        return RateLimiter::hit("wishlist-{$what}:{$this->targetUser->id}", $seconds) <= $limit;
    }

    /**
     * @param  array<int, CardSummaryData>  $cards
     * @return array<string, string>
     */
    private static function setNamesFor(array $cards): array
    {
        /** @var array<string, string> $names sets.tcgdex_id and sets.name are non-null string columns */
        $names = Set::whereIn('tcgdex_id', array_map(fn (CardSummaryData $r) => $r->setTcgdexId, $cards))
            ->pluck('name', 'tcgdex_id')->all();

        return $names;
    }

    /** @return list<string> */
    private static function printsOf(Card $card): array
    {
        return array_values(CardVariants::available($card->variants ?? [], $card->raw ?? [], $card->inferred_variants));
    }
}
