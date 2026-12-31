<?php

declare(strict_types=1);

namespace App\Livewire\Admin;

use App\Modules\Collection\Models\CollectionSale;
use App\Modules\Collection\Services\CollectionService;
use App\Modules\Collection\Support\SaleRules;
use App\Support\Cast;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The owner's sales and trades, by month. Every query goes through
 * CollectionSale's TenantScope, so another collector's record is a 404.
 */
#[Layout('layouts.app')]
final class Sales extends Component
{
    use WithPagination;

    public const PER_PAGE = 30;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public bool $confirmingDelete = false;

    public ?string $editPrice = '';

    public string $editDate = '';

    public ?string $editWho = '';

    public ?string $editNote = '';

    public function edit(int $id): void
    {
        $this->cancelEdit();
        $sale = $this->owned($id);

        $this->editingId = $sale->id;
        $this->editPrice = $sale->price_minor === null ? '' : number_format($sale->price_minor / 100, 2, '.', '');
        $this->editDate = $sale->occurred_on->toDateString();
        $this->editWho = $sale->counterparty;
        $this->editNote = $sale->notes;
    }

    public function cancelEdit(): void
    {
        if ($this->editingId !== null) {
            $this->dispatch('sale-editor-closed', triggerId: "sale-row-{$this->editingId}");
        }

        $this->reset(['editingId', 'confirmingDelete', 'editPrice', 'editDate', 'editWho', 'editNote']);
        $this->resetValidation();
    }

    public function save(): void
    {
        if ($this->editingId === null) {
            return;
        }

        $this->validate([
            'editPrice' => SaleRules::price(),
            'editDate' => SaleRules::date(),
            'editWho' => SaleRules::who(),
            'editNote' => SaleRules::note(),
        ], ['editDate.before_or_equal' => SaleRules::FUTURE_DATE_MESSAGE]);

        $this->owned($this->editingId)->update([
            'price_minor' => SaleRules::cents($this->editPrice),
            'occurred_on' => $this->editDate,
            'counterparty' => CollectionService::nullIfEmpty($this->editWho),
            'notes' => CollectionService::nullIfEmpty($this->editNote),
        ]);

        $this->cancelEdit();
    }

    public function confirmDelete(): void
    {
        $this->confirmingDelete = true;
    }

    public function keepRecord(): void
    {
        $this->confirmingDelete = false;
    }

    public function delete(): void
    {
        if ($this->editingId === null || ! $this->confirmingDelete) {
            return;
        }

        $this->owned($this->editingId)->delete();
        $this->cancelEdit();
        $this->resetPage();
    }

    public function render(): View
    {
        // The money adds only sales that have a price, and counts the same ones.
        $totals = CollectionSale::query()
            ->toBase()
            ->selectRaw("coalesce(sum(price_minor * quantity) filter (where kind = 'sold'), 0) as money")
            ->selectRaw("count(*) filter (where kind = 'sold' and price_minor is not null) as sales")
            ->selectRaw("count(*) filter (where kind = 'traded') as trades")
            ->first();

        return view('livewire.admin.sales', [
            'sales' => CollectionSale::query()->with('card.set')->orderByDesc('occurred_on')->orderByDesc('id')->paginate(self::PER_PAGE),
            'money' => Cast::int($totals->money ?? 0),
            'salesCount' => Cast::int($totals->sales ?? 0),
            'tradesCount' => Cast::int($totals->trades ?? 0),
            'editing' => $this->editingId === null ? null : $this->owned($this->editingId)->load('card'),
        ]);
    }

    private function owned(int $id): CollectionSale
    {
        return CollectionSale::query()->find($id) ?? throw new NotFoundHttpException;
    }
}
