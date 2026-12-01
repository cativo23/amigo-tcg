<?php

declare(strict_types=1);

namespace App\Modules\Decks\Rules;

use Normalizer;

/**
 * Card-name normalisation shared with the browser: names compare equal
 * regardless of accents, curly quotes, case and runs of whitespace.
 */
final class Fold
{
    /**
     * The whitespace set JavaScript's `\s` and `trim()` use. PCRE's `\s` is
     * ASCII-only without UCP, and the two must collapse the same characters.
     */
    public const WHITESPACE_BODY = '\t\n\x0B\f\r \x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    private const WHITESPACE = '['.self::WHITESPACE_BODY.']';

    public static function fold(string $input): string
    {
        $input = self::scrub($input);
        $text = Normalizer::normalize($input, Normalizer::FORM_D);
        if ($text === false) {
            return '';
        }

        $text = (string) preg_replace('/[\x{0300}-\x{036F}]/u', '', $text);
        $text = str_replace(["\u{2018}", "\u{2019}"], "'", $text);
        $text = mb_strtolower($text, 'UTF-8');
        $text = (string) preg_replace('/'.self::WHITESPACE.'+/u', ' ', $text);

        return trim($text, ' ');
    }

    /**
     * JavaScript's `trim()`: strips the whitespace set above from both ends. It walks the
     * characters instead of using a regex, because an end-anchored pattern over a long run of
     * whitespace is quadratic, and trimming by byte mask corrupts multibyte characters.
     */
    public static function trim(string $text): string
    {
        static $whitespace = null;
        $whitespace ??= array_flip(mb_str_split(self::expandWhitespace(), 1, 'UTF-8'));

        $chars = mb_str_split(self::scrub($text), 1, 'UTF-8');
        $start = 0;
        $end = count($chars);
        while ($start < $end && isset($whitespace[$chars[$start]])) {
            $start++;
        }
        while ($end > $start && isset($whitespace[$chars[$end - 1]])) {
            $end--;
        }

        return implode('', array_slice($chars, $start, $end - $start));
    }

    /** True when the text has no character outside the whitespace set (one pass, stops at the first). */
    public static function isBlank(string $text): bool
    {
        return preg_match('/[^'.self::WHITESPACE_BODY.']/u', self::scrub($text)) !== 1;
    }

    /** JavaScript strings are always valid UTF-16; PHP's matching functions refuse invalid UTF-8. */
    public static function scrub(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    private static function expandWhitespace(): string
    {
        $chars = ["\t", "\n", "\x0B", "\f", "\r", ' ', "\u{00A0}", "\u{1680}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}", "\u{FEFF}"];
        for ($c = 0x2000; $c <= 0x200A; $c++) {
            $chars[] = mb_chr($c, 'UTF-8');
        }

        return implode('', $chars);
    }
}
