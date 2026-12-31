<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\CollectionSale;
use App\Modules\Collection\Services\SaleRecorder;
use App\Modules\Collection\Services\SaleRefused;
use App\Modules\Collection\Services\SaleResult;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('collection-photos');
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->collection = Collection::factory()->for($this->user)->create(['slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $this->card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    $this->item = fn (array $attributes = [], ?Collection $in = null): CollectionItem => CollectionItem::create($attributes + [
        'collection_id' => ($in ?? $this->collection)->id, 'card_id' => $this->card->id, 'card_tcgdex_id' => 'me05-116',
        'variant' => 'holofoil', 'condition' => 'LP', 'quantity' => 1,
    ]);
    $this->sell = fn (int $itemId, int $quantity = 1, ?string $submission = null): SaleResult => app(SaleRecorder::class)->record(
        $itemId, $submission ?? (string) Str::uuid(), 'sold', $quantity, 450, today(), 'Alex', 'Cash',
    );
});

test('recording the only copy keeps its identity and removes it', function () {
    $item = ($this->item)(['grade_company' => 'PSA', 'grade_value' => '9']);

    $result = ($this->sell)($item->id);

    expect(CollectionItem::find($item->id))->toBeNull()
        ->and($result->remaining)->toBe(0)
        ->and($result->sale->only(['user_id', 'collection_id', 'card_id', 'card_tcgdex_id', 'variant', 'condition', 'grade_company', 'grade_value', 'quantity', 'kind', 'price_minor', 'counterparty', 'notes']))->toBe([
            'user_id' => $this->user->id, 'collection_id' => $this->collection->id, 'card_id' => $this->card->id,
            'card_tcgdex_id' => 'me05-116', 'variant' => 'holofoil', 'condition' => 'LP', 'grade_company' => 'PSA',
            'grade_value' => '9', 'quantity' => 1, 'kind' => 'sold', 'price_minor' => 450, 'counterparty' => 'Alex', 'notes' => 'Cash',
        ]);
});

test('recording part of a stack leaves the rest', function () {
    $item = ($this->item)(['quantity' => 3]);

    $result = ($this->sell)($item->id);

    expect($item->fresh()->quantity)->toBe(2)
        ->and($result->remaining)->toBe(2)
        ->and($result->sale->quantity)->toBe(1);
});

test('more copies than held are refused and nothing changes', function () {
    $item = ($this->item)();

    expect(fn () => ($this->sell)($item->id, 2))->toThrow(SaleRefused::class, 'You only have 1.')
        ->and($item->fresh()->quantity)->toBe(1)
        ->and(CollectionSale::count())->toBe(0);
});

test('another users copy is refused like a missing one', function () {
    $theirs = Collection::factory()->for(User::factory()->create())->create(['slug' => 'theirs']);
    $item = ($this->item)([], $theirs);

    expect(fn () => ($this->sell)($item->id))->toThrow(SaleRefused::class, 'That copy is no longer in your collection.')
        ->and(CollectionItem::find($item->id))->not->toBeNull()
        ->and(CollectionSale::withoutGlobalScopes()->count())->toBe(0);
});

test('a resent submission records once, even after the last copy is gone', function (int $held) {
    $item = ($this->item)(['quantity' => $held]);
    $submission = (string) Str::uuid();
    $first = ($this->sell)($item->id, 1, $submission);

    $again = ($this->sell)($item->id, 1, $submission);

    expect($again->sale->id)->toBe($first->sale->id)
        ->and($again->remaining)->toBe($held - 1)
        ->and(CollectionSale::count())->toBe(1);
})->with([1, 3]);

test('a failed removal records nothing and keeps the photo', function () {
    Storage::disk('collection-photos')->put('a.jpg', 'x');
    $item = ($this->item)(['photo_path' => 'a.jpg']);
    CollectionItem::deleting(function (): void {
        throw new RuntimeException('refused');
    });

    expect(fn () => ($this->sell)($item->id))->toThrow(RuntimeException::class)
        ->and(CollectionSale::count())->toBe(0)
        ->and(CollectionItem::find($item->id))->not->toBeNull();
    Storage::disk('collection-photos')->assertExists('a.jpg');
});

test('the photo goes only when the last copy goes', function () {
    Storage::disk('collection-photos')->put('a.jpg', 'x');
    $item = ($this->item)(['photo_path' => 'a.jpg', 'quantity' => 2]);

    ($this->sell)($item->id);
    Storage::disk('collection-photos')->assertExists('a.jpg');

    ($this->sell)($item->id);
    Storage::disk('collection-photos')->assertMissing('a.jpg');
});
