@php
    use App\Modules\Catalog\Support\CardVariants;
    use App\Modules\Collection\Models\CollectionSale;
    use App\Support\Money;

    $printName = fn (CollectionSale $sale): string => ($sale->variant ? CardVariants::label($sale->variant).', ' : '')
        .(CollectionSale::CONDITION_NAMES[$sale->condition] ?? $sale->condition)
        .($sale->grade_company || $sale->grade_value ? ', '.trim($sale->grade_company.' '.$sale->grade_value) : '');
@endphp
<div class="nw-wrap nw-sales py-10" x-data x-on:sale-editor-closed.window="$nextTick(() => (document.getElementById($event.detail.triggerId) ?? $refs.title).focus())">
    <div class="flex flex-wrap items-end justify-between gap-3 mb-2">
        <div>
            <h1 class="nw-display nw-h1 nw-h1--sm nw-focus-quiet" tabindex="-1" x-ref="title">Sales and trades</h1>
            @if ($sales->total() > 0)
                <p class="nw-sales-summary">
                    <b class="mono">{{ Money::format($money) }}</b> from {{ $salesCount }} {{ Str::plural('sale', $salesCount) }}@if ($tradesCount > 0) · {{ $tradesCount }} {{ Str::plural('trade', $tradesCount) }}@endif
                </p>
            @endif
        </div>
        @if ($sales->total() > 0)
            <a href="{{ route('admin.sales.export') }}" class="nw-btn-secondary" download>Export CSV</a>
        @endif
    </div>

    @forelse ($sales->getCollection()->groupBy(fn (CollectionSale $sale) => $sale->occurred_on->format('F Y')) as $month => $rows)
        <h2 class="nw-sales-month">{{ $month }}</h2>
        <ul>
            @foreach ($rows as $sale)
                <li wire:key="sale-{{ $sale->id }}">
                    <button type="button" id="sale-row-{{ $sale->id }}" class="nw-sales-row" wire:click="edit({{ $sale->id }})">
                        <span class="nw-sales-day"><b class="mono">{{ $sale->occurred_on->format('j') }}</b><small>{{ $sale->occurred_on->format('M') }}</small></span>
                        <span class="nw-sales-art">
                            @if ($sale->card->official_image_url)
                                <img src="{{ $sale->card->official_image_url }}" alt="" loading="lazy" decoding="async" data-optional>
                            @endif
                        </span>
                        <span class="nw-sales-info">
                            <span><b>{{ $sale->card->name }}</b> <span class="nw-sales-tag {{ $sale->kind }}">{{ ucfirst($sale->kind) }}</span></span>
                            <small>{{ $printName($sale) }}@if ($sale->quantity > 1) · ×{{ $sale->quantity }}@endif</small>
                            @if ($sale->counterparty)<small>To {{ $sale->counterparty }}</small>@endif
                            @if ($sale->notes)<small class="note">{{ $sale->notes }}</small>@endif
                        </span>
                        <span class="nw-sales-price">
                            @if ($sale->price_minor === null)
                                <small>No price</small>
                            @else
                                <b class="mono">{{ Money::format($sale->price_minor * $sale->quantity) }}</b>
                                @if ($sale->quantity > 1)<small class="mono">{{ Money::format($sale->price_minor) }} each</small>@endif
                            @endif
                        </span>
                        <span class="nw-sales-go" aria-hidden="true">&rsaquo;</span>
                    </button>
                </li>
            @endforeach
        </ul>
    @empty
        <div class="nw-empty mt-6">
            <p>Nothing sold or traded yet.</p>
            <p>When a copy leaves your collection, open the card and tap Sold or traded.</p>
        </div>
    @endforelse

    <div class="mt-6">{{ $sales->links() }}</div>

    @if ($editing)
        <div class="nw-drawer-backdrop" data-exit wire:click.self="cancelEdit" wire:keydown.escape.window="cancelEdit">
            <form class="nw-card nw-drawer" wire:key="edit-{{ $editing->id }}" wire:submit="save" novalidate role="dialog" aria-modal="true" aria-labelledby="sale-edit-title"
                x-data="focusTrap({ visibleOnly: true })"
                x-init="$nextTick(() => firstFocusable()?.focus())"
                x-on:keydown.tab.window.prevent="$event.shiftKey || nextFocusable().focus()"
                x-on:keydown.shift.tab.window.prevent="prevFocusable().focus()">
                <div class="nw-sale-head">
                    <div class="grow">
                        <div id="sale-edit-title" class="text-lg font-bold">{{ $editing->card->name }}</div>
                        <p>{{ $printName($editing) }}@if ($editing->quantity > 1) · ×{{ $editing->quantity }}@endif</p>
                    </div>
                    <button type="button" class="nw-sale-icon" wire:click="cancelEdit" aria-label="Close">✕</button>
                </div>
                <div class="nw-sale-body">
                    <p class="nw-sale-hint">The card and quantity can't be changed.</p>
                    <label>
                        <span class="nw-sale-label">{{ $editing->kind === 'sold' ? 'Price each' : 'Value each' }} <small>(optional)</small></span>
                        <input type="text" inputmode="decimal" class="nw-input w-full mono" wire:model="editPrice" x-on:input="$event.target.value = $event.target.value.replace(',', '.'); $wire.editPrice = $event.target.value">
                    </label>
                    @error('editPrice') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror
                    <label><span class="nw-sale-label">Date</span><input type="date" class="nw-input w-full" wire:model="editDate"></label>
                    @error('editDate') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror
                    <label><span class="nw-sale-label">Who got it <small>(optional)</small></span><input type="text" class="nw-input w-full" maxlength="120" wire:model="editWho"></label>
                    @error('editWho') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror
                    <label><span class="nw-sale-label">Note <small>(optional)</small></span><textarea class="nw-input w-full" rows="3" maxlength="1000" wire:model="editNote"></textarea></label>
                    @error('editNote') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror

                    @if ($confirmingDelete)
                        <div class="nw-sales-confirm" role="alert" x-data x-init="$nextTick(() => { $refs.keep.focus(); $el.scrollIntoView({ block: 'center' }) })">
                            <p>Delete this record? The copy is not added back to your collection.</p>
                            <button type="button" class="nw-btn-danger" wire:click="delete">Delete record</button>
                            <button type="button" class="nw-btn-secondary" wire:click="keepRecord" x-ref="keep">Keep it</button>
                        </div>
                    @else
                        <button type="button" class="nw-sale-more nw-sales-delete" wire:click="confirmDelete">Delete</button>
                    @endif
                </div>
                <div class="nw-sale-foot"><button type="submit" class="nw-btn-primary" wire:loading.attr="disabled" wire:target="save">Save changes</button></div>
            </form>
        </div>
    @endif
</div>
