@props([
    'id',
    'title',
])

{{-- A native dialog: showModal() gives the focus trap and Escape; resources/js/decks/dialog.js returns focus to the opener. --}}
<dialog {{ $attributes->class(['ui-dialog']) }} id="{{ $id }}" aria-labelledby="{{ $id }}-title">
    <div class="ui-dialog__panel">
        <div class="ui-dialog__head">
            <h2 class="ui-dialog__title" id="{{ $id }}-title">{{ $title }}</h2>
            <button type="button" class="ui-dialog__close" data-dialog-close aria-label="Close">&times;</button>
        </div>
        <div class="ui-dialog__body">
            {{ $slot }}
        </div>
    </div>
</dialog>
