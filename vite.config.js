import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/css/revamp.css',
                'resources/css/ui.css',
                'resources/css/decks.css',
                'resources/js/decks.js',
                'resources/css/decks-print.css',
                'resources/js/decks-print.js',
                'resources/css/collection.css',
                'resources/css/set.css',
                'resources/css/sets.css',
                'resources/css/wishlist.css',
                'resources/js/collection.js',
                'resources/css/card.css',
                'resources/js/card.js',
                'resources/css/activity.css',
                'resources/js/activity.js',
                'resources/js/landing-stage.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
