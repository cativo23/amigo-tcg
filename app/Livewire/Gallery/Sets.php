<?php

declare(strict_types=1);

namespace App\Livewire\Gallery;

use App\Livewire\Gallery\Concerns\ResolvesPublicCollection;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\DecidingPriceRows;
use App\Modules\Catalog\Support\Completion;
use App\Modules\Catalog\Support\PrintedStrip;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Services\MasterSets;
use App\Modules\Collection\Services\PublicCollection;
use App\Modules\Collection\Services\Valuation;
use App\Support\Cast;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection as SupportCollection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/** Sets are collections within the collection: completion, a mini printed strip and owned value per set. */
#[Layout('layouts.revamp')]
final class Sets extends Component
{
    use ResolvesPublicCollection;

    public const SORTS = ['value' => 'by value', 'newest' => 'newest first', 'completion' => 'most complete'];

    /** Value cards cover this share of the value, within the bounds below; the rest is a compact table. */
    private const CARD_COVERAGE = 0.75;

    private const MIN_CARDS = 3;

    private const MAX_CARDS = 6;

    #[Url(except: 'value')]
    public string $sort = 'value';

    public function mount(string $username): void
    {
        $this->resolveTargetUser($username);
    }

    public function render(): View
    {
        $public = $this->publicCollection();
        $valuation = new Valuation;

        // Each set's imported card numbers and the ones the collector owns
        // publicly ride in this same query as json subselects, so the strip
        // costs no query of its own however many sets there are and owns
        // every card however large the collection. Sets released the same
        // day fall back to name order.
        $sets = $public->setsQuery()
            ->addSelect([
                'imported_numbers' => Card::query()
                    ->selectRaw("coalesce(json_agg(cards.local_id), '[]'::json)")
                    ->whereColumn('cards.set_id', 'sets.id'),
                'owned_numbers' => $public->scopeItems(CollectionItem::query()
                    ->join('cards', 'cards.id', '=', 'collection_items.card_id')
                    ->selectRaw("coalesce(json_agg(distinct cards.local_id), '[]'::json)")
                    ->whereColumn('cards.set_id', 'sets.id')),
            ])
            ->orderByDesc('released_on')
            ->orderBy('name')
            ->get();

        // One query for the owned cards (bounded by the cap) and one for the
        // price rows that decide their current prices, grouped per set in PHP,
        // so the per-set value never becomes a query per set.
        $ownedBySet = app(DecidingPriceRows::class)
            ->loadOnto($public->cardsInIdOrder()->take(PublicCollection::MAX_CARDS)->get())
            ->groupBy('set_id');

        $setValues = $sets->mapWithKeys(fn ($set) => [
            $set->id => $valuation->total($ownedBySet->get($set->id, collect())),
        ]);

        $sort = array_key_exists($this->sort, self::SORTS) ? $this->sort : 'value';

        // What tcgdex reports for the set, else what the catalogue holds. The
        // strip and the printed "x / y" both read this one figure.
        $totals = $sets->mapWithKeys(fn (Set $set) => [
            $set->id => Cast::int($set->card_count ?: $set->getAttribute('real_card_count')),
        ]);

        // The collector's master sets count by version, with the set page's own figures.
        $listed = array_intersect(app(MasterSets::class)->setIds($this->targetUser->id), $sets->modelKeys());
        $master = app(MasterSets::class)->figures(
            array_intersect_key($totals->all(), array_flip($listed)),
            fn (Builder $items): Builder => $public->scopeItems($items),
        );
        $owned = $sets->mapWithKeys(fn (Set $set) => [
            $set->id => $master[$set->id]['owned'] ?? Cast::int($set->getAttribute('owned_card_count')),
        ]);
        $totals = $totals->map(fn (int $total, int $id): int => $master[$id]['total'] ?? $total);

        // The query's order is newest first (name among equals); the other sorts keep it as the tie-break
        // because sortBy is stable.
        $sets = match ($sort) {
            'value' => $sets->sortByDesc(fn (Set $set) => $setValues[$set->id]),
            'completion' => $sets->sortByDesc(fn (Set $set) => Completion::percent($owned->get($set->id, 0), $totals->get($set->id, 0))),
            default => $sets,
        };
        $sets = $sets->values();

        // Shares are arithmetic on the totals above: no price row is read for them.
        $collectionValue = Cast::int($setValues->sum());
        $shares = $collectionValue > 0
            ? $sets->mapWithKeys(function (Set $set) use ($setValues, $collectionValue) {
                $minor = $setValues[$set->id];

                return [$set->id => $minor > 0 ? max(1, (int) round($minor / $collectionValue * 100)) : null];
            })
            : collect();
        // A share of one priced set is 100% of nothing to compare: it says nothing, so it is left out.
        if ($shares->filter()->count() < 2) {
            $shares = collect();
        }
        $cardSets = $sort === 'value' ? $sets->take($this->cardCount($sets, $setValues, $collectionValue)) : $sets;
        $tailSets = $sets->slice($cardSets->count())->values();

        // One fact, and only when there is a split to speak of: the leading set's share of the value.
        $top = $sets->sortByDesc(fn (Set $set) => $setValues[$set->id])->first();
        $callout = $top !== null && $shares->get($top->id) !== null
            ? "{$top->name} holds {$shares->get($top->id)}% of the value."
            : null;

        // The same slot rule as the set page's strip, compressed into runs.
        $strips = $sets->mapWithKeys(fn (Set $set) => [
            $set->id => PrintedStrip::runs($master[$set->id]['strip'] ?? PrintedStrip::slots($this->importedCards($set), $totals->get($set->id, 0))),
        ]);

        $name = $this->collectorName();

        return view('livewire.gallery.sets', [
            'sets' => $sets,
            'cardSets' => $cardSets,
            'tailSets' => $tailSets,
            'shares' => $shares,
            'callout' => $callout,
            'setValues' => $setValues,
            'totals' => $totals,
            'owned' => $owned,
            'masterIds' => array_keys($master),
            'strips' => $strips,
            'activeSort' => $sort,
        ])->layoutData([
            'title' => "Sets · {$name}'s collection",
            'description' => "The {$sets->count()} Pokémon TCG sets in {$name}'s collection, with completion and owned value per set.",
            'isOwner' => $this->isOwnerViewing(),
        ]);
    }

    /**
     * How many of the value-ordered sets get a card: enough to cover CARD_COVERAGE of the value, never fewer
     * than MIN_CARDS nor more than MAX_CARDS. Without a priced set every set is a card.
     *
     * @param  EloquentCollection<int, Set>  $sets
     * @param  SupportCollection<int, int>  $setValues
     */
    private function cardCount(EloquentCollection|SupportCollection $sets, SupportCollection $setValues, int $collectionValue): int
    {
        if ($collectionValue <= 0) {
            return $sets->count();
        }

        $covered = 0;
        $count = 0;
        foreach ($sets as $set) {
            $count++;
            $covered += $setValues[$set->id];
            if ($covered >= $collectionValue * self::CARD_COVERAGE) {
                break;
            }
        }

        return min(max($count, self::MIN_CARDS), self::MAX_CARDS);
    }

    /**
     * The set's imported cards as the strip rule wants them: number plus
     * whether the collector owns it. Both lists come from the sets query, so
     * ownership covers every public card, not just the ones priced for the
     * owned value.
     *
     * @return list<array{number: string, owned: bool}>
     */
    private function importedCards(Set $set): array
    {
        $ownedNumbers = array_flip($this->numbers($set, 'owned_numbers'));

        return array_map(
            fn (string $number) => ['number' => $number, 'owned' => isset($ownedNumbers[$number])],
            $this->numbers($set, 'imported_numbers'),
        );
    }

    /** @return list<string> */
    private function numbers(Set $set, string $attribute): array
    {
        $numbers = json_decode(Cast::string($set->getAttribute($attribute)), true);

        return is_array($numbers) ? array_values(array_map(fn (mixed $number): string => Cast::string($number), $numbers)) : [];
    }
}
