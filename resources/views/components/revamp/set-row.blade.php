@use('App\Modules\Catalog\Support\Completion')

@props([
    'set',        // Set with owned_card_count loaded
    'username',
    'value',      // int US cents the owned cards are worth
    'share',      // ?int percent of the collection value
    'total',      // int cards in the set, or its versions for a master set
    'owned',      // int of them held
    'master' => false,
])

{{-- One set of the value tail: a compact row with the value on the right (phones keep it there). --}}
<li class="sts-trow">
    <a href="{{ route('gallery.show', ['username' => $username, 'setTcgdexId' => $set->tcgdex_id]) }}">
        <span class="sts-trow-name">{{ $set->name }}@if ($master) <span class="sts-master">Master set</span>@endif</span>
        <span class="sts-trow-meta">{{ $owned }} / {{ $total }} · {{ Completion::percent($owned, $total) }}%@if ($share !== null) · <span class="sts-share">{{ $share }}% of value</span>@endif</span>
        <span class="sts-trow-value"><x-value-totals :total="$value" /></span>
    </a>
</li>
