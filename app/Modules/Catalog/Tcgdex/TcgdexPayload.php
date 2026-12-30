<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Tcgdex;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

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

    /**
     * A value the caller cannot do without, as text.
     *
     * @throws RuntimeException when the field is missing or not a single value
     */
    public static function required(mixed $data, string $key): string
    {
        $value = self::scalar($data, $key);

        if ($value === null) {
            throw new RuntimeException("tcgdex sent no \"{$key}\".");
        }

        return (string) $value;
    }

    /** A single value of any scalar type, for a field tcgdex sends as text or as a number. */
    public static function scalar(mixed $data, string $key): int|float|string|bool|null
    {
        $value = self::value($data, $key);

        return is_scalar($value) ? $value : null;
    }

    /** @return array<array-key, mixed> */
    public static function map(mixed $data, string $key): array
    {
        $value = self::value($data, $key);

        return is_array($value) ? $value : [];
    }

    /**
     * A date or date-time tcgdex sent as text, null when the field is absent.
     *
     * @throws InvalidArgumentException when the field holds anything else, or
     *                                  text that is not a date
     */
    public static function timestamp(mixed $data, string $key): ?CarbonImmutable
    {
        $value = self::value($data, $key);

        if ($value === null) {
            return null;
        }

        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("\"{$key}\" is not a date string.");
        }

        return CarbonImmutable::parse($value);
    }

    private static function value(mixed $data, string $key): mixed
    {
        return is_array($data) ? ($data[$key] ?? null) : null;
    }
}
