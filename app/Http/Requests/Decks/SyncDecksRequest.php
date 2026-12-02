<?php

declare(strict_types=1);

namespace App\Http\Requests\Decks;

use App\Modules\Decks\Http\DeckPayload;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * @phpstan-import-type SyncDeck from \App\Modules\Decks\Rules\DeckSyncMerge
 */
final class SyncDecksRequest extends FormRequest
{
    /** An ISO-8601 time from 2000 to 2099, the shape `Date.prototype.toISOString()` writes (offsets allowed). */
    private const ISO_TIME = '/^20[0-9]{2}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,6})?(Z|[+-][0-9]{2}:[0-9]{2})$/D';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>|string> */
    public function rules(): array
    {
        // Only the list itself: each deck is checked in after(), in one pass, because wildcard rules make
        // the validator flatten every card of every deck first.
        return [
            'decks' => ['present', 'array', 'list', 'max:'.config('decks.limits.decks')],
        ];
    }

    protected function prepareForValidation(): void
    {
        $decks = $this->input('decks');
        if (! is_array($decks)) {
            return;
        }
        $this->merge(['decks' => array_map(
            fn (mixed $deck): mixed => is_array($deck) && array_key_exists('name', $deck) ? ['name' => DeckPayload::cleanName($deck['name'])] + $deck : $deck,
            $decks,
        )]);
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['decks']) as $key) {
                $validator->errors()->add((string) $key, "The {$key} field is not accepted.");
            }
            $decks = $this->input('decks');
            // Over the cap the rules have already failed; scanning thousands of entries would only fill the error bag.
            if (! is_array($decks) || count($decks) > (int) config('decks.limits.decks')) {
                return;
            }
            $ids = [];
            foreach ($decks as $i => $deck) {
                if (! is_array($deck)) {
                    $validator->errors()->add("decks.{$i}", 'Each deck must be an object.');

                    continue;
                }
                DeckPayload::checkShape($validator, $deck, "decks.{$i}.");
                DeckPayload::check($validator, $deck, "decks.{$i}.");
                $id = $deck['id'] ?? null;
                if (! is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) {
                    $validator->errors()->add("decks.{$i}.id", 'The deck id is not valid.');
                }
                $at = $deck['updatedAt'] ?? null;
                if (! is_string($at) || preg_match(self::ISO_TIME, $at) !== 1 || strtotime($at) === false) {
                    $validator->errors()->add("decks.{$i}.updatedAt", 'The edit time is not a time.');
                }
                if (is_string($id) && isset($ids[$id])) {
                    $validator->errors()->add("decks.{$i}.id", 'Each deck id can appear only once.');
                }
                $ids[is_string($id) ? $id : ''] = true;
            }
        }];
    }

    /** @return list<SyncDeck> */
    public function decks(): array
    {
        /** @var list<SyncDeck> $decks */
        $decks = array_values($this->validated()['decks']);

        return $decks;
    }
}
