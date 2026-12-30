@use('App\Modules\Catalog\Support\Completion')
@use('App\Modules\Catalog\Support\Rarity')

<div class="nw-wrap py-10" x-data="setGrid" @if ($master) data-master @endif x-on:set-cards-changed.window="refreshWhenIdle()" x-on:click="opener = $event.target.closest('.nw-tile-image')?.id ?? opener" x-on:card-editor-closed.window="$nextTick(() => (document.getElementById(opener) ?? document.getElementById($event.detail.triggerId))?.focus())">
    <section class="nw-masthead">
        <div class="nw-eyebrow">
            <a href="{{ route('admin.sets.index') }}" wire:navigate>My sets</a>
            <span aria-hidden="true">/</span>
            <span>{{ $set->series ?: 'Pokémon TCG' }} · {{ Str::upper($set->tcgdex_id) }}@if ($set->released_on) · {{ $set->released_on->format('M Y') }}@endif</span>
        </div>

        <div class="flex flex-wrap items-end justify-between gap-x-8 gap-y-4">
            <h1 class="nw-display nw-h1 nw-h1--md">{{ $set->name }}</h1>
            @if ($set->safe_logo_url)
                <img src="{{ $set->safe_logo_url }}" alt="" class="h-12 sm:h-16 max-w-[220px] object-contain mb-1" decoding="async" data-optional>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <div class="nw-seg">
                <button type="button" aria-pressed="{{ $master ? 'true' : 'false' }}" aria-describedby="master-help" wire:click="setMaster({{ $master ? 'false' : 'true' }})">Master set</button>
            </div>
            <span id="master-help" class="nw-count">Collect each card in all its versions.</span>
        </div>

        @php $pct = Completion::percent($ownedCount, $totalCount); @endphp
        <div class="nw-stats" aria-label="Set summary">
            <div class="nw-stat">
                <div class="k">Collected</div>
                <div class="v">{{ $ownedCount }}<small>of {{ $totalCount }}{{ $master ? ' versions' : '' }} · {{ $pct }}%</small></div>
            </div>
            <div class="nw-stat">
                <div class="k">Missing</div>
                <div class="v">{{ max(0, $totalCount - $ownedCount) }}</div>
            </div>
        </div>
        <div class="nw-bar mt-3" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $totalCount }}" aria-valuenow="{{ $ownedCount }}" aria-label="{{ $pct }}% of the set collected"><i style="transform: translateX({{ $pct - 100 }}%)"></i></div>
    </section>

    <livewire:admin.set-import-banner :set-tcgdex-id="$set->tcgdex_id" />

    <div class="nw-toolbar">
        <div class="nw-count" role="status">Showing <b>{{ $entries->count() }}</b> {{ Str::plural($master ? 'version' : 'card', $entries->count()) }}</div>

        <div class="nw-toolbar-group">
            <label class="sr-only" for="set-search">Search this set</label>
            <input id="set-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Search this set…" class="nw-pill-input w-40 sm:w-52" autocomplete="off">

            @if ($rarities->count() > 1)
                <label class="sr-only" for="set-rarity">Filter by rarity</label>
                <select id="set-rarity" wire:model.live="rarityFilter" class="nw-pill-select">
                    <option value="">All rarities</option>
                    @foreach ($rarities as $rarity)
                        {{-- title-case the label only; the value must match the stored string --}}
                        <option value="{{ $rarity }}">{{ Rarity::label($rarity) }}</option>
                    @endforeach
                </select>
            @endif

            <div class="nw-seg" role="group" aria-label="Sort">
                <span class="lbl">Sort</span>
                <button type="button" wire:click="sortBy('number')" aria-pressed="{{ $sort === 'number' ? 'true' : 'false' }}">Number</button>
                <button type="button" wire:click="sortBy('value')" aria-pressed="{{ $sort === 'value' ? 'true' : 'false' }}">Value</button>
                <button type="button" wire:click="sortBy('name')" aria-pressed="{{ $sort === 'name' ? 'true' : 'false' }}">Name</button>
                <button type="button" wire:click="sortBy('rarity')" aria-pressed="{{ $sort === 'rarity' ? 'true' : 'false' }}">Rarity</button>
            </div>

            <div class="nw-seg" role="group" aria-label="Missing cards">
                <button type="button" wire:click="toggleMissing" aria-pressed="{{ $hideMissing ? 'false' : 'true' }}">Show missing</button>
            </div>
        </div>
    </div>

    @if ($entries->isEmpty())
        <div class="nw-empty">
            @if ($awaitingCards)
                <div class="t">Cards are on their way</div>
                <p>They appear here as soon as they load.</p>
            @else
                <div class="t">No cards match</div>
                <p>Nothing in {{ $set->name }} matches that.</p>
            @endif
        </div>
    @else
        <div class="nw-grid" wire:key="grid-{{ $master ? 'master-' : '' }}{{ $sort }}-{{ md5($search.$rarityFilter.($hideMissing ? '1' : '0')) }}">
            @php $seen = []; @endphp
            @foreach ($entries as $entry)
                @include('livewire.admin.partials.set-grid-tile', ['entry' => $entry, 'index' => $loop->index, 'firstOfCard' => ! isset($seen[$entry['card']->id])])
                @php $seen[$entry['card']->id] = true; @endphp
            @endforeach
        </div>
    @endif

    <livewire:admin.card-editor presentation="panel" />

    <div class="nw-toasts" aria-live="polite" tabindex="-1" wire:ignore>
        <template x-for="toast in toasts" :key="toast.id">
            <div class="nw-toast" tabindex="-1" :data-toast="toast.id"
                x-on:mouseenter="hold(toast, true)" x-on:mouseleave="hold(toast, false)"
                x-on:focusin="hold(toast, true)" x-on:focusout="hold(toast, false)">
                <span class="msg" x-text="toast.message"></span>
                <button type="button" x-show="toast.subject" x-on:click="$el.closest('.nw-toast').focus(); undo(toast)"
                    :disabled="!toast.undoable" :aria-disabled="!toast.undoable"
                    :aria-label="'Undo adding ' + toast.subject">Undo</button>
                <button type="button" class="x" aria-label="Dismiss" x-on:click="dismiss(toast.id)">✕</button>
            </div>
        </template>
    </div>
</div>
