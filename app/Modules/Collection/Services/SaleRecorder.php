<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\CollectionSale;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Takes copies out of the signed-in collector's collection and writes the
 * sale or trade record, together or not at all. The item row is locked, so
 * two requests can never take the same copy.
 */
final class SaleRecorder
{
    /**
     * @param  string  $submissionId  one per opened form: a repeat returns the first record
     * @param  int|null  $priceMinor  per copy, in USD cents
     *
     * @throws SaleRefused
     */
    public function record(
        int $itemId,
        string $submissionId,
        string $kind,
        int $quantity,
        ?int $priceMinor,
        CarbonInterface $on,
        ?string $who,
        ?string $note,
    ): SaleResult {
        $photo = null;

        $result = DB::transaction(function () use ($itemId, $submissionId, $kind, $quantity, $priceMinor, $on, $who, $note, &$photo): SaleResult {
            $item = CollectionItem::query()
                ->whereIn('collection_id', Collection::query()->select('id'))
                ->lockForUpdate()
                ->find($itemId);

            // Looked up after the lock, so a repeat that waited for the first
            // request to commit sees its record.
            $recorded = CollectionSale::query()->where('submission_id', $submissionId)->first();

            if ($recorded !== null) {
                return new SaleResult($recorded, $item->quantity ?? 0);
            }

            if ($item === null) {
                throw new SaleRefused('That copy is no longer in your collection.');
            }

            if ($quantity < 1 || $quantity > $item->quantity) {
                throw new SaleRefused("You only have {$item->quantity}.");
            }

            $sale = CollectionSale::create([
                'user_id' => auth()->id(),
                'submission_id' => $submissionId,
                'collection_id' => $item->collection_id,
                'card_id' => $item->card_id,
                'card_tcgdex_id' => $item->card_tcgdex_id,
                'variant' => $item->variant,
                'condition' => $item->condition,
                'grade_company' => $item->grade_company,
                'grade_value' => $item->grade_value,
                'quantity' => $quantity,
                'kind' => $kind,
                'price_minor' => $priceMinor,
                'occurred_on' => $on,
                'counterparty' => $who,
                'notes' => $note,
            ]);

            $remaining = $item->quantity - $quantity;

            // Through the model, so the observer warms the value chart.
            if ($remaining === 0) {
                $photo = $item->photo_path;
                $item->delete();
            } else {
                $item->decrement('quantity', $quantity);
            }

            return new SaleResult($sale, $remaining);
        });

        // After the commit: a rolled-back sale must keep its photo.
        if ($photo !== null) {
            Storage::disk('collection-photos')->delete($photo);
        }

        return $result;
    }
}
