@use('App\Modules\Catalog\Support\Completion')
@use('App\Modules\Catalog\Support\PrintedStrip')
@use('App\Support\Money')

<div class="sts-page">
    <section class="sts-head" aria-labelledby="sts-title">
        <h1 id="sts-title" class="sts-title">Sets</h1>
        @if ($sets->isNotEmpty())
            <p class="sts-summary"><span class="sts-mono">{{ $sets->count() }}</span> {{ Str::plural('set', $sets->count()) }} <span class="sts-sep" aria-hidden="true">·</span> {{ \App\Livewire\Gallery\Sets::SORTS[$activeSort] }}</p>
            <nav class="sts-sorts" aria-label="Sort sets">
                @foreach (['value' => 'Value', 'newest' => 'Newest', 'completion' => 'Completion'] as $key => $label)
                    <a class="sts-sort" href="{{ route('gallery.sets', ['username' => $targetUser->username] + ($key === 'value' ? [] : ['sort' => $key])) }}" @if ($activeSort === $key) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            @if (collect($setValues)->contains(fn (int $value) => $value > 0))
                <p class="sts-note">Approx. TCGplayer market prices.</p>
                <x-revamp.cap-note class="sts-note" :total="(int) $sets->sum('owned_card_count')" />
            @endif
            @if ($callout !== null)
                <p class="sts-callout">{{ $callout }}</p>
            @endif
        @endif
    </section>

    @if ($sets->isEmpty())
        <section class="sts-empty" aria-labelledby="sts-empty-t">
            <div class="sts-pockets" aria-hidden="true"><i></i><i></i><i></i></div>
            <h2 class="sts-empty-t" id="sts-empty-t">No sets yet</h2>
            <p>Sets appear here once at least one card from them is in the public collection.</p>
        </section>
    @else
        {{-- role="list": list-style: none makes WebKit/VoiceOver drop the list semantics otherwise --}}
        <ol class="sts-shelf" role="list">
            @foreach ($cardSets as $set)
                @php
                    $count = $owned[$set->id];
                    $total = $totals[$set->id];
                    $pct = Completion::percent($count, $total);
                    $isMaster = in_array($set->id, $masterIds, true);
                    $unit = $isMaster ? 'versions' : 'cards';
                    $code = $set->display_code;
                    $year = $set->released_on?->format('Y');
                    // Built here, not with @foreach in the markup: Livewire's morph markers would land inside the strip.
                    // Printed raw, so it may only ever hold the class constants and PrintedStrip's float percents, never catalogue text.
                    $runs = '';
                    foreach ($strips[$set->id] as $run) {
                        $class = $run['state'] === PrintedStrip::OWNED ? 'sts-own' : 'sts-miss';
                        $runs .= '<i class="'.$class.'" style="left: '.$run['left'].'%; width: '.$run['width'].'%"></i>';
                    }
                    $label = $set->name.($isMaster ? ', master set' : '').", {$count} of {$total} {$unit}, {$pct}% collected".($setValues[$set->id] > 0 ? ', '.Money::format($setValues[$set->id]).' owned' : '');
                @endphp
                <li class="sts-set" style="--i: {{ min($loop->index, 12) }}">
                    <a class="sts-card" href="{{ route('gallery.show', ['username' => $targetUser->username, 'setTcgdexId' => $set->tcgdex_id]) }}" aria-label="{{ $label }}">
                        <span class="sts-tab" aria-hidden="true"><span class="sts-tab-code">{{ $code }}</span>@if ($year) <span class="sts-mono">{{ $year }}</span>@endif</span>
                        <span class="sts-face">
                            <span class="sts-logo">
                                @if ($set->safe_logo_url)
                                    <img src="{{ $set->safe_logo_url }}" alt="" loading="lazy" decoding="async" data-optional>
                                @endif
                                <span class="sts-code">{{ $code }}</span>
                            </span>
                            <span class="sts-info" aria-hidden="true">
                                <span class="sts-name">{{ $set->name }}</span>
                                <span class="sts-series">{{ $set->series ?: 'Pokémon TCG' }} · {{ $code }}@if ($year) · {{ $year }}@endif @if ($isMaster)<span class="sts-master">Master set</span>@endif</span>
                                <span class="sts-strip">{!! $runs !!}</span>
                                <span class="sts-row">
                                    <span>Completed <b>{{ $count }} / {{ $total }} <small>{{ $pct }}%</small></b></span>
                                    <span class="sts-r">Owned value <b><x-value-totals :total="$setValues[$set->id]" /></b>@if ($shares->get($set->id) !== null)<span class="sts-share">{{ $shares->get($set->id) }}% of value</span>@endif</span>
                                </span>
                            </span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ol>
        @if ($tailSets->isNotEmpty())
            <ol class="sts-table" role="list" aria-label="Sets holding the rest of the value">
                @foreach ($tailSets as $set)
                    <x-revamp.set-row :set="$set" :username="$targetUser->username" :value="$setValues[$set->id]" :share="$shares->get($set->id)" :total="$totals[$set->id]" :owned="$owned[$set->id]" :master="in_array($set->id, $masterIds, true)" />
                @endforeach
            </ol>
        @endif
    @endif
</div>

@push('head')
    @vite('resources/css/sets.css')
@endpush
