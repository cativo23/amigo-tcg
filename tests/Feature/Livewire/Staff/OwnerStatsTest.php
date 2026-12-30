<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Carbon::setTestNow('2026-12-30 12:00:00');
    Permission::firstOrCreate(['name' => 'manage-platform-settings']);
});

function statsOwner(array $attributes = []): User
{
    $owner = User::factory()->create($attributes);
    $owner->givePermissionTo('manage-platform-settings');

    return $owner;
}

function statsEntry(User $user, string $createdAt, int $quantity = 1, bool $public = false): void
{
    $collection = Collection::withoutGlobalScopes()->firstWhere('user_id', $user->id)
        ?? Collection::factory()->create(['user_id' => $user->id, 'is_public' => $public]);
    $set = Set::firstOrCreate(['tcgdex_id' => 'sv1'], ['name' => 'Scarlet & Violet']);
    $number = Card::count() + 1;
    $card = Card::create(['tcgdex_id' => "sv1-{$number}", 'set_id' => $set->id, 'local_id' => (string) $number, 'name' => 'Sprigatito', 'variants' => [], 'raw' => []]);

    CollectionItem::create([
        'collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => $card->tcgdex_id,
        'variant' => 'normal', 'condition' => 'NM', 'quantity' => $quantity,
    ])->forceFill(['created_at' => $createdAt])->save();
}

test('a guest cannot reach the stats page', function () {
    $this->get('/staff/stats')->assertRedirect('/login');
});

test('a regular member is forbidden from the stats page', function () {
    $this->actingAs(User::factory()->create())->get('/staff/stats')->assertForbidden();
    Livewire::actingAs(User::factory()->create())->test('staff.owner-stats')->assertForbidden();
});

test('the totals count members, verified members and public collections', function () {
    $owner = statsOwner();
    statsEntry(User::factory()->create(), '2026-12-30 01:00:00', public: true);
    statsEntry(User::factory()->unverified()->create(), '2026-12-30 01:00:00');
    statsEntry(User::factory()->create(['suspended_at' => now()]), '2026-12-30 01:00:00', public: true);

    Livewire::actingAs($owner)->test('staff.owner-stats')
        ->assertViewHas('members', 4)
        ->assertViewHas('verified', 3)
        ->assertViewHas('publicCollections', 1);
});

test('the demo account is left out of every figure', function () {
    $owner = statsOwner(['created_at' => '2026-11-01']);
    statsEntry(User::factory()->create(['email' => config('amigotcg.demo.email')]), '2026-12-30 01:00:00', public: true);

    Livewire::actingAs($owner)->test('staff.owner-stats')
        ->assertViewHas('members', 1)
        ->assertViewHas('publicCollections', 0)
        ->assertViewHas('days', fn (array $days) => $days[0]['signups'] === 0 && $days[0]['entries'] === 0);
});

test('the last 30 UTC days list sign-ups and new entries, newest first', function () {
    $owner = statsOwner(['created_at' => '2026-10-01']);
    $member = User::factory()->create(['created_at' => '2026-12-29 23:59:59']);
    statsEntry($member, '2026-12-30 00:00:00', quantity: 4);
    statsEntry($member, '2026-12-30 11:00:00');
    statsEntry($member, '2026-12-01 00:00:00');
    statsEntry($member, '2026-11-30 23:59:59');

    Livewire::actingAs($owner)->test('staff.owner-stats')
        ->assertViewHas('days', function (array $days) {
            expect($days)->toHaveCount(30)
                ->and($days[0])->toBe(['day' => '2026-12-30', 'signups' => 0, 'entries' => 2])
                ->and($days[1])->toBe(['day' => '2026-12-29', 'signups' => 1, 'entries' => 0])
                ->and($days[29])->toBe(['day' => '2026-12-01', 'signups' => 0, 'entries' => 1]);

            return true;
        });
});

test('the nav links to the stats page only for the platform owner', function () {
    $this->actingAs(statsOwner())->get('/profile')->assertSee(route('staff.stats'));
    $this->actingAs(User::factory()->create())->get('/profile')->assertDontSee(route('staff.stats'));
});
