<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Loads the parity vectors in tests/Fixtures/decks as Pest dataset rows and
 * compares results in a canonical JSON form, so a string "097" never equals
 * the integer 97 and key order never matters.
 */
final class DeckVectors
{
    /** @return array<string, array{0: array<string, mixed>, 1: mixed}> */
    public static function dataset(string $file): array
    {
        $rows = [];
        foreach (self::json($file) as $vector) {
            $name = $vector['name'];
            if (isset($rows[$name])) {
                throw new RuntimeException("Duplicate vector name in {$file}: {$name}");
            }
            $rows[$name] = [$vector['input'], $vector['expected']];
        }

        return $rows;
    }

    public static function json(string $file): mixed
    {
        return json_decode(
            (string) file_get_contents(__DIR__."/../Fixtures/decks/{$file}"),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /** @return list<array<string, mixed>> */
    public static function goldenCards(): array
    {
        static $cards = null;

        return $cards ??= self::json('cards.json');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    public static function cardsOf(array $input): array
    {
        return $input['cards'] === 'golden' ? self::goldenCards() : $input['cards'];
    }

    /** @param  list<array<string, mixed>>  $cards */
    public static function lookup(array $cards): \Closure
    {
        return function (string $s, string $c) use ($cards): ?array {
            foreach ($cards as $card) {
                if ($card['s'] === $s && $card['c'] === $c) {
                    return $card;
                }
            }

            return null;
        };
    }

    public static function canonical(mixed $value): string
    {
        return json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::sorted(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
