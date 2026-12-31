<?php

declare(strict_types=1);

use App\Livewire\Admin\CardEditor;
use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\CollectionSale;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->collection = Collection::factory()->for($this->user)->create(['slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $this->card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex', 'variants' => ['holo' => true]]);
    $this->item = CollectionItem::create([
        'collection_id' => $this->collection->id, 'card_id' => $this->card->id, 'card_tcgdex_id' => 'me05-116',
        'variant' => 'holofoil', 'condition' => 'NM', 'quantity' => 3,
    ]);
    $this->open = fn (): Testable => Livewire::test(CardEditor::class)->call('openCardEditor', $this->card->id);
});

test('recording a sale writes it and keeps the row quantity right', function () {
    ($this->open)()
        ->call('startSale', 0)
        ->assertSet('saleItemId', $this->item->id)
        ->set('salePrice', '4.50')->set('saleDate', today()->toDateString())->set('saleWho', 'Alex')
        ->call('recordSale')
        ->assertHasNoErrors()
        ->assertSet('saleDone.stamp', 'SOLD')
        ->assertSet('saleDone.message', 'Sale recorded. 2 left.')
        ->assertSet('editingRows.0.quantity', 2)
        ->assertDispatched('card-copies-changed')
        // A later autosave of the row must not write the sold copy back.
        ->call('updateRow', 0);

    expect($this->item->fresh()->quantity)->toBe(2)
        ->and(CollectionSale::sole()->only(['price_minor', 'counterparty', 'notes']))->toBe(['price_minor' => 450, 'counterparty' => 'Alex', 'notes' => null]);
});

test('trading the last copy keeps the stamp screen until Done, then closes', function () {
    ($this->open)()
        ->call('startSale', 0)
        ->set('saleKind', 'traded')->set('saleQuantity', 3)->set('saleDate', today()->toDateString())
        ->call('recordSale')
        ->assertSet('saleDone.stamp', 'TRADED')
        ->assertSet('saleDone.message', 'Trade recorded. This card is no longer in your collection.')
        ->assertSet('editingCardId', $this->card->id)
        ->call('finishSale')
        ->assertSet('editingCardId', null);

    expect(CollectionSale::sole()->price_minor)->toBeNull();
});

test('a second submit records nothing', function () {
    ($this->open)()
        ->call('startSale', 0)->set('saleDate', today()->toDateString())
        ->call('recordSale')
        ->call('recordSale');

    expect(CollectionSale::count())->toBe(1);
});

test('bad input is refused and nothing is recorded', function (string $field, mixed $value) {
    ($this->open)()
        ->call('startSale', 0)->set('saleDate', today()->toDateString())
        ->set($field, $value)
        ->call('recordSale')
        ->assertHasErrors($field);

    expect(CollectionSale::count())->toBe(0)->and($this->item->fresh()->quantity)->toBe(3);
})->with([
    'unknown kind' => ['saleKind', 'gifted'],
    'no copies' => ['saleQuantity', 0],
    'more than held' => ['saleQuantity', 4],
    'negative price' => ['salePrice', '-1'],
    'three decimals' => ['salePrice', '1.234'],
    'exponent' => ['salePrice', '1e3'],
    'long name' => ['saleWho', str_repeat('a', 121)],
    'long note' => ['saleNote', str_repeat('a', 1001)],
    'not a date' => ['saleDate', 'yesterday'],
]);

test('a local date ahead of the server is accepted, a later one is not', function () {
    $this->travelTo('2026-12-30 20:00:00 UTC');
    $editor = ($this->open)()->call('startSale', 0);

    $editor->set('saleDate', '2027-01-01')->call('recordSale')->assertHasErrors('saleDate')->assertSee("The date can't be in the future.");
    $editor->set('saleDate', '2026-12-31')->call('recordSale')->assertHasNoErrors();
});

test('the form saves the row first, so the record matches the screen', function () {
    $this->item->update(['variant' => null]);

    ($this->open)()->call('startSale', 0)->set('saleDate', today()->toDateString())->call('recordSale');

    expect(CollectionSale::sole()->variant)->toBe('holofoil');
});

test('a row that cannot be saved does not open the form', function () {
    ($this->open)()->set('editingRows.0.quantity', 0)->call('startSale', 0)->assertSet('saleItemId', null)->assertHasErrors('editingRows.0.quantity');
});

test('closing or opening another card drops the form', function (string $method) {
    $editor = ($this->open)()->call('startSale', 0)->set('saleNote', 'x');

    $method === 'open' ? $editor->call('openCardEditor', $this->card->id) : $editor->call($method);

    $editor->assertSet('saleItemId', null)->assertSet('saleNote', '')->assertSet('saleDone', null);
})->with(['closeCardEditor', 'cancelSale', 'open']);

test('a copy removed elsewhere gives a message, not an error page', function (string $moment) {
    $editor = ($this->open)();
    if ($moment === 'submit') {
        $editor->call('startSale', 0)->set('saleDate', today()->toDateString());
    }
    $this->item->delete();

    $editor->call($moment === 'submit' ? 'recordSale' : 'startSale', ...($moment === 'submit' ? [] : [0]))
        ->assertOk()
        ->assertSee('That copy is no longer in your collection.')
        ->assertSet('saleItemId', null)
        ->assertSet('editingRows', [])
        ->assertDispatched('card-copies-changed');

    expect(CollectionSale::count())->toBe(0);
})->with(['start', 'submit']);

test('another users item cannot be sold through a tampered row', function () {
    $other = User::factory()->create();
    $theirs = CollectionItem::create([
        'collection_id' => Collection::factory()->for($other)->create(['slug' => 'theirs'])->id,
        'card_id' => $this->card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 1,
    ]);

    ($this->open)()->set('editingRows.0.id', $theirs->id)->call('startSale', 0)->assertSet('saleItemId', null);

    expect($theirs->fresh())->not->toBeNull()->and(CollectionSale::withoutGlobalScopes()->count())->toBe(0);
});

test('an autosave from a stale editor does not restore copies sold elsewhere', function () {
    $stale = ($this->open)();
    ($this->open)()->call('startSale', 0)->set('saleDate', today()->toDateString())->call('recordSale');

    $stale->set('editingRows.0.notes', 'binder 2')->call('updateRow', 0)->assertSet('editingRows.0.quantity', 2);

    expect($this->item->fresh()->only(['quantity', 'notes']))->toBe(['quantity' => 2, 'notes' => 'binder 2']);
});

test('a quantity typed over a stale one is refused and refreshed', function () {
    $stale = ($this->open)();
    $this->item->update(['quantity' => 5]);

    $stale->set('editingRows.0.quantity', 2)->call('updateRow', 0)
        ->assertHasErrors('editingRows.0.quantity')
        ->assertSet('editingRows.0.quantity', 5);

    expect($this->item->fresh()->quantity)->toBe(5);
});

test('plain remove writes no record', function () {
    ($this->open)()->call('confirmRemoveRow', 0)->call('removeVariantRow', 0);

    expect(CollectionSale::count())->toBe(0);
});

test('adding a variant that merges into copies added elsewhere keeps them whole', function () {
    $editor = ($this->open)();
    CollectionItem::create([
        'collection_id' => $this->collection->id, 'card_id' => $this->card->id, 'card_tcgdex_id' => 'me05-116',
        'condition' => 'NM', 'quantity' => 3, 'notes' => 'from a trade',
    ]);

    $editor->call('addVariantRow')
        ->assertSet('editingRows.1.quantity', 4)
        ->assertSet('editingRows.1.notes', 'from a trade')
        ->call('updateRow', 1);

    expect(CollectionItem::where('notes', 'from a trade')->sole()->quantity)->toBe(4);
});
