<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Modules\Collection\Models\CollectionSale;
use App\Support\Csv;

/** Writes the authenticated user's sales and trades as CSV, newest first. */
final class SalesCsvExporter
{
    public const HEADER = [
        'date', 'type', 'card_name', 'set_name', 'number', 'variant', 'condition', 'grade_company',
        'grade_value', 'quantity', 'price_each_usd', 'total_usd', 'who', 'note',
    ];

    /** @param resource $out */
    public function write($out): void
    {
        // A BOM so Excel reads the file as UTF-8 instead of mangling accented names.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::HEADER, escape: '', eol: "\r\n");

        $sales = CollectionSale::query()->with('card.set')->orderByDesc('occurred_on')->orderByDesc('id');

        foreach ($sales->lazy(200) as $sale) {
            fputcsv($out, array_map(Csv::neutraliseFormula(...), [
                $sale->occurred_on->toDateString(),
                $sale->kind,
                $sale->card->name,
                $sale->card->set->name,
                $sale->card->local_id,
                (string) $sale->variant,
                $sale->condition,
                (string) $sale->grade_company,
                (string) $sale->grade_value,
                (string) $sale->quantity,
                $this->dollars($sale->price_minor),
                $this->dollars($sale->price_minor === null ? null : $sale->price_minor * $sale->quantity),
                (string) $sale->counterparty,
                (string) $sale->notes,
            ]), escape: '', eol: "\r\n");
        }
    }

    private function dollars(?int $minor): string
    {
        return $minor === null ? '' : number_format($minor / 100, 2, '.', '');
    }
}
