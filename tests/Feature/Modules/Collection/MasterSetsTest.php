<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\MasterSet;
use App\Modules\Collection\Services\MasterSets;
use App\Support\AccountDeleter;

function masterSetFixture(string $id = 'sv08.5'): Set
{
    return Set::create(['tcgdex_id' => $id, 'name' => $id]);
}

test('no set is a master set until the collector marks it', function () {
    $user = User::factory()->create();

    expect(app(MasterSets::class)->has($user->id, masterSetFixture()->id))->toBeFalse();
});

test('a set is turned on and off, and repeating either changes nothing', function () {
    $user = User::factory()->create();
    $set = masterSetFixture();
    $masters = app(MasterSets::class);

    $masters->mark($user->id, $set->id, true);
    $masters->mark($user->id, $set->id, true);
    expect($masters->has($user->id, $set->id))->toBeTrue();

    $masters->mark($user->id, $set->id, false);
    $masters->mark($user->id, $set->id, false);
    expect($masters->has($user->id, $set->id))->toBeFalse();
});

test('the choice belongs to one collector and one set', function () {
    [$user, $other] = User::factory()->count(2)->create();
    $set = masterSetFixture();
    $second = masterSetFixture('sv01');
    $masters = app(MasterSets::class);

    $masters->mark($user->id, $set->id, true);

    expect($masters->setIds($user->id))->toBe([$set->id])
        ->and($masters->setIds($other->id))->toBe([])
        ->and($masters->has($user->id, $second->id))->toBeFalse();
});

test('a signed-in member cannot read another collector\'s choice through the model', function () {
    [$user, $other] = User::factory()->count(2)->create();
    app(MasterSets::class)->mark($user->id, masterSetFixture()->id, true);

    $this->actingAs($other);

    expect(MasterSet::query()->count())->toBe(0);
});

test('deleting the account removes the choices', function () {
    $user = User::factory()->create();
    app(MasterSets::class)->mark($user->id, masterSetFixture()->id, true);

    app(AccountDeleter::class)->delete($user);

    $this->assertDatabaseCount('master_sets', 0);
});
