<?php

declare(strict_types=1);

namespace App\Livewire\Gallery;

use App\Livewire\Gallery\Concerns\ResolvesPublicCollection;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Support\Completion;
use App\Modules\Catalog\Support\PrintedStrip;
use App\Modules\Catalog\Support\Rarity;
use App\Modules\Catalog\Support\StripScale;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Services\CollectionTotal;
use App\Modules\Collection\Services\MasterSets;
use App\Modules\Collection\Services\Valuation;
use App\Modules\Collection\Services\WishlistAddResult;
use App\Modules\Collection\Services\WishlistService;
use App\Modules\Collection\Support\MasterBinder;
use App\Modules\Collection\Support\PocketImages;
use App\Support\Cast;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One set, every synced card in it: the collector's copies as the default
 * state, the gaps as empty pockets a visitor can switch on to see what is
 * still missing without the gaps competing with the collection.
 */
#[Layout('layouts.revamp')]
final class Show extends Component
{
    use ResolvesPublicCollection;

    private const SORTS = ['number', 'value', 'name', 'rarity'];

    /** The shelf of priciest cards only appears once the set holds more priced cards than it shows. */
    private const SHELF_SIZE = 4;

    public Set $set;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'number')]
    public string $sort = 'number';

    #[Url(as: 'rarity', except: '')]
    public string $rarityFilter = '';

    // Missing cards are opt-in, off by default: a set page opens on just
    // the collector's own cards, not the whole official checklist.
    #[Url(as: 'missing', except: false)]
    public bool $showMissing = false;

    public function toggleMissing(): void
    {
        $this->showMissing = ! $this->showMissing;
    }

    public function mount(string $username, string $setTcgdexId): void
    {
        $this->resolveTargetUser($username);

        $set = Set::where('tcgdex_id', $setTcgdexId)->first();

        // A set the collector has no public card from does not exist in
        // this gallery — 404, not an empty page.
        if ($set === null || ! $this->publicCollection()->ownsSet($set)) {
            throw new NotFoundHttpException;
        }

        $this->set = $set;
    }

    /** What the last pocket tap has to say when it changed nothing. */
    public string $wantNotice = '';

    public function toggleWant(int $cardId, WishlistService $wishlist): void
    {
        abort_unless($this->canKeepWishlist(), 404);
        $card = $this->set->cards()->findOrFail($cardId);
        $userId = $this->targetUser->id;
        $this->wantNotice = '';

        // Taking a want back is never limited: only adding can grow anything.
        if (isset($wishlist->wantedAmong($userId, [$card->id])[$card->id])) {
            $wishlist->removeCard($userId, $card->id);

            return;
        }

        // Counted and checked in one step, so parallel requests cannot all pass.
        if (RateLimiter::hit("wishlist-add:{$userId}", 60) > Wishlist::ADD_LIMIT_PER_MINUTE) {
            $this->wantNotice = Wishlist::TOO_MANY;

            return;
        }

        $this->wantNotice = match ($wishlist->add($userId, $card, null)) {
            WishlistAddResult::Owned => 'You already have this card.',
            WishlistAddResult::Full => Wishlist::FULL,
            default => '',
        };
    }

    public function sortBy(string $sort): void
    {
        if (in_array($sort, self::SORTS, true)) {
            $this->sort = $sort;
        }
    }

    /** Clear drops what narrows the grid; the order and the missing toggle stay. */
    public function clearFilters(): void
    {
        $this->reset('search', 'rarityFilter');
    }

    public function render(): View
    {
        $public = $this->publicCollection();
        $resolver = new CardPriceResolver;
        $valuation = new Valuation($resolver);

        // Every card of the set, loaded once with the price rows that decide
        // its current price (see DecidingPriceRows): the strip, the counts
        // and the owned value cover the whole set, and the grid is a slice
        // of these same cards, so no filter loads them a second time.
        $cards = app(DecidingPriceRows::class)->loadOnto($this->set->cards()
            ->with([
                'set',
                'collectionItems' => fn ($q) => $public->scopeItems($q)->orderBy('created_at'),
            ])
            ->get());
        $byNumber = $cards->sortBy(fn (Card $card) => self::numberKey($card))->values();
        $owns = fn (Card $card): bool => $card->collectionItems->isNotEmpty();
        $ownedCards = $byNumber->filter($owns)->values();

        // Search and rarity only choose which of those cards the grid shows.
        $matching = null;
        if ($this->search !== '' || $this->rarityFilter !== '') {
            $query = $this->set->cards();
            if ($this->search !== '') {
                // Postgres' LIKE is case-sensitive; ILIKE is the case-insensitive form.
                $query->where('name', 'ilike', '%'.trim($this->search).'%');
            }
            if ($this->rarityFilter !== '') {
                $query->where('rarity', $this->rarityFilter);
            }
            $matching = $query->pluck('id')->flip();
        }

        $totalCount = $this->set->card_count ?: $cards->count();
        // The collector's own choice for this set; a visitor sees the set the way they count it.
        $binder = app(MasterSets::class)->has($this->targetUser->id, $this->set->id)
            ? MasterBinder::of($byNumber, $totalCount, resolver: $resolver)
            : null;

        $rows = $binder === null
            ? $byNumber->toBase()->map(fn (Card $card): array => [
                'card' => $card,
                'snapshot' => $valuation->headlineSnapshot($card),
                'items' => $card->collectionItems,
                'owned' => $owns($card),
                'version' => null,
                'label' => '',
                'image' => null,
                'wantable' => true,
            ])
            : $this->pocketRows($binder, $resolver, PocketImages::for($cards->modelKeys()));

        $entries = $rows
            ->filter(fn (array $row): bool => ($this->showMissing || $row['owned']) && ($matching === null || $matching->has($row['card']->id)))
            ->map(fn (array $row): array => [
                ...$row,
                // A missing card's pocket shows its price, never a move.
                'weekDelta' => $row['owned'] ? $resolver->weekDeltaFor($row['card'], $row['snapshot']) : null,
            ]);

        $sorted = match ($this->sort) {
            'name' => $entries->sortBy(fn ($e) => $e['card']->name),
            'rarity' => $entries->sortBy(fn ($e) => $e['card']->rarity ?? ''),
            'value' => $entries->sortByDesc(fn ($e) => $e['snapshot']->market_minor ?? -1),
            default => $entries, // already in the set's number order
        };

        // Owned cards lead within the chosen order for every sort EXCEPT
        // "number", which stays the set's true order: owned and missing
        // interleaved by their real position.
        if ($this->sort !== 'number') {
            $sorted = $sorted->sortByDesc(fn (array $e): int => (int) $e['owned']);
        }
        $sorted = $sorted->values();

        $ownedCount = $ownedCards->count();
        $ownedTotal = $valuation->total($ownedCards);
        $mostValuable = $ownedCards
            ->map(fn (Card $card) => ['card' => $card, 'snapshot' => $valuation->headlineSnapshot($card)])
            ->filter(fn ($p) => $p['snapshot'] !== null && $p['snapshot']->market_minor !== null)
            ->sortByDesc(fn ($p) => $p['snapshot']->market_minor)
            ->first();

        // One card holding over half of the owned value is the page's one fact.
        $ranked = $ownedCards
            ->map(fn (Card $card) => ['card' => $card, 'minor' => $valuation->cardTotal($card) ?? 0])
            ->filter(fn (array $p) => $p['minor'] > 0)
            ->sortByDesc('minor')
            ->values();
        $topCard = $ranked->first();
        $callout = $topCard !== null && $ranked->count() >= 2 && $ownedTotal < $topCard['minor'] * 2
            ? sprintf('%s is %d%% of the set value.', $topCard['card']->name, round($topCard['minor'] / $ownedTotal * 100))
            : null;
        // The set's share of the collection, from the cached collection total (no price row of the rest of the
        // collection is read here). Only when the set is part of a larger whole: a set that is all of it,
        // or a figure past it (cards beyond the total's cap), says nothing.
        $collectionTotal = $ownedTotal > 0 ? app(CollectionTotal::class)->for($public) : 0;
        $share = $ownedTotal > 0 && $collectionTotal > $ownedTotal
            ? max(1, (int) round($ownedTotal / $collectionTotal * 100))
            : null;
        $shelf = $ranked->count() > self::SHELF_SIZE
            ? $ranked->take(self::SHELF_SIZE)->map(function (array $p) use ($valuation, $resolver) {
                $snapshot = $valuation->headlineSnapshot($p['card']);

                return [
                    'card' => $p['card'],
                    'snapshot' => $snapshot,
                    'weekDelta' => $resolver->weekDeltaFor($p['card'], $snapshot),
                    'items' => $p['card']->collectionItems,
                ];
            })
            : collect();

        // The completion figure is the sets list's too: it never rounds a real, nonzero owned count down to 0%.
        $strip = $binder === null ? $this->strip($byNumber, $totalCount) : $binder->strip;
        // What the rest of the set costs: one of each card not owned, at its pocket's price. Over the whole
        // set, never the grid, so a search or the toggle never changes it. Every strip slot not owned counts
        // as missing, the numbers the catalogue has not imported included: they are missing, just unpriced.
        $missing = $valuation->missingTotal($byNumber->reject($owns));
        $missingSlots = count(array_filter($strip, fn (array $slot) => $slot['state'] !== 'owned'));
        // The pockets the toggle can reveal: imported ones nothing fills. Cards the catalogue has not
        // imported are never pockets; they are the strip's absent slots.
        $missingCount = $cards->count() - $ownedCount;

        // A master set counts its pockets; the value figures above stay those of the copies held.
        if ($binder !== null) {
            $missingCount = count(array_filter($binder->pockets, fn (array $pocket): bool => ! $pocket['filled']));
            $missing = ['total' => $binder->missingTotal, 'priced' => $binder->missingPriced];
            $missingSlots = $binder->missing();
            $ownedCount = $binder->owned;
            $totalCount = $binder->total;
        }
        $percent = Completion::percent($ownedCount, $totalCount);

        // tcgdex's literal "None" (promos, unrated prints) is not a rarity
        // anyone can pick; the rest follow the printed ladder.
        $rarities = $cards->pluck('rarity')->unique()
            ->map(fn (mixed $rarity): string => Cast::string($rarity))
            ->filter(fn (string $rarity) => Rarity::label($rarity) !== '')
            ->sort(fn (string $a, string $b) => Rarity::rank($a) <=> Rarity::rank($b) ?: strcmp($a, $b))
            ->values();

        $name = $this->collectorName();

        // Null for everyone but the owner, whose pockets then carry no control at all.
        $wanted = $this->canKeepWishlist()
            ? app(WishlistService::class)->wantedAmong($this->targetUser->id, $cards->modelKeys())
            : null;

        return view('livewire.gallery.show', [
            'wanted' => $wanted,
            'master' => $binder !== null,
            'entries' => $sorted,
            'ownedCount' => $ownedCount,
            'totalCount' => $totalCount,
            'ownedTotal' => $ownedTotal,
            'callout' => $callout,
            'share' => $share,
            'shelf' => $shelf,
            'mostValuable' => $mostValuable,
            'rarities' => $rarities,
            'missingCount' => $missingCount,
            'missingTotal' => $missing['total'],
            'missingPriced' => $missing['priced'],
            'missingSlots' => $missingSlots,
            'percent' => $percent,
            'strip' => $strip,
            'ticks' => StripScale::ticks(count($strip)),
            'setCode' => $this->set->display_code,
            'isFiltered' => $this->search !== '' || $this->rarityFilter !== '',
            'canEditSet' => $this->isOwnerViewing() && auth()->user()?->can('use-collection') === true,
        ])->layoutData([
            'title' => "{$this->set->name} · {$name}'s collection",
            'description' => sprintf(
                '%s of %s %s from %s%s in %s\'s Pokémon TCG %s.',
                $ownedCount,
                $totalCount,
                $binder === null ? 'cards' : 'versions',
                $this->set->name,
                $this->set->series ? " ({$this->set->series})" : '',
                $name,
                $binder === null ? 'collection' : 'master set',
            ),
            'ogImage' => $mostValuable['card']->official_image_url ?? $this->set->safe_logo_url,
            'isOwner' => $this->isOwnerViewing(),
        ]);
    }

    /**
     * A master set's rows, one per pocket in card order. After a card's
     * pockets come the copies that fill none, one row per print, so a copy
     * that counts in the value is never missing from the page.
     *
     * @param  array<int, array<string, string>>  $images  see PocketImages::for()
     * @return Collection<int, array{card: Card, snapshot: ?CardPriceSnapshot, items: Collection<int, CollectionItem>, owned: bool, version: ?string, label: string, image: ?string, wantable: bool}>
     */
    private function pocketRows(MasterBinder $binder, CardPriceResolver $resolver, array $images): Collection
    {
        $rows = [];

        foreach (collect($binder->pockets)->groupBy(fn (array $pocket): int => $pocket['card']->id) as $pockets) {
            $card = $pockets->firstOrFail()['card'];
            // A want is per card, so it is offered once, and only while no copy is held.
            $wantable = $card->collectionItems->isEmpty();
            $placed = [];

            foreach ($pockets as $pocket) {
                $several = $pocket['label'] !== '';
                $placed = [...$placed, ...array_map(fn (CollectionItem $item): int => $item->id, $pocket['items'])];
                $rows[] = [
                    'card' => $card,
                    'snapshot' => $pocket['snapshot'],
                    'items' => collect($pocket['items']),
                    'owned' => $pocket['filled'],
                    'version' => $several ? $pocket['variant'] : null,
                    'label' => $pocket['label'],
                    'image' => $images[$card->id][$pocket['variant'] ?? ''] ?? null,
                    'wantable' => $wantable,
                ];
                $wantable = false;
            }

            foreach ($card->collectionItems->whereNotIn('id', $placed)->groupBy(fn (CollectionItem $item): string => (string) $item->variant) as $variant => $items) {
                $rows[] = [
                    'card' => $card,
                    'snapshot' => $resolver->resolveForVariant($card, $variant === '' ? null : (string) $variant),
                    'items' => $items->values()->toBase(),
                    'owned' => true,
                    'version' => 'other-'.$variant,
                    'label' => $variant === '' ? 'No version set' : CardVariants::label((string) $variant),
                    'image' => null,
                    'wantable' => false,
                ];
            }
        }

        return collect($rows);
    }

    /**
     * The printed strip's slots, from the rule shared with the sets list (`PrintedStrip`): numbered cards at
     * their number, lettered ones after, every position the catalogue has not imported an absent slot.
     * The one place this page calls it.
     *
     * @param  Collection<int, Card>  $byNumber  every imported card of the set, collectionItems loaded
     * @return list<array{number: ?string, state: 'owned'|'missing'|'absent'}>
     */
    private function strip(Collection $byNumber, int $total): array
    {
        $imported = $byNumber->map(fn (Card $card) => [
            'number' => (string) $card->local_id,
            'owned' => $card->collectionItems->isNotEmpty(),
        ])->all();

        return PrintedStrip::slots($imported, $total);
    }

    /** The set's own order: numbers compare zero-padded, so "3" sorts before "116". */
    private static function numberKey(Card $card): string
    {
        return str_pad((string) $card->local_id, 5, '0', STR_PAD_LEFT);
    }
}
