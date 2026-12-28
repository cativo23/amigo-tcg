<option value="">All types</option>
@foreach ($kinds as $group => $options)
    <optgroup label="{{ $group }}">
        @foreach ($options as $value => $label)
            <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
    </optgroup>
@endforeach
