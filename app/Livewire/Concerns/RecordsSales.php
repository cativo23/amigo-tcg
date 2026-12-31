<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\CollectionSale;
use App\Modules\Collection\Services\CollectionService;
use App\Modules\Collection\Services\SaleRecorder;
use App\Modules\Collection\Services\SaleRefused;
use App\Modules\Collection\Support\SaleRules;
use App\Support\Cast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * The "Sold or traded" step of the card editor. The copy is identified by
 * its id, never by its row's position, which shifts as rows are removed.
 */
trait RecordsSales
{
    #[Locked]
    public ?int $saleItemId = null;

    #[Locked]
    public ?string $saleSubmission = null;

    /** How many copies the form was opened on: the stepper's ceiling. */
    #[Locked]
    public int $saleHeld = 0;

    #[Locked]
    public ?string $saleVariant = null;

    #[Locked]
    public string $saleCondition = '';

    /** @var array{stamp: string, message: string}|null */
    #[Locked]
    public ?array $saleDone = null;

    public string $saleKind = 'sold';

    public mixed $saleQuantity = 1;

    public ?string $salePrice = '';

    public string $saleDate = '';

    public ?string $saleWho = '';

    public ?string $saleNote = '';

    public function startSale(int $index): void
    {
        $this->resetSale();
        $itemId = $this->editingRows[$index]['id'] ?? null;

        if ($itemId === null) {
            return;
        }

        if ($this->saleItem($itemId) === null) {
            $this->refuseMissingCopy($itemId);

            return;
        }

        // The record copies what is stored, so what is on screen is stored first.
        if (! $this->updateRow($index)) {
            return;
        }

        $item = $this->saleItem($itemId);

        if ($item === null) {
            $this->refuseMissingCopy($itemId);

            return;
        }

        $this->saleItemId = $item->id;
        $this->saleSubmission = (string) Str::uuid();
        $this->saleHeld = $item->quantity;
        $this->saleVariant = $item->variant;
        $this->saleCondition = $item->condition;
        // The browser replaces this with its own local date.
        $this->saleDate = today()->toDateString();
    }

    public function cancelSale(): void
    {
        $this->resetSale();
        $this->resetValidation();
    }

    public function recordSale(SaleRecorder $recorder): void
    {
        $itemId = $this->saleItemId;

        if ($itemId === null || $this->saleSubmission === null) {
            return;
        }

        $this->validate([
            'saleKind' => ['required', Rule::in(CollectionSale::KINDS)],
            'saleQuantity' => ['required', 'integer', 'min:1'],
            'salePrice' => SaleRules::price(),
            'saleDate' => SaleRules::date(),
            'saleWho' => SaleRules::who(),
            'saleNote' => SaleRules::note(),
        ], ['saleDate.before_or_equal' => SaleRules::FUTURE_DATE_MESSAGE]);

        try {
            $result = $recorder->record(
                $itemId,
                $this->saleSubmission,
                $this->saleKind,
                Cast::int($this->saleQuantity),
                SaleRules::cents($this->salePrice),
                Carbon::createFromFormat('!Y-m-d', $this->saleDate) ?? today(),
                CollectionService::nullIfEmpty($this->saleWho),
                CollectionService::nullIfEmpty($this->saleNote),
            );
        } catch (SaleRefused $refused) {
            $item = $this->saleItem($itemId);

            if ($item === null) {
                $this->refuseMissingCopy($itemId);

                return;
            }

            $this->saleHeld = $item->quantity;
            $this->setRowQuantity($itemId, $item->quantity);
            $this->addError('saleQuantity', $refused->getMessage());

            return;
        }

        $traded = $result->sale->kind === 'traded';
        $left = $result->remaining > 0 ? "{$result->remaining} left." : 'This card is no longer in your collection.';

        $this->setRowQuantity($itemId, $result->remaining);
        $this->resetSale();
        $this->saleDone = [
            'stamp' => $traded ? 'TRADED' : 'SOLD',
            'message' => ($traded ? 'Trade' : 'Sale').' recorded. '.$left,
        ];

        $this->dispatch('card-copies-changed', cardId: $this->editingCardId);
    }

    public function finishSale(): void
    {
        $this->resetSale();

        if ($this->editingRows === []) {
            $this->closeCardEditor();
        }
    }

    private function resetSale(): void
    {
        $this->reset(['saleItemId', 'saleSubmission', 'saleHeld', 'saleVariant', 'saleCondition', 'saleDone', 'saleKind', 'saleQuantity', 'salePrice', 'saleDate', 'saleWho', 'saleNote']);
    }

    /**
     * The copy, only if it is in one of the caller's own collections.
     *
     * @phpstan-impure another request can remove it between two calls
     */
    private function saleItem(int $itemId): ?CollectionItem
    {
        return CollectionItem::query()->whereIn('collection_id', Collection::query()->select('id'))->find($itemId);
    }

    private function refuseMissingCopy(int $itemId): void
    {
        $this->resetSale();
        $this->setRowQuantity($itemId, 0);
        $this->addError('sale', 'That copy is no longer in your collection.');
        $this->dispatch('card-copies-changed', cardId: $this->editingCardId);
    }

    /** Keeps the row matching what is stored; a row with no copies left is dropped. */
    private function setRowQuantity(int $itemId, int $quantity): void
    {
        foreach ($this->editingRows as $index => $row) {
            if ($row['id'] !== $itemId) {
                continue;
            }

            if ($quantity > 0) {
                $this->editingRows[$index]['quantity'] = $quantity;
                $this->storedQuantities[$itemId] = $quantity;
            } else {
                unset($this->editingRows[$index], $this->storedQuantities[$itemId]);
                $this->editingRows = array_values($this->editingRows);
                $this->confirmingRemoveRowIndex = null;
            }

            return;
        }
    }
}
