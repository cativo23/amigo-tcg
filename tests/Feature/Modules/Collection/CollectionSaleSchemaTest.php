<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\CollectionSale;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @param array<string, mixed> $attributes */
function saleSchemaInsert(User $user, array $attributes = []): CollectionSale
{
    $set = Set::firstOrCreate(['tcgdex_id' => 'me05'], ['name' => 'Pitch Black']);
    $card = Card::firstOrCreate(['tcgdex_id' => 'me05-116'], ['set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);

    return DB::transaction(fn () => CollectionSale::create($attributes + [
        'user_id' => $user->id, 'submission_id' => (string) Str::uuid(), 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116',
        'condition' => 'NM', 'quantity' => 1, 'kind' => 'sold', 'occurred_on' => '2026-12-31',
    ]));
}

test('a collector sees only their own sale records', function () {
    [$mine, $theirs] = User::factory()->count(2)->create()->all();
    $own = saleSchemaInsert($mine);
    saleSchemaInsert($theirs);

    $this->actingAs($mine);

    expect(CollectionSale::query()->pluck('id')->all())->toBe([$own->id]);
});

test('the database refuses an impossible sale record', function (array $bad) {
    $user = User::factory()->create();

    expect(fn () => saleSchemaInsert($user, $bad))->toThrow(QueryException::class, 'collection_sales_');
})->with([
    'no copies' => [['quantity' => 0]],
    'unknown kind' => [['kind' => 'gifted']],
    'negative price' => [['price_minor' => -1]],
]);

test('one submission cannot be recorded twice', function () {
    $user = User::factory()->create();
    $id = (string) Str::uuid();
    saleSchemaInsert($user, ['submission_id' => $id]);

    expect(fn () => saleSchemaInsert($user, ['submission_id' => $id]))->toThrow(QueryException::class, 'collection_sales_user_id_submission_id_unique');
});

test('deleting the account deletes its sale records', function () {
    $user = User::factory()->create();
    saleSchemaInsert($user);

    $user->delete();

    expect(DB::table('collection_sales')->count())->toBe(0);
});
