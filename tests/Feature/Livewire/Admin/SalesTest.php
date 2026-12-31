<?php

declare(strict_types=1);

use App\Livewire\Admin\Sales;
use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\CollectionSale;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::findOrCreate('user')->givePermissionTo(Permission::findOrCreate('use-collection'));
    $this->user = User::factory()->create()->assignRole('user');
    $this->actingAs($this->user);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $this->card = fn (string $name): Card => Card::firstOrCreate(['tcgdex_id' => 'me05-'.Str::slug($name)], ['set_id' => $set->id, 'local_id' => Str::slug($name), 'name' => $name]);
    $this->sale = fn (string $name, array $attributes = []): CollectionSale => CollectionSale::create($attributes + [
        'user_id' => $this->user->id, 'submission_id' => (string) Str::uuid(), 'card_id' => ($this->card)($name)->id,
        'card_tcgdex_id' => ($this->card)($name)->tcgdex_id, 'variant' => 'holofoil', 'condition' => 'NM',
        'quantity' => 1, 'kind' => 'sold', 'price_minor' => 450, 'occurred_on' => '2026-12-12',
    ]);
});

test('records are grouped by month, newest first', function () {
    ($this->sale)('Older', ['occurred_on' => '2026-11-30']);
    ($this->sale)('Newest', ['occurred_on' => '2026-12-31']);
    ($this->sale)('Middle', ['occurred_on' => '2026-12-12']);

    Livewire::test(Sales::class)->assertSeeInOrder(['December 2026', 'Newest', 'Middle', 'November 2026', 'Older']);
});

test('the summary adds only priced sales and counts trades apart', function () {
    ($this->sale)('A', ['quantity' => 2, 'price_minor' => 450]);
    ($this->sale)('B', ['price_minor' => 900]);
    ($this->sale)('C', ['price_minor' => null]);
    ($this->sale)('D', ['kind' => 'traded', 'price_minor' => 5000]);

    Livewire::test(Sales::class)->assertSeeText('$18.00 from 2 sales · 1 trade');
});

test('a row shows its total, the price each, and says when there is none', function () {
    ($this->sale)('Priced', ['quantity' => 2, 'counterparty' => 'Alex', 'notes' => 'At the meetup']);
    ($this->sale)('Unpriced', ['price_minor' => null]);

    Livewire::test(Sales::class)
        ->assertSee(['$9.00', '$4.50 each', 'No price', 'To Alex', 'At the meetup', 'Holofoil, Near Mint']);
});

test('an empty history says how to start one', function () {
    Livewire::test(Sales::class)->assertSee(['Nothing sold or traded yet.', 'open the card and tap Sold or traded'])->assertDontSee('Export CSV');
});

test('a long history is paged', function () {
    foreach (range(1, 31) as $i) {
        ($this->sale)("Card {$i}");
    }

    Livewire::test(Sales::class)->assertViewHas('sales', fn ($sales) => $sales->count() === 30 && $sales->total() === 31);
});

test('only the price, date, person and note of a record change', function () {
    $sale = ($this->sale)('A');

    Livewire::test(Sales::class)
        ->call('edit', $sale->id)
        ->assertSet('editPrice', '4.50')
        ->set('editPrice', '6')->set('editDate', '2026-12-01')->set('editWho', 'Sam')->set('editNote', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    expect($sale->fresh()->only(['price_minor', 'counterparty', 'notes', 'quantity', 'kind']))->toBe(['price_minor' => 600, 'counterparty' => 'Sam', 'notes' => null, 'quantity' => 1, 'kind' => 'sold'])
        ->and($sale->fresh()->occurred_on->toDateString())->toBe('2026-12-01');
});

test('bad edits are refused', function (string $field, string $value) {
    $sale = ($this->sale)('A');

    Livewire::test(Sales::class)->call('edit', $sale->id)->set($field, $value)->call('save')->assertHasErrors($field);

    expect($sale->fresh()->price_minor)->toBe(450);
})->with([
    'negative price' => ['editPrice', '-1'],
    'future date' => ['editDate', '2999-01-01'],
    'long name' => ['editWho', str_repeat('a', 121)],
]);

test('deleting needs a confirmation and removes only the record', function () {
    $sale = ($this->sale)('A');
    $page = Livewire::test(Sales::class)->call('edit', $sale->id);

    $page->call('delete');
    expect(CollectionSale::count())->toBe(1);

    $page->call('confirmDelete')->call('delete')->assertSet('editingId', null);
    expect(CollectionSale::count())->toBe(0);
});

test('another collectors records are never listed, opened or counted', function () {
    $theirs = ($this->sale)('Secret', ['user_id' => User::factory()->create()->id]);

    Livewire::test(Sales::class)->assertDontSee('Secret')->assertSee('Nothing sold or traded yet.')
        ->call('edit', $theirs->id)->assertStatus(404);
});

test('the page is for signed-in collectors only', function () {
    $this->get('/admin/sales')->assertOk()->assertSee('Sales and trades');

    $this->actingAs(User::factory()->create()->syncRoles([]));
    $this->get('/admin/sales')->assertForbidden();

    auth()->logout();
    $this->get('/admin/sales')->assertRedirect('/login');
});

test('closing the edit panel says which row to return to', function (string $action) {
    $sale = ($this->sale)('A');
    $page = Livewire::test(Sales::class)->call('edit', $sale->id);

    $action === 'delete' ? $page->call('confirmDelete')->call('delete') : $page->call($action);

    $page->assertDispatched('sale-editor-closed', triggerId: "sale-row-{$sale->id}");
})->with(['cancelEdit', 'save', 'delete']);
