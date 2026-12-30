@use('App\Modules\Catalog\Support\CardImage')
@use('App\Support\Money')

@props([
    'card',              // a card of the set the collector does not own, with `set` loaded
    'snapshot' => null,  // ?CardPriceSnapshot — what the card costs, on the pocket's slip
    'href',
    'index' => 0,        // entrance stagger
    'wanted' => null,    // ?bool — the owner's want state; null renders no control
    'version' => null,   // ?string — the print key, when the card takes several pockets
    'versionLabel' => '',
    'image' => null,     // ?string — that version's own picture
])

@php
    $imageUrl = $image ?? CardImage::tile($card->official_image_url);
    $srcset = $image === null ? CardImage::srcset($card->official_image_url) : null;
    $price = $snapshot !== null && $snapshot->market_minor !== null ? Money::format($snapshot->market_minor) : null;
    $label = implode(', ', array_filter([$card->name, '#'.$card->local_id, $versionLabel, 'missing', $price]));
@endphp

<li wire:key="miss-{{ $card->id }}{{ $version !== null ? '-'.$version : '' }}" class="col-slot set-miss col-enter" style="--i: {{ $index }}">
    <a href="{{ $href }}" class="set-pocket{{ $versionLabel !== '' ? ' set-pocket--version' : '' }}" aria-label="{{ $label }}">
        <span class="set-pocket-face">
            @if ($imageUrl)
                {{-- The card behind the plastic is decoration: a failed load simply disappears (app.js, data-optional). --}}
                <img src="{{ $imageUrl }}"@if ($srcset) srcset="{{ $srcset }}" sizes="{{ CardImage::TILE_SIZES }}"@endif alt="" width="245" height="342" decoding="async" loading="lazy" data-optional>
            @endif
            <span class="set-pencil" aria-hidden="true">{{ $card->local_id }}</span>
            @if ($price)
                <span class="set-gprice" aria-hidden="true">{{ $price }}</span>
            @endif
        </span>
        <span class="col-meta" aria-hidden="true">
            <span class="col-nm">{{ $card->name }}</span>
            <span class="col-sub"><span class="col-mono">#{{ $card->local_id }}</span><span>{{ $versionLabel !== '' ? $versionLabel : 'missing' }}</span></span>
        </span>
    </a>
    @if ($wanted !== null)
        <button type="button" class="set-want" wire:click="toggleWant({{ $card->id }})" aria-pressed="{{ $wanted ? 'true' : 'false' }}" aria-label="{{ $wanted ? 'Remove '.$card->name.' from wishlist' : 'Add '.$card->name.' to wishlist' }}">{{ $wanted ? 'Wanted ✓' : 'Want' }}</button>
    @endif
</li>
