{{-- A shell: the decks live in the visitor's browser, so nothing about a deck is rendered here. --}}
<div class="dk-page" wire:ignore data-dk-page="list" data-index-url="{{ route('decks.index-file') }}" data-editor-base="{{ url('/decks') }}">
    <div class="dk-head">
        <div>
            <h1 class="dk-title">Decks</h1>
            <p class="dk-intro">Build 60-card Standard decks. They are saved in this browser, so you do not need an account.</p>
        </div>
        <button type="button" class="btn" data-dk-new hidden>New deck</button>
    </div>

    <div class="dk-notices" data-dk-notices></div>

    <ol class="dk-list" data-dk-list hidden></ol>

    <section class="dk-empty" data-dk-empty hidden>
        <h2>No decks yet</h2>
        <p>Start a deck, search the Standard card list and add cards.</p>
        <button type="button" class="btn" data-dk-new>New deck</button>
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
    ]])
    @include('livewire.decks.partials.chrome')
    @include('livewire.decks.partials.notices')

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
