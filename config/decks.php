<?php

return [
    /*
    | Where the committed Standard index, its metadata and the set rules
    | live. The index is rebuilt on a dev machine (decks:build-index) and
    | committed, so a rotation is a reviewable diff; the server only reads it.
    */
    'data_path' => database_path('data/decks'),

    /*
    | Disk cache of tcgdex responses for the index builder, keyed by
    | sha1(request path). Delete the folder to refresh everything. Decklist's
    | own cache (.cache/tcgdex) uses the same keys and can be pointed at with
    | `decks:build-index --cache=...`. The set list is
    | cached too; `decks:build-index --fresh` re-reads it.
    */
    'cache_path' => storage_path('app/decks-tcgdex-cache'),

    'concurrency' => 8,

    'attempts' => 6,

    'backoff_ms' => 1000,

    /*
    | Caps on what the account deck endpoints accept. A payload over any of
    | them is rejected whole; nothing is trimmed. The browser store applies
    | the same name and quantity limits (resources/js/decks/limits.js).
    */
    'limits' => [
        'decks' => 50,
        'name' => 60,
        'lines' => 60,
        'cards' => 60,
        'per_minute' => 30,
    ],
];
