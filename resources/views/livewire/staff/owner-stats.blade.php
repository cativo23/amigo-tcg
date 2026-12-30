<div class="nw-wrap py-10">
    <h1 class="nw-display nw-h1 nw-h1--sm mb-4">{{ __('Stats') }}</h1>

    <dl class="mb-6 grid max-w-2xl grid-cols-1 gap-3 sm:grid-cols-3">
        @foreach ([__('Members') => $members, __('Verified') => $verified, __('Public collections') => $publicCollections] as $label => $figure)
            <div class="nw-card p-4">
                <dt class="text-sm" style="color: var(--muted)">{{ $label }}</dt>
                <dd class="nw-display text-2xl tabular-nums">{{ number_format($figure) }}</dd>
            </div>
        @endforeach
    </dl>

    <div class="nw-card max-w-2xl overflow-hidden">
        <table class="w-full text-sm">
            <caption class="p-3 text-left font-medium">{{ __('Last :count days (UTC)', ['count' => count($days)]) }}</caption>
            <thead>
                <tr class="nw-topbar text-left">
                    <th class="p-3">{{ __('Day') }}</th>
                    <th class="p-3 text-right">{{ __('Sign-ups') }}</th>
                    <th class="p-3 text-right">{{ __('New entries') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($days as $row)
                    <tr wire:key="day-{{ $row['day'] }}" class="border-t" style="border-color: var(--hair)">
                        <td class="p-3">{{ $row['day'] }}</td>
                        <td class="p-3 text-right tabular-nums">{{ number_format($row['signups']) }}</td>
                        <td class="p-3 text-right tabular-nums">{{ number_format($row['entries']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="mt-4 max-w-2xl text-sm" style="color: var(--muted)">
        {{ __('A new entry is a card saved for the first time in that print and condition. Extra copies and removed entries are not counted. The demo account is left out.') }}
    </p>
</div>
