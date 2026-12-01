<?php

declare(strict_types=1);

namespace App\Modules\Decks\Rules;

use DomainException;

/**
 * Standard legality, computed from the Play! Pokémon Handbook rules: a
 * regulation mark from H up, a dated set rule, Basic Energy, or a reprint
 * (same name and normalised text) of a card already legal by mark.
 *
 * @phpstan-type RawCard array{id: string, name: string, setId: string, text: string, mark?: string|null, basicEnergy?: bool|null, setRelease?: string|null}
 * @phpstan-type Context array{today: string, setRules: array<string, array{legalFrom: string, note?: string}>, legalByMark: list<RawCard>}
 */
final class Legality
{
    public const LEGAL_MARKS_FROM = 'H';

    /** Cards released from this date must carry a mark or a set rule; earlier ones without a mark are simply rotated. */
    private const MARK_ERA_START = '2024-04-01';

    /** Source data has stray values like "j" and "None"; keep only a single uppercase letter. */
    public static function normalizeMark(?string $mark): ?string
    {
        if ($mark === null) {
            return null;
        }
        $m = mb_strtoupper(Fold::trim($mark), 'UTF-8');

        return mb_strlen($m, 'UTF-8') === 1 ? $m : null;
    }

    /** @param RawCard $card */
    public static function hasLegalMark(array $card): bool
    {
        $mark = self::normalizeMark($card['mark'] ?? null);

        return $mark !== null && strcmp($mark, self::LEGAL_MARKS_FROM) >= 0;
    }

    /**
     * @param  RawCard  $card
     * @param  Context  $context
     *
     * @throws DomainException when a recent card has no mark, no set rule and no reprint match
     */
    public static function isLegal(array $card, array $context): bool
    {
        if (self::hasLegalMark($card) || ! empty($card['basicEnergy'])) {
            return true;
        }

        $rule = $context['setRules'][$card['setId']] ?? null;
        if ($rule !== null && strcmp($rule['legalFrom'], $context['today']) <= 0) {
            return true;
        }

        foreach ($context['legalByMark'] as $legal) {
            if ($legal['name'] === $card['name'] && $legal['text'] === $card['text']) {
                return true;
            }
        }

        $mark = $card['mark'] ?? null;
        if (($mark !== null && $mark !== '') || $rule !== null) {
            return false;
        }

        $release = $card['setRelease'] ?? null;
        if ($release === null || $release === '' || strcmp($release, self::MARK_ERA_START) >= 0) {
            throw new DomainException(
                "Unknown legality for \"{$card['name']}\" (set {$card['setId']}): no regulation mark, no entry in set-rules.json and no reprint match",
            );
        }

        return false;
    }
}
