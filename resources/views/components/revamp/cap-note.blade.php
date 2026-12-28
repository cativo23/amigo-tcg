@use('App\Modules\Collection\Services\PublicCollection')

@props([
    'total', // distinct cards in the public collection
])

@if ($total > PublicCollection::MAX_CARDS)
    <p {{ $attributes }}>Values cover the first {{ PublicCollection::MAX_CARDS }} of {{ number_format($total) }} cards.</p>
@endif
