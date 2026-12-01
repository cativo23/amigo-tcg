<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Modules\Decks\Models\Deck;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

final class DeckFactory extends Factory
{
    protected $model = Deck::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'client_id' => Str::lower(Str::random(21)),
            'name' => 'My deck',
            'format' => 'standard',
            'visibility' => 'private',
        ];
    }
}
