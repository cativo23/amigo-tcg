<div class="nw-wrap py-10">
    <h1 class="nw-display nw-h1 nw-h1--sm mb-4">Photo reports</h1>

    <p class="mb-6 max-w-2xl text-sm" style="color: var(--muted)">
        {{ __('Reports sent from the Report photo link on public card pages. Removing deletes the photo for good; the copy keeps everything else. The terms promise two emails, written by you: the owner gets what was removed, the rule and why, with 14 days to object; a reporter who left an address gets your decision. Reports about minors are listed first.') }}
    </p>

    @if ($notice !== '') <p class="text-sm mb-4" role="status">{{ $notice }}</p> @endif
    @error('reports') <p class="text-sm mb-4" style="color: var(--danger)" role="alert">{{ $message }}</p> @enderror

    <h2 class="font-medium mb-3">{{ __('Open') }}</h2>
    @forelse ($open as $entry)
        @php($item = $entry['item'])
        <article wire:key="open-{{ $item?->id }}" class="nw-card p-5 mb-4 max-w-3xl">
            <div class="flex flex-wrap gap-4">
                @if ($entry['photoUrl'])
                    <a href="{{ $entry['photoUrl'] }}" target="_blank" rel="noopener"><img src="{{ $entry['photoUrl'] }}" alt="Reported photo" width="96" class="rounded-sm" loading="lazy"></a>
                @else
                    <p class="text-sm" style="color: var(--muted)">{{ __('Photo already gone') }}</p>
                @endif
                <div class="flex-1 min-w-0 text-sm">
                    <p class="font-medium">
                        @if ($entry['cardUrl'])<a href="{{ $entry['cardUrl'] }}" target="_blank" rel="noopener">{{ $item?->card->name }} · {{ $item?->card->set->name }} #{{ $item?->card->local_id }}</a>@endif
                    </p>
                    <p style="color: var(--muted)">
                        {{ __('Owner') }}: {{ '@'.($entry['owner']?->username ?? '?') }} · {{ $entry['owner']?->email }}
                    </p>
                    <p style="color: var(--muted)">{{ trans_choice(':count report|:count reports', $entry['reports']->count()) }}</p>
                    <ul class="mt-2 grid gap-2">
                        @foreach ($entry['reports'] as $report)
                            <li wire:key="report-{{ $report->id }}">
                                <strong>{{ $reasons[$report->reason] ?? $report->reason }}</strong>
                                <span style="color: var(--muted)">· {{ $report->created_at->diffForHumans() }} · {{ $report->reporter_email ?? __('no email') }}</span>
                                @if ($report->note) <br><span>{{ $report->note }}</span> @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                @if ($removing === $item?->id)
                    <span class="text-sm" role="alert">{{ __('Remove this photo? It cannot be recovered.') }}</span>
                    <button type="button" wire:click="remove" class="nw-row-btn nw-row-btn--danger">{{ __('Remove photo') }}</button>
                    <button type="button" wire:click="cancelRemove" class="nw-row-btn">{{ __('Cancel') }}</button>
                @else
                    @if ($entry['replaced'])
                        <span class="text-sm" style="color: var(--muted)">{{ __('Photo replaced since the report') }}</span>
                    @else
                        <button type="button" wire:click="confirmRemove({{ $item?->id }})" class="nw-row-btn nw-row-btn--danger">{{ __('Remove photo') }}</button>
                    @endif
                    <button type="button" wire:click="dismiss({{ $item?->id }})" class="nw-row-btn">{{ __('Dismiss') }}</button>
                @endif
            </div>
        </article>
    @empty
        <p class="text-sm mb-6" style="color: var(--muted)">{{ __('No open reports.') }}</p>
    @endforelse

    <h2 class="font-medium mt-8 mb-3">{{ __('Decided') }}</h2>
    <p class="mb-3 max-w-2xl text-sm" style="color: var(--muted)">{{ __('Kept for :days days after the decision, then deleted. Tick Notified once you have sent the emails.', ['days' => config('amigotcg.moderation.keep_days')]) }}</p>
    <div class="nw-card overflow-hidden max-w-3xl">
        <table class="w-full text-sm">
            <thead>
                <tr class="nw-topbar text-left">
                    <th class="p-3">{{ __('Decided') }}</th>
                    <th class="p-3">{{ __('Decision') }}</th>
                    <th class="p-3">{{ __('Owner') }}</th>
                    <th class="p-3">{{ __('Reporters') }}</th>
                    <th class="p-3">{{ __('Notified') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($decided as $entry)
                    @php($first = $entry['reports']->first())
                    <tr wire:key="decided-{{ $first->id }}" class="border-t" style="border-color: var(--hair)">
                        <td class="p-3" style="color: var(--muted)">{{ $first->resolved_at?->diffForHumans() }}</td>
                        <td class="p-3">{{ $first->resolution === \App\Modules\Collection\Models\PhotoReport::REMOVED ? __('Removed') : __('Dismissed') }}</td>
                        <td class="p-3">{{ $entry['owner']?->email }}</td>
                        <td class="p-3">{{ $entry['reports']->pluck('reporter_email')->filter()->unique()->implode(', ') ?: __('no email') }}</td>
                        <td class="p-3">
                            <input type="checkbox" aria-label="{{ __('Notified') }}" @checked($first->notified_at !== null) wire:click="toggleNotified({{ $first->id }})">
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-6 text-center" style="color: var(--muted)">{{ __('Nothing decided in the last :days days.', ['days' => config('amigotcg.moderation.keep_days')]) }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
