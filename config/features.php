<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Feature flags
|--------------------------------------------------------------------------
|
| Switches for pages that are built behind a flag and shown once they are
| ready. Each is off unless its environment variable says otherwise.
|
| decks: the deck builder. While it is off the pages /decks and /decks/{id}
| answer 404 and the "Decks" entry is absent from the gallery navigation.
*/

return [
    'decks' => filter_var(env('FEATURE_DECKS', false), FILTER_VALIDATE_BOOLEAN),
];
