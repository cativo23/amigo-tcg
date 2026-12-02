{{-- Signed in only: the question asked once at login (D19) and the wording the account mode needs, as data. --}}
<x-ui.dialog id="dk-ask" title="Add decks from this browser?">
    <p class="dk-dialog-text" data-dk-ask-text></p>
    <ul class="dk-ask-list" data-dk-ask-list></ul>
    <p class="dk-dialog-text dk-ask-note">If you keep them on this device, they stay in this browser only. You can add them later from your deck list.</p>
    <div class="dk-form-actions">
        <button type="button" class="btn dk-btn-small" data-dk-ask-add>Add to my account</button>
        <button type="button" class="dk-act" data-dk-ask-keep>Keep on this device</button>
    </div>
</x-ui.dialog>

@php
    $accountCopy = [
        'ask' => ['one' => 'Add 1 deck from this browser to your account?', 'other' => 'Add {n} decks from this browser to your account?'],
        'added' => ['one' => '1 deck added to your account.', 'other' => '{n} decks added to your account.'],
        'copies' => ['one' => ' 1 older version was kept as an earlier copy.', 'other' => ' {n} older versions were kept as earlier copies.'],
        'addFailed' => 'The decks could not be added to your account. They are still in this browser.',
        'kept' => 'Kept on this device.',
        'device' => ['one' => 'On this device only (1)', 'other' => 'On this device only ({n})'],
    ];
@endphp
<script type="application/json" data-dk-account-copy>@json($accountCopy)</script>
