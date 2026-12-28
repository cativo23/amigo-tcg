@use('App\Modules\Catalog\Support\ChartRange')
@use('App\Modules\Collection\Services\CollectionCover')
@use('App\Modules\Catalog\Support\PriceChart')
@use('App\Support\DayLabel')
@use('App\Support\Money')

@php
    // The line's two ends, as drawn: after the coverage guard, so the move is the move of what the chart shows.
    $first = $chart ? $series->first()['minor'] : null;
    $last = $chart ? $series->last()['minor'] : null;
    // A move's sign comes from Money::move (true minus for a fall, ± for none). Colour is the view's job:
    // a rise is the accent, a fall is --color-flat, nothing else is coloured.
@endphp

<div class="act-page">
    <section class="act-head" aria-labelledby="act-h">
        <h1 id="act-h" class="act-who">Activity</h1>
        @if ($total !== null)
            <p class="act-v act-figure">{{ Money::format($total) }} @if ($chart)<small class="act-move price-move price-move--{{ $chart->move() > 0 ? 'up' : ($chart->move() < 0 ? 'down' : 'flat') }}">{{ trim(Money::glyph($last - $first).' '.Money::move($last - $first)) }} · {{ CollectionCover::MOVE_LABEL }} · {{ $chartRange->label() }}</small>@endif</p>
            @if ($updatedAt)
                <p class="act-summary">Prices as of <span class="act-mono">{{ DayLabel::of($updatedAt) }}</span></p>
            @endif
        @else
            <p class="act-v act-figure">No prices yet</p>
        @endif
        @if ($total !== null)
            <p class="act-note">Approx. TCGplayer market prices.</p>
            <x-revamp.cap-note class="act-note" :total="$cardCount" />
        @endif
    </section>

    <section class="act-history" aria-labelledby="act-cv-h" data-act-history>
        <div class="act-tabs" role="tablist" aria-label="Collection value range" data-act-tabs>
            @foreach (ChartRange::cases() as $option)
                @php $isOn = $option === $chartRange; @endphp
                <button type="button" role="tab" id="act-tab-{{ $option->value }}" class="act-tab" aria-selected="{{ $isOn ? 'true' : 'false' }}" tabindex="{{ $isOn ? 0 : -1 }}" aria-controls="act-chart-panel" wire:click="selectRange('{{ $option->value }}')" wire:key="range-{{ $option->value }}">{{ $option->button() }}</button>
            @endforeach
        </div>
        <div class="act-sheet act-chart-sheet" role="tabpanel" id="act-chart-panel" aria-labelledby="act-tab-{{ $chartRange->value }}">
            <div class="act-ch-head">
                <div>
                    <h2 class="act-k" id="act-cv-h">Collection value · {{ $chartRange->label() }}</h2>
                    @if ($chart)
                        <p class="act-span act-mono">{{ DayLabel::of($series->first()['date']) }} – {{ DayLabel::of($series->last()['date']) }}</p>
                    @endif
                </div>
                {{-- The slot shows pointer and keyboard readings to the eye; only a keyboard reading reaches a screen reader, through the slider's aria-valuetext, so a mouse sweep does not flood it. --}}
                <p class="act-read act-mono" data-act-read aria-hidden="true"></p>
            </div>
            <div class="act-plot">
                @if ($chart)
                    @php
                        // The slider rests on the newest day; its value text is the same words the script writes for a reading.
                        $readings = $chart->readings();
                        $lastIndex = count($readings) - 1;
                        $restText = $readings[$lastIndex]['read'];
                        $pct = fn (float $y): string => round($y / PriceChart::HEIGHT * 100, 2).'%';
                        $isUp = $chart->move() > 0;
                        $isDown = $chart->move() < 0;
                    @endphp
                    {{-- A slider's children are presentational, so the drawing is described here and the slider points at it. --}}
                    <p class="sr-only" id="act-chart-sum">Collection value over {{ $chartRange->label() }}, from {{ Money::format($first) }} to {{ Money::format($last) }}</p>
                    <div class="act-chart" tabindex="0" role="slider" aria-label="Value by day" aria-valuemin="0" aria-valuemax="{{ $lastIndex }}" aria-valuenow="{{ $lastIndex }}" aria-valuetext="{{ $restText }}" aria-describedby="act-chart-sum" data-act-chart data-points='@json($readings)'>
                        <svg class="act-svg" viewBox="0 0 {{ PriceChart::WIDTH }} {{ PriceChart::HEIGHT }}" preserveAspectRatio="none" aria-hidden="true">
                            <line class="act-grid" x1="0" x2="{{ PriceChart::WIDTH }}" y1="{{ $chart->highY }}" y2="{{ $chart->highY }}"/>
                            <line class="act-grid" x1="0" x2="{{ PriceChart::WIDTH }}" y1="{{ $chart->lowY }}" y2="{{ $chart->lowY }}"/>
                            @foreach ($chart->areas as $d)
                                <path class="act-area{{ $isDown ? ' chart--down' : '' }}" d="{{ $d }}"/>
                            @endforeach
                            @foreach ($chart->lines as $d)
                                <path class="act-line{{ $isDown ? ' chart--down' : '' }}" d="{{ $d }}"/>
                            @endforeach
                        </svg>
                        <span class="act-ylab act-mono" style="top: {{ $pct($chart->highY) }}" aria-hidden="true">{{ Money::format($chart->high) }}</span>
                        <span class="act-ylab act-mono" style="top: {{ $pct($chart->lowY) }}" aria-hidden="true">{{ Money::format($chart->low) }}</span>
                        <span class="act-cross" aria-hidden="true"></span>
                        <span class="act-dot" aria-hidden="true"></span>
                        <span class="act-end{{ $isUp ? ' act-end--up' : '' }}{{ $isDown ? ' chart--down' : '' }}" style="left: 100%; top: {{ $pct($chart->points[$lastIndex]['y']) }}" aria-hidden="true"></span>
                        <span class="act-cover" aria-hidden="true"></span>
                    </div>
                    <p class="act-xlabs act-mono" aria-hidden="true"><span>{{ DayLabel::of($series->first()['date']) }}</span><span>{{ DayLabel::of($series->last()['date']) }}</span></p>
                @else
                    <p class="act-no-hist">A value chart appears once two daily price snapshots exist.</p>
                @endif
            </div>
            @if ($chart && $linePricedSince)
                <p class="act-since">The line starts on {{ $linePricedSince->format('j M') }}, the first day most of these cards had a price.</p>
            @elseif ($chart && $historySince)
                <p class="act-since">History since <span class="act-mono">{{ DayLabel::of($historySince) }}</span></p>
            @endif
        </div>
    </section>

    <section class="act-feed" aria-labelledby="act-fd-h">
        <div class="act-sec-head">
            <h2 class="act-sec-t" id="act-fd-h">Latest · {{ $feedCount }} {{ Str::plural('update', $feedCount) }}</h2>
            <p class="act-sec-r">Price moves under $1 are not listed.</p>
        </div>

        @forelse ($days as $day)
            @php $dayKey = $day['date']->toDateString(); $dayCount = $day['entries']->sum(fn (array $row) => $row['type'] === 'group' ? $row['count'] : 1); @endphp
            <section class="act-day" style="--i: {{ $loop->index }}" wire:key="day-{{ $dayKey }}">
                <h3 class="act-dtab" id="act-day-{{ $dayKey }}"><b>{{ DayLabel::of($day['date']) }}</b><span class="sr-only">, </span><span>{{ $dayCount }} {{ Str::plural('update', $dayCount) }}</span></h3>
                {{-- role="list": list-style: none makes WebKit/VoiceOver drop the list semantics otherwise --}}
                <ul class="act-dsheet" role="list">
                    @foreach ($day['entries'] as $entry)
                        @if ($entry['type'] === 'group')
                            @php
                                // The key is the one toggleGroup() takes: the day names one group.
                                $groupKey = $entry['day']->toDateString();
                                $isOpen = in_array($groupKey, $openGroups, true);
                            @endphp
                            <li class="act-row act-grp" wire:key="group-{{ $groupKey }}">
                                <span class="act-thumb act-grp-mark" aria-hidden="true"><span class="act-plus">+</span></span>
                                <div class="act-body">
                                    <p class="act-rt act-grp-t">{{ $entry['count'] }} small additions</p>
                                    <p class="act-rs act-grp-s">{{ $entry['setName'] }} · each {{ Money::format($entry['maxMinor']) }} or less</p>
                                </div>
                                <button type="button" class="act-grp-toggle" wire:click="toggleGroup('{{ $groupKey }}')" aria-expanded="{{ $isOpen ? 'true' : 'false' }}">{{ $isOpen ? 'Hide' : 'Show all' }}</button>
                            </li>
                            @if ($isOpen)
                                <li class="act-grp-members" wire:key="members-{{ $groupKey }}">
                                    <ul class="act-grp-list" role="list">
                                        @foreach ($entry['entries'] as $member)
                                            <x-revamp.activity-row :entry="$member" :username="$targetUser->username" />
                                        @endforeach
                                    </ul>
                                </li>
                            @endif
                        @else
                            <x-revamp.activity-row :entry="$entry" :username="$targetUser->username" />
                        @endif
                    @endforeach
                </ul>
            </section>
        @empty
            <div class="act-empty">
                <div class="act-pockets" aria-hidden="true"><i></i><i></i><i></i></div>
                <h3 class="act-empty-t">Nothing yet</h3>
                <p>Additions and price movements show up here as they happen.</p>
            </div>
        @endforelse
    </section>
</div>

@push('head')
    @vite('resources/css/activity.css')
@endpush

@push('scripts')
    @vite('resources/js/activity.js')
@endpush
