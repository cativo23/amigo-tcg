<?php

declare(strict_types=1);

namespace App\Modules\Decks\Http;

use Illuminate\Validation\Validator;

/**
 * The shape and caps of a deck sent by the browser, shared by the save and
 * sync requests. Anything outside it is rejected, never trimmed: an unknown
 * key could be a player name or a reference to a stored row.
 */
final class DeckPayload
{
    public const DECK_KEYS = ['name', 'cards'];

    public const CARD_KEYS = ['s', 'c', 'q'];

    private const SET_CODE = '/^[A-Za-z0-9:-]{1,16}$/D';

    private const NUMBER = '/^[A-Za-z]{0,3}[0-9]{1,4}[A-Za-z]{0,3}$/D';

    /** One of the `decks.limits` caps. */
    public static function limit(string $name): int
    {
        return config()->integer("decks.limits.{$name}");
    }

    /**
     * @return array<string, list<string>|string>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'name' => ['required', 'string', 'min:1', 'max:'.self::limit('name')],
            // The entries themselves are checked in check(), in one pass: wildcard rules over up to
            // 3,000 entries made a full sync spend seconds in validation.
            $prefix.'cards' => ['present', 'array', 'max:'.self::limit('lines')],
        ];
    }

    /**
     * The name and the card list, for a deck validated without wildcard rules (the sync request).
     *
     * @param  array<array-key, mixed>  $deck
     */
    public static function checkShape(Validator $validator, array $deck, string $path): void
    {
        $longest = self::limit('name');
        $lines = self::limit('lines');
        $name = $deck['name'] ?? null;
        if (! is_string($name) || $name === '' || mb_strlen($name) > $longest) {
            $validator->errors()->add("{$path}name", "The name must be 1 to {$longest} characters.");
        }
        $cards = $deck['cards'] ?? null;
        if (! is_array($cards) || ! array_is_list($cards)) {
            $validator->errors()->add("{$path}cards", 'The cards must be a list.');
        } elseif (count($cards) > $lines) {
            $validator->errors()->add("{$path}cards", "A deck holds at most {$lines} card lines.");
        }
    }

    /** Collapses runs of whitespace in the name, the way the browser store does. */
    public static function cleanName(mixed $name): mixed
    {
        return is_string($name) ? trim((string) preg_replace('/\s+/u', ' ', $name)) : $name;
    }

    /**
     * Each card entry, unknown keys, repeated printings and more cards than a deck holds.
     *
     * @param  array<array-key, mixed>  $deck
     */
    public static function check(Validator $validator, array $deck, string $path): void
    {
        $allowed = array_merge(self::DECK_KEYS, $path === '' ? [] : ['id', 'updatedAt']);
        foreach (array_diff(array_keys($deck), $allowed) as $key) {
            $validator->errors()->add($path.$key, "The {$key} field is not accepted.");
        }

        $cards = $deck['cards'] ?? null;
        if (! is_array($cards) || count($cards) > self::limit('lines')) {
            if (is_array($cards)) {
                $validator->errors()->add("{$path}cards", 'A deck holds at most '.self::limit('lines').' card lines.');
            }

            return;
        }

        $seen = [];
        $total = 0;
        $most = self::limit('cards');
        foreach ($cards as $i => $card) {
            $at = "{$path}cards.{$i}";
            if (! is_array($card)) {
                $validator->errors()->add($at, 'Each card must be an object with s, c and q.');

                continue;
            }
            foreach (array_diff(array_keys($card), self::CARD_KEYS) as $key) {
                $validator->errors()->add("{$at}.{$key}", "The {$key} field is not accepted.");
            }
            $s = $card['s'] ?? null;
            $c = $card['c'] ?? null;
            $q = $card['q'] ?? null;
            if (! is_string($s) || preg_match(self::SET_CODE, $s) !== 1) {
                $validator->errors()->add("{$at}.s", 'The set code is not valid.');
            }
            if (! is_string($c) || preg_match(self::NUMBER, $c) !== 1) {
                $validator->errors()->add("{$at}.c", 'The collector number is not valid.');
            }
            if (! is_int($q) || $q < 1 || $q > $most) {
                $validator->errors()->add("{$at}.q", "The quantity must be a whole number from 1 to {$most}.");
            } else {
                $total += $q;
            }
            $printing = (is_string($s) ? $s : '').'|'.(is_string($c) ? $c : '');
            if (isset($seen[$printing])) {
                $validator->errors()->add($at, 'A printing can appear only once in a deck.');
            }
            $seen[$printing] = true;
        }

        if ($total > $most) {
            $validator->errors()->add("{$path}cards", "A deck holds at most {$most} cards.");
        }
    }
}
