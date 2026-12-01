<?php

return [
    /*
    | Where the committed Standard index and its metadata live. The index is
    | rebuilt on a dev machine (decks:build-index) and committed, so a
    | rotation is a reviewable diff; the server only reads it.
    */
    'data_path' => database_path('data/decks'),
];
