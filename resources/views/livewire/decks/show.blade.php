{{-- A shell: the deck id names a deck in the visitor's browser; the script looks it up. --}}
<div class="dk-page" wire:ignore data-dk-page="editor" data-deck-id="{{ $id }}" data-index-url="{{ route('decks.index-file') }}" data-list-url="{{ route('decks.index') }}" data-decks-base="{{ url('/decks') }}" @if (auth()->user()?->hasVerifiedEmail()) data-account="{{ auth()->id() }}" @endif>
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

    {{-- No head band: the back control and the search share the left column's first row; the deck panel on the
         right carries the name, the count, the status and the deck's actions. Under 900 px one view shows at a
         time and a bottom bar switches between them. --}}
    <div data-dk-editor hidden>
        <div class="dk-ed" data-tab="search" data-dk-ed>
            <section class="dk-ed-search" id="dk-panel-search" aria-label="Search cards">
                <div class="dk-ed-searchbar">
                    <x-ui.back :href="route('decks.index')" label="All decks" />
                    <div class="dk-ed-field">
                        <svg class="dk-ed-field-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
                        <x-ui.field label="Search cards" for="dk-q">
                            <input id="dk-q" type="search" placeholder="Search cards, e.g. poke pad" autocomplete="off" disabled>
                        </x-ui.field>
                    </div>
                    <div class="dk-kinds" role="group" aria-label="Card kind">
                        <button type="button" class="dk-chip" aria-pressed="true" data-dk-kind="">All</button>
                        <button type="button" class="dk-chip" aria-pressed="false" data-dk-kind="P"><svg class="dk-pip" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M7 1a6 6 0 1 0 0 12A6 6 0 0 0 7 1z"/></svg>Pokémon</button>
                        <button type="button" class="dk-chip" aria-pressed="false" data-dk-kind="T"><svg class="dk-pip" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M7 .5 13.5 7 7 13.5.5 7z"/></svg>Trainer</button>
                        <button type="button" class="dk-chip" aria-pressed="false" data-dk-kind="E"><svg class="dk-pip" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M7 .6 12.6 3.8v6.4L7 13.4 1.4 10.2V3.8z"/></svg>Energy</button>
                    </div>
                </div>
                <div class="dk-ed-results-wrap" data-dk-results></div>
            </section>

            <section class="dk-panel" id="dk-panel-deck" aria-labelledby="dk-title">
                <div class="dk-panel-head">
                    <div class="dk-panel-titlerow">
                        <h1 class="dk-title dk-ed-name" id="dk-title" data-dk-title></h1>
                        <button type="button" class="dk-icon-btn" aria-label="Rename deck" data-dk-rename>
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m14 6 4 4"/></svg>
                        </button>
                        <div class="dk-menu">
                            <button type="button" class="dk-icon-btn" aria-label="Deck actions" aria-expanded="false" aria-controls="dk-actions" data-dk-actions>
                                <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true" focusable="false"><circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/></svg>
                            </button>
                            <div class="dk-menu-list" id="dk-actions" data-dk-actions-list hidden>
                                <button type="button" class="dk-menu-item" data-dk-import>Import from Pokémon TCG Live</button>
                                <button type="button" class="dk-menu-item" data-dk-export>Export for Pokémon TCG Live</button>
                            </div>
                        </div>
                    </div>
                    <div class="dk-panel-tally">
                        <p class="dk-total"><strong data-dk-count></strong> <span class="dk-total-of">/ 60</span><span class="sr-only"> cards</span></p>
                        <a class="dk-print" href="{{ route('decks.print', ['id' => $id]) }}">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M7 9V3h10v6M7 17H4v-7h16v7h-3M7 14h10v7H7z"/></svg>
                            <span>Print</span>
                        </a>
                    </div>
                    <p class="dk-ed-status" data-dk-status hidden>
                        <svg class="dk-ed-status-ok" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" data-dk-status-ok><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg>
                        <svg class="dk-ed-status-warn" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" data-dk-status-warn><path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17h.01"/></svg>
                        <span data-dk-status-text></span>
                        <button type="button" class="dk-ed-status-more" aria-expanded="false" aria-controls="dk-issues" data-dk-status-more hidden></button>
                    </p>
                    <ul class="dk-ed-issues" id="dk-issues" data-dk-issues hidden></ul>
                    <div class="dk-strip" aria-hidden="true"><i data-dk-strip></i></div>
                </div>
                <div class="dk-panel-list" data-dk-deck-list>
                    <div data-dk-groups></div>
                    <p class="dk-ed-empty" data-dk-empty hidden>This deck has no cards yet. Search for a card to start it.</p>
                </div>
            </section>
        </div>
        {{-- Outside both views, so the note shows whichever one a phone has open. --}}
        <div class="dk-ed-flash" data-dk-flash></div>

        <div class="dk-ed-dock">
            <p class="dk-dock-count"><strong data-dk-tab-count></strong><span>/60</span></p>
            <span class="dk-dock-status" aria-hidden="true" data-dk-dock-status>
                <svg class="dk-ed-status-ok" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" focusable="false"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg>
                <svg class="dk-ed-status-warn" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17h.01"/></svg>
            </span>
            <div class="dk-ed-tabs" role="tablist" aria-label="Builder view">
                <button type="button" class="dk-ed-tab" role="tab" id="dk-tab-search" aria-selected="true" aria-controls="dk-panel-search" data-dk-tab="search">Search</button>
                <button type="button" class="dk-ed-tab" role="tab" id="dk-tab-deck" aria-selected="false" aria-controls="dk-panel-deck" data-dk-tab="deck">Deck</button>
            </div>
        </div>
    </div>

    @include('livewire.decks.partials.copy', ['copy' => [
        'legal' => 'Legal for Standard.',
        'statusMore' => '+{n}',
        'moreIssues' => 'Show {n} more issues',
        'inDeck' => '{n} in the deck',
        'suggest' => ['Boss’s Orders', 'Ultra Ball', 'Rare Candy'],
        'loading' => 'Loading cards…',
        'typePrompt' => 'Type a card name, or pick a kind, to search the Standard list.',
        'suggestLabel' => 'Suggested searches',
        'noMatch' => 'No Standard card matches “{query}”.',
        'found' => '{n} cards found',
        'showMore' => 'Show more ({n} left)',
        'add' => 'Add',
        'remove' => 'Remove',
        'addLabel' => 'Add {name}, {set} {number}',
        'addOne' => 'Add one {name}',
        'zoomLabel' => 'View {name}, {set} {number}, large',
        'zoomAdd' => 'Add one {name}',
        'zoomRemove' => 'Remove one {name}',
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
    @if (auth()->user()?->hasVerifiedEmail())
        @include('livewire.decks.partials.account')
    @endif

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

    {{-- A search result: the card as large as the column allows, then its name and code, with add and remove
         beside them so they never cover the art. The badge counts the copies of this printing in the deck. --}}
    <template data-dk-tile>
        <li class="dk-tile">
            <div class="dk-tile-card">
                <button type="button" class="dk-tile-art" data-dk-thumb data-dk-zoom></button>
                <span class="dk-tile-badge" data-dk-badge hidden></span>
            </div>
            <div class="dk-tile-cap">
                <div class="dk-tile-text">
                    <div class="dk-tile-name" data-dk-card-name></div>
                    <div class="dk-ed-meta"><span class="dk-mono" data-dk-code></span><span class="dk-ed-tag" data-dk-mark hidden></span></div>
                </div>
                <span class="dk-tile-ctl">
                    <button type="button" class="dk-tile-btn" data-dk-sub hidden>−</button>
                    <button type="button" class="dk-tile-btn dk-tile-btn--add" data-dk-add>+</button>
                </span>
            </div>
        </li>
    </template>

    <template data-dk-deck-row>
        <li class="dk-ed-row">
            <button type="button" class="dk-ed-thumb" data-dk-thumb data-dk-zoom></button>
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
                    <span data-dk-group-name></span><span class="dk-mono" data-dk-group-count></span><span class="dk-ed-fan" aria-hidden="true" data-dk-fan></span><svg class="dk-ed-chev" viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m4 6 4 4 4-4"/></svg>
                </button>
            </h3>
            <ul class="dk-ed-results" data-dk-group-list></ul>
        </section>
    </template>

    {{-- The card as large as the window allows, opened from a tile's or a deck row's art. It steps through the list
         it was opened from and changes the copies in place; resources/js/decks/dialog.js returns the focus. --}}
    <dialog class="dk-zoom" id="dk-zoom" aria-labelledby="dk-zoom-title">
        <div class="dk-zoom-grid">
            <button type="button" class="dk-zoom-nav" aria-label="Previous card" data-dk-zoom-prev>
                <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M15 18l-6-6 6-6"/></svg>
            </button>
            <div class="dk-zoom-card" data-dk-zoom-card></div>
            <button type="button" class="dk-zoom-nav" aria-label="Next card" data-dk-zoom-next>
                <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 18l6-6-6-6"/></svg>
            </button>
            <div class="dk-zoom-side">
                <div class="dk-zoom-head">
                    <h2 class="dk-zoom-title" id="dk-zoom-title" data-dk-zoom-title></h2>
                    <button type="button" class="dk-icon-btn" aria-label="Close" data-dialog-close>
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6 6 18"/></svg>
                    </button>
                </div>
                <p class="dk-ed-meta dk-zoom-meta" data-dk-zoom-meta></p>
                <p class="dk-zoom-label">In this deck</p>
                <span class="dk-ed-qty">
                    <button type="button" class="dk-ed-step" data-dk-zoom-minus>−</button>
                    <output class="dk-zoom-count" data-dk-zoom-count></output>
                    <button type="button" class="dk-ed-step" data-dk-zoom-plus>+</button>
                </span>
                <p class="dk-zoom-note" role="status" aria-live="polite" data-dk-zoom-note></p>
                <p class="dk-zoom-hint"><kbd>←</kbd> <kbd>→</kbd> another card · <kbd>Esc</kbd> close</p>
            </div>
        </div>
    </dialog>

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
