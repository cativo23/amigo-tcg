@use('App\Modules\Catalog\Support\CardImage')
@use('App\Modules\Catalog\Support\CardVariants')
@use('App\Modules\Catalog\Support\Rarity')
@use('App\Support\Money')
@use('Illuminate\Support\Facades\Storage')

@props([
    'card',              // App\Modules\Catalog\Models\Card with `set` loaded
    'snapshot' => null,  // ?CardPriceSnapshot — the resolved display price
    'weekDelta' => null, // ?PriceDelta — move against the same print a week earlier
    'items' => null,     // owned copies (CollectionItem collection); null/empty = none
    'href',
    'index' => 0,        // position inside the batch that just loaded (entrance stagger)
    'eager' => false,
    'priority' => false, // fetchpriority=high: the first tile only
    'keyPrefix' => 'tile', // the wire:key prefix: a card shown twice on one page (shelf and grid) needs two
    'inSet' => false,    // on its own set's page: numbered within the set (#116); the set is the page
    'versionLabel' => '', // the print this tile stands for, when a card has several tiles
    'image' => null,     // ?string — that version's own picture
])

@php
    $items = collect($items ?? []);
    $quantity = (int) $items->sum('quantity');
    // What marks an owned print as not the plain one (a Prize Pack's stamp), once per stamp.
    $stamps = $items->flatMap(fn ($i) => CardVariants::stampLabels($i->variant))->unique()->sort()->values();
    $stampText = $stamps->take(2)->implode(', ').($stamps->count() > 2 ? ' +'.($stamps->count() - 2) : '');
    $graded = $items->first(fn ($i) => $i->grade_company !== null && $i->grade_value !== null);
    // The official art is the tile's image; the collector's photo stands in only when there is none.
    $photo = $card->official_image_url ? null : $items->first(fn ($i) => $i->photo_path !== null);
    $imageUrl = $photo ? Storage::disk('collection-photos')->url($photo->photo_path) : ($image ?? CardImage::tile($card->official_image_url));
    // A graded slab replaces the rarity chip entirely, so a slab gets no tier accent.
    $srcset = $photo || $image !== null ? null : CardImage::srcset($card->official_image_url);
    $tier = $graded ? 'standard' : Rarity::tier($card->rarity);
    $abbreviation = Rarity::abbreviate($card->rarity);
    $priced = $snapshot !== null && $snapshot->market_minor !== null;
    $move = null;
    if ($priced && $weekDelta !== null) {
        $d = $weekDelta->deltaMinor;
        $move = [
            'direction' => $d > 0 ? 'up' : ($d < 0 ? 'down' : 'flat'),
            'text' => trim(Money::glyph($d).' '.Money::move($d)).' · 7d',
            'spoken' => $d > 0 ? 'up '.Money::format($d).' in 7 days'
                : ($d < 0 ? 'down '.Money::format(-$d).' in 7 days' : 'unchanged in 7 days'),
        ];
    }
    $number = $inSet ? '#'.$card->local_id : ($card->set?->abbreviation ? $card->set->abbreviation.' ' : '').$card->local_id;
    $parts = [$card->name, $inSet ? $number : trim(($card->set?->name ?? '').' '.$card->local_id)];
    if ($versionLabel !== '') {
        $parts[] = $versionLabel;
    }
    if ($quantity > 1) {
        $parts[] = $quantity.' copies';
    }
    if ($graded) {
        $parts[] = 'graded '.$graded->grade_company.' '.$graded->grade_value;
    }
    if ($stamps->isNotEmpty()) {
        $parts[] = $stamps->implode(', ');
    }
    $parts[] = $priced ? Money::format($snapshot->market_minor) : 'no price';
    if ($move) {
        $parts[] = $move['spoken'];
    }
    $label = implode(', ', $parts);
    $loading = $eager ? ($priority ? 'fetchpriority="high"' : '') : 'loading="lazy"';
@endphp

<li wire:key="{{ $keyPrefix }}-{{ $card->id }}" class="col-slot col-enter" style="--i: {{ $index }}">
    <a href="{{ $href }}" class="col-card col-tier-{{ $tier }}" aria-label="{{ $label }}">
        <span class="col-frame">
            @if ($tier === 'chase')
                <span class="col-ring" aria-hidden="true"></span>
            @endif
            <span class="col-pic{{ $imageUrl ? '' : ' col-pic--empty' }}">
                @if ($imageUrl)
                    <img src="{{ $imageUrl }}"@if ($srcset) srcset="{{ $srcset }}" sizes="{{ CardImage::TILE_SIZES }}"@endif alt="" width="245" height="342" decoding="async" data-name="{{ $card->name }}" {!! $loading !!}>
                @else
                    <b>{{ $card->name }}</b><span>No image</span>
                @endif
            </span>
            @if ($stamps->isNotEmpty())
                {{-- A stamped print looks like the plain one in its catalogue art, so the stamp is set on the card; the link's label already names it. --}}
                <span class="col-seal" aria-hidden="true">{{ $stampText }}</span>
            @endif
        </span>
        <span class="col-tag" aria-hidden="true">
            <span class="col-tag-face">
                @if ($priced)
                    <span class="col-price">{{ Money::format($snapshot->market_minor) }}</span>
                    @if ($move)
                        <span class="col-delta price-move price-move--{{ $move['direction'] }}">{{ $move['text'] }}</span>
                    @endif
                @else
                    <span class="col-price">No price</span>
                @endif
            </span>
            <span class="col-tag-hole"></span>
        </span>
        <span class="col-meta" aria-hidden="true">
            <span class="col-nm">{{ $card->name }}</span>
            <span class="col-sub">
                <span class="col-mono">{{ $number }}</span>
                @if ($versionLabel !== '')
                    <span>{{ $versionLabel }}</span>
                @endif
                @if ($graded)
                    <span class="col-slab">{{ $graded->grade_company }} {{ $graded->grade_value }}</span>
                @elseif ($abbreviation !== '')
                    <span class="col-rar{{ $tier !== 'standard' ? ' col-rar--'.$tier : '' }}" title="{{ Rarity::label($card->rarity) }}">{{ $abbreviation }}</span>
                @endif
                @if ($quantity > 1)
                    <span class="col-qty" title="{{ $quantity }} copies">×{{ $quantity }}</span>
                @endif
            </span>
        </span>
    </a>
    {{-- A page's own controls for this tile, outside the link. --}}
    {{ $slot ?? '' }}
</li>
