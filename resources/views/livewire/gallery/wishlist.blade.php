@use('App\Modules\Catalog\Support\CardImage')
@use('App\Modules\Catalog\Support\CardVariants')
@use('App\Support\Money')

<div class="col-page">
    <header class="wl-head">
        <h1 class="wl-title">{{ $heading }}</h1>
        @if ($count > 0)
            @php
                $unpriced = $count - $priced;
                $summaryTail = $unpriced === 0
                    ? 'for one of each.'
                    : "for {$priced} of them. {$unpriced} ".($unpriced === 1 ? 'has' : 'have').' no price.';
            @endphp
            <p class="col-summary"><span class="col-mono">{{ $count }}</span> {{ Str::plural('card', $count) }}@if ($priced > 0) <span class="col-sep" aria-hidden="true">·</span> <span class="col-mono">{{ Money::format($total) }}</span> {{ $summaryTail }}@endif</p>
            @if ($priced > 0)
                <p class="col-note">Approx. TCGplayer market prices.</p>
            @endif
        @endif
        @if ($owner)
            @php $published = $targetUser->wishlist_is_public; @endphp
            <div class="wl-share">
                <p role="status">{{ $published ? 'Anyone with the link can see this list. Your targets stay private.' : 'Only you can see this list.' }}</p>
                <button type="button" class="wl-btn" wire:click="setPublic({{ $published ? 'false' : 'true' }})">{{ $published ? 'Make private' : 'Make public' }}</button>
            </div>
        @endif
    </header>

    <section class="wl-body" aria-label="Wanted cards">
        <div class="wl-sheet">
            <div class="col-tools">
                <div class="col-count-row">
                    <p class="col-count" role="status">@if ($count > 0)Showing <b>{{ $entries->count() }}</b> {{ Str::plural('card', $entries->count()) }}@endif</p>
                </div>
                <div class="col-controls">
                    @if ($count > 0)
                        <label class="sr-only" for="wl-filter">Search your wishlist</label>
                        <span class="col-search">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"></circle><path d="M16 16l4.5 4.5"></path></svg>
                            <input id="wl-filter" type="search" wire:model.live.debounce.300ms="search" placeholder="Search your wishlist…" autocomplete="off" spellcheck="false">
                        </span>
                    @endif
                    @if ($owner)
                        <button type="button" class="wl-btn" x-data x-on:click="document.getElementById('wl-add').showModal()">Add a card</button>
                    @endif
                </div>
            </div>

            @if ($count === 0)
                <div class="col-empty">
                    <div class="col-pockets" aria-hidden="true"><i></i><i></i><i></i></div>
                    @if (! $owner)
                        <h2 class="col-empty-t">Nothing on this wishlist right now.</h2>
                    @elseif ($hasHidden)
                        <h2 class="col-empty-t">You have every card on your list.</h2>
                    @else
                        <h2 class="col-empty-t">Nothing on your wishlist yet.</h2>
                        <p>Add the cards you're looking for, from a set's missing pockets or by searching here.</p>
                    @endif
                </div>
            @elseif ($entries->isEmpty())
                <div class="col-empty">
                    <h2 class="col-empty-t">No cards match that name.</h2>
                </div>
            @else
                <ol class="col-grid">
                    @foreach ($entries as $entry)
                        <x-revamp.card-tile
                            :card="$entry['card']"
                            :snapshot="$entry['snapshot']"
                            :week-delta="$entry['weekDelta']"
                            :key-prefix="'want-'.$entry['id']"
                            :index="min($loop->index, 24)"
                            :eager="$loop->index < 8"
                            :priority="$loop->index === 0"
                            :href="route('gallery.card', ['username' => $targetUser->username, 'setTcgdexId' => $entry['card']->set->tcgdex_id, 'localId' => $entry['card']->local_id])"
                        >
                            @if ($owner)
                                <span class="wl-mark-row">@if ($entry['atTarget'])<span class="wl-mark">At your target</span>@endif</span>
                                <span class="wl-foot">
                                    @if ($entry['target'] !== null)
                                        <span>Target <b class="col-mono">{{ Money::format($entry['target']) }}</b></span>
                                    @endif
                                    <button type="button" class="wl-remove" x-data x-on:click="$wire.editTarget({{ $entry['id'] }}).then(() => document.getElementById('wl-target').showModal())" aria-label="{{ $entry['target'] === null ? 'Set target' : 'Edit target' }} for {{ $entry['card']->name }}">{{ $entry['target'] === null ? 'Set target' : 'Edit' }}</button>
                                </span>
                            @endif
                            <span class="wl-foot">
                                <span>{{ $entry['print'] }}</span>
                                @if ($owner)
                                    <button type="button" class="wl-remove" wire:click="remove({{ $entry['id'] }})" aria-label="Remove {{ $entry['card']->name }} from wishlist">Remove</button>
                                @endif
                            </span>
                        </x-revamp.card-tile>
                    @endforeach
                </ol>
            @endif
        </div>
    </section>

    @if ($owner)
    {{-- x-ui.dialog's own close script is the deck pages'; here Alpine closes on its × and on the backdrop. --}}
    <x-ui.dialog id="wl-add" title="Add a card" x-data x-on:close="$wire.resetDialog()" x-on:click="if ($event.target === $el || $event.target.closest('[data-dialog-close]')) $el.close()" wire:ignore.self>
        <form wire:submit="runSearch" class="wl-search">
            <label class="ui-field">
                <span class="ui-field__label">Search by card name</span>
                <input type="search" wire:model="cardSearch" autofocus maxlength="100" autocomplete="off" spellcheck="false">
            </label>
            <button type="submit" class="wl-btn">Search</button>
        </form>

        <p role="status">{{ $notice }}</p>

        @if ($searched && $results === [])
            <p>No cards match that name.</p>
        @elseif ($results !== [])
            <ul class="wl-results">
                @foreach ($results as $result)
                    <li wire:key="result-{{ $result->tcgdexId }}">
                        <button type="button" class="wl-result" wire:click="pick('{{ $result->tcgdexId }}')" aria-pressed="{{ $result->tcgdexId === $pickedTcgdexId ? 'true' : 'false' }}">
                            @if ($result->imageUrl)
                                <img src="{{ CardImage::tile($result->imageUrl) }}" alt="" width="44" height="61" loading="lazy" data-optional>
                            @endif
                            <span><b>{{ $result->name }}</b><small>{{ $resultSetNames[$result->setTcgdexId] ?? $result->setTcgdexId }} · #{{ $result->localId }}</small></span>
                        </button>
                    </li>
                @endforeach
            </ul>
            @if ($hasMoreResults)
                <button type="button" class="wl-btn" wire:click="loadMore">Load more</button>
            @endif
        @endif

        @if ($pickedCardId !== null)
            <label class="ui-field">
                <span class="ui-field__label">Print</span>
                <select wire:model="variant">
                    <option value="">Any print</option>
                    @foreach ($printOptions as $key)
                        <option value="{{ $key }}">{{ CardVariants::label($key) }}</option>
                    @endforeach
                </select>
            </label>
            <button type="button" class="wl-btn wl-btn--solid" wire:click="addWant">Add to wishlist</button>
        @endif
    </x-ui.dialog>

    <x-ui.dialog id="wl-target" title="Target price" x-data x-on:target-saved.window="$el.close()" x-on:click="if ($event.target === $el || $event.target.closest('[data-dialog-close]')) $el.close()" wire:ignore.self>
        <form wire:submit="saveTarget" class="wl-target">
            <label class="ui-field">
                <span class="ui-field__label">Price you'd pay (USD)</span>
                <input type="text" inputmode="decimal" wire:model="targetInput" autofocus autocomplete="off">
            </label>
            @error('targetInput')
                <p role="alert">{{ $message }}</p>
            @enderror
            <div class="wl-target-actions">
                <button type="submit" class="wl-btn wl-btn--solid">Save</button>
                <button type="button" class="wl-btn" wire:click="removeTarget">Remove target</button>
            </div>
        </form>
    </x-ui.dialog>
    @endif
</div>

@push('head')
    @vite(['resources/css/collection.css', 'resources/css/ui.css', 'resources/css/wishlist.css'])
@endpush

@push('scripts')
    @vite('resources/js/collection.js')
@endpush
