<?php

declare(strict_types=1);

namespace App\Modules\Decks\Rules;

/**
 * Parses the text Pokémon TCG Live exports ("4 N's Zorua JTG 97") against the
 * Standard index. It never throws and never drops a line: every line comes
 * back in `lines`, matched or with the reason it was not.
 *
 * @phpstan-import-type Entry from DeckRules
 *
 * @phpstan-type Card array<string, mixed>
 * @phpstan-type Line array{raw: string, name: string, requested: int, accepted: int, via: 'set'|'name'|null, card?: Card, reason?: string}
 * @phpstan-type Preview array{error?: 'empty'|'too-large'|'no-cards', lines: list<Line>, deck: list<Entry>, requestedTotal: int, acceptedTotal: int}
 */
final class TcgLiveParser
{
    public const MAX_IMPORT_CHARS = 100_000;

    private const MAX_RAW = 200;

    /** Whitespace Decklist turns into a plain space before parsing a line. */
    /**
     * `^(\d{1,3})\s+(.+?)(?:\s+([A-Z0-9:-]+)\s+([A-Za-z]{0,3}\d+[A-Za-z]*))?$` with JavaScript's `\s`. The
     * possessive runs and the look-behind only stop a long run of whitespace from being
     * rescanned from every position (quadratic); they do not change what matches.
     */
    private const CARD_LINE = '/^([0-9]{1,3})['.Fold::WHITESPACE_BODY.']++([^\n\r\x{2028}\x{2029}]+?)(?:(?<!['.Fold::WHITESPACE_BODY.'])['.Fold::WHITESPACE_BODY.']++([A-Z0-9:-]+)['.Fold::WHITESPACE_BODY.']++([A-Za-z]{0,3}[0-9]+[A-Za-z]*))?$/uD';

    private const FIELD_SPACE = '\t\x{00A0}\x{2000}-\x{200B}\x{202F}\x{3000}\x{FEFF}';

    private const ENERGY_TYPES = [
        'G' => 'Grass', 'R' => 'Fire', 'W' => 'Water', 'L' => 'Lightning',
        'P' => 'Psychic', 'F' => 'Fighting', 'D' => 'Darkness', 'M' => 'Metal',
    ];

    /**
     * @param  list<Card>  $cards  the Standard index, in index order (the name tie-break depends on it)
     * @return Preview
     */
    public static function parse(string $text, array $cards): array
    {
        $text = Fold::scrub($text);

        if (Fold::isBlank($text)) {
            return self::empty('empty');
        }
        if (self::utf16Length($text) > self::MAX_IMPORT_CHARS) {
            return self::empty('too-large');
        }

        $bySet = [];
        $byName = [];
        foreach ($cards as $card) {
            $bySet[$card['s'].'-'.$card['c']] = $card;
            $best = $byName[$card['f']] ?? null;
            if ($best === null || strcmp((string) ($card['m'] ?? ''), (string) ($best['m'] ?? '')) >= 0) {
                $byName[$card['f']] = $card;
            }
        }
        $lookup = fn (string $s, string $c): ?array => $bySet["{$s}-{$c}"] ?? null;

        $lines = [];
        $deck = [];
        $sawCard = false;

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $rawLine) {
            $line = Fold::trim((string) preg_replace('/ {2,}/', ' ', (string) preg_replace('/['.self::FIELD_SPACE.']/u', ' ', $rawLine)));
            if ($line === '') {
                continue;
            }
            $folded = Fold::fold($line);
            if (preg_match('/^(pokemon|trainer|energy) *:/', $folded) === 1 || preg_match('/^total cards *:/', $folded) === 1) {
                continue;
            }

            $raw = self::utf16Length($line) > self::MAX_RAW ? self::cutUtf16($line, self::MAX_RAW).'…' : $line;
            $m = [];
            if (preg_match(self::CARD_LINE, $line, $m) !== 1) {
                $lines[] = ['raw' => $raw, 'name' => $raw, 'requested' => 0, 'accepted' => 0, 'via' => null, 'reason' => 'Not a card line (expected "4 Card Name SET 123")'];

                continue;
            }
            $sawCard = true;
            $requested = (int) $m[1];
            $name = self::expandEnergy(str_replace(["\u{2018}", "\u{2019}"], "'", $m[2]));
            $set = $m[3] ?? '';
            $num = $m[4] ?? '';

            $card = null;
            $via = null;
            if ($set !== '' && $num !== '') {
                $key = $set.'-'.(preg_match('/^[0-9]+$/D', $num) === 1 ? str_pad($num, 3, '0', STR_PAD_LEFT) : $num);
                $card = $bySet[$key] ?? null;
                // A gallery number ("TG25") belongs to the sub-set the index keeps under "SET:TG".
                if ($card === null && preg_match('/^([A-Za-z]{1,3})[0-9]+[A-Za-z]*$/D', $num, $gallery) === 1) {
                    $card = $bySet[$set.':'.strtoupper($gallery[1]).'-'.$num] ?? null;
                }
                if ($card !== null) {
                    $via = 'set';
                }
            }
            if ($card === null) {
                $card = $byName[Fold::fold($name)] ?? null;
                if ($card !== null) {
                    $via = 'name';
                }
            }
            if ($card === null) {
                $lines[] = ['raw' => $raw, 'name' => $name, 'requested' => $requested, 'accepted' => 0, 'via' => null, 'reason' => 'No card with this name or set and number in the Standard index'];

                continue;
            }

            $accepted = 0;
            for ($i = 0; $i < $requested; $i++) {
                $res = DeckRules::addCard($deck, $card, $lookup);
                if (isset($res['blocked'])) {
                    break;
                }
                $deck = $res['deck'];
                $accepted++;
            }
            $out = ['raw' => $raw, 'name' => $name, 'requested' => $requested, 'accepted' => $accepted, 'via' => $via, 'card' => $card];
            if ($accepted < $requested) {
                $out['reason'] = "File says {$requested}, saved as {$accepted} to respect the deck rules";
            }
            $lines[] = $out;
        }

        if (! $sawCard) {
            return ['error' => 'no-cards'] + self::empty(null, $lines);
        }

        return [
            'lines' => $lines,
            'deck' => $deck,
            'requestedTotal' => array_sum(array_column($lines, 'requested')),
            'acceptedTotal' => array_sum(array_column($lines, 'accepted')),
        ];
    }

    /**
     * The one-line result of an import, in the preview's wording.
     *
     * @param  Preview  $preview
     */
    public static function summary(array $preview): string
    {
        return "Imported {$preview['acceptedTotal']} of {$preview['requestedTotal']} cards matched";
    }

    /**
     * @param  'empty'|'too-large'|'no-cards'|null  $error
     * @param  list<Line>  $lines
     * @return Preview
     */
    private static function empty(?string $error, array $lines = []): array
    {
        $preview = ['lines' => $lines, 'deck' => [], 'requestedTotal' => 0, 'acceptedTotal' => 0];

        return $error === null ? $preview : ['error' => $error] + $preview;
    }

    /** Basic {D} Energy -> Basic Darkness Energy; other names pass through. */
    private static function expandEnergy(string $name): string
    {
        return (string) preg_replace_callback(
            '/\{([A-Z])\}/',
            fn (array $m): string => self::ENERGY_TYPES[$m[1]] ?? $m[0],
            $name,
        );
    }

    private static function utf16Length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** The first $units UTF-16 code units of the text, the way JavaScript's `slice(0, n)` cuts it. */
    private static function cutUtf16(string $text, int $units): string
    {
        $out = '';
        $used = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $width = mb_ord($char, 'UTF-8') > 0xFFFF ? 2 : 1;
            if ($used + $width > $units) {
                break;
            }
            $out .= $char;
            $used += $width;
        }

        return $out;
    }
}
