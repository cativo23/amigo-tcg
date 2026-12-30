<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Support\MasterPockets;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\MasterSet;
use App\Modules\Collection\Scopes\TenantScope;
use App\Modules\Collection\Support\MasterBinder;
use App\Support\Cast;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Which sets a collector counts by print. Every method names the collector
 * and drops TenantScope, because a public page reads the choice of someone
 * other than whoever is signed in; callers that write pass the signed-in id,
 * never one the browser sent.
 */
final class MasterSets
{
    /** Bump when MasterPockets changes what counts, so cached layouts are dropped. */
    private const LAYOUT_VERSION = 1;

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

        $held = CollectionItem::query()
            ->whereIn('card_id', Card::query()->whereIn('set_id', $ids)->select('id'));
        $scopeItems($held);
        $copies = $held->get(['id', 'card_id', 'variant', 'quantity'])->groupBy('card_id');

        $figures = [];

        foreach ($this->layouts($ids) as $setId => $layout) {
            $cards = [];
            $keys = [];

            foreach ($layout as $id => [$number, $prints]) {
                $card = (new Card)->forceFill(['id' => $id, 'local_id' => $number]);
                $cards[] = $card->setRelation('collectionItems', $copies->get($id) ?? $card->newCollection());
                $keys[$id] = $prints;
            }

            $binder = MasterBinder::of($cards, $totals[$setId], priced: false, keys: $keys);
            $figures[$setId] = ['owned' => $binder->owned, 'total' => $binder->total, 'strip' => $binder->strip];
        }

        return $figures;
    }

    /**
     * Each set's cards with their pocket keys. Working them out means decoding
     * every card's catalogue payload, so it is kept under a name made of every
     * card's row version: any insert or update in the set, however it lands,
     * gives a new name.
     *
     * @param  list<int>  $setIds
     * @return array<int, array<int, array{0: string, 1: list<string>}>> set id => card id => [number, keys]
     */
    private function layouts(array $setIds): array
    {
        $names = [];
        foreach (Card::query()->whereIn('set_id', $setIds)->groupBy('set_id')
            ->selectRaw("set_id, md5(string_agg(id || ':' || xmin::text || ':' || coalesce(updated_at::text, ''), ',' order by id)) as version")
            ->toBase()->get() as $row) {
            $names[Cast::int($row->set_id)] = implode(':', [
                'master-pockets', self::LAYOUT_VERSION, Cast::int($row->set_id), Cast::string($row->version),
            ]);
        }

        $cached = $names === [] ? [] : Cache::many(array_values($names));
        $layouts = [];
        $missing = [];

        foreach ($names as $setId => $name) {
            /** @var array<int, array{0: string, 1: list<string>}>|null $layout */
            $layout = $cached[$name] ?? null;

            if ($layout === null) {
                $missing[] = $setId;
            } else {
                $layouts[$setId] = $layout;
            }
        }

        if ($missing === []) {
            return $layouts;
        }

        // Only the parts of the tcgdex payload that name a card's prints.
        $cards = Card::query()
            ->whereIn('set_id', $missing)
            ->select(['id', 'set_id', 'local_id', 'variants', 'inferred_variants'])
            ->selectRaw("jsonb_build_object('variants_detailed', raw->'variants_detailed', 'pricing', raw->'pricing') as raw")
            ->get();

        foreach ($cards as $card) {
            $layouts[$card->set_id][$card->id] = [
                (string) $card->local_id,
                MasterPockets::keys($card->variants ?? [], $card->raw ?? [], $card->inferred_variants),
            ];
        }

        foreach ($missing as $setId) {
            Cache::put($names[$setId], $layouts[$setId], now()->addDay());
        }

        return $layouts;
    }

    /** @return Builder<MasterSet> */
    private function of(int $userId): Builder
    {
        return MasterSet::withoutGlobalScope(TenantScope::class)->where('user_id', $userId);
    }
}
