@props([
    'href',
    'label',
])

<a {{ $attributes->merge(['class' => 'ui-back']) }} href="{{ $href }}"><svg class="ui-back__arrow" viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M13 8H3M7.5 3.5 3 8l4.5 4.5"/></svg><span>{{ $label }}</span></a>
