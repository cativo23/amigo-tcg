<?php

declare(strict_types=1);

use App\Modules\Decks\Rules\DeckSyncMerge;
use Carbon\CarbonImmutable;

function deckOf(string $id, string $name, array $cards, string $at): array
{
    return ['id' => $id, 'name' => $name, 'cards' => array_map(fn (array $c): array => ['s' => $c[0], 'c' => $c[1], 'q' => $c[2]], $cards), 'updatedAt' => $at];
}

function plan(array $server, array $sent, string $now = '2026-12-01T12:00:00.000Z'): array
{
    $n = 0;

    return DeckSyncMerge::plan($server, $sent, CarbonImmutable::parse($now), function () use (&$n): string {
        $n++;

        return "copy{$n}";
    });
}

const T1 = '2026-12-01T10:00:00.000Z';
const T2 = '2026-12-01T11:00:00.000Z';

it('adds a browser deck the account does not have, under the same id', function (): void {
    $result = plan([], [deckOf('a', 'Zoroark', [['JTG', '097', 4]], T1)]);

    expect(array_column($result['add'], 'id'))->toBe(['a'])
        ->and($result['update'])->toBe([])->and($result['copies'])->toBe([]);
});

it('leaves a deck alone when both sides hold the same name and cards, in any order and at any time', function (): void {
    $server = [deckOf('a', 'Zoroark', [['JTG', '097', 4], ['MEG', '131', 3]], T1)];
    $sent = [deckOf('a', 'Zoroark', [['MEG', '131', 3], ['JTG', '097', 4]], T2)];

    expect(plan($server, $sent)['unchanged'])->toBe(['a']);
});

it('takes a newer browser rename without an earlier copy when the cards are the same', function (): void {
    $result = plan([deckOf('a', 'Old', [['JTG', '097', 4]], T1)], [deckOf('a', 'New', [['JTG', '097', 4]], T2)]);

    expect(array_column($result['update'], 'name'))->toBe(['New'])->and($result['copies'])->toBe([]);
});

it('keeps the account name when the account is newer and only the name differs', function (): void {
    $result = plan([deckOf('a', 'Server', [['JTG', '097', 4]], T2)], [deckOf('a', 'Browser', [['JTG', '097', 4]], T1)]);

    expect($result['unchanged'])->toBe(['a'])->and($result['copies'])->toBe([]);
});

it('takes the newer browser deck and saves the account version as an earlier copy', function (): void {
    $result = plan([deckOf('a', 'Zoroark', [['JTG', '097', 4]], T1)], [deckOf('a', 'Zoroark', [['JTG', '097', 3]], T2)]);

    expect($result['update'][0]['cards'])->toBe([['s' => 'JTG', 'c' => '097', 'q' => 3]])
        ->and($result['copies'])->toBe([[
            'id' => 'copy1', 'name' => 'Zoroark (earlier copy)', 'cards' => [['s' => 'JTG', 'c' => '097', 'q' => 4]], 'updatedAt' => T1, 'copyOf' => 'a',
        ]]);
});

it('keeps the newer account deck and saves the browser version as an earlier copy', function (): void {
    $result = plan([deckOf('a', 'Zoroark', [['JTG', '097', 4]], T2)], [deckOf('a', 'Mine', [['JTG', '097', 3]], T1)]);

    expect($result['unchanged'])->toBe(['a'])
        ->and($result['update'])->toBe([])
        ->and($result['copies'][0])->toMatchArray(['name' => 'Mine (earlier copy)', 'copyOf' => 'a', 'updatedAt' => T1]);
});

it('treats equal times as the account being newer', function (): void {
    $result = plan([deckOf('a', 'S', [['JTG', '097', 4]], T1)], [deckOf('a', 'B', [['JTG', '097', 3]], T1)]);

    expect($result['update'])->toBe([])->and($result['copies'][0]['name'])->toBe('B (earlier copy)');
});

it('cuts a long name so the earlier copy still fits in 60 characters', function (): void {
    $long = str_repeat('a', 60);
    $result = plan([deckOf('a', $long, [['JTG', '097', 4]], T2)], [deckOf('a', $long, [['JTG', '097', 3]], T1)]);

    expect($result['copies'][0]['name'])->toBe(str_repeat('a', 45).' (earlier copy)')
        ->and(mb_strlen($result['copies'][0]['name']))->toBe(60);
});

it('does not make the same earlier copy twice: an identical deck already on the account counts as kept', function (): void {
    $server = [
        deckOf('a', 'Zoroark', [['JTG', '097', 4]], T2),
        deckOf('x', 'Mine (earlier copy)', [['JTG', '097', 3]], T1),
    ];

    $result = plan($server, [deckOf('a', 'Mine', [['JTG', '097', 3]], T1)]);

    expect($result['copies'])->toBe([])->and($result['unchanged'])->toBe(['a']);
});

it('stores a browser time from the future as now, so a wrong clock cannot win every later sync', function (): void {
    $result = plan([], [deckOf('a', 'Z', [], '2030-01-01T00:00:00.000Z')]);

    expect($result['add'][0]['updatedAt'])->toBe('2026-12-01T12:00:00.000Z');
});

it('never names an account deck the browser did not send', function (): void {
    $result = plan([deckOf('other', 'Kept', [['JTG', '097', 4]], T1)], [deckOf('a', 'New', [], T1)]);

    expect(json_encode($result))->not->toContain('"other"')->not->toContain('Kept');
});

it('counts how many decks the account would hold after the merge', function (): void {
    $server = [deckOf('a', 'S', [['JTG', '097', 4]], T2)];
    $sent = [deckOf('a', 'B', [['JTG', '097', 3]], T1), deckOf('b', 'New', [], T1)];

    expect(DeckSyncMerge::totalAfter($server, plan($server, $sent)))->toBe(3);
});
