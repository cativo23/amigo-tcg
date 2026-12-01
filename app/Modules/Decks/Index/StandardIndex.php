<?php

declare(strict_types=1);

namespace App\Modules\Decks\Index;

use JsonException;

/** The committed Standard card index and the metadata (date, hash, count) written with it. */
final class StandardIndex
{
    public const FILE = 'standard-index.json';

    public const META_FILE = 'index-meta.json';

    public function path(): string
    {
        return rtrim((string) config('decks.data_path'), '/').'/'.self::FILE;
    }

    public function metaPath(): string
    {
        return rtrim((string) config('decks.data_path'), '/').'/'.self::META_FILE;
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
     * @return array{date: string, hash: string, count: int}
     *
     * @throws JsonException
     */
    public function meta(): array
    {
        /** @var array{date: string, hash: string, count: int} $meta */
        $meta = json_decode((string) file_get_contents($this->metaPath()), true, 8, JSON_THROW_ON_ERROR);

        return $meta;
    }
}
