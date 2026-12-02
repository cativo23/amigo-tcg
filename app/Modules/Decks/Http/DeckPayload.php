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

    /**
     * @return array<string, list<string>|string>
     */
    public static function rules(string $prefix = ''): array
    {
        $limits = (array) config('decks.limits');

        return [
            $prefix.'name' => ['required', 'string', 'min:1', 'max:'.$limits['name']],
            $prefix.'cards' => ['present', 'array', 'max:'.$limits['lines']],
            $prefix.'cards.*' => ['array'],
            $prefix.'cards.*.s' => ['required', 'string', 'regex:/^[A-Za-z0-9:-]{1,16}$/D'],
            $prefix.'cards.*.c' => ['required', 'string', 'regex:/^[A-Za-z]{0,3}[0-9]{1,4}[A-Za-z]{0,3}$/D'],
            $prefix.'cards.*.q' => ['required', 'integer', 'between:1,'.$limits['cards']],
        ];
    }

    /** Collapses runs of whitespace in the name, the way the browser store does. */
    public static function cleanName(mixed $name): mixed
    {
        return is_string($name) ? trim((string) preg_replace('/\s+/u', ' ', $name)) : $name;
    }

    /**
     * Unknown keys, repeated printings and more cards than a deck holds.
     *
     * @param  array<string, mixed>  $deck
     */
    public static function check(Validator $validator, array $deck, string $path): void
    {
        $allowed = array_merge(self::DECK_KEYS, $path === '' ? [] : ['id', 'updatedAt']);
        foreach (array_diff(array_keys($deck), $allowed) as $key) {
            $validator->errors()->add($path.$key, "The {$key} field is not accepted.");
        }

        $cards = $deck['cards'] ?? null;
        if (! is_array($cards)) {
            return;
        }

        $seen = [];
        $total = 0;
        foreach ($cards as $i => $card) {
            if (! is_array($card)) {
                continue;
            }
            foreach (array_diff(array_keys($card), self::CARD_KEYS) as $key) {
                $validator->errors()->add("{$path}cards.{$i}.{$key}", "The {$key} field is not accepted.");
            }
            $printing = ($card['s'] ?? '').'|'.($card['c'] ?? '');
            if (isset($seen[$printing])) {
                $validator->errors()->add("{$path}cards.{$i}", 'A printing can appear only once in a deck.');
            }
            $seen[$printing] = true;
            $total += is_numeric($card['q'] ?? null) ? (int) $card['q'] : 0;
        }

        $max = (int) config('decks.limits.cards');
        if ($total > $max) {
            $validator->errors()->add("{$path}cards", "A deck holds at most {$max} cards.");
        }
    }
}
