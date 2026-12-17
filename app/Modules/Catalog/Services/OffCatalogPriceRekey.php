<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Tcgcsv\TcgcsvPriceParser;
use Illuminate\Support\Facades\DB;

/**
 * Moves the TCGplayer prices and links stored under a variant the card does
 * not offer onto the print their product really prices.
 *
 * TCGplayer sells some prints under the one subtype their product has (a
 * stamped normal as Holofoil), and tcgdex's price used to be filed under that
 * subtype as if it were the print. The card then held a phantom series beside
 * the real one. A row or link is moved only when exactly one standard entry of
 * the card's `variants_detailed` carries its product and the card offers that
 * print (CardVariants::printOfProduct); anything else is counted and left
 * alone. Where the print already has a row for the same day, or a link, the
 * stray one is deleted rather than moved. Hand prices are never touched.
 *
 * Idempotent: a second run finds nothing. The week baselines of the variants
 * emptied this way are removed; prices:refresh-week-baselines rebuilds them.
 */
/**
 * @phpstan-type Report array{rows_deleted: int, rows_rekeyed: int, rows_unresolved: int, links_deleted: int, links_rekeyed: int, links_unresolved: int, baselines_deleted: int}
 */
final class OffCatalogPriceRekey
{
    /** @return Report */
    public function run(bool $apply, int $chunk = 200): array
    {
        $report = ['rows_deleted' => 0, 'rows_rekeyed' => 0, 'rows_unresolved' => 0, 'links_deleted' => 0, 'links_rekeyed' => 0, 'links_unresolved' => 0, 'baselines_deleted' => 0];

        Card::query()
            ->where(fn ($q) => $q
                ->whereExists(fn ($s) => $s->select(DB::raw(1))->from('card_price_snapshots')->whereColumn('card_price_snapshots.card_id', 'cards.id')->where('source', 'tcgplayer'))
                ->orWhereExists(fn ($l) => $l->select(DB::raw(1))->from('card_tcgplayer_links')->whereColumn('card_tcgplayer_links.card_id', 'cards.id')))
            ->chunkById($chunk, function ($cards) use (&$report, $apply) {
                foreach ($cards as $card) {
                    DB::transaction(function () use ($card, $apply, &$report) {
                        $this->card($card, $apply, $report);
                    });
                }
            });

        return $report;
    }

    /** @param  Report  $report */
    private function card(Card $card, bool $apply, array &$report): void
    {
        $offered = CardVariants::available($card->variants ?? [], $card->raw ?? [], $card->inferred_variants);
        $printOf = [];
        $resolve = function (int $productId) use ($card, &$printOf): ?string {
            return $printOf[$productId] ??= CardVariants::printOfProduct($card->variants ?? [], $card->raw ?? [], $productId);
        };
        $emptied = [];

        $claimed = [];
        $rows = DB::table('card_price_snapshots')->where('card_id', $card->id)->where('source', 'tcgplayer')
            ->whereNotIn('variant', $offered)->orderBy('captured_on')->orderBy('id')->get();

        foreach ($rows as $row) {
            $raw = is_string($row->raw) ? (json_decode($row->raw, true) ?: []) : [];
            $productId = $raw['productId'] ?? null;
            $target = is_int($productId) ? $resolve($productId) : null;

            if ($target === null) {
                $report['rows_unresolved']++;

                continue;
            }

            $emptied[$row->variant] = true;
            $key = $target.'|'.$row->captured_on;
            $taken = isset($claimed[$key]) || DB::table('card_price_snapshots')
                ->where('card_id', $card->id)->where('source', 'tcgplayer')->where('variant', $target)->where('captured_on', $row->captured_on)->exists();

            if ($taken) {
                $report['rows_deleted']++;
                if ($apply) {
                    DB::table('card_price_snapshots')->where('id', $row->id)->delete();
                }

                continue;
            }

            $claimed[$key] = true;
            $report['rows_rekeyed']++;
            if ($apply) {
                $raw['subType'] ??= TcgcsvPriceParser::subTypeFor($row->variant) ?? $row->variant;
                DB::table('card_price_snapshots')->where('id', $row->id)->update(['variant' => $target, 'raw' => json_encode($raw)]);
            }
        }

        $links = DB::table('card_tcgplayer_links')->where('card_id', $card->id)->whereNotIn('variant', $offered)->orderBy('id')->get();
        foreach ($links as $link) {
            $target = $resolve((int) $link->product_id);

            if ($target === null) {
                $report['links_unresolved']++;

                continue;
            }

            $emptied[$link->variant] = true;
            $taken = isset($claimed['link|'.$target])
                || DB::table('card_tcgplayer_links')->where('card_id', $card->id)->where('variant', $target)->exists();

            if ($taken) {
                $report['links_deleted']++;
                if ($apply) {
                    DB::table('card_tcgplayer_links')->where('id', $link->id)->delete();
                }

                continue;
            }

            $claimed['link|'.$target] = true;
            $report['links_rekeyed']++;
            if ($apply) {
                DB::table('card_tcgplayer_links')->where('id', $link->id)->update(['variant' => $target, 'updated_at' => now()]);
            }
        }

        if ($emptied !== []) {
            $baselines = DB::table('card_price_week_baselines')->where('card_id', $card->id)->whereIn('variant', array_keys($emptied));
            $report['baselines_deleted'] += (clone $baselines)->count();
            if ($apply) {
                $baselines->delete();
            }
        }
    }
}
