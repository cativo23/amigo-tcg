<?php

declare(strict_types=1);

namespace App\Modules\Decks\Rules;

use stdClass;

/**
 * The deck-editing rules: 60 cards, 4 copies of a name (Basic Energy
 * exempt). A deck is a list of `['s' => set code, 'c' => number, 'q' => quantity]`
 * and a card is an index entry (short keys, see the Standard index).
 *
 * @phpstan-type Entry array{s: string, c: string, q: int}
 * @phpstan-type Card array{n: string, f: string, s: string, c: string, i: string, k: string, m?: string, b?: int, a?: int, r?: int, x?: int, e?: int, p?: string}
 * @phpstan-type Lookup callable(string, string): (Card|null)
 * @phpstan-type Result array{deck: list<Entry>, blocked?: 'total'|'copies'}
 */
final class DeckRules
{
    public const MAX_DECK = 60;

    public const MAX_COPIES = 4;

    /** @param list<Entry> $deck */
    public static function totalOf(array $deck): int
    {
        return array_sum(array_column($deck, 'q'));
    }

    /**
     * @param  list<Entry>  $deck
     * @param  Card  $card
     * @param  Lookup  $lookup
     * @return Result
     */
    public static function addCard(array $deck, array $card, callable $lookup): array
    {
        if (self::totalOf($deck) >= self::MAX_DECK) {
            return ['deck' => $deck, 'blocked' => 'total'];
        }
        if (empty($card['e']) && self::copiesOf($deck, $card['n'], $lookup) >= self::MAX_COPIES) {
            return ['deck' => $deck, 'blocked' => 'copies'];
        }

        $found = false;
        $next = array_map(function (array $entry) use ($card, &$found): array {
            if ($entry['s'] === $card['s'] && $entry['c'] === $card['c']) {
                $found = true;
                $entry['q']++;
            }

            return $entry;
        }, $deck);
        if (! $found) {
            $next[] = ['s' => $card['s'], 'c' => $card['c'], 'q' => 1];
        }

        return ['deck' => $next];
    }

    /**
     * @param  list<Entry>  $deck
     * @return list<Entry>
     */
    public static function removeOne(array $deck, string $s, string $c): array
    {
        $next = [];
        foreach ($deck as $entry) {
            if ($entry['s'] === $s && $entry['c'] === $c) {
                if ($entry['q'] > 1) {
                    $entry['q']--;
                    $next[] = $entry;
                }

                continue;
            }
            $next[] = $entry;
        }

        return $next;
    }

    /**
     * @param  list<Entry>  $deck
     * @return list<Entry>
     */
    public static function removeAll(array $deck, string $s, string $c): array
    {
        return array_values(array_filter($deck, fn (array $e): bool => ! ($e['s'] === $s && $e['c'] === $c)));
    }

    /**
     * Sets a printing's quantity directly (typed by hand), cut down to what the rules allow.
     *
     * @param  list<Entry>  $deck
     * @param  Lookup  $lookup
     * @return Result
     */
    public static function setQuantity(array $deck, string $s, string $c, int|float|null $wanted, callable $lookup): array
    {
        $current = null;
        foreach ($deck as $entry) {
            if ($entry['s'] === $s && $entry['c'] === $c) {
                $current = $entry;
                break;
            }
        }
        $card = $lookup($s, $c);
        if ($current === null || $card === null || $wanted === null || ! is_finite((float) $wanted)) {
            return ['deck' => $deck];
        }

        $q = floor((float) $wanted);
        if ($q <= 0) {
            return ['deck' => self::removeAll($deck, $s, $c)];
        }

        $blocked = null;
        if (empty($card['e'])) {
            $others = 0;
            foreach ($deck as $entry) {
                $other = ! ($entry['s'] === $s && $entry['c'] === $c) ? $lookup($entry['s'], $entry['c']) : null;
                if ($other !== null && $other['n'] === $card['n']) {
                    $others += $entry['q'];
                }
            }
            if ($q > self::MAX_COPIES - $others) {
                $q = max(self::MAX_COPIES - $others, 0);
                $blocked = 'copies';
            }
        }

        $room = self::MAX_DECK - (self::totalOf($deck) - $current['q']);
        if ($q > $room) {
            $q = max($room, 0);
            $blocked = 'total';
        }

        if ($q <= 0) {
            $result = ['deck' => self::removeAll($deck, $s, $c)];
        } else {
            $result = ['deck' => array_map(
                fn (array $e): array => $e['s'] === $s && $e['c'] === $c ? ['s' => $e['s'], 'c' => $e['c'], 'q' => (int) $q] : $e,
                $deck,
            )];
        }

        return $blocked === null ? $result : $result + ['blocked' => $blocked];
    }

    /**
     * Merges entries of the same printing, caps each quantity at MAX_DECK and drops anything below 1.
     *
     * @param  list<Entry>  $deck
     * @return list<Entry>
     */
    public static function normalizeDeck(array $deck): array
    {
        $merged = [];
        foreach ($deck as $entry) {
            $key = $entry['s']."\0".$entry['c'];
            if (isset($merged[$key])) {
                $merged[$key]['q'] += $entry['q'];
            } else {
                $merged[$key] = ['s' => $entry['s'], 'c' => $entry['c'], 'q' => $entry['q']];
            }
        }

        $out = [];
        foreach ($merged as $entry) {
            $entry['q'] = min($entry['q'], self::MAX_DECK);
            if ($entry['q'] >= 1) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * Never throws: anything unreadable becomes an empty deck, and malformed entries are dropped.
     *
     * @return list<Entry>
     */
    public static function restoreDeck(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $parsed = json_decode($raw);
        if (! is_array($parsed)) {
            return [];
        }

        $entries = [];
        foreach ($parsed as $e) {
            if (! $e instanceof stdClass || ! isset($e->s, $e->c, $e->q) || ! is_string($e->s) || ! is_string($e->c)) {
                continue;
            }
            $q = $e->q;
            $integral = is_int($q) || (is_float($q) && is_finite($q) && floor($q) === $q);
            if (! $integral || $q < 1) {
                continue;
            }
            $entries[] = ['s' => $e->s, 'c' => $e->c, 'q' => (int) min($q, self::MAX_DECK)];
        }

        return self::normalizeDeck($entries);
    }

    /**
     * Copies of a card name across every printing in the deck.
     *
     * @param  list<Entry>  $deck
     * @param  Lookup  $lookup
     */
    private static function copiesOf(array $deck, string $name, callable $lookup): int
    {
        $n = 0;
        foreach ($deck as $entry) {
            $card = $lookup($entry['s'], $entry['c']);
            if ($card !== null && $card['n'] === $name) {
                $n += $entry['q'];
            }
        }

        return $n;
    }
}
