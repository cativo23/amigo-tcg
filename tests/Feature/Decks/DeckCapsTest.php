<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Decks\Models\Deck;
use App\Modules\Decks\Models\DeckCard;

function card(string $s = 'MEG', string $c = '131', int|string $q = 1): array
{
    return ['s' => $s, 'c' => $c, 'q' => $q];
}

function save(User $user, array $body, string $id = 'abc_123')
{
    return test()->actingAs($user)->putJson("/decks/{$id}.json", $body);
}

it('rejects a payload over a cap and writes nothing', function (string $label, array $body): void {
    save(User::factory()->create(), $body)->assertStatus(422);

    expect(Deck::count())->toBe(0)->and(DeckCard::count())->toBe(0);
})->with([
    'more than 60 card lines' => ['lines', ['name' => 'x', 'cards' => array_map(fn (int $i): array => card('MEG', (string) $i), range(1, 61))]],
    'more than 60 cards in total' => ['total', ['name' => 'x', 'cards' => [card('MEG', '1', 40), card('MEG', '2', 21)]]],
    'a quantity of 61' => ['quantity', ['name' => 'x', 'cards' => [card('MEG', '1', 61)]]],
    'a quantity of 0' => ['zero', ['name' => 'x', 'cards' => [card('MEG', '1', 0)]]],
    'a quantity that is text' => ['text', ['name' => 'x', 'cards' => [card('MEG', '1', 'four')]]],
    'a fractional quantity' => ['fraction', ['name' => 'x', 'cards' => [['s' => 'MEG', 'c' => '1', 'q' => 1.5]]]],
    'a name of 61 characters' => ['name', ['name' => str_repeat('a', 61), 'cards' => []]],
    'a blank name' => ['blank', ['name' => "  \t ", 'cards' => []]],
    'a set code with a space' => ['set', ['name' => 'x', 'cards' => [card('ME G', '1')]]],
    'a set code of 17 characters' => ['set17', ['name' => 'x', 'cards' => [card(str_repeat('A', 17), '1')]]],
    'a number with a symbol' => ['number', ['name' => 'x', 'cards' => [card('MEG', '12-3')]]],
    'a number of five digits' => ['digits', ['name' => 'x', 'cards' => [card('MEG', '12345')]]],
    'a number sent as an integer' => ['int', ['name' => 'x', 'cards' => [['s' => 'MEG', 'c' => 131, 'q' => 1]]]],
    'the same printing twice' => ['duplicate', ['name' => 'x', 'cards' => [card('MEG', '131'), card('MEG', '131', 2)]]],
    'cards that are not a list' => ['notlist', ['name' => 'x', 'cards' => 'MEG 131']],
    'no cards key' => ['nocards', ['name' => 'x']],
]);

it('accepts the limits themselves: 60 lines of one card, a 60 character name, gallery and promo numbers', function (): void {
    $user = User::factory()->create();
    $lines = array_map(fn (int $i): array => card('MEG', (string) $i), range(1, 60));

    save($user, ['name' => str_repeat('a', 60), 'cards' => $lines], 'full')->assertOk();
    save($user, ['name' => 'Gallery', 'cards' => [card('LOR:TG', 'TG25'), card('SVP', '109', 2), card('TWM', '167')]], 'gallery')->assertOk();

    expect(DeckCard::count())->toBe(63);
});

it('collapses whitespace in the name before it is stored, like the browser does', function (): void {
    save(User::factory()->create(), ['name' => "  My \t  deck  ", 'cards' => []])->assertOk()->assertJsonPath('name', 'My deck');
});

it('refuses a 51st deck and writes nothing, but still lets an existing deck be edited', function (): void {
    $user = User::factory()->create();
    Deck::factory()->count(49)->create(['user_id' => $user->id]);
    $existing = Deck::factory()->create(['user_id' => $user->id, 'client_id' => 'existing']);

    save($user, ['name' => 'one too many', 'cards' => []], 'new_deck')->assertStatus(422);
    $this->actingAs($user);
    expect(Deck::count())->toBe(50);

    save($user, ['name' => 'edited', 'cards' => []], $existing->client_id)->assertOk();
});

it('refuses a deck id outside the pattern and writes nothing', function (string $id): void {
    // The path then matches only the collector page, which takes no PUT.
    save(User::factory()->create(), ['name' => 'x', 'cards' => []], $id)->assertStatus(405);

    expect(Deck::withoutGlobalScopes()->count())->toBe(0);
})->with(['65 characters' => str_repeat('a', 65), 'a space' => 'a%20b', 'a dot' => 'a.b']);

it('rate limits the account routes per user and keeps counting each user apart', function (): void {
    config(['decks.limits.per_minute' => 3]);
    $first = User::factory()->create();
    $second = User::factory()->create();

    foreach (range(1, 3) as $_) {
        $this->actingAs($first)->getJson('/decks/account.json')->assertOk();
    }
    $this->actingAs($first)->getJson('/decks/account.json')->assertStatus(429);
    $this->actingAs($second)->getJson('/decks/account.json')->assertOk();
});
