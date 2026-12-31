<?php

declare(strict_types=1);

namespace App\Modules\Collection\Support;

/** The fields of a sale or trade record that both the form and the history page take. */
final class SaleRules
{
    public const FUTURE_DATE_MESSAGE = "The date can't be in the future.";

    /** @return array<int, string> */
    public static function price(): array
    {
        // `decimal` refuses exponent notation, which `numeric` alone lets through.
        return ['nullable', 'decimal:0,2', 'min:0', 'max:999999.99'];
    }

    /**
     * The browser sends its local date, which can be a day ahead of the
     * server's: accepted up to today in the furthest-ahead time zone.
     *
     * @return array<int, string>
     */
    public static function date(): array
    {
        return ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Pacific/Kiritimati')->toDateString()];
    }

    /** @return array<int, string> */
    public static function who(): array
    {
        return ['nullable', 'string', 'max:120'];
    }

    /** @return array<int, string> */
    public static function note(): array
    {
        return ['nullable', 'string', 'max:1000'];
    }

    public static function cents(?string $price): ?int
    {
        return $price === null || $price === '' ? null : (int) round((float) $price * 100);
    }
}
