@props([
    'tone' => 'info',
])

@php
    $tone = in_array($tone, ['danger', 'warning', 'info'], true) ? $tone : 'info';
@endphp

<div {{ $attributes->class(['ui-notice', 'ui-notice--'.$tone]) }} role="{{ $tone === 'danger' ? 'alert' : 'status' }}">
    {{ $slot }}
</div>
