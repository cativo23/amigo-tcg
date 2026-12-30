<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Modules\Catalog\Models\Card;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\MasterSet;
use App\Modules\Collection\Scopes\TenantScope;
use App\Modules\Collection\Support\MasterBinder;
use App\Support\Cast;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which sets a collector counts by print. Every method names the collector
 * and drops TenantScope, because a public page reads the choice of someone
 * other than whoever is signed in; callers that write pass the signed-in id,
 * never one the browser sent.
 */
final class MasterSets
{
    public function has(int $userId, int $setId): bool
    {
        return $this->of($userId)->where('set_id', $setId)->exists();
    }

    /** @return list<int> */
    public function setIds(int $userId): array
    {
        return array_values($this->of($userId)->orderBy('set_id')->pluck('set_id')
            ->map(fn (mixed $id): int => Cast::int($id))->all());
    }

    public function mark(int $userId, int $setId, bool $master): void
    {
        if ($master) {
            MasterSet::query()->insertOrIgnore([
                'user_id' => $userId, 'set_id' => $setId, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return;
        }

        $this->of($userId)->where('set_id', $setId)->delete();
    }

    /**
     * The counts and strip of each master set for a page that lists sets, in
     * two queries however many there are. The strip and figures are the set
     * page's own (MasterBinder), without prices.
     *
     * @param  array<int, int>  $totals  set id => how many cards the set has
     * @param  Closure(Builder<CollectionItem>): mixed  $scopeItems  narrows the copies query to those that count
     * @return array<int, array{owned: int, total: int, strip: list<array{number: ?string, state: 'owned'|'missing'|'absent'}>}>
     */
    public function figures(array $totals, Closure $scopeItems): array
    {
        if ($totals === []) {
            return [];
        }

        $ids = array_keys($totals);

        // Only the parts of the tcgdex payload that name a card's prints.
        $cards = Card::query()
            ->whereIn('set_id', $ids)
            ->select(['id', 'set_id', 'local_id', 'variants', 'inferred_variants'])
            ->selectRaw("jsonb_build_object('variants_detailed', raw->'variants_detailed', 'pricing', raw->'pricing') as raw")
            ->get();

        $held = CollectionItem::query()
            ->whereIn('card_id', Card::query()->whereIn('set_id', $ids)->select('id'));
        $scopeItems($held);
        $copies = $held->get(['id', 'card_id', 'variant', 'quantity'])->groupBy('card_id');

        foreach ($cards as $card) {
            $card->setRelation('collectionItems', $copies->get($card->id) ?? $card->newCollection());
        }

        $figures = [];

        foreach ($cards->groupBy('set_id') as $setId => $inSet) {
            $binder = MasterBinder::of($inSet, $totals[(int) $setId], priced: false);
            $figures[(int) $setId] = ['owned' => $binder->owned, 'total' => $binder->total, 'strip' => $binder->strip];
        }

        return $figures;
    }

    /** @return Builder<MasterSet> */
    private function of(int $userId): Builder
    {
        return MasterSet::withoutGlobalScope(TenantScope::class)->where('user_id', $userId);
    }
}
