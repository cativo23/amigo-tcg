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

    /** Special foils that are still the card's ordinary pull from a pack. */
    private const PACK_FOILS = ['gold', 'rainbow'];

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

        $keys = array_values(array_filter(
            CardVariants::available($tcgdexVariants, $raw, $inferred),
            fn (string $key): bool => ! CardVariants::isSpecial($key) || in_array($key, $patterns, true),
        ));

        // A one-pocket card is filled by any copy and priced as it is, so
        // there is nothing to leave out of it.
        if (count($keys) < 2) {
            return $keys;
        }

        return array_values(array_filter(
            $keys,
            fn (string $key): bool => CardVariants::isSpecial($key) || self::comesFromPacks($key, $raw),
        ));
    }

    /**
     * Whether a base print can be pulled: CardVariants also reports one for a
     * type the catalogue lists only as a stamped or special-foil entry. A type
     * with no entry at all is taken at the catalogue's word.
     *
     * @param  array<array-key, mixed>  $raw
     */
    private static function comesFromPacks(string $key, array $raw): bool
    {
        $entries = array_filter(
            is_array($raw['variants_detailed'] ?? null) ? $raw['variants_detailed'] : [],
            fn (mixed $e): bool => is_array($e)
                && ($e['size'] ?? 'standard') === 'standard'
                && is_string($e['type'] ?? null)
                && CardVariants::baseKey($e['type']) === $key,
        );

        return $entries === [] || array_any(
            $entries,
            // A lone pattern is reported as the plain reverse, and comes out of packs all the same.
            fn (array $e): bool => empty($e['stamp']) && (empty($e['foil']) || in_array($e['foil'], self::PACK_FOILS, true)
                || ($key === 'reverse-holofoil' && in_array($e['foil'], self::PATTERN_FOILS, true))),
        );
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
