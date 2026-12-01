<?php

declare(strict_types=1);

namespace App\Modules\Decks\Index;

use JsonException;
use RuntimeException;

/**
 * The versioned legality data that regulation marks cannot express: a set
 * (by tcgdex id) that is legal from a date, or never. An unlisted set with
 * no mark and no reprint match stops the index build.
 *
 * @phpstan-type Rules array<string, array{legalFrom: string, note?: string}>
 */
final class SetRules
{
    public const FILE = 'set-rules.json';

    /** @return Rules */
    public static function load(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Set rules not found: {$path}");
        }

        try {
            $rules = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Set rules are not valid JSON ({$e->getMessage()}): {$path}", 0, $e);
        }
        if (! is_array($rules)) {
            throw new RuntimeException("Set rules must be a JSON object: {$path}");
        }
        foreach ($rules as $id => $rule) {
            if (! is_array($rule) || ! isset($rule['legalFrom']) || ! is_string($rule['legalFrom']) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $rule['legalFrom'])) {
                throw new RuntimeException("Set rule for {$id} needs a legalFrom date (YYYY-MM-DD)");
            }
        }

        /** @var Rules $rules */
        return $rules;
    }
}
