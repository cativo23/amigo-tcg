<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Tcgdex;

use App\Modules\Catalog\Data\PriceEntryData;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Tcgcsv\TcgcsvPriceParser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Reads the TCGplayer prices out of a tcgdex card payload. A block or a figure
 * that cannot be read is left out; a timestamp that is not a date rejects the
 * card, since a price's age is judged by it.
 */
final class TcgdexPricingParser
{
    /**
     * The prices of the card's base prints, from its top-level `pricing`.
     *
     * @param  array<array-key, mixed>  $card  the card's full tcgdex payload
     * @return list<PriceEntryData>
     */
    public function base(string $tcgdexId, array $card): array
    {
        $tp = TcgdexPayload::map(TcgdexPayload::map($card, 'pricing'), 'tcgplayer');
        $updated = $this->updated($tcgdexId, $tp);

        if (! $this->isUsd($tcgdexId, $tp)) {
            return [];
        }

        $entries = [];

        foreach ($tp as $label => $block) {
            if (! is_array($block) || ! isset($block['marketPrice'])) {
                continue; // 'unit' and 'updated' sit beside the labels
            }

            $key = (string) $label;
            $raw = $block;
            $print = $this->printOfLabel($key, $block, $tp, $card);

            if ($print !== null) {
                // The label is TCGplayer's subtype, not this app's print:
                // the price is filed under the print and the subtype kept.
                $raw['subType'] = TcgcsvPriceParser::subTypeFor($key) ?? $key;
                $key = $print;
            }

            $entries[] = $this->entry($key, $block, $updated, $raw);
        }

        return $entries;
    }

    /**
     * Prices for the prints only `variants_detailed` can tell apart — a
     * Poké Ball/Master Ball pattern reverse, a cosmos holo, a stamped
     * promo. Each is its own product with its own `pricing`, stored
     * under its CardVariants key so it never borrows the base print's
     * price (a Master Ball reverse sells for ten times the plain one).
     * Base prints — including one tcgdex files with its foil or stamp,
     * see CardVariants::specialPrints() — are skipped: the top-level
     * `pricing` already covers them.
     *
     * @param  array<array-key, mixed>  $card  the card's full tcgdex payload
     * @return list<PriceEntryData>
     */
    public function special(string $tcgdexId, array $card): array
    {
        $entries = [];

        foreach (CardVariants::specialPrints($card) as ['key' => $key, 'entry' => $entry]) {
            $tp = TcgdexPayload::map(TcgdexPayload::map($entry, 'pricing'), 'tcgplayer');

            if (! $this->isUsd($tcgdexId, $tp)) {
                continue;
            }

            // tcgplayer files the product under whichever printing label it
            // uses ('holofoil' for a pattern reverse); the entry is one
            // product, so its first priced label is it.
            foreach ($tp as $block) {
                if (is_array($block) && isset($block['marketPrice'])) {
                    $entries[] = $this->entry($key, $block, $this->updated($tcgdexId, $tp), $block);

                    break;
                }
            }
        }

        return $entries;
    }

    /**
     * @param  array<array-key, mixed>  $block  one label's prices
     * @param  array<array-key, mixed>  $raw  what is stored beside the figures
     */
    private function entry(string $variant, array $block, ?CarbonImmutable $updated, array $raw): PriceEntryData
    {
        return new PriceEntryData(
            source: 'tcgplayer',
            variant: $variant,
            marketMinor: $this->toMinorUnits(TcgdexPayload::number($block, 'marketPrice')),
            lowMinor: $this->toMinorUnits(TcgdexPayload::number($block, 'lowPrice')),
            sourceUpdatedAt: $updated,
            raw: $raw,
        );
    }

    /** @param  array<array-key, mixed>  $tcgplayer */
    private function updated(string $tcgdexId, array $tcgplayer): ?CarbonImmutable
    {
        try {
            return TcgdexPayload::timestamp($tcgplayer, 'updated');
        } catch (InvalidArgumentException) {
            throw MalformedCatalogResponseException::forCard($tcgdexId, '"pricing.tcgplayer.updated" is not a date.');
        }
    }

    /**
     * The print a price label really prices, when it is not one the card
     * offers. TCGplayer sells some prints under the one subtype its product
     * has — a stamped normal as Holofoil, a stamped holo promo as Normal —
     * and tcgdex passes that subtype on as the price's key. The label is
     * read as the print only when the card has no print of that key and
     * exactly one standard, non-special entry of `variants_detailed` carries
     * the priced product, as the only label of the pricing block with it.
     * Anything less certain keeps the label as tcgdex sent it.
     *
     * @param  array<array-key, mixed>  $data  the priced label's block
     * @param  array<array-key, mixed>  $tp  the card's whole tcgplayer pricing block
     * @param  array<array-key, mixed>  $card  the card's full tcgdex payload
     */
    private function printOfLabel(string $label, array $data, array $tp, array $card): ?string
    {
        $variants = TcgdexPayload::map($card, 'variants');
        $productId = TcgdexPayload::int($data, 'productId');

        if ($productId === null || in_array($label, CardVariants::available($variants, $card), true)) {
            return null;
        }

        $labelsOnProduct = array_filter($tp, fn (mixed $v) => TcgdexPayload::int($v, 'productId') === $productId);

        if (count($labelsOnProduct) !== 1) {
            return null;
        }

        $print = CardVariants::printOfProduct($variants, $card, $productId);

        // Never onto a print this block already prices under its own label.
        return $print !== null && ! isset($tp[$print]) ? $print : null;
    }

    private function toMinorUnits(int|float|string|null $amount): ?int
    {
        return $amount === null ? null : (int) round((float) $amount * 100);
    }

    /**
     * Whether a tcgplayer pricing block is in US dollars: a missing unit means
     * USD, and a block in any other unit is dropped (false) with a warning,
     * since prices are stored in US dollars only. Never throws: a foreign unit
     * must not fail the card's import.
     *
     * @param  array<array-key, mixed>  $tcgplayer
     */
    private function isUsd(string $tcgdexId, array $tcgplayer): bool
    {
        $unit = $tcgplayer['unit'] ?? 'USD';

        if ($unit === 'USD') {
            return true;
        }

        Log::warning(sprintf(
            'tcgdex card [%s] has tcgplayer prices in [%s], not USD; skipping them.',
            $tcgdexId,
            is_scalar($unit) ? (string) $unit : get_debug_type($unit),
        ));

        return false;
    }
}
