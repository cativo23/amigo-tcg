{{-- A shell: the deck id names a deck in the visitor's browser; the script looks it up. --}}
<div class="dk-page" wire:ignore data-dk-page="editor" data-deck-id="{{ $id }}" data-index-url="{{ route('decks.index-file') }}" data-list-url="{{ route('decks.index') }}" data-decks-base="{{ url('/decks') }}" @auth data-account="{{ auth()->id() }}" @endauth>
    {{-- Outside both panels: a storage problem has to be explained whether or not the deck was found. --}}
    <div class="dk-notices" data-dk-notices></div>

    <div data-dk-missing hidden>
        <div class="dk-ed-head">
            <x-ui.back :href="route('decks.index')" label="All decks" />
            <h1 class="dk-title">Deck not found</h1>
            <p class="dk-intro">This browser has no deck with that link. Decks are saved in the browser where they were made.</p>
            <p class="dk-ed-missing-link"><a class="btn" href="{{ route('decks.index') }}">Back to decks</a></p>
        </div>
    </div>

    <div data-dk-editor hidden>
        <div class="dk-ed-head">
            <x-ui.back :href="route('decks.index')" label="All decks" />
            <div class="dk-ed-titlerow">
                <h1 class="dk-title dk-ed-name" data-dk-title></h1>
                <button type="button" class="dk-act" data-dk-rename>Rename</button>
                <button type="button" class="dk-act" data-dk-import>Import from Pokémon TCG Live</button>
                <button type="button" class="dk-act" data-dk-export>Export for Pokémon TCG Live</button>
                <a class="dk-act" href="{{ route('decks.print', ['id' => $id]) }}">Print</a>
            </div>
            <p class="dk-ed-count"><strong class="dk-mono" data-dk-count></strong></p>
        </div>

        <div class="dk-ed-tabs" role="tablist" aria-label="Builder view">
            <button type="button" class="dk-ed-tab" role="tab" id="dk-tab-search" aria-selected="true" aria-controls="dk-panel-search" data-dk-tab="search">Search</button>
            <button type="button" class="dk-ed-tab" role="tab" id="dk-tab-deck" aria-selected="false" aria-controls="dk-panel-deck" data-dk-tab="deck">Deck <span class="dk-mono" data-dk-tab-count></span></button>
        </div>

        <div class="dk-ed" data-tab="search" data-dk-ed>
            <section class="dk-ed-search" id="dk-panel-search" aria-labelledby="dk-search-h">
                <h2 class="dk-ed-h2" id="dk-search-h">Search cards</h2>
                <div class="dk-ed-searchbar">
                    <div class="dk-ed-field">
                        <x-ui.field label="Search cards" for="dk-q">
                            <input id="dk-q" type="search" placeholder="Poké Pad, Boss’s Orders…" autocomplete="off" disabled>
                        </x-ui.field>
                    </div>
                    <div class="dk-ed-flash" data-dk-flash></div>
                </div>
                <div data-dk-results></div>
            </section>

            <section class="dk-ed-deck" id="dk-panel-deck" aria-labelledby="dk-deck-h">
                <h2 class="dk-ed-h2" id="dk-deck-h">The deck</h2>
                <section class="dk-ed-check" aria-labelledby="dk-check-h" data-dk-check hidden>
                    <h2 class="dk-ed-h2" id="dk-check-h">Deck check</h2>
                    <div data-dk-issues></div>
                </section>
                <div data-dk-groups></div>
                <p class="dk-ed-empty" data-dk-empty hidden>This deck has no cards yet. Search for a card to start it.</p>
            </section>
        </div>
    </div>

    @include('livewire.decks.partials.copy', ['copy' => [
        'count' => '{n} of 60 cards',
        'legal' => 'Legal for Standard.',
        'loading' => 'Loading cards…',
        'typePrompt' => 'Type a card name to search the Standard list.',
        'noMatch' => 'No Standard card matches “{query}”.',
        'found' => '{n} cards found',
        'showMore' => 'Show more ({n} left)',
        'add' => 'Add',
        'remove' => 'Remove',
        'addLabel' => 'Add {name}, {set} {number}',
        'addOne' => 'Add one {name}',
        'removeOne' => 'Remove one {name}',
        'removeUnavailable' => 'Remove {name}',
        'noImage' => 'No image',
        'copiesOf' => 'Copies of {name}',
        'unavailableCard' => 'This card is no longer in the Standard card list. Remove or replace it.',
        'blocked' => [
            'total' => 'The deck already has 60 cards.',
            'copies' => 'A deck can hold 4 copies of {name}. Basic Energy has no limit.',
        ],
        'setTo' => 'Set to {q}: {reason}',
        'saved' => 'Deck saved',
        'groups' => ['P' => 'Pokémon', 'T' => 'Trainer', 'E' => 'Energy', 'gone' => 'No longer in the card list'],
        'nameEmpty' => 'Give the deck a name.',
        'titleSuffix' => ' · Decks · AMIGO TCG',
        'import' => [
            'needIndex' => 'The card list is still loading. Try again in a moment.',
            'errors' => [
                'empty' => 'Paste the deck text first.',
                'too-large' => 'That text is too long to be a deck.',
                'no-cards' => 'No card lines found. A line looks like “4 Ultra Ball MEG 131”.',
            ],
            'via' => ['set' => 'Matched by set and number', 'name' => 'Matched by name only, check the printing', 'none' => 'Not matched'],
            'confirm' => [
                'nothing' => 'No card matched, so there is nothing to import.',
                'button' => ['create' => 'Create deck', 'replace' => 'Replace deck'],
                'replaces' => ['one' => 'Replaces the {n} card in this deck.', 'other' => 'Replaces the {n} cards in this deck.'],
            ],
            'announce' => 'Preview ready',
            'replaced' => 'Deck replaced',
        ],
        'export' => [
            'needIndex' => 'The card list is still loading. Try again in a moment.',
            'empty' => 'This deck has no cards to export yet.',
            'omitted' => '{n} cards are no longer in the Standard card list and are not in this text.',
            'copied' => 'Copied to the clipboard',
            'selected' => 'Could not copy automatically. The text is selected, copy it with your keyboard.',
        ],
    ]])
    @include('livewire.decks.partials.chrome')
    @include('livewire.decks.partials.notices')
    @auth
        @include('livewire.decks.partials.account')
    @endauth

    @include('livewire.decks.partials.import-dialog', ['mode' => 'replace'])

    <x-ui.dialog id="dk-export" title="Export for Pokémon TCG Live">
        <p class="dk-dialog-text" data-dk-export-note hidden></p>
        <x-ui.field label="Deck text" for="dk-export-text" hint="In the game, choose Import and paste this text.">
            <textarea id="dk-export-text" class="dk-import-text" rows="12" readonly spellcheck="false" aria-describedby="dk-export-text-hint" data-dk-export-text></textarea>
        </x-ui.field>
        <div class="dk-form-actions">
            <button type="button" class="btn dk-btn-small" data-dk-export-copy>Copy text</button>
            <button type="button" class="dk-act" data-dialog-close>Close</button>
        </div>
    </x-ui.dialog>

    <template data-dk-result-row>
        <li class="dk-ed-row">
            <span class="dk-ed-thumb" data-dk-thumb></span>
            <div>
                <div class="dk-ed-card-name" data-dk-card-name></div>
                <div class="dk-ed-meta"><span class="dk-mono" data-dk-code></span><span class="dk-ed-tag" data-dk-mark hidden></span></div>
            </div>
            <button type="button" class="dk-ed-add" data-dk-add></button>
        </li>
    </template>

    <template data-dk-deck-row>
        <li class="dk-ed-row">
            <span class="dk-ed-thumb" data-dk-thumb></span>
            <div>
                <div class="dk-ed-card-name" data-dk-card-name></div>
                <div class="dk-ed-meta"><span class="dk-mono" data-dk-code></span><span class="dk-ed-tag" data-dk-mark hidden></span></div>
                <p class="dk-ed-meta dk-ed-gone-note" data-dk-gone-note hidden></p>
            </div>
            <span class="dk-ed-qty" data-dk-qty>
                <button type="button" class="dk-ed-step" data-dk-minus>−</button>
                <input type="text" inputmode="numeric" autocomplete="off" data-dk-qty-input>
                <button type="button" class="dk-ed-step" data-dk-plus>+</button>
            </span>
            <button type="button" class="dk-ed-add" data-dk-remove hidden></button>
        </li>
    </template>

    <template data-dk-group>
        <section class="dk-ed-group">
            <h3>
                <button type="button" class="dk-ed-sec" aria-expanded="true" data-dk-group-toggle>
                    <span data-dk-group-name></span><span class="dk-mono" data-dk-group-count></span><svg class="dk-ed-chev" viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m4 6 4 4 4-4"/></svg>
                </button>
            </h3>
            <ul class="dk-ed-results" data-dk-group-list></ul>
        </section>
    </template>

    <x-ui.dialog id="dk-rename" title="Rename deck">
        <form data-dk-rename-form novalidate>
            <div data-dk-rename-field>
                <x-ui.field label="Deck name" for="dk-rename-name">
                    <input id="dk-rename-name" name="name" maxlength="60" autocomplete="off">
                </x-ui.field>
            </div>
            <div class="dk-form-actions">
                <button type="submit" class="btn dk-btn-small">Save name</button>
                <button type="button" class="dk-act" data-dialog-close>Cancel</button>
            </div>
        </form>
    </x-ui.dialog>
</div>

@push('head')
    @vite(['resources/css/ui.css', 'resources/css/decks.css'])
@endpush

@push('scripts')
    @vite('resources/js/decks.js')
@endpush
