<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\CollectionSale;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::findOrCreate('user')->givePermissionTo(Permission::findOrCreate('use-collection'));
    $this->user = User::factory()->create(['username' => 'ash'])->assignRole('user');
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    $this->sale = fn (User $user, array $attributes = []): CollectionSale => CollectionSale::create($attributes + [
        'user_id' => $user->id, 'submission_id' => (string) Str::uuid(), 'card_id' => $card->id,
        'card_tcgdex_id' => 'me05-116', 'variant' => 'holofoil', 'condition' => 'NM', 'quantity' => 2,
        'kind' => 'sold', 'price_minor' => 450, 'occurred_on' => '2026-12-12',
    ]);
    /** @return list<list<string>> */
    $this->export = function (): array {
        $body = $this->actingAs($this->user)->get(route('admin.sales.export'))->assertOk()->streamedContent();
        expect($body)->toStartWith("\xEF\xBB\xBF");

        return array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\r\n", trim(substr($body, 3))));
    };
});

test('the export holds only my records, newest first, with their totals', function () {
    ($this->sale)($this->user, ['occurred_on' => '2026-11-30', 'kind' => 'traded', 'price_minor' => null, 'quantity' => 1]);
    ($this->sale)($this->user, ['counterparty' => 'Alex', 'notes' => 'At the meetup']);
    ($this->sale)(User::factory()->create(), ['counterparty' => 'Not mine']);

    expect(($this->export)())->toBe([
        ['date', 'type', 'card_name', 'set_name', 'number', 'variant', 'condition', 'grade_company', 'grade_value', 'quantity', 'price_each_usd', 'total_usd', 'who', 'note'],
        ['2026-12-12', 'sold', 'Mega Darkrai ex', 'Pitch Black', '116', 'holofoil', 'NM', '', '', '2', '4.50', '9.00', 'Alex', 'At the meetup'],
        ['2026-11-30', 'traded', 'Mega Darkrai ex', 'Pitch Black', '116', 'holofoil', 'NM', '', '', '1', '', '', '', ''],
    ]);
});

test('typed text cannot run as a spreadsheet formula', function () {
    ($this->sale)($this->user, ['counterparty' => '=HYPERLINK("http://x")', 'notes' => '+1']);

    $row = ($this->export)()[1];

    expect($row[12])->toBe('\'=HYPERLINK("http://x")')->and($row[13])->toBe("'+1");
});

test('the file is named after the collector', function () {
    $this->travelTo('2026-12-31 12:00:00');

    $this->actingAs($this->user)->get(route('admin.sales.export'))
        ->assertDownload(Str::slug(config('brand.name')).'-ash-sales-2026-12-31.csv');
});

test('a guest cannot export', function () {
    $this->get(route('admin.sales.export'))->assertRedirect('/login');
});
