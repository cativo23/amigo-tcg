<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

/**
 * The pockets a card takes in a master set: one per print that comes out of a
 * booster pack. Base prints and the approved pattern reverses count; stamped
 * prints, promos and other special foils do not, and a foil added to the
 * catalogue counts only once it is listed here.
 *
 * A card with fewer than two such prints is one pocket that any copy of it
 * fills.
 */
final class MasterPockets
{
    private const PATTERN_FOILS = [
        'pokeball', 'greatball', 'ultraball', 'masterball', 'loveball',
        'friendball', 'quickball', 'duskball', 'energy', 'team-rocket',
    ];

    /**
     * The card's pack-pulled print keys; arguments as CardVariants::available().
     *
     * @param  array<array-key, mixed>  $tcgdexVariants
     * @param  array<array-key, mixed>  $raw
     * @param  array<int, string>|null  $inferred
     * @return list<string>
     */
    public static function keys(array $tcgdexVariants, array $raw = [], ?array $inferred = null): array
    {
        $patterns = array_map(fn (string $foil): string => "reverse-holofoil:{$foil}", self::PATTERN_FOILS);

        return array_values(array_filter(
            CardVariants::available($tcgdexVariants, $raw, $inferred),
            fn (string $key): bool => ! CardVariants::isSpecial($key) || in_array($key, $patterns, true),
        ));
    }

    /**
     * Whether each pocket is filled, in the order of $keys (one entry when the
     * card is a single pocket).
     *
     * @param  list<string>  $keys  from keys()
     * @param  array<array-key, ?string>  $held  the print of every copy held
     * @return non-empty-list<bool>
     */
    public static function filled(array $keys, array $held): array
    {
        if (count($keys) < 2) {
            return [$held !== []];
        }

        return array_map(fn (string $key): bool => in_array($key, $held, true), $keys);
    }
}
