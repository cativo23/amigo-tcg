<?php

declare(strict_types=1);

namespace App\Livewire\Admin;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Support\Rarity;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Services\CollectionService;
use App\Modules\Collection\Services\MasterSets;
use App\Modules\Collection\Services\Valuation;
use App\Modules\Collection\Support\MasterBinder;
use App\Modules\Collection\Support\PocketImages;
use App\Modules\Collection\Support\VariantChips;
use App\Support\Cast;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Every local card of one set for the signed-in owner: what they have,
 * and the gaps. Copies are read through Collection's TenantScope, so a
 * private collection works and another user's copies never show.
 *
 * @phpstan-type Entry array{card: Card, snapshot: ?CardPriceSnapshot, owned: bool, quantity: int, chips: list<array{variant: ?string, label: string, count: int}>,
 *     version: ?string, label: string, image: ?string, items: list<CollectionItem>, unfilled: int}
 *
 * `version` and `label` are set only for one of several pockets of a card in a
 * master set.
 */
#[Layout('layouts.app')]
final class SetGrid extends Component
{
    private const SORTS = ['number', 'value', 'name', 'rarity'];

    public const QUICK_ADD_LIMIT_PER_MINUTE = 120;

    // How long a quick add stays undoable; a little longer than the toast.
    public const UNDO_WINDOW_SECONDS = 30;

    // How long the per-card lock is held at most: well past the longest a
    // locked callback can run, so a slow one never loses it mid-way.
    private const CARD_LOCK_TTL_SECONDS = 10;

    // How long a tap waits for the per-card lock; lowered by tests that hold it.
    public static int $lockWaitSeconds = 2;

    private const BUSY = ['ok' => false, 'message' => 'Busy, try again.'];

    #[Locked]
    public Set $set;

    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'rarity', except: '')]
    public string $rarityFilter = '';

    // Missing cards are shown by default: this screen exists to fill gaps.
    #[Url(as: 'hide-missing', except: false)]
    public bool $hideMissing = false;

    #[Url(except: 'number')]
    public string $sort = 'number';

    public function mount(string $setTcgdexId): void
    {
        $set = Set::where('tcgdex_id', $setTcgdexId)->first();

        if ($set === null) {
            throw new NotFoundHttpException;
        }

        $this->set = $set;
    }

    /** Count this set by version or by card, for the signed-in collector only. */
    public function setMaster(bool $master): void
    {
        app(MasterSets::class)->mark((int) auth()->id(), $this->set->id, $master);
    }

    public function toggleMissing(): void
    {
        $this->hideMissing = ! $this->hideMissing;
    }

    /**
     * Receiving the editor's event is the whole job: Livewire re-renders
     * the grid after any action, so chips and tile counts reflect the edit.
     */
    #[On('card-copies-changed')]
    public function refreshAfterCardChange(): void {}

    public function sortBy(string $sort): void
    {
        if (in_array($sort, self::SORTS, true)) {
            $this->sort = $sort;
        }
    }

    /**
     * Adds one Near Mint, ungraded copy of $variant and reports what the
     * database now holds, so the page only ever shows a +1 the server
     * confirmed. The card, the variant and the collection are all
     * re-resolved here; nothing the browser sends is trusted.
     *
     * Accepts any variant the tile shows a chip for: a print the card
     * offers, a stored key the owner already holds (a hand-entered custom
     * print, even one whose key is not a well-formed variant), or no
     * variant when the card lists no prints or the owner already holds
     * unspecified copies. Anything else is refused.
     *
     * @return array{ok: bool, message?: string, itemId?: int, created?: bool, variantCount?: int, cardTotal?: int}
     */
    #[Renderless]
    public function quickAdd(int $cardId, ?string $variant = null): array
    {
        $key = 'quick-add:'.auth()->id();

        if (RateLimiter::tooManyAttempts($key, self::QUICK_ADD_LIMIT_PER_MINUTE)) {
            return ['ok' => false, 'message' => 'Slow down: too many adds in a minute.'];
        }

        $card = $this->set->cards()->whereKey($cardId)->first();

        if ($card === null) {
            return ['ok' => false, 'message' => 'That card is not in this set.'];
        }

        $variant = CollectionService::nullIfEmpty($variant);

        $offered = CardVariants::available($card->variants ?? [], $card->raw ?? [], $card->inferred_variants);
        $held = CollectionItem::query()
            ->whereIn('collection_id', Collection::query()->pluck('id'))
            ->where('card_id', $card->id)
            ->pluck('variant')
            ->map(fn (mixed $held): ?string => CollectionService::nullIfEmpty(is_string($held) ? $held : null))
            ->all();

        $allowed = $variant === null
            ? $offered === [] || in_array(null, $held, true)
            : in_array($variant, $offered, true) || in_array($variant, $held, true);

        if (! $allowed) {
            return ['ok' => false, 'message' => 'That card does not come in that print.'];
        }

        // The add and its ledger entry happen under one lock, so an undo of
        // the same card never sees the new copy without its pending unit.
        // The collection and the rate-limit hit are part of the locked work:
        // a busy answer creates nothing and costs no attempt. The limit is
        // checked before the lock, so requests already waiting on it can
        // each land one add past the limit.
        $item = $this->withCardLock($card->id, function () use ($card, $variant, $key): CollectionItem {
            $collection = Collection::firstOrCreate(
                ['user_id' => auth()->id(), 'slug' => 'my-collection'],
                ['name' => 'My Collection', 'is_public' => false],
            );

            $item = app(CollectionService::class)->addItemForCard($collection, $card, [
                'variant' => $variant,
                'condition' => 'NM',
                'quantity' => 1,
            ]);

            $ledger = $this->undoLedger($item->id);

            Cache::put($this->ledgerKey($item->id), [
                'pending' => $ledger['pending'] + 1,
                'created' => $item->wasRecentlyCreated || $ledger['created'],
            ], self::UNDO_WINDOW_SECONDS);

            RateLimiter::hit($key, 60);

            return $item;
        });

        if ($item === null) {
            return self::BUSY;
        }

        return [
            'ok' => true,
            'itemId' => $item->id,
            'created' => $item->wasRecentlyCreated,
            ...$this->countsFor($card, $variant),
        ];
    }

    /**
     * What the undo window holds for a copy: how many adds can still be taken
     * back, and whether one of them created the row.
     *
     * @return array{pending: int, created: bool}
     */
    private function undoLedger(int $itemId): array
    {
        $ledger = Cache::get($this->ledgerKey($itemId));
        $ledger = is_array($ledger) ? $ledger : [];

        return ['pending' => Cast::int($ledger['pending'] ?? null), 'created' => ($ledger['created'] ?? null) === true];
    }

    /**
     * The undo ledger of one row: how many quick-add taps are still
     * undoable and whether a tap created the row. One cache value, rewritten
     * with a fresh window on every tap and undo, so the two never expire
     * apart.
     */
    private function ledgerKey(int $itemId): string
    {
        return 'quick-add:ledger:'.auth()->id().':'.$itemId;
    }

    /**
     * Runs $callback under a per-user, per-card lock shared by quickAdd and
     * undoQuickAdd. The lock is per card because quickAdd only learns the
     * row's id once the add has merged or created it, and every row an add
     * can touch belongs to that card. Returns null, with $callback not run,
     * when the lock cannot be taken in time.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null
     */
    private function withCardLock(int $cardId, callable $callback): mixed
    {
        try {
            return Cache::lock('quick-add:lock:'.auth()->id().':'.$cardId, self::CARD_LOCK_TTL_SECONDS)->block(self::$lockWaitSeconds, $callback);
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * Takes back one copy a quick add made. The server's ledger decides
     * what is undoable: each tap leaves one pending unit for its row, and
     * an undo consumes one. Only a plain Near Mint, ungraded copy without
     * photo or notes qualifies; anything edited since belongs to the
     * panel. A row is deleted only when a tap created it and its last
     * pending unit is the one being undone; otherwise it keeps at least
     * the copies it had.
     *
     * @return array{ok: bool, message?: string, variantCount?: int, cardTotal?: int}
     */
    #[Renderless]
    public function undoQuickAdd(int $itemId): array
    {
        $key = 'quick-undo:'.auth()->id();

        if (RateLimiter::tooManyAttempts($key, self::QUICK_ADD_LIMIT_PER_MINUTE)) {
            return ['ok' => false, 'message' => 'Slow down: too many undos in a minute.'];
        }

        $found = CollectionItem::query()
            ->whereIn('collection_id', Collection::query()->pluck('id'))
            ->whereIn('card_id', Card::query()->where('set_id', $this->set->id)->select('id'))
            ->find($itemId);

        if ($found === null) {
            RateLimiter::hit($key, 60);

            return ['ok' => false, 'message' => 'That copy is no longer in your collection.'];
        }

        // The decision is made on a row re-read under the lock and the
        // database row lock, so a tap that merged in meanwhile is counted.
        // The ledger is written after the transaction commits, so a failed
        // commit consumes no unit, and before the lock is released, so the
        // next tap or undo of this card reads the updated ledger. A busy
        // answer costs no attempt.
        $result = $this->withCardLock($found->card_id, function () use ($itemId, $found, $key): array {
            RateLimiter::hit($key, 60);

            $outcome = $this->decideUndo($itemId, $found->card_id);
            $ledgerKey = $this->ledgerKey($itemId);

            if ($outcome['ledger'] === 'forget') {
                Cache::forget($ledgerKey);
            } elseif (is_array($outcome['ledger'])) {
                Cache::put($ledgerKey, $outcome['ledger'], self::UNDO_WINDOW_SECONDS);
            }

            return $outcome['result'];
        });

        return $result ?? self::BUSY;
    }

    /**
     * Applies one undo inside a transaction and says what the ledger should
     * become, without touching the cache.
     *
     * @return array{result: array{ok: bool, message?: string, variantCount?: int, cardTotal?: int}, ledger: 'forget'|array{pending: int, created: bool}|null}
     */
    private function decideUndo(int $itemId, int $lockedCardId): array
    {
        return DB::transaction(function () use ($itemId, $lockedCardId): array {
            $item = CollectionItem::query()
                ->whereIn('collection_id', Collection::query()->pluck('id'))
                ->whereIn('card_id', Card::query()->where('set_id', $this->set->id)->select('id'))
                ->where('card_id', $lockedCardId)
                ->with('card')
                ->lockForUpdate()
                ->find($itemId);

            $refuse = fn (string $message): array => ['result' => ['ok' => false, 'message' => $message], 'ledger' => null];

            if ($item === null) {
                return $refuse('That copy is no longer in your collection.');
            }

            if ($item->photo_path !== null || filled($item->notes)) {
                return $refuse('That copy has a photo or notes: edit it in the panel.');
            }

            if ($item->condition !== 'NM' || filled($item->grade_company) || filled($item->grade_value)) {
                return $refuse('That copy was edited since: use the panel.');
            }

            ['pending' => $pending, 'created' => $created] = $this->undoLedger($item->id);

            if ($pending < 1) {
                return $refuse('Nothing to undo.');
            }

            if ($item->quantity > 1) {
                $item->decrement('quantity');
            } elseif ($pending === 1 && $created) {
                $item->delete();
            } else {
                return $refuse('Nothing to undo.');
            }

            return [
                'result' => ['ok' => true, ...$this->countsFor($item->card, $item->variant)],
                'ledger' => $pending === 1 ? 'forget' : ['pending' => $pending - 1, 'created' => $created],
            ];
        });
    }

    /**
     * What the owner holds of one card across their collections: the total
     * of one variant (null and '' both mean no variant) and the total of
     * the whole card.
     *
     * @return array{variantCount: int, cardTotal: int}
     */
    private function countsFor(Card $card, ?string $variant): array
    {
        $variant = CollectionService::nullIfEmpty($variant);

        $items = CollectionItem::query()
            ->whereIn('collection_id', Collection::query()->pluck('id'))
            ->where('card_id', $card->id)
            ->get(['variant', 'quantity']);

        return [
            'variantCount' => Cast::int($items->filter(fn (CollectionItem $item): bool => CollectionService::nullIfEmpty($item->variant) === $variant)->sum('quantity')),
            'cardTotal' => Cast::int($items->sum('quantity')),
        ];
    }

    public function render(): View
    {
        $collectionIds = Collection::query()->pluck('id');
        $resolver = new CardPriceResolver;
        $valuation = new Valuation($resolver);

        // Every card of the set, loaded once with the price rows that decide
        // its current price (see DecidingPriceRows), as the public set page
        // loads them: the cache entry is keyed on the whole set's cards, so
        // a search or a rarity only chooses which of them the grid shows and
        // never writes an entry of its own.
        $cards = app(DecidingPriceRows::class)->loadOnto($this->set->cards()->with([
            'collectionItems' => fn ($q) => $q->whereIn('collection_id', $collectionIds)->orderBy('created_at'),
        ])->get());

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

        $localCount = $this->set->cards()->count();
        $totalCount = $this->set->card_count ?: $localCount;

        $shown = fn (Card $card): bool => $matching === null || $matching->has($card->id);
        $master = app(MasterSets::class)->has((int) auth()->id(), $this->set->id);

        // The stat band describes the whole set, not what the toolbar narrowed to.
        if ($master) {
            $binder = MasterBinder::of($cards->sortBy('local_id', SORT_NATURAL | SORT_FLAG_CASE)->values(), $totalCount, resolver: $resolver);
            $entries = $this->pocketEntries($binder, PocketImages::for($cards->modelKeys()))
                ->filter(fn (array $entry): bool => $shown($entry['card']));
            $ownedCount = $binder->owned;
            $totalCount = $binder->total;
        } else {
            $entries = $cards->toBase()
                ->filter($shown)
                ->map(fn (Card $card): array => $this->entryFor($card, $valuation));
            $ownedCount = CollectionItem::query()
                ->whereIn('collection_id', $collectionIds)
                ->whereIn('card_id', Card::query()->where('set_id', $this->set->id)->select('id'))
                ->distinct()
                ->count('card_id');
        }

        if ($this->hideMissing) {
            // A card whose copies fill no pocket keeps one tile, which says so:
            // the collector does own it.
            $held = $entries->filter(fn (array $entry): bool => $entry['owned'])->keyBy(fn (array $entry): int => $entry['card']->id);
            $loose = $entries->filter(fn (array $entry): bool => $entry['unfilled'] > 0 && ! $held->has($entry['card']->id))
                ->unique(fn (array $entry): int => $entry['card']->id);
            /** @var SupportCollection<int, Entry> $entries */
            $entries = $entries->filter(fn (array $entry): bool => $entry['owned'])->concat($loose);
        }

        $entries = $this->sortEntries($entries);

        // tcgdex files the literal string "None" under rarity for unrated
        // prints; Rarity::label() already encodes what counts as a real one.
        $rarities = $this->set->cards()->whereNotNull('rarity')->distinct()->orderBy('rarity')->pluck('rarity')
            ->map(fn (mixed $rarity): string => Cast::string($rarity))
            ->filter(fn (string $rarity) => Rarity::label($rarity) !== '')
            ->values();

        return view('livewire.admin.set-grid', [
            'entries' => $entries,
            'master' => $master,
            'ownedCount' => $ownedCount,
            'totalCount' => $totalCount,
            'awaitingCards' => $localCount === 0 && $totalCount > 0,
            'rarities' => $rarities,
        ]);
    }

    /**
     * The tile total is the sum of the chip counts, so the two cannot disagree.
     *
     * @return Entry
     */
    private function entryFor(Card $card, Valuation $valuation): array
    {
        $chips = VariantChips::for($card, $card->collectionItems);

        return [
            'card' => $card,
            'snapshot' => $valuation->headlineSnapshot($card),
            'owned' => $card->collectionItems->isNotEmpty(),
            'quantity' => array_sum(array_column($chips, 'count')),
            'chips' => $chips,
            'version' => null,
            'label' => '',
            'image' => null,
            'items' => array_values($card->collectionItems->all()),
            'unfilled' => 0,
        ];
    }

    /**
     * A master set's tiles, one per pocket. A card with several pockets offers
     * only the pocket's version on each; every tile carries the card's count of
     * copies that fill none, and the grid says it on the first one it shows. A
     * card with one pocket reads as it always does.
     *
     * @param  array<int, array<string, string>>  $images  see PocketImages::for()
     * @return SupportCollection<int, Entry>
     */
    private function pocketEntries(MasterBinder $binder, array $images): SupportCollection
    {
        $entries = [];

        foreach ($binder->pockets as $pocket) {
            $card = $pocket['card'];
            $several = $pocket['label'] !== '';
            $copies = array_sum(array_map(fn (CollectionItem $item): int => $item->quantity, $pocket['items']));

            $entries[] = [
                'card' => $card,
                'snapshot' => $pocket['snapshot'],
                'owned' => $pocket['filled'],
                'quantity' => $copies,
                'chips' => $several
                    ? [['variant' => $pocket['variant'], 'label' => $pocket['label'], 'count' => $copies]]
                    : VariantChips::for($card, $card->collectionItems),
                'version' => $several ? $pocket['variant'] : null,
                'label' => $pocket['label'],
                'image' => $images[$card->id][$pocket['variant'] ?? ''] ?? null,
                'items' => $pocket['items'],
                'unfilled' => $binder->unfilled[$card->id] ?? 0,
            ];
        }

        return collect($entries);
    }

    /**
     * Every sort orders the whole set: owned and missing cards interleave
     * by the chosen key and never split into an owned block and a missing
     * block. Ties fall back to card number so the order is stable. Value
     * compares raw minor units, the way Gallery\Show orders them.
     *
     * @param  SupportCollection<int, Entry>  $entries
     * @return SupportCollection<int, Entry>
     */
    private function sortEntries(SupportCollection $entries): SupportCollection
    {
        $primary = match ($this->sort) {
            'name' => fn (array $a, array $b): int => strcasecmp($a['card']->name, $b['card']->name),
            'rarity' => fn (array $a, array $b): int => strcmp($a['card']->rarity ?? '', $b['card']->rarity ?? ''),
            'value' => fn (array $a, array $b): int => ($b['snapshot']->market_minor ?? -1) <=> ($a['snapshot']->market_minor ?? -1),
            default => fn (array $a, array $b): int => 0,
        };

        return $entries
            ->sort(fn (array $a, array $b): int => $primary($a, $b) ?: self::compareNumbers($a, $b))
            ->values();
    }

    /**
     * Natural, case-insensitive order of the printed card number, so "2"
     * precedes "10" and "TG2" precedes "TG10".
     *
     * @param  Entry  $a
     * @param  Entry  $b
     */
    private static function compareNumbers(array $a, array $b): int
    {
        return strnatcasecmp($a['card']->local_id, $b['card']->local_id);
    }
}
