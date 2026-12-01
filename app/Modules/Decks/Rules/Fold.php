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
    private const WHITESPACE = '[\t\n\x0B\f\r \x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    public static function fold(string $input): string
    {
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
}
