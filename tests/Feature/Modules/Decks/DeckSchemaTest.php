<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Collection\Scopes\TenantScope;
use App\Modules\Decks\Models\Deck;
use App\Modules\Decks\Models\DeckCard;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Postgres aborts the whole test transaction after a failed statement, so every statement
// expected to fail runs in its own savepoint.
function inSavepoint(Closure $statement): Closure
{
    return fn () => DB::transaction($statement);
}

test('a card appears once per deck', function () {
    $deck = Deck::factory()->create();
    DeckCard::create(['deck_id' => $deck->id, 'set_code' => 'JTG', 'number' => '097', 'quantity' => 2]);

    expect(inSavepoint(fn () => DeckCard::create(['deck_id' => $deck->id, 'set_code' => 'JTG', 'number' => '097', 'quantity' => 1])))
        ->toThrow(UniqueConstraintViolationException::class);

    // The same printing in another deck is fine.
    $other = Deck::factory()->create();
    expect(DeckCard::create(['deck_id' => $other->id, 'set_code' => 'JTG', 'number' => '097', 'quantity' => 1])->exists)->toBeTrue();
});

test('deleting a user deletes their decks and deck cards', function () {
    $user = User::factory()->create();
    $deck = Deck::factory()->for($user)->create();
    DeckCard::create(['deck_id' => $deck->id, 'set_code' => 'JTG', 'number' => '097', 'quantity' => 4]);
    $survivor = Deck::factory()->create();
    DeckCard::create(['deck_id' => $survivor->id, 'set_code' => 'MEG', 'number' => '131', 'quantity' => 1]);

    $user->delete();

    expect(Deck::withoutGlobalScope(TenantScope::class)->pluck('id')->all())->toBe([$survivor->id])
        ->and(DeckCard::count())->toBe(1);
});

test('the tenant scope shows a user only their own decks and fails closed with nobody signed in', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Deck::factory()->for($owner)->create(['name' => 'Mine']);
    Deck::factory()->for($other)->create(['name' => 'Theirs']);

    expect(Deck::count())->toBe(0);

    $this->actingAs($owner);
    expect(Deck::pluck('name')->all())->toBe(['Mine']);

    expect(Deck::withoutGlobalScope(TenantScope::class)->count())->toBe(2);
});

test('a deck is private by default and the format is standard', function () {
    $deck = Deck::withoutGlobalScope(TenantScope::class)->create([
        'user_id' => User::factory()->create()->id,
        'client_id' => 'abc12345',
        'name' => 'Zoroark',
    ])->refresh();

    expect($deck->visibility)->toBe('private')
        ->and($deck->format)->toBe('standard');
});

test('a deck id is unique, url-safe and cannot be the word index.json', function () {
    Deck::factory()->create(['client_id' => 'abc-DEF_123']);

    expect(inSavepoint(fn () => Deck::factory()->create(['client_id' => 'abc-DEF_123'])))
        ->toThrow(UniqueConstraintViolationException::class);

    foreach (['index.json', 'has space', 'a/b', 'a?b', '', "abc\n", str_repeat('x', 65)] as $bad) {
        expect(inSavepoint(fn () => Deck::factory()->create(['client_id' => $bad])))
            ->toThrow(QueryException::class, 'client_id');
    }
});

test('a deck card quantity must be between 1 and 60', function () {
    $deck = Deck::factory()->create();

    foreach ([0, 61, -1] as $bad) {
        expect(inSavepoint(fn () => DeckCard::create(['deck_id' => $deck->id, 'set_code' => 'JTG', 'number' => (string) (100 + $bad), 'quantity' => $bad])))
            ->toThrow(QueryException::class);
    }
    expect(DeckCard::create(['deck_id' => $deck->id, 'set_code' => 'JTG', 'number' => '001', 'quantity' => 60])->exists)->toBeTrue();
});

test('no column on the deck tables holds a player name, Play! ID or birthdate', function () {
    // An allow-list, not a deny-list: any new column has to be argued for here (D5).
    expect(Schema::getColumnListing('decks'))->toEqualCanonicalizing([
        'id', 'user_id', 'client_id', 'name', 'format', 'visibility', 'created_at', 'updated_at',
    ])->and(Schema::getColumnListing('deck_cards'))->toEqualCanonicalizing([
        'id', 'deck_id', 'set_code', 'number', 'quantity', 'created_at', 'updated_at',
    ]);
});

test('a deck card has its own id and no link to the catalogue or the collection', function () {
    $columns = collect(Schema::getColumns('deck_cards'))->keyBy('name');

    expect($columns['id']['auto_increment'])->toBeTrue()
        ->and(collect(Schema::getForeignKeys('deck_cards'))->pluck('foreign_table')->all())->toBe(['decks']);
});
