<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Serves the cached tcgdex slice in tests/Fixtures/decks/tcgdex-slice
 * through Http::fake, so the index builder runs with no network.
 */
final class TcgdexSlice
{
    /** @param  array<string, callable(array<string, mixed>): array<string, mixed>>  $mutations  per path, e.g. '/sets/sv06.5' */
    public static function fake(array $mutations = []): void
    {
        $base = rtrim((string) config('tcgdex.base_url'), '/');
        $dir = __DIR__.'/../Fixtures/decks/tcgdex-slice';

        Http::fake(function (Request $request) use ($base, $dir, $mutations): Response|PromiseInterface {
            $path = substr($request->url(), strlen($base));
            $file = match (true) {
                $path === '/sets' => "{$dir}/sets.json",
                (bool) preg_match('#^/sets/([\w.-]+)$#', $path, $m) => "{$dir}/sets/{$m[1]}.json",
                (bool) preg_match('#^/cards/([\w.-]+)$#', $path, $m) => "{$dir}/cards/{$m[1]}.json",
                default => null,
            };
            if ($file === null || ! is_file($file)) {
                return Http::response('', 404);
            }
            $body = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (isset($mutations[$path])) {
                $body = $mutations[$path]($body);
            }

            return Http::response($body);
        });
    }
}
