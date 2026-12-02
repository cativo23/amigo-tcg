@props([
    'id',
    'name',
    'label',
    'minYear' => null,
    'next' => null,
])

{{-- A month list plus a typed day and year; resources/js/ui/date-picker.js moves between them and keeps the hidden value.
     The earliest year defaults to 99 years ago, so the two-digit year of MM/DD/YY names one century. --}}
@php($minYear ??= now()->year - 99)
<fieldset class="ui-date" data-ui-date data-min-year="{{ $minYear }}" @if ($next) data-next="{{ $next }}" @endif
    data-hint-example="For example March, 09, 1995"
    data-hint-year="Type the year in four digits, for example 1995."
    data-hint-invalid="That date does not exist. Check the month and day."
    data-hint-range="Use a date from {{ $minYear }} to today.">
    <legend class="ui-field__label">{{ $label }}</legend>
    <div class="ui-date__parts">
        <div class="ui-field ui-date__part">
            <label class="ui-field__label" for="{{ $id }}-m">Month</label>
            <select id="{{ $id }}-m" autocomplete="off" aria-describedby="{{ $id }}-hint" data-ui-date-part="m">
                <option value="">Month</option>
                @foreach (['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'] as $i => $month)
                    <option value="{{ $i + 1 }}">{{ str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) }} · {{ $month }}</option>
                @endforeach
            </select>
        </div>
        <div class="ui-field ui-date__part">
            <label class="ui-field__label" for="{{ $id }}-d">Day</label>
            <input id="{{ $id }}-d" class="ui-date__day" inputmode="numeric" maxlength="2" autocomplete="off" aria-describedby="{{ $id }}-hint" data-ui-date-part="d">
        </div>
        <div class="ui-field ui-date__part">
            <label class="ui-field__label" for="{{ $id }}-y">Year</label>
            <input id="{{ $id }}-y" class="ui-date__year" inputmode="numeric" maxlength="4" autocomplete="off" aria-describedby="{{ $id }}-hint" data-ui-date-part="y">
        </div>
    </div>
    <p class="ui-field__hint" id="{{ $id }}-hint" aria-live="polite" data-ui-date-hint>For example March, 09, 1995</p>
    <input type="hidden" id="{{ $id }}" name="{{ $name }}" maxlength="8" autocomplete="off" data-ui-date-value>
</fieldset>
