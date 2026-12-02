<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Collection\Scopes\TenantScope;
use App\Modules\Decks\Models\Deck;
use App\Modules\Decks\Models\DeckCard;

function ownDeck(User $user, string $clientId = 'abc_123', array $cards = [['JTG', '097', 4]]): Deck
{
    $deck = Deck::factory()->create(['user_id' => $user->id, 'client_id' => $clientId, 'name' => 'Mine']);
    foreach ($cards as [$set, $number, $quantity]) {
        DeckCard::create(['deck_id' => $deck->id, 'set_code' => $set, 'number' => $number, 'quantity' => $quantity]);
    }

    return $deck;
}

it('answers 401 to a guest on every account route', function (): void {
    $this->getJson('/decks/account.json')->assertUnauthorized();
    $this->putJson('/decks/abc.json', ['name' => 'x', 'cards' => []])->assertUnauthorized();
    $this->deleteJson('/decks/abc.json')->assertUnauthorized();
});

it('lists only the signed-in user\'s decks, newest edit first, without any internal id', function (): void {
    $me = User::factory()->create();
    $other = User::factory()->create();
    ownDeck($other, 'theirs', [['MEG', '114', 3]]);
    $older = ownDeck($me, 'older');
    $older->forceFill(['updated_at' => now()->subDay()])->save();
    ownDeck($me, 'newer', [['MEG', '131', 4], ['POR', '081', 3]]);

    $response = $this->actingAs($me)->getJson('/decks/account.json')->assertOk();

    expect(array_column($response->json('decks'), 'id'))->toBe(['newer', 'older']);
    expect($response->json('decks.0'))->toHaveKeys(['id', 'name', 'cards', 'updatedAt']);
    expect(array_keys($response->json('decks.0')))->not->toContain('user_id', 'client_id');
    expect($response->json('decks.0.cards'))->toBe([['s' => 'MEG', 'c' => '131', 'q' => 4], ['s' => 'POR', 'c' => '081', 'q' => 3]]);
    expect($response->json('decks.0.updatedAt'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/');
});

it('creates a deck under the path id and takes the owner from the session, never from the body', function (): void {
    $me = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($me)->putJson('/decks/new_deck-1.json', [
        'name' => 'Zoroark',
        'cards' => [['s' => 'JTG', 'c' => '097', 'q' => 4]],
        'user_id' => $other->id,
    ])->assertStatus(422);

    $this->actingAs($me)->putJson('/decks/new_deck-1.json', [
        'name' => 'Zoroark',
        'cards' => [['s' => 'JTG', 'c' => '097', 'q' => 4]],
    ])->assertOk()->assertJsonPath('id', 'new_deck-1')->assertJsonPath('name', 'Zoroark');

    $deck = Deck::withoutGlobalScope(TenantScope::class)->where('client_id', 'new_deck-1')->firstOrFail();
    expect($deck->user_id)->toBe($me->id);
    expect($deck->cards()->count())->toBe(1);
});

it('replaces the name and cards of an own deck, and repeating the same request changes nothing more', function (): void {
    $me = User::factory()->create();
    ownDeck($me, 'abc_123');
    $body = ['name' => 'Renamed', 'cards' => [['s' => 'MEG', 'c' => '131', 'q' => 3]]];

    $first = $this->actingAs($me)->putJson('/decks/abc_123.json', $body)->assertOk()->json();
    $second = $this->actingAs($me)->putJson('/decks/abc_123.json', $body)->assertOk()->json();

    expect($second['cards'])->toBe($first['cards'])->toBe([['s' => 'MEG', 'c' => '131', 'q' => 3]]);
    expect(Deck::count())->toBe(1);
    expect(DeckCard::count())->toBe(1);
});

it('answers 404, never 403, for a deck id that belongs to someone else, and leaves that deck alone', function (): void {
    $me = User::factory()->create();
    $owner = User::factory()->create();
    $theirs = ownDeck($owner, 'theirs', [['MEG', '114', 3]]);

    $this->actingAs($me)->putJson('/decks/theirs.json', ['name' => 'Taken', 'cards' => []])->assertNotFound();
    $this->actingAs($me)->deleteJson('/decks/theirs.json')->assertNotFound();

    $theirs->refresh();
    expect($theirs->name)->toBe('Mine');
    expect($theirs->cards()->count())->toBe(1);
});

it('answers 404 when deleting a deck that does not exist', function (): void {
    $this->actingAs(User::factory()->create())->deleteJson('/decks/nothing.json')->assertNotFound();
});

it('deletes an own deck together with its cards', function (): void {
    $me = User::factory()->create();
    ownDeck($me, 'abc_123', [['MEG', '131', 4], ['POR', '081', 3]]);

    $this->actingAs($me)->deleteJson('/decks/abc_123.json')->assertOk()->assertJson(['deleted' => true]);

    expect(Deck::count())->toBe(0);
    expect(DeckCard::count())->toBe(0);
});

it('lists nothing for a deck that is private to another user, even by a direct query', function (): void {
    $owner = User::factory()->create();
    ownDeck($owner, 'theirs');

    expect(Deck::query()->count())->toBe(0);
    $this->actingAs(User::factory()->create())->getJson('/decks/account.json')->assertOk()->assertExactJson(['decks' => []]);
});

it('accepts no name, Play! ID or birthdate and no reference to a stored card id', function (string $key): void {
    $me = User::factory()->create();
    $cards = $key === 'cards.id'
        ? [['s' => 'MEG', 'c' => '131', 'q' => 1, 'id' => 7]]
        : [['s' => 'MEG', 'c' => '131', 'q' => 1]];
    $body = ['name' => 'x', 'cards' => $cards];
    if ($key !== 'cards.id') {
        $body[$key] = 'value';
    }

    $this->actingAs($me)->putJson('/decks/abc.json', $body)->assertStatus(422);
    expect(Deck::count())->toBe(0);
})->with(['playerName' => 'player_name', 'playId' => 'play_id', 'birthdate' => 'birthdate', 'a card id' => 'cards.id']);
