{{-- Paste, preview every line, confirm. $mode 'create' makes a new named deck (the list); 'replace' swaps the open deck's cards (the editor). --}}
<x-ui.dialog id="dk-import" title="Import from Pokémon TCG Live">
    <form data-dk-import-form data-mode="{{ $mode }}" novalidate>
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
            @if ($mode === 'create')
                <x-ui.field label="Deck name" for="dk-import-name" hint="Up to 60 characters.">
                    <input id="dk-import-name" maxlength="60" value="Imported deck" autocomplete="off" aria-describedby="dk-import-name-hint">
                </x-ui.field>
            @endif
            <div class="dk-form-actions">
                <button type="submit" class="btn dk-btn-small" data-dk-import-confirm>{{ $mode === 'create' ? 'Create deck' : 'Replace deck' }}</button>
                <button type="button" class="dk-act" data-dialog-close>Cancel</button>
            </div>
        </div>
    </form>
</x-ui.dialog>
