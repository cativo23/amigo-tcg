@use('App\Support\Money')

@props([
    'total',           // ?int US cents; null or 0 when nothing is priced
    'empty' => '—',
])

@if (! $total)
    <span>{{ $empty }}</span>
@else
    <span>{{ Money::format($total) }}</span>
@endif
