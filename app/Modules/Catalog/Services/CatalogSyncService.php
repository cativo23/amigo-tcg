<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Contracts\CardCatalogProvider;
use App\Modules\Catalog\Contracts\CardImageFallback;
use App\Modules\Catalog\Contracts\LinkedCardImage;
use App\Modules\Catalog\Data\CardDetailData;
use App\Modules\Catalog\Exceptions\CatalogIdentityMismatchException;
use App\Modules\Catalog\Exceptions\DuplicateCardNumberException;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Tcgcsv\TcgcsvFallbackPrices;
use App\Modules\Catalog\Tcgcsv\TcgplayerProductImage;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CatalogSyncService
{
    /** @var array<string, Set> */
    private array $syncedSets = [];

    public function __construct(
        private readonly CardCatalogProvider $provider,
        private readonly ?CardImageFallback $imageFallback = null,
        private readonly ?TcgcsvFallbackPrices $fallbackPrices = null,
        private readonly ?LinkedCardImage $linkedImage = null,
    ) {}

    public function syncCard(string $tcgdexCardId): Card
    {
        $cardDetail = $this->provider->findCard($tcgdexCardId);

        if ($cardDetail->tcgdexId !== $tcgdexCardId) {
            throw CatalogIdentityMismatchException::forCardMismatch($tcgdexCardId, $cardDetail->tcgdexId);
        }

        // A card already in the Catalog has a known, valid set_id — no
        // need to re-fetch/re-upsert the Set from tcgdex just to look
        // it up again. This matters specifically for SyncCardPricingJob
        // (Phase 4's daily refresh): every job used to call findSet()
        // unconditionally, doubling the daily HTTP-call count the design
        // spec explicitly budgeted for ("refreshing N cards is N HTTP
        // calls") to 2N. A brand-new card (catalog:import-set's actual
        // job, Phase 1) still goes through the full syncSet() below,
        // since its set_id isn't known yet. Trade-off: a set's OWN
        // metadata (card_count, logo_url, etc.) no longer gets refreshed
        // as a side effect of a pricing-only sync — acceptable, since
        // this job's whole point is prices, not set discovery, and sets
        // rarely change after release.
        $existingCard = Card::where('tcgdex_id', $tcgdexCardId)->first();

        // The Set upsert (and its memoization cache) must complete and commit
        // independently of the card/snapshot transaction below. If it were
        // nested inside DB::transaction() and that transaction rolled back
        // (e.g. because the Card write fails), the in-memory $syncedSets
        // cache would still reference a Set row that no longer exists in the
        // database, causing a foreign-key violation on the next card synced
        // from the same set.
        // `??` also covers a null $existingCard, not just a null set.
        $set = $existingCard->set ?? $this->syncSet($cardDetail->setTcgdexId);
        $set = $this->refreshCountsOncePerDay($set);

        $imageUrl = $this->imageUrlFor($cardDetail, $existingCard, $set);

        $card = DB::transaction(function () use ($cardDetail, $set, $imageUrl, $existingCard): Card {
            $localId = $this->localIdFor($cardDetail, $set, $existingCard);

            $card = Card::updateOrCreate(
                ['tcgdex_id' => $cardDetail->tcgdexId],
                [
                    'set_id' => $set->id,
                    'local_id' => $localId,
                    'name' => $cardDetail->name,
                    'rarity' => $cardDetail->rarity,
                    'variants' => $cardDetail->variants,
                    'official_image_url' => $imageUrl,
                    'raw' => $cardDetail->raw,
                    'synced_at' => CarbonImmutable::now(),
                ],
            );

            $this->storePriceSnapshots($card, $cardDetail);
            $this->storeInferredVariants($card, $set);
            $this->refreshWeekBaselines($card);

            // The row was written inside this transaction, so it exists.
            return $card->fresh(['priceSnapshots']) ?? $card;
        });

        $this->fillImageFromProduct($card);

        return $card;
    }

    /**
     * The last resort for a card with no image on tcgdex: its TCGplayer
     * product's, asked again on each sync in case the card's product was
     * corrected. It runs after the transaction, since it reads the stored
     * card and asks another host.
     */
    private function fillImageFromProduct(Card $card): void
    {
        $stored = (string) $card->official_image_url;
        if ($stored !== '' && ! TcgplayerProductImage::isProductImage($stored)) {
            return;
        }

        $url = ($this->linkedImage ?? app(LinkedCardImage::class))->resolve($card);

        if ($url !== null && $url !== $stored) {
            $card->update(['official_image_url' => $url]);
        }
    }

    /**
     * The number to store: the provider's, unless another card of the set
     * holds it. Then a stored card keeps the number it has, so the rest of
     * its sync (prices included) is saved, and a new card is refused.
     */
    private function localIdFor(CardDetailData $cardDetail, Set $set, ?Card $existingCard): string
    {
        $held = Card::where('set_id', $set->id)->where('local_id', $cardDetail->localId)
            ->where('tcgdex_id', '!=', $cardDetail->tcgdexId)->value('tcgdex_id');

        if ($held === null) {
            return $cardDetail->localId;
        }

        Log::warning('Catalog sync: card number already held by another card', [
            'tcgdex_card_id' => $cardDetail->tcgdexId, 'local_id' => $cardDetail->localId, 'held_by' => $held,
        ]);

        if ($existingCard === null) {
            throw DuplicateCardNumberException::forCard($cardDetail->tcgdexId, $cardDetail->localId);
        }

        return $existingCard->local_id;
    }

    /**
     * tcgdex's own image when it sends one; otherwise the image already
     * stored, so a day when the asset check fails can't erase it; only
     * then the fallback, which looks the file up on tcgdex's asset server.
     * A stored TCGplayer image is a stand-in, so the asset server is still
     * asked first. Done here, the one place the image is saved, so screens
     * that call findCard() without storing anything pay nothing for it.
     */
    private function imageUrlFor(CardDetailData $cardDetail, ?Card $existingCard, Set $set): ?string
    {
        if ($cardDetail->officialImageUrl !== null) {
            return $cardDetail->officialImageUrl;
        }

        // Kept even if tcgdex stops sending an image it used to: rare, and
        // better than an image that disappears whenever the check fails.
        $stored = (string) $existingCard?->official_image_url;
        if ($stored !== '' && ! TcgplayerProductImage::isProductImage($stored)) {
            return $stored;
        }

        $asset = ($this->imageFallback ?? app(CardImageFallback::class))->resolve($set->tcgdex_id, $cardDetail->localId);

        return $asset ?? ($stored !== '' ? $stored : null);
    }

    /**
     * The local row for a set, created from tcgdex when it is missing.
     * A set already stored is returned as is: no request, so choosing a
     * set the collector already has works while tcgdex is down. A missing
     * one costs a single findSet() call and leaves nothing behind when
     * that call fails.
     */
    public function ensureSet(string $setTcgdexId): Set
    {
        return Set::where('tcgdex_id', $setTcgdexId)->first() ?? $this->syncSet($setTcgdexId);
    }

    /**
     * Fetches the set from tcgdex and stores it with the variant counts the
     * payload carries, even when the set is already stored. For callers that
     * need the counts right now, such as the add-copy flow.
     */
    public function recordSetCounts(string $setTcgdexId): Set
    {
        return $this->syncSet($setTcgdexId);
    }

    /**
     * A stored set whose variant counts are unknown or all zero is asked
     * for again, at most once per UTC day, so the nightly sync notices when
     * tcgdex confirms it without requesting a set payload that never carries
     * counts for every card every night. A failed request is reported and
     * the stored set is used, so the card's prices still sync.
     */
    public function refreshCountsOncePerDay(Set $set): Set
    {
        $counts = $set->variant_counts;
        if (is_array($counts) && array_sum($counts) > 0) {
            return $set;
        }

        $day = CarbonImmutable::now('UTC')->format('Y-m-d');
        if (! Cache::add("set-counts:{$set->tcgdex_id}:{$day}", true, CarbonImmutable::now()->addDay())) {
            return $set;
        }

        try {
            return $this->syncSet($set->tcgdex_id);
        } catch (Throwable $e) {
            report($e);

            return $set;
        }
    }

    private function syncSet(string $setTcgdexId): Set
    {
        return $this->syncedSets[$setTcgdexId] ??= $this->doSyncSet($setTcgdexId);
    }

    private function doSyncSet(string $setTcgdexId): Set
    {
        $setSummary = $this->provider->findSet($setTcgdexId);

        if ($setSummary->tcgdexId !== $setTcgdexId) {
            throw CatalogIdentityMismatchException::forSetMismatch($setTcgdexId, $setSummary->tcgdexId);
        }

        // A payload without counts leaves the stored ones as they were.
        $counts = $setSummary->variantCounts === null ? [] : ['variant_counts' => $setSummary->variantCounts];

        return Set::updateOrCreate(
            ['tcgdex_id' => $setSummary->tcgdexId],
            [
                'name' => $setSummary->name,
                'abbreviation' => $setSummary->abbreviation,
                'series' => $setSummary->series,
                'released_on' => $setSummary->releasedOn,
                'card_count' => $setSummary->cardCount,
                'logo_url' => $setSummary->logoUrl,
                ...$counts,
            ],
        );
    }

    /**
     * The card's deduced base variants, from the TCGplayer labels stored for
     * it in the price window, written only while tcgdex has not filled the
     * card's prints in and only when the list changes. Cleared to null as
     * soon as the rule stops applying, so the real data takes over.
     */
    private function storeInferredVariants(Card $card, Set $set): void
    {
        /** @var list<string> $labels card_price_snapshots.variant is a non-null string column */
        $labels = CardPriceSnapshot::query()
            ->where('card_id', $card->id)
            ->where('source', 'tcgplayer')
            ->whereIn('origin', ['tcgdex', 'tcgcsv'])
            ->where('captured_on', '>=', CarbonImmutable::today()->subDays(CardPriceResolver::STALE_AFTER_DAYS)->toDateString())
            ->distinct()
            ->pluck('variant')
            ->all();

        $inferred = CardVariants::inferUnconfirmed($card->raw ?? [], $labels, $set->variant_counts);

        if ($inferred !== $card->inferred_variants) {
            $card->update(['inferred_variants' => $inferred]);
        }
    }

    private function storePriceSnapshots(Card $card, CardDetailData $cardDetail): void
    {
        $today = CarbonImmutable::today()->toDateString();
        $heldBack = $this->heldBackTcgplayerVariants($card, $cardDetail);

        foreach ($cardDetail->prices as $price) {
            if ($price->source === 'tcgplayer' && isset($heldBack[$price->variant])) {
                continue;
            }

            CardPriceSnapshot::updateOrCreate(
                [
                    'card_id' => $card->id,
                    'source' => $price->source,
                    'variant' => $price->variant,
                    'captured_on' => $today,
                ],
                [
                    // Explicit, not the column default: a default only
                    // applies on insert, and this may update a row another
                    // origin wrote for the same day.
                    'origin' => 'tcgdex',
                    'market_minor' => $price->marketMinor,
                    'low_minor' => $price->lowMinor,
                    'raw' => $price->raw,
                    'source_updated_at' => $price->sourceUpdatedAt,
                ],
            );
        }
    }

    /**
     * The card's week baselines, rebuilt from the prices just written and
     * inside the same transaction, so a page reads both or neither. A query
     * error in the refresh rolls back to its own savepoint and is reported:
     * the day's prices are kept and the card shows no 7-day move until the
     * next refresh (the nightly rebuild at the latest). A deadlock or
     * serialization failure is not caught: it leaves no usable savepoint, so
     * the whole sync rolls back and its job retries.
     */
    private function refreshWeekBaselines(Card $card): void
    {
        try {
            app(WeekBaselines::class)->refreshCards([$card->id]);
        } catch (QueryException $e) {
            report($e);
        }
    }

    /**
     * The linked variants whose TCGplayer row this sync leaves unwritten,
     * keyed by variant: those with a kept tcgcsv price (the previous
     * evening's checked build) while tcgdex sent no price for them (or a
     * zero one), or one TCGplayer last updated over STALE_AFTER_DAYS ago — a
     * frozen price tcgdex keeps re-sending. A price with no update date
     * counts as current, and a kept price whose product or subtype no longer
     * matches the link is ignored.
     *
     * The day's row is written by the evening tcgcsv run, when that day's
     * build is read. Writing tcgdex's frozen price now would block that run
     * (it never overwrites a row tcgdex wrote today), and copying last
     * evening's build would date it today, so it would show yesterday's
     * price as today's until the run replaced it. Until then the resolver
     * keeps using the previous day's row.
     *
     * @return array<string, true>
     */
    private function heldBackTcgplayerVariants(Card $card, CardDetailData $cardDetail): array
    {
        // The container leaves an optional, unbound class parameter at its
        // default, so the store is resolved here like the image fallback.
        $store = $this->fallbackPrices ?? app(TcgcsvFallbackPrices::class);
        if (! $store->enabled()) {
            return [];
        }

        $links = CardTcgplayerLink::where('card_id', $card->id)->get(['variant', 'product_id', 'sub_type'])->keyBy('variant');
        if ($links->isEmpty()) {
            return [];
        }

        $theirs = [];
        foreach ($cardDetail->prices as $price) {
            if ($price->source === 'tcgplayer') {
                $theirs[$price->variant] = $price;
            }
        }

        $staleBefore = CarbonImmutable::today()->subDays(CardPriceResolver::STALE_AFTER_DAYS);
        $heldBack = [];
        foreach ($store->forCard($card->id, array_values(array_map('strval', $links->keys()->all()))) as $variant => $entry) {
            $link = $links->get($variant);
            if ($link === null || $entry['productId'] !== (int) $link->product_id || $entry['subType'] !== $link->sub_type) {
                continue;
            }

            $price = $theirs[$variant] ?? null;
            $current = $price !== null
                && ($price->marketMinor ?? 0) > 0
                && ($price->sourceUpdatedAt === null || ! $price->sourceUpdatedAt->lt($staleBefore));
            if (! $current) {
                $heldBack[$variant] = true;
            }
        }

        return $heldBack;
    }
}
