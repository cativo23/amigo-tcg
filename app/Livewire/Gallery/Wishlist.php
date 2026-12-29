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
use App\Modules\Collection\Services\WishlistAddResult;
use App\Modules\Collection\Services\WishlistService;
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
 * The owner's private list of cards to find, each at its current price, and
 * the search that adds any card of the catalogue to it. Anyone else gets the
 * same 404 as a page that does not exist.
 */
#[Layout('layouts.revamp')]
final class Wishlist extends Component
{
    use ResolvesPublicCollection;

    public const ADD_LIMIT_PER_MINUTE = 60;

    public const SEARCH_LIMIT_PER_MINUTE = 30;

    public const FULL = 'Your wishlist is full (500 cards). Remove one to add another.';

    public const TOO_MANY = 'Too many cards added in a minute. Wait a moment, then try again.';

    private const ADD_FAILED = 'Could not add this card right now. Please try again.';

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

    public string $notice = '';

    public function mount(string $username): void
    {
        $this->resolveTargetUser($username);
        $this->guard();
    }

    public function runSearch(CardCatalogProvider $provider): void
    {
        $this->guard();
        $this->reset('results', 'resultSetNames', 'pickedCardId', 'pickedTcgdexId', 'printOptions', 'variant', 'searched', 'notice');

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
        $this->resultSetNames = Set::whereIn('tcgdex_id', array_map(fn (CardSummaryData $r) => $r->setTcgdexId, $this->results))
            ->pluck('name', 'tcgdex_id')->all();
    }

    /** Only a listed result can be picked; one the catalogue does not hold yet is synced here. */
    public function pick(string $tcgdexId, CatalogSyncService $sync): void
    {
        $this->guard();
        $this->reset('pickedCardId', 'pickedTcgdexId', 'printOptions', 'variant', 'notice');

        if (collect($this->results)->doesntContain(fn (CardSummaryData $r) => $r->tcgdexId === $tcgdexId)) {
            return;
        }

        $card = Card::where('tcgdex_id', $tcgdexId)->first();

        if ($card === null) {
            if (! $this->attempt('add', self::ADD_LIMIT_PER_MINUTE)) {
                $this->notice = self::TOO_MANY;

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

        abort_unless($wishlist->remove($this->targetUser->id, $itemId), 404);
    }

    public function render(WishlistService $wishlist): View
    {
        $wants = $wishlist->visible($this->targetUser->id);
        $resolver = new CardPriceResolver;

        // One read for every wanted card, whatever the filter shows.
        app(DecidingPriceRows::class)->loadOnto(new EloquentCollection($wants->map->card->unique('id')->values()->all()));

        $entries = $wants->map(function (WishlistItem $want) use ($resolver): array {
            $snapshot = $resolver->resolveForVariant($want->card, $want->variant);

            return [
                'id' => $want->id,
                'card' => $want->card,
                'print' => $want->variant === null ? 'Any print' : CardVariants::label($want->variant),
                'snapshot' => $snapshot,
                'weekDelta' => $resolver->weekDeltaFor($want->card, $snapshot),
            ];
        });
        $prices = $entries->map(fn (array $e) => $e['snapshot']?->market_minor)->filter(fn (?int $minor) => $minor !== null);
        $query = Str::lower(trim($this->search));

        return view('livewire.gallery.wishlist', [
            'entries' => $query === '' ? $entries : $entries->filter(fn (array $e) => str_contains(Str::lower($e['card']->name), $query)),
            'count' => $entries->count(),
            'priced' => $prices->count(),
            'total' => (int) $prices->sum(),
            // Told apart so an all-found list does not read as one never started.
            'hasHidden' => $entries->isEmpty() && WishlistItem::query()->where('user_id', $this->targetUser->id)->exists(),
        ])->layoutData([
            'title' => 'Wishlist',
            'isOwner' => true,
        ]);
    }

    private function guard(): void
    {
        if (! $this->canKeepWishlist()) {
            throw new NotFoundHttpException;
        }
    }

    private function attempt(string $what, int $perMinute): bool
    {
        $key = "wishlist-{$what}:{$this->targetUser->id}";

        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }

    /** @return list<string> */
    private static function printsOf(Card $card): array
    {
        return array_values(CardVariants::available($card->variants ?? [], $card->raw ?? [], $card->inferred_variants));
    }
}
