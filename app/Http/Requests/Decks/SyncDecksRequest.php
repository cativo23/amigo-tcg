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
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>|string> */
    public function rules(): array
    {
        return [
            'decks' => ['present', 'array', 'max:'.config('decks.limits.decks')],
            'decks.*' => ['array'],
            'decks.*.id' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9_-]{1,64}$/D'],
            'decks.*.updatedAt' => ['required', 'string', 'date'],
            ...DeckPayload::rules('decks.*.'),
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
            if (! is_array($decks)) {
                return;
            }
            foreach ($decks as $i => $deck) {
                if (is_array($deck)) {
                    DeckPayload::check($validator, $deck, "decks.{$i}.");
                }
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
