{{-- A shell: the decks live in the visitor's browser, so nothing about a deck is rendered here. --}}
<div class="dk-page" wire:ignore data-dk-page="list" data-index-url="{{ route('decks.index-file') }}" data-editor-base="{{ url('/decks') }}" data-decks-base="{{ url('/decks') }}" @auth data-account="{{ auth()->id() }}" @endauth>
    <div class="dk-head">
        <div>
            @if ($username = auth()->user()?->username)
                <x-ui.back :href="route('gallery.index', ['username' => $username])" label="Your collection" />
            @else
                <x-ui.back :href="route('home')" label="Home" />
            @endif
            <h1 class="dk-title">Decks</h1>
            @auth
                <p class="dk-intro">Build 60-card Standard decks. They are saved on your account, so they follow you to any device.</p>
            @else
                <p class="dk-intro">Build 60-card Standard decks. They are saved in this browser, so you do not need an account.</p>
            @endauth
        </div>
        <div class="dk-head-acts">
            <button type="button" class="dk-act" data-dk-import>Import from Pokémon TCG Live</button>
            <button type="button" class="btn" data-dk-new hidden>New deck</button>
        </div>
    </div>

    <div class="dk-notices" data-dk-notices></div>

    @auth
        <section class="dk-device" data-dk-device hidden aria-labelledby="dk-device-h">
            <h2 class="dk-device-h" id="dk-device-h" data-dk-device-title></h2>
            <p class="dk-device-text">These decks are saved in this browser, not on your account.</p>
            <ul class="dk-device-list" data-dk-device-list></ul>
            <button type="button" class="btn dk-btn-small" data-dk-device-add>Add to account</button>
        </section>
    @endauth

    <ol class="dk-list" data-dk-list hidden></ol>

    <section class="dk-empty" data-dk-empty hidden>
        <h2>No decks yet</h2>
        <p>Start a deck, search the Standard card list and add cards.</p>
        <button type="button" class="btn" data-dk-new>New deck</button>
        <p class="dk-empty-alt">Already have a deck in the game? <button type="button" class="dk-act" data-dk-import>Import it from Pokémon TCG Live</button></p>
    </section>

    @include('livewire.decks.partials.copy', ['copy' => [
        'cardCount' => ['one' => '1 card', 'other' => '{n} cards'],
        'legal' => '✓ Legal',
        'toFix' => '{n} to fix',
        'edited' => 'Edited {time}',
        'loading' => 'Loading cards…',
        'announce' => ['created' => 'Deck created', 'renamed' => 'Deck renamed', 'duplicated' => 'Deck duplicated', 'deleted' => 'Deck deleted'],
        'nameEmpty' => 'Give the deck a name.',
        'newDeckName' => 'New deck',
        'title' => 'Decks · AMIGO TCG',
        'import' => [
            'defaultName' => 'Imported deck',
            'needIndex' => 'The card list is still loading. Try again in a moment.',
            'errors' => [
                'empty' => 'Paste the deck text first.',
                'too-large' => 'That text is too long to be a deck.',
                'no-cards' => 'No card lines found. A line looks like “4 Ultra Ball MEG 131”.',
            ],
            'via' => ['set' => 'Matched by set and number', 'name' => 'Matched by name only, check the printing', 'none' => 'Not matched'],
            'nothing' => 'No card matched, so there is nothing to create.',
            'announce' => 'Preview ready',
        ],
    ]])
    @include('livewire.decks.partials.chrome')
    @include('livewire.decks.partials.notices')
    @auth
        @include('livewire.decks.partials.account')
    @endauth

    <template data-dk-row>
        <li class="dk-row">
            <a class="dk-name" data-dk-name href="#"></a>
            <span class="dk-status" data-dk-status></span>
            <p class="dk-meta"><span class="dk-mono" data-dk-cards></span><span data-dk-edited></span></p>
            <div class="dk-acts">
                <button type="button" class="dk-act" data-dk-rename>Rename</button>
                <button type="button" class="dk-act" data-dk-duplicate>Duplicate</button>
                <button type="button" class="dk-act dk-act--danger" data-dk-delete>Delete</button>
            </div>
        </li>
    </template>

    <x-ui.dialog id="dk-new" title="New deck">
        <form data-dk-new-form novalidate>
            <x-ui.field label="Deck name" for="dk-new-name" hint="Up to 60 characters.">
                <input id="dk-new-name" name="name" maxlength="60" value="New deck" autocomplete="off" aria-describedby="dk-new-name-hint">
            </x-ui.field>
            <div class="dk-form-actions">
                <button type="submit" class="btn dk-btn-small">Create deck</button>
                <button type="button" class="dk-act" data-dialog-close>Cancel</button>
            </div>
        </form>
    </x-ui.dialog>

    <x-ui.dialog id="dk-import" title="Import from Pokémon TCG Live">
        <form data-dk-import-form novalidate>
            <x-ui.field label="Deck text" for="dk-import-text" hint="In the game, open the deck, choose Export, then paste the text here.">
                <textarea id="dk-import-text" class="dk-import-text" rows="8" spellcheck="false" autocomplete="off" aria-describedby="dk-import-text-hint"></textarea>
            </x-ui.field>
            <p class="ui-field__error" role="alert" data-dk-import-error hidden></p>
            <div class="dk-form-actions">
                <button type="button" class="btn dk-btn-small" data-dk-import-preview>Preview</button>
            </div>
            <div class="dk-import-result" data-dk-import-result hidden>
                <p class="dk-import-summary" role="status" data-dk-import-summary></p>
                <ul class="dk-import-lines" data-dk-import-lines aria-label="Every line of the text"></ul>
                <x-ui.field label="Deck name" for="dk-import-name" hint="Up to 60 characters.">
                    <input id="dk-import-name" maxlength="60" value="Imported deck" autocomplete="off" aria-describedby="dk-import-name-hint">
                </x-ui.field>
                <div class="dk-form-actions">
                    <button type="submit" class="btn dk-btn-small" data-dk-import-create>Create deck</button>
                    <button type="button" class="dk-act" data-dialog-close>Cancel</button>
                </div>
            </div>
        </form>
    </x-ui.dialog>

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

    <x-ui.dialog id="dk-delete" title="Delete this deck?">
        <p class="dk-dialog-text">“<span data-dk-delete-name></span>” will be removed from this browser. This cannot be undone.</p>
        <div class="dk-form-actions">
            <button type="button" class="btn dk-btn-small dk-btn--danger" data-dk-delete-confirm>Delete deck</button>
            <button type="button" class="dk-act" data-dialog-close autofocus>Keep deck</button>
        </div>
    </x-ui.dialog>
</div>

@push('head')
    @vite(['resources/css/ui.css', 'resources/css/decks.css'])
@endpush

@push('scripts')
    @vite('resources/js/decks.js')
@endpush
