<?php

declare(strict_types=1);

namespace App\Support;

final class Csv
{
    /**
     * Spreadsheet apps run a cell starting with = + - @ (or a tab, CR or
     * LF that precedes one) as a formula, so a note like =HYPERLINK(...)
     * would execute on open; some locales treat the full-width forms the
     * same way. A leading apostrophe makes it plain text.
     */
    public static function neutraliseFormula(string $value): string
    {
        $first = mb_substr($value, 0, 1);

        return $first !== '' && in_array($first, ['=', '+', '-', '@', "\t", "\r", "\n", '＝', '＋', '－', '＠'], true)
            ? "'".$value
            : $value;
    }
}
