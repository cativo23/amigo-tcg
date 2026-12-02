{{-- A shell: the deck id names a deck in the visitor's browser; the script looks it up and builds the sheet. --}}
<div class="dk-page dk-pr" wire:ignore data-dk-page="print" data-deck-id="{{ $id }}" data-index-url="{{ route('decks.index-file') }}" data-editor-url="{{ route('decks.show', ['id' => $id]) }}" data-list-url="{{ route('decks.index') }}" @if ($indexDate) data-index-date="{{ $indexDate }}" @endif @auth data-account="{{ auth()->id() }}" @endauth>
    <div class="dk-notices" data-dk-notices data-dk-print-controls></div>

    <div data-dk-missing hidden>
        <div class="dk-ed-head">
            <a class="dk-ed-back" href="{{ route('decks.index') }}">All decks</a>
            <h1 class="dk-title">Deck not found</h1>
            <p class="dk-intro">This browser has no deck with that link. Open the deck in the builder first, then print it from there.</p>
            <p class="dk-ed-missing-link"><a class="btn" href="{{ route('decks.index') }}">Back to decks</a></p>
        </div>
    </div>

    <div data-dk-sheet-page hidden>
        <div class="dk-ed-head" data-dk-print-controls>
            <a class="dk-ed-back" href="{{ route('decks.show', ['id' => $id]) }}">Back to the deck</a>
            <h1 class="dk-title dk-pr-title"><span class="dk-pr-verb">Print</span> <span data-dk-title></span></h1>
        </div>

        <div class="dk-pr-body">
            <section class="dk-pr-player" aria-labelledby="dk-player-h" data-dk-print-controls>
                <h2 class="dk-ed-h2" id="dk-player-h">Player details</h2>
                <p class="dk-pr-note">Kept only in this browser. They are never sent to AMIGO TCG.</p>
                <form class="dk-pr-form" autocomplete="off" novalidate data-dk-player>
                    <x-ui.field label="Player name" for="dk-p-name">
                        <input id="dk-p-name" name="name" maxlength="60" autocomplete="name" placeholder="First Last">
                    </x-ui.field>
                    <x-ui.field label="Play! Pokémon ID" for="dk-p-id">
                        <input id="dk-p-id" name="id" class="dk-mono" maxlength="12" inputmode="numeric" autocomplete="off" placeholder="0000000">
                    </x-ui.field>
                    <x-ui.field label="Birthdate" for="dk-p-birthdate" hint="MM/DD/YY">
                        <input id="dk-p-birthdate" name="birthdate" class="dk-mono" maxlength="8" inputmode="numeric" autocomplete="bday" placeholder="MM/DD/YY" aria-describedby="dk-p-birthdate-hint">
                    </x-ui.field>
                    <x-ui.field label="Division" for="dk-p-division">
                        <select id="dk-p-division" name="division">
                            <option value="">Select division</option>
                            <option>Juniors</option>
                            <option>Seniors</option>
                            <option>Masters</option>
                        </select>
                    </x-ui.field>
                    <div class="dk-pr-wide">
                        <x-ui.field label="Comment" for="dk-p-comment">
                            <textarea id="dk-p-comment" name="comment" rows="2" maxlength="200" placeholder="Optional note for the judge"></textarea>
                        </x-ui.field>
                    </div>
                    <div class="dk-pr-wide">
                        <button type="button" class="dk-act" data-dk-player-clear>Clear player details</button>
                    </div>
                </form>
            </section>

            <div class="dk-pr-preview">
                <p class="dk-pr-state" data-dk-print-controls>
                    <button type="button" class="btn dk-btn-small" data-dk-print disabled aria-describedby="dk-print-reason">Print / Save PDF</button>
                    <span id="dk-print-reason" class="dk-pr-reason" data-dk-print-reason></span>
                </p>

                <article class="dk-sheet" aria-label="Deck list as printed">
                    <p class="dk-sheet-h1">Deck list</p>
                    <dl class="dk-sheet-player">
                        <div><dt>Player name</dt><dd data-dk-s-name></dd></div>
                        <div><dt>Play! Pokémon ID</dt><dd data-dk-s-id></dd></div>
                        <div><dt>Birthdate (MM/DD/YY)</dt><dd data-dk-s-birthdate></dd></div>
                        <div>
                            <dt>Division</dt>
                            <dd class="dk-sheet-div">
                                @foreach (['Juniors', 'Seniors', 'Masters'] as $division)
                                    <span><i class="dk-box" data-dk-s-division="{{ $division }}"></i>{{ $division }}</span>
                                @endforeach
                            </dd>
                        </div>
                        <div class="dk-sheet-wide"><dt>Comment</dt><dd data-dk-s-comment></dd></div>
                    </dl>

                    <p class="dk-sheet-empty" data-dk-s-empty hidden>No cards in this deck yet.</p>
                    <div class="dk-sheet-cols" data-dk-s-cols>
                        <section class="dk-sheet-blk" data-dk-s-block="pokemon">
                            <h2><span>Pokémon</span><span data-dk-s-total></span></h2>
                            <table>
                                <thead><tr><th>Qty</th><th>Name</th><th>Set</th><th>No.</th><th>Mark</th><th>Copies</th></tr></thead>
                                <tbody data-dk-s-rows></tbody>
                            </table>
                        </section>
                        <div class="dk-sheet-right">
                            <section class="dk-sheet-blk" data-dk-s-block="trainer">
                                <h2><span>Trainer</span><span data-dk-s-total></span></h2>
                                <table>
                                    <thead><tr><th>Qty</th><th>Name</th><th>Copies</th></tr></thead>
                                    <tbody data-dk-s-rows></tbody>
                                </table>
                            </section>
                            <section class="dk-sheet-blk" data-dk-s-block="energy">
                                <h2><span>Energy</span><span data-dk-s-total></span></h2>
                                <table>
                                    <thead><tr><th>Qty</th><th>Name</th></tr></thead>
                                    <tbody data-dk-s-rows></tbody>
                                </table>
                            </section>
                        </div>
                    </div>
                    <p class="dk-sheet-total" data-dk-s-all-row><span>Total cards</span><b data-dk-s-all></b></p>
                    @if ($indexDate)
                        <p class="dk-sheet-foot">Card data {{ $indexDate }}</p>
                    @endif
                </article>
            </div>
        </div>
    </div>

    @include('livewire.decks.partials.copy', ['copy' => [
        'loading' => 'Loading cards…',
        'failed' => 'The card list did not load, so the deck cannot be printed yet.',
        'add' => ['one' => 'Add {n} more card to print', 'other' => 'Add {n} more cards to print'],
        'remove' => ['one' => 'Remove {n} card to print', 'other' => 'Remove {n} cards to print'],
        'ready' => 'Ready to print: 60 cards.',
        'issuesTitle' => 'This deck breaks a deck rule. You can still print it.',
        'badBirthdate' => 'Use MM/DD/YY, for example 03/09/95. You can still print.',
        'birthdateHint' => 'MM/DD/YY',
        'titleSuffix' => ' · Print · AMIGO TCG',
        'cleared' => 'Player details cleared',
    ]])

    <noscript>
        <div class="dk-noscript">
            <x-ui.notice tone="warning">The print sheet needs JavaScript. Turn it on to print a deck.</x-ui.notice>
        </div>
    </noscript>
    <p class="sr-only" role="status" aria-live="polite" data-dk-live></p>

    <template data-dk-notice="index-failed">
        <x-ui.notice tone="danger">The card list did not load. <button type="button" class="dk-act" data-dk-retry>Try again</button></x-ui.notice>
    </template>
    <template data-dk-notice="issues">
        <x-ui.notice tone="warning"><span data-dk-msg></span><ul class="dk-pr-issues" data-dk-issues></ul></x-ui.notice>
    </template>

    <template data-dk-row-pokemon>
        <tr><td class="dk-q" data-c="q"></td><td data-c="name"></td><td data-c="set"></td><td data-c="num"></td><td data-c="mark"></td><td class="dk-boxes" data-c="boxes"></td></tr>
    </template>
    <template data-dk-row-trainer>
        <tr><td class="dk-q" data-c="q"></td><td data-c="name"></td><td class="dk-boxes" data-c="boxes"></td></tr>
    </template>
    <template data-dk-row-energy>
        <tr><td class="dk-q" data-c="q"></td><td data-c="name"></td></tr>
    </template>

    <x-ui.dialog id="dk-clear-player" title="Clear player details?">
        <p class="dk-dialog-text">Name, ID, birthdate, division and comment will be emptied on this device. Your decks are not touched.</p>
        <div class="dk-form-actions">
            <button type="button" class="btn dk-btn-small" data-dk-player-clear-confirm>Clear details</button>
            <button type="button" class="dk-act" data-dialog-close>Cancel</button>
        </div>
    </x-ui.dialog>
</div>

@push('head')
    @vite(['resources/css/ui.css', 'resources/css/decks.css', 'resources/css/decks-print.css'])
@endpush

@push('scripts')
    @vite('resources/js/decks-print.js')
@endpush
