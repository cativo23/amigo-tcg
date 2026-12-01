@props([
    'label',
    'for',
    'hint' => null,
    'error' => null,
])

<div class="ui-field @if ($error) ui-field--invalid @endif">
    <label class="ui-field__label" for="{{ $for }}">{{ $label }}</label>
    {{ $slot }}
    @if ($hint)
        <p class="ui-field__hint" id="{{ $for }}-hint">{{ $hint }}</p>
    @endif
    @if ($error)
        <p class="ui-field__error" id="{{ $for }}-error" role="alert">{{ $error }}</p>
    @endif
</div>
