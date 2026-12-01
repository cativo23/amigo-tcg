<?php

declare(strict_types=1);

use App\Modules\Decks\Index\TcgdexNotFound;
use App\Modules\Decks\Index\TcgdexSource;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->cache = sys_get_temp_dir().'/tcgdex-src-'.bin2hex(random_bytes(4));
});

afterEach(fn () => File::deleteDirectory($this->cache));

test('the default retry policy rides out a tcgdex outage of about half a minute', function () {
    $attempts = (int) config('decks.attempts');
    $waited = 0;
    for ($k = 0; $k < $attempts - 1; $k++) {
        $waited += (int) config('decks.backoff_ms') * (2 ** $k);
    }

    expect($waited)->toBeGreaterThanOrEqual(30_000);
});

test('a request that fails with 503 several times is retried until it succeeds', function () {
    Http::fake(['*' => Http::sequence()
        ->push('', 503)->push('', 503)->push('', 503)->push('', 503)->push('', 503)
        ->push(['id' => 'x'], 200)]);

    $source = new TcgdexSource('https://tcgdex.test/v2/en', $this->cache, attempts: 6, backoffMs: 0);

    expect($source->get('/cards/x'))->toBe(['id' => 'x']);
    Http::assertSentCount(6);
});

test('a request that keeps failing stops after the configured attempts and names the card', function () {
    Http::fake(['*' => Http::response('', 503)]);
    $source = new TcgdexSource('https://tcgdex.test/v2/en', $this->cache, attempts: 3, backoffMs: 0);

    expect(fn () => $source->get('/cards/x'))->toThrow(RuntimeException::class, '/cards/x');
    Http::assertSentCount(3);
});

test('a 404 is not retried and is not cached', function () {
    Http::fake(['*' => Http::response('', 404)]);
    $source = new TcgdexSource('https://tcgdex.test/v2/en', $this->cache, attempts: 6, backoffMs: 0);

    expect(fn () => $source->get('/cards/gone'))->toThrow(TcgdexNotFound::class);
    expect(fn () => $source->get('/cards/gone'))->toThrow(TcgdexNotFound::class);

    Http::assertSentCount(1);
    expect(glob($this->cache.'/*.json') ?: [])->toBe([]);
});
