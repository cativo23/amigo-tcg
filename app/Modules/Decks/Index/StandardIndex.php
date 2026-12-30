<?php

declare(strict_types=1);

namespace App\Modules\Decks\Index;

use Illuminate\Support\Facades\File;
use JsonException;
use RuntimeException;

/** The committed Standard card index and the metadata (date, hash, count) written with it. */
final class StandardIndex
{
    public const FILE = 'standard-index.json';

    public const META_FILE = 'index-meta.json';

    public function path(): string
    {
        return rtrim(config()->string('decks.data_path'), '/').'/'.self::FILE;
    }

    public function metaPath(): string
    {
        return rtrim(config()->string('decks.data_path'), '/').'/'.self::META_FILE;
    }

    public function exists(): bool
    {
        return is_file($this->path()) && is_file($this->metaPath());
    }

    /** The exact bytes of the index file, as the browser and the server both read them. */
    public function json(): string
    {
        return (string) file_get_contents($this->path());
    }

    /**
     * @return array{date: string, hash: string, count: int, sets?: list<string>}
     *
     * @throws JsonException
     */
    public function meta(): array
    {
        /** @var array{date: string, hash: string, count: int, sets?: list<string>} $meta */
        $meta = json_decode((string) file_get_contents($this->metaPath()), true, 8, JSON_THROW_ON_ERROR);

        return $meta;
    }

    /**
     * Writes the index and its metadata. The metadata also records every
     * tcgdex set id seen at build time, which is what decks:check-index
     * compares against.
     *
     * @param  list<string>  $sets
     */
    public function write(string $json, string $date, string $hash, int $count, array $sets): void
    {
        File::ensureDirectoryExists(dirname($this->path()));

        $meta = "{\n  \"date\": ".json_encode($date).",\n  \"hash\": ".json_encode($hash).",\n  \"count\": {$count},\n  \"sets\": "
            .json_encode($sets, JSON_UNESCAPED_SLASHES)."\n}\n";

        // Both files are written whole to temporary names first, so a failed write never leaves
        // an index whose hash (the route's ETag) belongs to different content.
        $tmpIndex = $this->path().'.tmp';
        $tmpMeta = $this->metaPath().'.tmp';
        if (file_put_contents($tmpIndex, $json) === false || file_put_contents($tmpMeta, $meta) === false) {
            @unlink($tmpIndex);
            @unlink($tmpMeta);

            throw new RuntimeException('Could not write the index files to '.dirname($this->path()));
        }
        rename($tmpIndex, $this->path());
        rename($tmpMeta, $this->metaPath());
    }
}
