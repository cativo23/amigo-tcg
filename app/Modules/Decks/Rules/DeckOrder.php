<?php

declare(strict_types=1);

namespace App\Modules\Decks\Rules;

use Collator;
use RuntimeException;

/**
 * The deck order shown on screen and printed: Pokémon first with each
 * evolution line kept together (basic first, lines by total copies), then
 * Trainers, then Energy, with entries the index no longer has last. Names
 * compare with the en-US ICU collation, the one the browser's rules pin, so a
 * deck is listed the same way on both sides.
 *
 * @phpstan-type Entry array{s: string, c: string, q: int}
 * @phpstan-type Card array<string, mixed>
 * @phpstan-type Resolved array{entry: Entry, card: Card}
 * @phpstan-type Line array{root: string, items: list<Resolved>}
 * @phpstan-type Sorted array{pokemon: list<Entry>, trainer: list<Entry>, energy: list<Entry>, unavailable: list<Entry>}
 */
final class DeckOrder
{
    private static ?Collator $collator = null;

    /**
     * @param  list<Entry>  $deck
     * @param  callable(string, string): (array<string, mixed>|null)  $lookup
     * @return Sorted
     */
    public static function sort(array $deck, callable $lookup): array
    {
        $groups = ['P' => [], 'T' => [], 'E' => []];
        $unavailable = [];
        foreach ($deck as $entry) {
            $card = $lookup($entry['s'], $entry['c']);
            if ($card === null) {
                $unavailable[] = $entry;

                continue;
            }
            $groups[(string) $card['k']][] = ['entry' => $entry, 'card' => $card];
        }

        return [
            'pokemon' => self::sortPokemon($groups['P']),
            'trainer' => self::entries(self::stable($groups['T'], self::byQuantityThenName(self::nameTotals($groups['T'])))),
            'energy' => self::entries(self::stable($groups['E'], self::byQuantityThenName(self::nameTotals($groups['E'])))),
            'unavailable' => $unavailable,
        ];
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function sortNames(array $names): array
    {
        usort($names, self::compare(...));

        return $names;
    }

    /**
     * @param  list<Resolved>  $items
     * @return list<Entry>
     */
    private static function sortPokemon(array $items): array
    {
        $present = [];
        foreach ($items as $item) {
            $present[(string) $item['card']['n']] = true;
        }

        $firstOf = function (string $name) use ($items): ?array {
            foreach ($items as $item) {
                if ($item['card']['n'] === $name) {
                    return $item['card'];
                }
            }

            return null;
        };

        $rootOf = function (string $name) use ($firstOf, $present): string {
            $seen = [];
            while (true) {
                $parent = $firstOf($name)['p'] ?? null;
                if (! is_string($parent) || $parent === '' || ! isset($present[$parent]) || isset($seen[$parent])) {
                    return $name;
                }
                $seen[$name] = true;
                $name = $parent;
            }
        };

        $depthOf = function (string $name) use ($firstOf, $present): int {
            $depth = 0;
            $seen = [];
            while (! isset($seen[$name])) {
                $seen[$name] = true;
                $parent = $firstOf($name)['p'] ?? null;
                if (! is_string($parent) || $parent === '' || ! isset($present[$parent])) {
                    break;
                }
                $depth++;
                $name = $parent;
            }

            return $depth;
        };

        // Grouped by position, not by root as an array key: a name like "2" would turn the key into an int.
        $roots = [];
        $members = [];
        $position = [];
        foreach ($items as $item) {
            $root = $rootOf((string) $item['card']['n']);
            if (! isset($position[$root])) {
                $position[$root] = count($roots);
                $roots[] = $root;
                $members[] = [];
            }
            $members[$position[$root]][] = $item;
        }
        /** @var list<Line> $lines */
        $lines = array_map(fn (string $root, array $group): array => ['root' => $root, 'items' => $group], $roots, $members);

        $byName = self::byQuantityThenName(self::nameTotals($items));
        $total = fn (array $line): int => array_sum(array_map(fn (array $i): int => $i['entry']['q'], $line));

        $lines = self::stable($lines, fn (array $a, array $b): int => ($total($b['items']) <=> $total($a['items'])) ?: self::compare($a['root'], $b['root']));

        $out = [];
        foreach ($lines as $line) {
            $line = self::stable($line['items'], fn (array $a, array $b): int => ($depthOf((string) $a['card']['n']) <=> $depthOf((string) $b['card']['n'])) ?: $byName($a, $b));
            array_push($out, ...self::entries($line));
        }

        return $out;
    }

    /**
     * Copies per card name across every printing: the rules count by name, so the order does too.
     *
     * @param  list<Resolved>  $items
     * @return array<string, int>
     */
    private static function nameTotals(array $items): array
    {
        $totals = [];
        foreach ($items as $item) {
            $name = (string) $item['card']['n'];
            $totals[$name] = ($totals[$name] ?? 0) + $item['entry']['q'];
        }

        return $totals;
    }

    /**
     * Name total first (so printings of one name stay together), then the printing's own quantity.
     *
     * @param  array<string, int>  $totals
     * @return callable(Resolved, Resolved): int
     */
    private static function byQuantityThenName(array $totals): callable
    {
        return fn (array $a, array $b): int => (($totals[(string) $b['card']['n']] ?? 0) <=> ($totals[(string) $a['card']['n']] ?? 0))
            ?: self::compare((string) $a['card']['n'], (string) $b['card']['n'])
            ?: ($b['entry']['q'] <=> $a['entry']['q'])
            ?: self::compare((string) $a['card']['s'], (string) $b['card']['s'])
            ?: self::compare((string) $a['card']['c'], (string) $b['card']['c']);
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @param  callable(T, T): int  $compare
     * @return list<T>
     */
    private static function stable(array $items, callable $compare): array
    {
        usort($items, $compare);

        return $items;
    }

    /**
     * @param  list<Resolved>  $items
     * @return list<Entry>
     */
    private static function entries(array $items): array
    {
        return array_map(fn (array $item): array => $item['entry'], $items);
    }

    private static function compare(string $a, string $b): int
    {
        self::$collator ??= new Collator('en_US');

        $result = self::$collator->compare($a, $b);
        if ($result === false) {
            throw new RuntimeException('The en-US collation could not compare two card names.');
        }

        return $result;
    }
}
