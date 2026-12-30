<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Tcgdex;

/**
 * Typed reads over decoded tcgdex JSON, whether it just arrived or was stored
 * in cards.raw. A field that is missing or of another type reads as null (an
 * empty array for map()), so a caller never has to trust the payload's shape.
 */
final class TcgdexPayload
{
    public static function string(mixed $data, string $key): ?string
    {
        $value = self::value($data, $key);

        return is_string($value) ? $value : null;
    }

    public static function int(mixed $data, string $key): ?int
    {
        $value = self::value($data, $key);

        return is_int($value) ? $value : null;
    }

    /** An amount as tcgdex sent it: an int, a float or a numeric string. */
    public static function number(mixed $data, string $key): int|float|string|null
    {
        $value = self::value($data, $key);

        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? $value : null;
    }

    /** @return array<array-key, mixed> */
    public static function map(mixed $data, string $key): array
    {
        $value = self::value($data, $key);

        return is_array($value) ? $value : [];
    }

    private static function value(mixed $data, string $key): mixed
    {
        return is_array($data) ? ($data[$key] ?? null) : null;
    }
}
