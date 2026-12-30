<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Reads a value whose type cannot be known ahead (a cache entry, a Redis
 * reply) as the type the caller needs, falling back to a default instead of
 * coercing something that is not one.
 */
final class Cast
{
    /** A number or numeric text, which is how phpredis returns a counter. */
    public static function int(mixed $value, int $default = 0): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    public static function string(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }
}
