<form class="nw-sale" wire:key="sale-form-{{ $saleItemId }}" wire:submit="recordSale" x-data="saleForm" novalidate>
    <div class="nw-sale-head">
        <button type="button" class="nw-sale-icon" aria-label="Back"
            x-on:click="$wire.cancelSale().then(() => document.getElementById('sale-open-{{ $saleItemId }}')?.focus())">&larr;</button>
        @if ($editingCardImage)
            <img src="{{ $editingCardImage }}" alt="" data-optional>
        @endif
        <div>
            <div id="card-editor-title" class="text-lg font-bold">Sold or traded</div>
            <p>{{ $editingCardName }} · {{ $saleVariant ? \App\Modules\Catalog\Support\CardVariants::label($saleVariant).', ' : '' }}{{ \App\Modules\Collection\Models\CollectionSale::CONDITION_NAMES[$saleCondition] ?? $saleCondition }}, you have {{ $saleHeld }}</p>
        </div>
    </div>

    <div class="nw-sale-body">
        <div class="nw-sale-seg" role="group" aria-label="Sold or traded">
            <button type="button" x-on:click="$wire.saleKind = 'sold'" x-bind:aria-pressed="$wire.saleKind === 'sold'">Sold</button>
            <button type="button" x-on:click="$wire.saleKind = 'traded'" x-bind:aria-pressed="$wire.saleKind === 'traded'">Traded</button>
        </div>

        <div class="nw-sale-pair">
            <div>
                <span class="nw-sale-label" id="sale-qty-label">How many</span>
                <div class="nw-sale-step" role="group" aria-labelledby="sale-qty-label">
                    <button type="button" x-on:click="step(-1)" x-bind:disabled="$wire.saleQuantity <= 1" aria-label="One fewer">&minus;</button>
                    <output class="mono" x-text="$wire.saleQuantity">1</output>
                    <button type="button" x-on:click="step(1)" x-bind:disabled="$wire.saleQuantity >= $wire.saleHeld" aria-label="One more">+</button>
                </div>
            </div>
            <div>
                <label class="nw-sale-label" for="sale-price"><span x-text="$wire.saleKind === 'sold' ? 'Price each' : 'Value each'">Price each</span> <small>(optional)</small></label>
                <span class="nw-sale-money nw-input">
                    <span class="mono" aria-hidden="true">$</span>
                    <input id="sale-price" class="mono" type="text" inputmode="decimal" autocomplete="off" wire:model="salePrice" placeholder="0.00"
                        x-on:input="$event.target.value = $event.target.value.replace(',', '.'); $wire.salePrice = $event.target.value">
                </span>
            </div>
        </div>
        @error('saleQuantity') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror
        @error('salePrice') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror

        <div>
            <span class="nw-sale-label" id="sale-date-label">Date</span>
            <div class="nw-sale-chips" role="group" aria-labelledby="sale-date-label">
                <button type="button" x-on:click="pick('today')" x-bind:aria-pressed="day === 'today'">Today</button>
                <button type="button" x-on:click="pick('yesterday')" x-bind:aria-pressed="day === 'yesterday'">Yesterday</button>
                <button type="button" x-on:click="pick('other')" x-bind:aria-pressed="day === 'other'">Another day</button>
            </div>
            <input type="date" class="nw-input w-full mt-2" aria-label="Date of the sale or trade" wire:model="saleDate" x-show="day === 'other'" x-bind:max="maxDate" x-cloak>
            @error('saleDate') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror
        </div>

        <button type="button" class="nw-sale-more" x-show="! more" x-on:click="more = true; $nextTick(() => $refs.who.focus())">+ Who got it, note</button>
        <div x-show="more" x-cloak class="nw-sale-extra">
            <label><span class="nw-sale-label">Who got it <small>(optional)</small></span><input type="text" class="nw-input w-full" maxlength="120" wire:model="saleWho" x-ref="who"></label>
            <label><span class="nw-sale-label">Note <small>(optional)</small></span><textarea class="nw-input w-full" rows="2" maxlength="1000" wire:model="saleNote"></textarea></label>
        </div>
        @error('saleWho') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror
        @error('saleNote') <p class="nw-sale-error" role="alert">{{ $message }}</p> @enderror

        <p class="nw-sale-hint">Your value chart will be recalculated without these copies.</p>
    </div>

    <div class="nw-sale-foot">
        <button type="submit" class="nw-btn-primary" wire:loading.attr="disabled" wire:target="recordSale">
            <span x-text="$wire.saleKind === 'sold' ? 'Record sale' : 'Record trade'">Record sale</span>
            <span class="mono" x-show="total" x-text="'· ' + total" x-cloak></span>
        </button>
    </div>
</form>
