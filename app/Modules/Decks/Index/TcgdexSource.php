<?php

declare(strict_types=1);

namespace App\Modules\Decks\Index;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Reads tcgdex for the index builder, through a disk cache keyed by
 * sha1(request path) so a re-run sends no request. Only successful
 * responses are cached; a 404 is never cached and never retried.
 */
final class TcgdexSource
{
    /** @var array<string, true> */
    private array $missing = [];

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $cacheDir,
        private readonly int $concurrency = 8,
        private readonly int $attempts = 4,
        private readonly int $backoffMs = 500,
    ) {}

    public static function fromConfig(?string $cacheDir = null): self
    {
        return new self(
            rtrim(config()->string('tcgdex.base_url'), '/'),
            $cacheDir ?? config()->string('decks.cache_path'),
            config()->integer('decks.concurrency'),
            config()->integer('decks.attempts'),
            config()->integer('decks.backoff_ms'),
        );
    }

    /**
     * @return array<mixed>
     *
     * @throws TcgdexNotFound
     */
    public function get(string $path): array
    {
        $cached = $this->readCache($path);
        if ($cached !== null) {
            return $cached;
        }
        if (isset($this->missing[$path])) {
            throw new TcgdexNotFound("HTTP 404 for {$path}");
        }

        return $this->fetch($path, cache: true);
    }

    /** Drops one cached response (and any remembered 404) so the next read asks tcgdex again. */
    public function forget(string $path): void
    {
        unset($this->missing[$path]);
        $file = $this->cacheFile($path);
        if (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * Always asks tcgdex and never touches the cache: for checks that must see today's data.
     *
     * @return array<mixed>
     *
     * @throws TcgdexNotFound
     */
    public function fresh(string $path): array
    {
        return $this->fetch($path, cache: false);
    }

    /**
     * Fills the cache for many paths with a bounded number of requests in
     * flight. Anything that fails here is retried, with backoff, by get().
     *
     * @param  list<string>  $paths
     */
    public function prefetch(array $paths): void
    {
        $todo = array_values(array_filter(
            array_unique($paths),
            fn (string $p): bool => ! isset($this->missing[$p]) && ! is_file($this->cacheFile($p)),
        ));

        foreach (array_chunk($todo, max(1, $this->concurrency)) as $chunk) {
            $responses = Http::timeout(30)->pool(
                fn (Pool $pool): array => array_map(fn (string $p) => $pool->as($p)->get($this->baseUrl.$p), $chunk),
            );

            foreach ($chunk as $path) {
                $response = $responses[$path] ?? null;
                if (! $response instanceof Response) {
                    continue;
                }
                if ($response->status() === 404) {
                    $this->missing[$path] = true;
                } elseif ($response->successful() && $this->validJson($response->body())) {
                    $this->writeCache($path, $response->body());
                }
            }
        }
    }

    /**
     * @return array<mixed>
     *
     * @throws TcgdexNotFound
     */
    private function fetch(string $path, bool $cache): array
    {
        $last = null;
        for ($attempt = 0; $attempt < max(1, $this->attempts); $attempt++) {
            try {
                $response = Http::timeout(30)->get($this->baseUrl.$path);
                if ($response->status() === 404) {
                    $this->missing[$path] = true;
                    throw new TcgdexNotFound("HTTP 404 for {$path}");
                }
                if (! $response->successful()) {
                    throw new RuntimeException("HTTP {$response->status()} for {$path}");
                }
                $decoded = $this->decode($response->body());
                if ($cache) {
                    $this->writeCache($path, $response->body());
                }

                return $decoded;
            } catch (TcgdexNotFound $e) {
                throw $e;
            } catch (ConnectionException|RuntimeException|JsonException $e) {
                $last = $e;
                if ($this->backoffMs > 0) {
                    usleep($this->backoffMs * (2 ** $attempt) * 1000);
                }
            }
        }

        throw new RuntimeException("tcgdex request failed after {$this->attempts} attempts: {$path} ({$this->describe($last)})");
    }

    private function describe(?Throwable $e): string
    {
        return $e === null ? 'no detail' : $e->getMessage();
    }

    private function cacheFile(string $path): string
    {
        return rtrim($this->cacheDir, '/').'/'.sha1($path).'.json';
    }

    /** @return array<mixed>|null */
    private function readCache(string $path): ?array
    {
        $file = $this->cacheFile($path);
        if (! is_file($file)) {
            return null;
        }

        try {
            return $this->decode((string) file_get_contents($file));
        } catch (JsonException) {
            return null;
        }
    }

    private function writeCache(string $path, string $body): void
    {
        File::ensureDirectoryExists($this->cacheDir);
        file_put_contents($this->cacheFile($path), $body);
    }

    private function validJson(string $body): bool
    {
        try {
            $this->decode($body);

            return true;
        } catch (JsonException) {
            return false;
        }
    }

    /**
     * @return array<mixed>
     *
     * @throws JsonException
     */
    private function decode(string $body): array
    {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new JsonException('Expected a JSON object or list');
        }

        return $decoded;
    }
}
