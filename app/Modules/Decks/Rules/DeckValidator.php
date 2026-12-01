<?php

declare(strict_types=1);

namespace App\Modules\Decks\Rules;

/**
 * Checks a deck against the Standard deck-building rules; an empty result
 * means the deck is legal. Message text is part of the contract: the browser
 * shows the same words.
 *
 * @phpstan-import-type Entry from DeckRules
 * @phpstan-import-type Lookup from DeckRules
 *
 * @phpstan-type Issue array{code: string, severity: string, message: string, names?: list<string>}
 */
final class DeckValidator
{
    /**
     * @param  list<Entry>  $deck
     * @param  Lookup  $lookup
     * @return list<Issue>
     */
    public static function validate(array $deck, callable $lookup): array
    {
        $issues = [];

        $missing = array_values(array_filter($deck, fn (array $e): bool => $lookup($e['s'], $e['c']) === null));
        if ($missing !== []) {
            $keys = implode(', ', array_map(fn (array $e): string => $e['s'].'-'.$e['c'], $missing));
            $issues[] = [
                'code' => 'unavailable',
                'severity' => 'error',
                'message' => self::plural(count($missing), 'card')." no longer in the card list: {$keys}. Remove or replace.",
            ];
        }

        $known = [];
        foreach ($deck as $e) {
            $card = $lookup($e['s'], $e['c']);
            if ($card !== null) {
                $known[] = ['card' => $card, 'q' => $e['q']];
            }
        }

        $total = array_sum(array_column($known, 'q'));
        if ($total < DeckRules::MAX_DECK) {
            $issues[] = ['code' => 'size', 'severity' => 'error', 'message' => 'Add '.self::plural(DeckRules::MAX_DECK - $total, 'more card')." ({$total} of ".DeckRules::MAX_DECK.').'];
        } elseif ($total > DeckRules::MAX_DECK) {
            $issues[] = ['code' => 'size', 'severity' => 'error', 'message' => 'Remove '.self::plural($total - DeckRules::MAX_DECK, 'card')." ({$total} of ".DeckRules::MAX_DECK.').'];
        }

        $byName = [];
        foreach ($known as $x) {
            if (empty($x['card']['e'])) {
                $byName[(string) $x['card']['n']] = ($byName[(string) $x['card']['n']] ?? 0) + $x['q'];
            }
        }
        $over = array_map('strval', array_keys(array_filter($byName, fn (int $n): bool => $n > DeckRules::MAX_COPIES)));
        if ($over !== []) {
            $issues[] = ['code' => 'copies', 'severity' => 'error', 'message' => 'More than '.DeckRules::MAX_COPIES.' copies of: '.implode(', ', $over).'.', 'names' => $over];
        }

        if (! self::any($known, fn (array $x): bool => ! empty($x['card']['b']))) {
            $issues[] = ['code' => 'no-basic', 'severity' => 'error', 'message' => 'Add at least 1 Basic Pokémon.'];
        }
        if (self::quantityWith($known, 'a') > 1) {
            $issues[] = ['code' => 'ace-spec', 'severity' => 'error', 'message' => 'Only 1 ACE SPEC card is allowed in a deck.'];
        }
        if (self::quantityWith($known, 'r') > 1) {
            $issues[] = ['code' => 'radiant', 'severity' => 'error', 'message' => 'Only 1 Radiant Pokémon is allowed in a deck.'];
        }

        $prismOver = [];
        foreach ($known as $x) {
            $name = (string) $x['card']['n'];
            if (! empty($x['card']['x']) && ($byName[$name] ?? 0) > 1 && $x['q'] > 0) {
                $prismOver[$name] = $name;
            }
        }
        if ($prismOver !== []) {
            $names = array_values($prismOver);
            $issues[] = ['code' => 'prism', 'severity' => 'error', 'message' => 'Only 1 copy of each Prism Star card: '.implode(', ', $names).'.', 'names' => $names];
        }

        return $issues;
    }

    private static function plural(int $n, string $word): string
    {
        return "{$n} {$word}".($n === 1 ? '' : 's');
    }

    /**
     * @param  list<array{card: array<string, mixed>, q: int}>  $known
     * @param  callable(array{card: array<string, mixed>, q: int}): bool  $test
     */
    private static function any(array $known, callable $test): bool
    {
        foreach ($known as $x) {
            if ($test($x)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{card: array<string, mixed>, q: int}> $known */
    private static function quantityWith(array $known, string $flag): int
    {
        $n = 0;
        foreach ($known as $x) {
            if (! empty($x['card'][$flag])) {
                $n += $x['q'];
            }
        }

        return $n;
    }
}
