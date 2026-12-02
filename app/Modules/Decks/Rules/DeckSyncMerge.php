<?php

declare(strict_types=1);

namespace App\Modules\Decks\Rules;

use Carbon\CarbonImmutable;

/**
 * What a sync does with the decks the browser sends, decided without
 * touching storage. The rule: add what the account lacks (same id); when
 * both sides hold a deck with different cards, the newer stays as the deck
 * and the older is kept as "<name> (earlier copy)". Nothing is deleted, and
 * an account deck the browser did not send is never named in the result.
 * Running the same sync again adds nothing: a copy is skipped when the
 * account already holds a deck with that name and those cards.
 *
 * @phpstan-type Card array{s: string, c: string, q: int}
 * @phpstan-type SyncDeck array{id: string, name: string, cards: list<Card>, updatedAt: string}
 * @phpstan-type Copy array{id: string, name: string, cards: list<Card>, updatedAt: string, copyOf: string}
 * @phpstan-type Plan array{add: list<SyncDeck>, update: list<SyncDeck>, copies: list<Copy>, unchanged: list<string>}
 */
final class DeckSyncMerge
{
    public const COPY_SUFFIX = ' (earlier copy)';

    private const MAX_NAME = 60;

    /**
     * @param  list<SyncDeck>  $server  the account's decks
     * @param  list<SyncDeck>  $sent  the browser's decks
     * @param  callable(): string  $newId  makes the id of an earlier copy
     * @return Plan
     */
    public static function plan(array $server, array $sent, CarbonImmutable $now, callable $newId): array
    {
        $byId = [];
        $held = [];
        foreach ($server as $deck) {
            $byId[$deck['id']] = $deck;
            $held[self::identity($deck['name'], $deck['cards'])] = true;
        }

        $plan = ['add' => [], 'update' => [], 'copies' => [], 'unchanged' => []];

        foreach ($sent as $deck) {
            $deck['updatedAt'] = self::clamp($deck['updatedAt'], $now);
            $mine = $byId[$deck['id']] ?? null;

            if ($mine === null) {
                $plan['add'][] = $deck;
                $held[self::identity($deck['name'], $deck['cards'])] = true;

                continue;
            }

            $browserNewer = self::time($deck['updatedAt'])->greaterThan(self::time($mine['updatedAt']));
            $sameCards = self::cardKey($deck['cards']) === self::cardKey($mine['cards']);

            if ($sameCards) {
                if ($browserNewer && $deck['name'] !== $mine['name']) {
                    $plan['update'][] = $deck;
                } else {
                    $plan['unchanged'][] = $deck['id'];
                }

                continue;
            }

            [$kept, $older] = $browserNewer ? [$deck, $mine] : [$mine, $deck];
            if ($browserNewer) {
                $plan['update'][] = $kept;
            } else {
                $plan['unchanged'][] = $deck['id'];
            }

            $copyName = self::copyName($older['name']);
            $identity = self::identity($copyName, $older['cards']);
            if (! isset($held[$identity])) {
                $plan['copies'][] = ['id' => $newId(), 'name' => $copyName, 'cards' => $older['cards'], 'updatedAt' => $older['updatedAt'], 'copyOf' => $deck['id']];
                $held[$identity] = true;
            }
        }

        return $plan;
    }

    /**
     * How many decks the account holds once the plan is applied.
     *
     * @param  list<SyncDeck>  $server
     * @param  Plan  $plan
     */
    public static function totalAfter(array $server, array $plan): int
    {
        return count($server) + count($plan['add']) + count($plan['copies']);
    }

    /** "<name> (earlier copy)", with the name cut so the whole stays within 60 characters. */
    public static function copyName(string $name): string
    {
        $room = self::MAX_NAME - mb_strlen(self::COPY_SUFFIX);

        return rtrim(mb_substr($name, 0, $room)).self::COPY_SUFFIX;
    }

    /** A browser clock ahead of the server's is stored as now. */
    private static function clamp(string $at, CarbonImmutable $now): string
    {
        $time = self::time($at);

        return ($time->greaterThan($now) ? $now : $time)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    private static function time(string $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at)->utc();
    }

    /** @param  list<Card>  $cards */
    private static function cardKey(array $cards): string
    {
        $rows = array_map(fn (array $c): string => $c['s']."\0".$c['c']."\0".$c['q'], $cards);
        sort($rows);

        return implode("\n", $rows);
    }

    /** @param  list<Card>  $cards */
    private static function identity(string $name, array $cards): string
    {
        return $name."\n\n".self::cardKey($cards);
    }
}
