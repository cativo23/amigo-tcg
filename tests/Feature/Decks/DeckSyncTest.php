<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Collection\Scopes\TenantScope;
use App\Modules\Decks\Models\Deck;
use App\Modules\Decks\Models\DeckCard;

function accountDeck(User $user, string $id, string $name, array $cards, string $at): Deck
{
    $deck = Deck::factory()->create(['user_id' => $user->id, 'client_id' => $id, 'name' => $name]);
    foreach ($cards as [$s, $c, $q]) {
        DeckCard::create(['deck_id' => $deck->id, 'set_code' => $s, 'number' => $c, 'quantity' => $q]);
    }
    $deck->forceFill(['updated_at' => $at])->saveQuietly();

    return $deck;
}

function sent(string $id, string $name, array $cards, string $at): array
{
    return ['id' => $id, 'name' => $name, 'cards' => array_map(fn (array $c): array => ['s' => $c[0], 'c' => $c[1], 'q' => $c[2]], $cards), 'updatedAt' => $at];
}

function sync(User $user, array $decks)
{
    return test()->actingAs($user)->postJson('/decks/sync.json', ['decks' => $decks]);
}

function namesOf(User $user): array
{
    test()->actingAs($user);

    return Deck::query()->orderBy('name')->pluck('name')->all();
}

it('answers 401 to a guest', function (): void {
    $this->postJson('/decks/sync.json', ['decks' => []])->assertUnauthorized();
});

it('sync adds browser decks the account lacks, matched by deck id', function (): void {
    $me = User::factory()->create();
    accountDeck($me, 'kept', 'On the account', [['MEG', '114', 3]], '2026-11-30 10:00:00');

    $response = sync($me, [sent('fromBrowser', 'From the browser', [['JTG', '097', 4]], '2026-11-30T11:00:00.000Z')])->assertOk();

    expect($response->json('report.added'))->toBe(['fromBrowser'])
        ->and(array_column($response->json('decks'), 'id'))->toContain('fromBrowser', 'kept');
    expect(namesOf($me))->toBe(['From the browser', 'On the account']);
});

it('a deck on both sides keeps the newer version and saves the older as "<name> (earlier copy)"', function (): void {
    $me = User::factory()->create();
    accountDeck($me, 'a', 'Zoroark', [['JTG', '097', 4]], '2026-11-30 10:00:00');
    accountDeck($me, 'b', 'Server wins', [['MEG', '131', 4]], '2026-11-30 12:00:00');

    $response = sync($me, [
        sent('a', 'Zoroark', [['JTG', '097', 3]], '2026-11-30T11:00:00.000Z'),
        sent('b', 'Browser loses', [['MEG', '131', 2]], '2026-11-30T11:00:00.000Z'),
    ])->assertOk();

    $this->actingAs($me);
    expect(Deck::query()->where('client_id', 'a')->first()->cards()->value('quantity'))->toBe(3);
    expect(Deck::query()->where('client_id', 'b')->first()->cards()->value('quantity'))->toBe(4);
    expect(namesOf($me))->toBe(['Browser loses (earlier copy)', 'Server wins', 'Zoroark', 'Zoroark (earlier copy)']);
    expect(array_column($response->json('report.earlierCopies'), 'copyOf'))->toEqualCanonicalizing(['a', 'b']);
});

it('the sync response never changes a deck the browser did not send', function (): void {
    $me = User::factory()->create();
    $untouched = accountDeck($me, 'untouched', 'Leave me', [['MEG', '114', 3]], '2026-11-01 10:00:00');

    sync($me, [sent('a', 'New', [['JTG', '097', 4]], '2026-11-30T11:00:00.000Z')])->assertOk();

    $untouched->refresh();
    expect($untouched->name)->toBe('Leave me')
        ->and($untouched->updated_at->toDateTimeString())->toBe('2026-11-01 10:00:00')
        ->and($untouched->cards()->pluck('quantity')->all())->toBe([3]);
});

it('an account deck keeps its /decks/{id} URL after sync', function (): void {
    $me = User::factory()->create();
    $deck = accountDeck($me, 'stable_id', 'Zoroark', [['JTG', '097', 4]], '2026-11-30 10:00:00');

    $response = sync($me, [sent('stable_id', 'Zoroark', [['JTG', '097', 2]], '2026-11-30T11:00:00.000Z')])->assertOk();

    expect($deck->fresh()->client_id)->toBe('stable_id');
    expect(collect($response->json('decks'))->firstWhere('id', 'stable_id')['cards'])->toBe([['s' => 'JTG', 'c' => '097', 'q' => 2]]);
});

it('running the same sync twice adds nothing the second time', function (): void {
    $me = User::factory()->create();
    accountDeck($me, 'b', 'Server wins', [['MEG', '131', 4]], '2026-11-30 12:00:00');
    $decks = [
        sent('new', 'New', [['JTG', '097', 4]], '2026-11-30T11:00:00.000Z'),
        sent('b', 'Browser loses', [['MEG', '131', 2]], '2026-11-30T11:00:00.000Z'),
    ];

    sync($me, $decks)->assertOk();
    $first = namesOf($me);
    $second = sync($me, $decks)->assertOk();

    expect(namesOf($me))->toBe($first)
        ->and($second->json('report.added'))->toBe([])
        ->and($second->json('report.earlierCopies'))->toBe([]);
});

it('adds a deck whose id another user holds under a new id, leaving the other deck alone', function (): void {
    $me = User::factory()->create();
    $owner = User::factory()->create();
    $theirs = accountDeck($owner, 'clash', 'Theirs', [['MEG', '114', 3]], '2026-11-30 10:00:00');

    $response = sync($me, [sent('clash', 'Mine', [['JTG', '097', 4]], '2026-11-30T11:00:00.000Z')])->assertOk();

    $newId = $response->json('report.movedIds.clash');
    expect($newId)->toBeString()->not->toBe('clash');
    expect($response->json('report.added'))->toBe([$newId]);
    expect(namesOf($me))->toBe(['Mine']);
    expect($theirs->fresh()->name)->toBe('Theirs');
    expect(json_encode($response->json()))->not->toContain('Theirs');
});

it('rejects a sync that would leave the account over 50 decks and writes nothing', function (): void {
    $me = User::factory()->create();
    Deck::factory()->count(49)->create(['user_id' => $me->id]);

    sync($me, [
        sent('one', 'One', [], '2026-11-30T11:00:00.000Z'),
        sent('two', 'Two', [], '2026-11-30T11:00:00.000Z'),
    ])->assertStatus(422);

    $this->actingAs($me);
    expect(Deck::query()->count())->toBe(49);
});

it('rejects a malformed sync payload and writes nothing', function (array $body): void {
    $me = User::factory()->create();

    $this->actingAs($me)->postJson('/decks/sync.json', $body)->assertStatus(422);

    expect(Deck::withoutGlobalScope(TenantScope::class)->count())->toBe(0);
})->with([
    'more than 50 decks' => [['decks' => array_map(fn (int $i): array => sent("d{$i}", 'x', [], '2026-11-30T11:00:00.000Z'), range(1, 51))]],
    'the same id twice' => [['decks' => [sent('a', 'x', [], '2026-11-30T11:00:00.000Z'), sent('a', 'y', [], '2026-11-30T11:00:00.000Z')]]],
    'a time that is not a time' => [['decks' => [sent('a', 'x', [], 'yesterday-ish')]]],
    'an id with a dot' => [['decks' => [sent('a.b', 'x', [], '2026-11-30T11:00:00.000Z')]]],
    'a deck over 60 cards' => [['decks' => [sent('a', 'x', [['MEG', '1', 40], ['MEG', '2', 21]], '2026-11-30T11:00:00.000Z')]]],
    'an unknown deck key' => [['decks' => [sent('a', 'x', [], '2026-11-30T11:00:00.000Z') + ['birthdate' => '2010-01-01']]]],
    'an unknown top-level key' => [['decks' => [], 'user_id' => 1]],
    'no decks key' => [[]],
]);

it('rejects an edit time that is not an ISO-8601 time in a sane range, and writes nothing', function (string $at): void {
    $me = User::factory()->create();

    sync($me, [sent('a', 'x', [], $at)])->assertStatus(422);

    expect(Deck::withoutGlobalScope(TenantScope::class)->count())->toBe(0);
})->with(['year zero' => '0000-01-01T00:00:00.000Z', 'negative year' => '-0001-01-01T00:00:00Z', 'a word' => 'tomorrow', 'a US date' => '12/01/2026', 'far future' => '2999-01-01T00:00:00Z']);

it('accepts the browser\'s own toISOString format and an offset time', function (string $at): void {
    sync(User::factory()->create(), [sent('a', 'x', [], $at)])->assertOk();
})->with(['toISOString' => '2026-11-30T11:00:00.000Z', 'offset' => '2026-11-30T05:00:00-06:00', 'no millis' => '2026-11-30T11:00:00Z']);
