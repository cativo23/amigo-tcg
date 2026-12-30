<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Tcgdex\TcgdexPayload;
use Illuminate\Support\Str;

/**
 * Maps tcgdex's own `variants` flags (what print types a card actually
 * has: `holo`/`normal`/`reverse`/…) to this app's variant vocabulary
 * (`normal`/`holofoil`/`reverse-holofoil`). This is the real source of
 * truth for "what variants does this card have" — unlike synced
 * `CardPriceSnapshot` rows, which only cover the prints a marketplace
 * happens to price.
 *
 * tcgdex's `variants_detailed` adds prints the flags can't express — a
 * Poké Ball or Master Ball pattern reverse, a cosmos holo, a stamped
 * promo — which are separate products with their own prices. Each one
 * gets a key of the form `{base}[:{foil}][+{stamp}…]`, e.g.
 * `reverse-holofoil:pokeball` or `holofoil:cosmos+pre-release`, so the
 * three base keys (and every row already stored under them) keep their
 * exact meaning.
 */
final class CardVariants
{
    /** @var array<string, string> tcgdex's own key → this app's vocabulary */
    private const MAP = [
        'normal' => 'normal',
        'holo' => 'holofoil',
        'reverse' => 'reverse-holofoil',
    ];

    /** Stable display order, independent of the input array's key order. */
    private const ORDER = ['normal', 'holofoil', 'reverse-holofoil'];

    /**
     * Every key is built from these, and the same pattern validates keys
     * coming back from a form. A tcgdex foil/stamp value outside it never
     * becomes a key; a submitted key only has its shape checked.
     */
    private const SEGMENT = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /** Well under collection_items.variant's 255, with room to spare. */
    private const MAX_KEY_LENGTH = 120;

    /** The variant id tcgdex gives the print it invents for a card it has not filled in. */
    private const PLACEHOLDER_ID = 'generated';

    /**
     * tcgdex's own `foil` and `stamp` vocabulary (VariantStamps and
     * variant_detailed.foil in tcgdex/cards-database interfaces.d.ts), plus
     * one app-only foil below, so a print entered by hand gets the key
     * tcgdex would give it if it later lists that print.
     *
     * The app-only foil is `confetti`, McDonald's confetti holo. tcgdex
     * lists those prints only in their McDonald's sets, as plain holo, so
     * a Latin American copy printed with its original set number (the
     * McDonald's 2024 Pikachu as MEW 025/165) has no key there. It uses
     * tcgdex's key shape (holo + foil), so it is the key tcgdex would give
     * that print if it adopts the name `confetti`.
     */
    private const FOILS = [
        'pokeball', 'greatball', 'ultraball', 'masterball', 'gold', 'cosmos', 'galaxy',
        'starlight', 'energy', 'cracked-ice', 'mirror', 'league', 'player-reward',
        'professor-program', 'tinsel', 'loveball', 'friendball', 'quickball', 'team-rocket',
        'duskball', 'rainbow', 'glitter', 'confetti',
    ];

    /**
     * tcgdex's stamps, plus one app-only: `pokeween-2026`, the Halloween promo
     * reprints of Zubat, Golbat and Crobat (Chaos Rising 049-051), which
     * tcgdex does not list as a print.
     */
    private const STAMPS = [
        '10th-anniversary', '1st-edition', '1st-edition-error', '1st-edition-scratch-error',
        '1st-movie', '1st-movie-inverted', '25th-celebration', '30th-anniversary', '30th-pokeday',
        'ace-trainer', 'akira-miyazaki', 'asia-2023-24', 'asia-promo', 'bulbasaur', 'champion',
        'charmander', 'chase-moloney', 'chicago-2009', 'chris-fulop', 'christopher-kan',
        'city-championships', 'comic-con', 'countdown-calendar', 'curran-hill', 'd-edition-error',
        'david-cohen', 'destiny-deoxys', 'distributor-meeting', 'dylan-lefavour', 'eb-games',
        'finalist', 'fossil-museum', 'gabriel-fernandez', 'games-expo', 'gamestop', 'gen-con',
        'great-ball-league', 'grey-star', 'gustavo-wada', 'gym-challenge', 'hiroki-yano',
        'horizons', 'igor-costa', 'illustration-contest-2022', 'illustration-contest-2024',
        'inquest-gamer', 'international-championship-europe',
        'international-championship-latin-america', 'international-championship-north-america',
        'international-championships', 'jason-klaczynski', 'jason-martinez', 'jeremy-maron',
        'jeremy-scharff-kim', 'jesse-parker', 'jimmy-ballard', 'jose-cruz-galindo-resendiz',
        'jr-stamp-rally', 'judge', 'jun-hasebe', 'kevin-nguyen', 'kraze-club', 'liao-fu-guan',
        'master-ball-league', 'mcdonalds', 'michael-gonzalez', 'michael-pramawat', 'miska-saari',
        'mychael-bryan', 'national-championships', 'nintendo-world', 'origins', 'origins-2008',
        'paul-atanassov', 'pikachu', 'pikachu-tail', 'platinum', 'player-rewards-program',
        'poke-ball-league', 'pokeball', 'pokeween-2026', 'pokemon-4-ever', 'pokemon-center', 'pokemon-center-ny',
        'pokemon-day', 'pokemon-rocks-america', 'pokemon-together', 'poketour-99',
        'pop-tournament', 'pre-release', 'professor-program', 'quarter-finalist', 'rain-city',
        'reed-weichler', 'regional-championships', 'ross-cawthorn', 'sakuya-ota', 'scrye',
        'semi-finalist', 'set-logo', 'shao-tong-yen', 'shuto-itagaki', 'snowflake', 'squirtle',
        'stadium-challenge', 'staff', 'state-championships', 'stephen-silvestro', 'takashi-yoneda',
        'thank-you', 'tom-roos', 'top-eight', 'top-sixteen', 'top-thirty-two',
        'tournament-collection', 'trick-or-trade', 'tristan-robinson', 'tsubasa-nakamura',
        'tsuguyoshi-yamato', 'ultra-ball-league', 'w-promo', 'winner', 'wizard-world-chicago',
        'wizard-world-philadelphia', 'worlds-2004', 'worlds-2005', 'worlds-2007', 'worlds-2008',
        'worlds-2009', 'worlds-2010', 'worlds-2022', 'worlds-2023', 'worlds-2024', 'worlds-2025',
        'wotc', 'yuka-furusawa', 'yuta-komatsuda', 'zachary-bokhari',
    ];

    /** Ball names collectors write with their own spelling. */
    private const FOIL_LABELS = [
        'pokeball' => 'Poké Ball',
        'greatball' => 'Great Ball',
        'ultraball' => 'Ultra Ball',
        'masterball' => 'Master Ball',
        'loveball' => 'Love Ball',
        'friendball' => 'Friend Ball',
        'quickball' => 'Quick Ball',
        'duskball' => 'Dusk Ball',
    ];

    /**
     * @param  array<array-key, mixed>  $tcgdexVariants  a Card's `variants` column
     * @param  array<array-key, mixed>  $raw  the card's full tcgdex payload (a Card's `raw` column)
     * @param  array<int, string>|null  $inferred  a Card's `inferred_variants` column: the base variants deduced while
     *                                             tcgdex has not filled the card's prints in. Used only while the card is
     *                                             still placeholder-only; null or empty changes nothing.
     * @return array<int, string>
     */
    public static function available(array $tcgdexVariants, array $raw = [], ?array $inferred = null): array
    {
        if ($inferred !== null && $inferred !== [] && self::isPlaceholderOnly($raw)) {
            return array_values(array_intersect(self::ORDER, $inferred));
        }

        $mapped = collect(self::MAP)
            ->filter(fn (string $_, string $tcgdex) => ($tcgdexVariants[$tcgdex] ?? false) === true)
            ->values()
            ->all();

        $prints = self::specialPrints($raw);
        $special = array_values(array_unique(array_column($prints, 'key')));

        // A flagged base print whose type tcgdex lists ONLY as special
        // prints doesn't exist on its own — Ascended Heroes has no plain
        // reverse, just Poké Ball and Energy pattern ones — so it isn't
        // offered beside them. A type still has its base print when an
        // entry of it is plain, or is the stamped/foiled entry
        // specialPrints() recognised AS the base print (a promo's
        // {holo, set-logo}).
        /** @var array<int, mixed> $detailed */
        $detailed = is_array($raw['variants_detailed'] ?? null) ? $raw['variants_detailed'] : [];
        $printEntries = array_column($prints, 'entry');
        $basePresent = collect($detailed)
            ->filter(fn (mixed $e) => is_array($e) && self::baseKey(TcgdexPayload::string($e, 'type') ?? '') !== null)
            ->filter(fn (array $e) => (empty($e['foil']) && empty($e['stamp']))
                || (self::keyFor($e) !== null && ! in_array($e, $printEntries, true)))
            ->map(fn (array $e) => (string) self::baseKey(TcgdexPayload::string($e, 'type') ?? ''))
            ->unique();
        $onlySpecial = collect($prints)
            ->map(fn (array $p) => (string) self::baseKey(TcgdexPayload::string($p['entry'], 'type') ?? ''))
            ->unique()
            ->diff($basePresent)
            ->all();

        return [...collect(self::ORDER)->intersect($mapped)->diff($onlySpecial)->values()->all(), ...$special];
    }

    /**
     * Whether tcgdex has not filled in the card's prints: it lists at least one
     * entry in `variants_detailed` and every one is the placeholder it invents.
     *
     * @param  array<array-key, mixed>  $raw  the card's full tcgdex payload
     */
    public static function isPlaceholderOnly(array $raw): bool
    {
        $detailed = $raw['variants_detailed'] ?? null;

        if (! is_array($detailed) || $detailed === []) {
            return false;
        }

        foreach ($detailed as $entry) {
            if (! is_array($entry) || ($entry['variantId'] ?? null) !== self::PLACEHOLDER_ID) {
                return false;
            }
        }

        return true;
    }

    /**
     * The base variants of a card whose set tcgdex has not filled in, taken from
     * the TCGplayer price labels held for it, or null when the rule does not
     * apply: the set's counts are unknown or report any print, the card has real
     * print entries, or no label is one of the three base variants. Never a
     * special print: only normal, holofoil and reverse-holofoil are returned.
     *
     * @param  array<array-key, mixed>  $raw  the card's full tcgdex payload
     * @param  array<int, string>  $tcgplayerLabels  variant labels of the card's recent TCGplayer prices
     * @param  array<string, int>|null  $setCounts  the set's recorded variant counts
     * @return array<int, string>|null
     */
    public static function inferUnconfirmed(array $raw, array $tcgplayerLabels, ?array $setCounts): ?array
    {
        if ($setCounts === null || ! self::reportsNoPrints($setCounts) || ! self::isPlaceholderOnly($raw)) {
            return null;
        }

        $labels = array_values(array_intersect(self::ORDER, $tcgplayerLabels));

        return $labels === [] ? null : $labels;
    }

    /**
     * Whether a set reports no normal, holo or reverse print at all, the state
     * tcgdex leaves a set in until it fills the prints in.
     *
     * @param  array<string, int>  $setCounts
     */
    private static function reportsNoPrints(array $setCounts): bool
    {
        return ($setCounts['normal'] ?? null) === 0
            && ($setCounts['holo'] ?? null) === 0
            && ($setCounts['reverse'] ?? null) === 0;
    }

    /**
     * The `variants_detailed` entries that are prints of their own, beside
     * the base ones the flags already cover. tcgdex also files a card's
     * ONLY print of a type with its foil or stamp — a gold Hyper rare is
     * `{holo, foil: gold}`, a promo's sole print carries its stamp — and
     * offering that as a second option would split one physical card into
     * two collection rows. Such an entry is the base print when it is the
     * same product as the card's top-level pricing, or the lone entry of
     * its type with no plain sibling — unless their product ids show it is
     * a separate product.
     *
     * A Hyper rare is printed gold, so a gold entry filed beside the plain
     * one is that same card when it has no TCGplayer product of its own.
     *
     * @param  array<array-key, mixed>  $raw  the card's full tcgdex payload
     * @return array<int, array{key: string, entry: array<array-key, mixed>}>
     */
    public static function specialPrints(array $raw): array
    {
        $detailed = array_values(array_filter(
            is_array($raw['variants_detailed'] ?? null) ? $raw['variants_detailed'] : [],
            fn (mixed $entry) => is_array($entry),
        ));
        $baseProducts = self::baseProductIds(is_array($raw['pricing'] ?? null) ? $raw['pricing'] : []);

        $prints = [];
        foreach ($detailed as $entry) {
            $key = self::keyFor($entry);
            if ($key === null) {
                continue;
            }

            $siblings = array_filter($detailed, fn (array $e) => ($e['type'] ?? null) === $entry['type']);
            $hasPlainSibling = collect($siblings)->contains(fn (array $e) => empty($e['foil']) && empty($e['stamp']));
            $isLoneSpecial = collect($siblings)->filter(fn (array $e) => self::keyFor($e) !== null)->count() === 1;

            $entryProducts = self::productIds($entry['thirdParty'] ?? null);
            $sharesBaseProduct = array_intersect($entryProducts, $baseProducts) !== [];
            // A lone entry is the base print only when nothing says it is a
            // separate product. It is one when it and the card carry ids on
            // the same marketplace that differ — Boss's Orders' Prize Pack
            // cosmos is its only holo entry, yet a product of its own — or
            // when it has no ids at all while the card's other prints carry
            // the card's own (a Prize Pack entry tcgdex hasn't filled in).
            $isSeparateProduct = (
                self::differOnAMarketplace($entryProducts, $baseProducts)
                || ($entryProducts === [] && $baseProducts !== [] && collect($detailed)->contains(
                    fn (array $other) => $other !== $entry && array_intersect(self::productIds($other['thirdParty'] ?? null), $baseProducts) !== [],
                ))
            );

            $repeatsGoldCard = $hasPlainSibling
                && ($raw['rarity'] ?? null) === 'Hyper rare'
                && $key === self::baseKey(TcgdexPayload::string($entry, 'type') ?? '').':gold'
                && TcgdexPayload::scalar($entry['thirdParty'] ?? null, 'tcgplayer') === null;

            if ($sharesBaseProduct || $repeatsGoldCard || (! $hasPlainSibling && $isLoneSpecial && ! $isSeparateProduct)) {
                continue;
            }

            $prints[] = ['key' => $key, 'entry' => $entry];
        }

        return $prints;
    }

    /**
     * The key for a print entered by hand — one tcgdex doesn't list, like
     * a Prize Pack cosmos holo — built only from the foil and stamp
     * vocabulary above (tcgdex's, plus the app-only confetti foil). Null
     * for anything outside it, or for a plain base print, which needs no
     * composing.
     *
     * @param  array<int, string>  $stamps
     */
    public static function compose(string $base, ?string $foil, array $stamps): ?string
    {
        if (! in_array($base, self::ORDER, true)
            || ($foil !== null && ! in_array($foil, self::FOILS, true))
            || array_diff($stamps, self::STAMPS) !== []
            || ($foil === null && $stamps === [])) {
            return null;
        }

        $stamps = array_values(array_unique($stamps));
        sort($stamps);
        $key = $base.($foil !== null ? ":{$foil}" : '').implode('', array_map(fn (string $s) => "+{$s}", $stamps));

        return self::isValid($key) ? $key : null;
    }

    /**
     * Whether a key is one compose() builds: a base print with a known foil,
     * known stamps or both, the stamps sorted and not repeated. A card can list
     * keys that are not, since keyFor() takes tcgdex's names as they come.
     */
    public static function isComposable(string $key): bool
    {
        $stamps = explode('+', $key);
        [$base, $foil] = [...explode(':', (string) array_shift($stamps), 2), null];

        return self::compose((string) $base, $foil, $stamps) === $key;
    }

    /** @return array<string, string> foil => label */
    public static function foilOptions(): array
    {
        return collect(self::FOILS)
            ->mapWithKeys(fn (string $f) => [$f => self::FOIL_LABELS[$f] ?? Str::headline($f)])
            ->sort()
            ->all();
    }

    /** @return array<string, string> stamp => label */
    public static function stampOptions(): array
    {
        return collect(self::STAMPS)->mapWithKeys(fn (string $s) => [$s => self::stampLabel($s)])->sort()->all();
    }

    /**
     * The base print a TCGplayer product prices: the one whose standard,
     * non-special `variants_detailed` entry carries the product's id, when
     * exactly one entry does and the card offers that print. Null when none
     * or several do, so a product that cannot be told apart is never guessed.
     *
     * @param  array<array-key, mixed>  $tcgdexVariants  a Card's `variants` column
     * @param  array<array-key, mixed>  $raw  the card's full tcgdex payload (a Card's `raw` column)
     */
    public static function printOfProduct(array $tcgdexVariants, array $raw, int $productId): ?string
    {
        $specialEntries = array_column(self::specialPrints($raw), 'entry');
        $detailed = is_array($raw['variants_detailed'] ?? null) ? $raw['variants_detailed'] : [];
        $carriers = array_values(array_filter($detailed, fn (mixed $e) => is_array($e)
            && ($e['size'] ?? 'standard') === 'standard'
            && TcgdexPayload::int(TcgdexPayload::map($e, 'thirdParty'), 'tcgplayer') === $productId
            && ! in_array($e, $specialEntries, true)));

        if (count($carriers) !== 1) {
            return null;
        }

        $print = self::baseKey(TcgdexPayload::string($carriers[0], 'type') ?? '');

        return $print !== null && in_array($print, self::available($tcgdexVariants, $raw), true) ? $print : null;
    }

    /** This app's base key for a tcgdex print type (`holo` → `holofoil`), or null for one it doesn't offer. */
    public static function baseKey(string $tcgdexType): ?string
    {
        return self::MAP[$tcgdexType] ?? null;
    }

    /** A key for a print only `variants_detailed` describes (a foil or stamp suffix). */
    public static function isSpecial(string $key): bool
    {
        return str_contains($key, ':') || str_contains($key, '+');
    }

    /**
     * Whether two sets of `source:id` product ids name different products on
     * some marketplace both list — never a cardmarket id against a
     * tcgplayer one.
     *
     * @param  array<int, string>  $a
     * @param  array<int, string>  $b
     */
    private static function differOnAMarketplace(array $a, array $b): bool
    {
        foreach (['cardmarket', 'tcgplayer'] as $source) {
            $onA = array_filter($a, fn (string $id) => str_starts_with($id, "{$source}:"));
            $onB = array_filter($b, fn (string $id) => str_starts_with($id, "{$source}:"));

            if ($onA !== [] && $onB !== [] && array_intersect($onA, $onB) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $pricing
     * @return array<int, string>
     */
    private static function baseProductIds(array $pricing): array
    {
        $ids = [];

        $cardmarket = TcgdexPayload::scalar(TcgdexPayload::map($pricing, 'cardmarket'), 'idProduct');

        if ($cardmarket !== null) {
            $ids[] = 'cardmarket:'.$cardmarket;
        }

        foreach (TcgdexPayload::map($pricing, 'tcgplayer') as $label) {
            $productId = TcgdexPayload::scalar($label, 'productId');

            if ($productId !== null) {
                $ids[] = 'tcgplayer:'.$productId;
            }
        }

        return $ids;
    }

    /** @return array<int, string> */
    private static function productIds(mixed $thirdParty): array
    {
        $ids = [];

        foreach (['cardmarket', 'tcgplayer'] as $source) {
            $id = TcgdexPayload::scalar($thirdParty, $source);

            if ($id !== null) {
                $ids[] = $source.':'.$id;
            }
        }

        return $ids;
    }

    /**
     * The key for one `variants_detailed` entry, or null when it is just a
     * base print the flags already cover — or one this app doesn't offer
     * (a jumbo, a metal card) or can't safely key.
     *
     * @param  array<array-key, mixed>  $entry
     */
    public static function keyFor(array $entry): ?string
    {
        $base = self::baseKey(TcgdexPayload::string($entry, 'type') ?? '');

        if ($base === null || ($entry['size'] ?? 'standard') !== 'standard') {
            return null;
        }

        $foil = $entry['foil'] ?? null;
        $stamps = $entry['stamp'] ?? [];

        if (! is_array($stamps) || ($foil !== null && ! is_string($foil))) {
            return null;
        }

        if ($foil === null && $stamps === []) {
            return null;
        }

        sort($stamps);
        $key = $base.($foil !== null ? ":{$foil}" : '').implode('', array_map(fn (mixed $s) => '+'.(is_string($s) ? $s : '?'), $stamps));

        return self::isValid($key) ? $key : null;
    }

    public static function isValid(string $key): bool
    {
        return strlen($key) <= self::MAX_KEY_LENGTH && preg_match(self::pattern(), $key) === 1;
    }

    /**
     * Form validation for a submitted variant: the key's shape, not
     * membership in the card's list — the dropdown's options live in a
     * client-settable Livewire property, so they can't be the check.
     *
     * @return array<int, string>
     */
    public static function rules(): array
    {
        return ['nullable', 'string', 'max:'.self::MAX_KEY_LENGTH, 'regex:'.self::pattern()];
    }

    private static function pattern(): string
    {
        $base = implode('|', array_map(fn (string $b) => preg_quote($b, '/'), self::ORDER));

        // D: `$` must not match before a trailing newline.
        return '/^(?:'.$base.')(?::'.self::SEGMENT.')?(?:\\+'.self::SEGMENT.')*$/D';
    }

    public static function label(string $key): string
    {
        $head = explode(':', explode('+', $key)[0], 2);

        $parts = [Str::headline($head[0])];

        if (isset($head[1])) {
            $parts[] = self::FOIL_LABELS[$head[1]] ?? Str::headline($head[1]);
        }

        array_push($parts, ...self::stampLabels($key));

        return implode(' · ', $parts);
    }

    /**
     * The stamps of a variant key, named as label() names them: what tells a
     * print apart from the plain one of the same foil.
     *
     * @return list<string>
     */
    public static function stampLabels(?string $key): array
    {
        $stamps = array_filter(array_slice(explode('+', (string) $key), 1), fn (string $stamp): bool => $stamp !== '');

        return array_values(array_map(self::stampLabel(...), $stamps));
    }

    /** A stamp's name as collectors write it: a ball like the ball, Poké and Pokémon with their accent. */
    private static function stampLabel(string $stamp): string
    {
        return self::FOIL_LABELS[$stamp] ?? (string) preg_replace('/\bPoke(mon|ween)?\b/', 'Poké$1', Str::headline($stamp));
    }
}
