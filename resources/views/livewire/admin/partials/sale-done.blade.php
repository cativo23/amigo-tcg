<div class="nw-sale-done" wire:key="sale-done" x-data x-init="$nextTick(() => $refs.done.focus())">
    <div class="nw-sale-card">
        @if ($editingCardImage)
            <img src="{{ $editingCardImage }}" alt="" data-optional>
        @endif
        <span class="nw-sale-stamp">{{ $saleDone['stamp'] }}</span>
    </div>
    <div id="card-editor-title" class="font-bold">{{ $editingCardName }}</div>
    <p role="status">{{ $saleDone['message'] }}</p>
    <button type="button" class="nw-btn-primary" wire:click="finishSale" x-ref="done">Done</button>
</div>
