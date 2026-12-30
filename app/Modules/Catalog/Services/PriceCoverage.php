<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Where the catalog's TCGplayer pricing has a hole, read from the database
 * alone: cards that nothing links to a TCGplayer product, sets no group is
 * mapped for, and prints whose newest TCGplayer price is old by TCGplayer's
 * own date. How old the newest price rows are is not judged here: tcgcsv
 * writes a row only for the prints tcgdex does not price, so a quiet day is
 * normal, and both syncs are watched by catalog:check-pricing-freshness.
 */
final class PriceCoverage
{
    /**
     * Cards of a set with a mapped TCGplayer group that no link points at.
     *
     * @return list<string> tcgdex ids
     */
    public function unlinkedCards(): array
    {
        return array_values(DB::table('cards as c')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('set_tcgplayer_groups as g')->whereColumn('g.set_id', 'c.set_id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('card_tcgplayer_links as l')->whereColumn('l.card_id', 'c.id'))
            ->orderBy('c.tcgdex_id')
            ->pluck('c.tcgdex_id')
            ->map(fn (mixed $id): string => Cast::string($id))
            ->all());
    }

    /**
     * Sets that hold cards but have no mapped TCGplayer group, so nothing in
     * them can ever be linked.
     *
     * @return list<string> tcgdex ids
     */
    public function unmappedSets(): array
    {
        return array_values(DB::table('sets as s')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('cards as c')->whereColumn('c.set_id', 's.id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('set_tcgplayer_groups as g')->whereColumn('g.set_id', 's.id'))
            ->orderBy('s.tcgdex_id')
            ->pluck('s.tcgdex_id')
            ->map(fn (mixed $id): string => Cast::string($id))
            ->all());
    }

    /**
     * Sets whose cards use a deduced variant list (tcgdex has not filled in
     * their prints), with how many cards do.
     *
     * @return array<string, int> card count by set tcgdex id
     */
    public function unconfirmedSets(): array
    {
        return DB::table('cards as c')
            ->join('sets as s', 's.id', '=', 'c.set_id')
            ->whereNotNull('c.inferred_variants')
            ->groupBy('s.tcgdex_id')
            ->orderBy('s.tcgdex_id')
            ->selectRaw('s.tcgdex_id, COUNT(*) AS cards')
            ->pluck('cards', 'tcgdex_id')
            ->map(fn (mixed $count): int => Cast::int($count))
            ->all();
    }

    /**
     * Prints whose newest TCGplayer price, within the recent window, was last
     * updated by TCGplayer more than STALE_AFTER_DAYS ago (or captured that
     * long ago when the row has no TCGplayer date). A print with nothing in
     * the window is unpriced everywhere in the app and is not listed.
     *
     * @return list<array{card: string, variant: string, owned: bool}>
     */
    public function stalePrints(): array
    {
        $cutoff = CarbonImmutable::now()->subDays(CardPriceResolver::STALE_AFTER_DAYS);
        $owned = DB::table('collection_items')->distinct()->pluck('card_id')->flip();

        return array_values(DB::table('card_price_snapshots as s')
            ->join('cards as c', 'c.id', '=', 's.card_id')
            ->where('s.source', 'tcgplayer')
            ->where('s.captured_on', '>=', now()->subDays(CardPriceSnapshot::RECENT_DAYS)->toDateString())
            ->selectRaw('DISTINCT ON (s.card_id, s.variant) s.card_id, c.tcgdex_id, s.variant, COALESCE(s.source_updated_at, s.captured_on::timestamp) AS dated')
            ->orderBy('s.card_id')->orderBy('s.variant')->orderByRaw('COALESCE(s.source_updated_at, s.captured_on::timestamp) DESC')
            ->get()
            ->filter(fn ($row) => CarbonImmutable::parse($row->dated)->lt($cutoff))
            ->map(fn ($row) => ['card' => (string) $row->tcgdex_id, 'variant' => (string) $row->variant, 'owned' => $owned->has($row->card_id)])
            ->sortBy(fn (array $print) => $print['card'].' '.$print['variant'])
            ->all());
    }
}
