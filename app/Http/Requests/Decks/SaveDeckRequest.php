<?php

declare(strict_types=1);

namespace App\Http\Requests\Decks;

use App\Modules\Decks\Http\DeckPayload;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class SaveDeckRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>|string> */
    public function rules(): array
    {
        return DeckPayload::rules();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => DeckPayload::cleanName($this->input('name'))]);
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [fn (Validator $validator) => DeckPayload::check($validator, $this->all(), '')];
    }

    /** @return array{name: string, cards: list<array{s: string, c: string, q: int}>} */
    public function deck(): array
    {
        /** @var array{name: string, cards: list<array{s: string, c: string, q: int}>} $data */
        $data = $this->validated();

        return $data;
    }
}
