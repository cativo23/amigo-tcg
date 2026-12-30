<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Tcgcsv;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Tcgdex\TcgdexPayload;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Works out which TCGplayer product each of a card's prints is, from what
 * tcgdex has told us, and stores it. Links are sticky: tcgdex serves
 * product ids inconsistently, so a print keeps its link until a method at
 * least as trusted disagrees (CardTcgplayerLink::TRUST).
 *
 * One product and subtype prices one print: a print is refused a pair any
 * other print holds, on the same card or another.
 *
 * A link is only made for a product found in this run's prices, within
 * the groups the card's own set pulls (or a group one of its links already
 * uses) — so one group's payload can never price another set's card.
 */
final class TcgplayerLinkDiscovery
{
    /** @var array<int, array<int, int>> set id → its groups, looked up once per set per run */
    private array $setGroups = [];

    /** @var list<string> links refused because the card already has the product and subtype on another print */
    private array $conflicts = [];

    /** @var list<string> links refused because a print of another card holds the product and subtype */
    private array $crossCardConflicts = [];

    /** @var list<string> identity links a less trusted method names another product or subtype for */
    private array $disagreements = [];

    /**
     * @param  array<int, array<int, array<string, TcgcsvPriceRow>>>  $prices  groupId → productId → subType → row
     * @param  array<int, array<int, array{name: string, number: ?string}>>  $identities  groupId → productId → name and printed number, for the extra groups
     * @return int how many candidate prints were skipped because their product has no subtype that prices them
     */
    public function discover(Card $card, array $prices, array $identities = []): int
    {
        $products = $this->productsInGroupsOf($card, $prices);
        $skipped = 0;

        foreach ($this->candidates($card) as $variant => [$productId, $method, $ownProduct, $loneStamped, $namedSubType]) {
            // Checked on every run, not only when the link is made: once it
            // points at an extra group the product also turns up among the
            // card's own groups' products, and must not lose its verification.
            $subTypes = $ownProduct ? $this->extraGroupProduct($card, $productId, $prices, $identities) : null;
            $verified = $subTypes !== null;
            $subTypes ??= $products[$productId] ?? null;

            if ($subTypes === null) {
                continue;
            }

            // A price tcgdex filed under the print its product really prices
            // names the subtype it came from; that subtype or none.
            $subType = $namedSubType !== null
                ? (isset($subTypes[$namedSubType]) ? $namedSubType : null)
                : $this->subTypeFor($variant, $subTypes, $loneStamped);

            if ($subType === null) {
                $skipped++;

                continue;
            }

            $this->store($card, $variant, $productId, $subType, $subTypes[$subType]->groupId, $method, $verified);
        }

        return $skipped;
    }

    /** @return list<string> the links refused so far, as "card variant → product subtype (held by variant)" */
    public function conflicts(): array
    {
        return $this->conflicts;
    }

    /** @return list<string> the links refused because of another card, as "card variant → product subtype (held by ...)" */
    public function crossCardConflicts(): array
    {
        return $this->crossCardConflicts;
    }

    /** @return list<string> the disagreements seen so far, as "card variant → product subtype (identity link: ...)" */
    public function disagreements(): array
    {
        return $this->disagreements;
    }

    /**
     * Why a new identity match must not be stored, or null when it may be:
     * it is stampedUnconfirmed(), or another print holds the product and
     * subtype.
     */
    public function identityRefusal(Card $card, IdentityOutcome $outcome): ?string
    {
        if ($this->stampedUnconfirmed($card, $outcome)) {
            return 'stamped-unconfirmed';
        }

        return CardTcgplayerLink::holderOf((int) $outcome->productId, (string) $outcome->subType, $card->id, $outcome->variant) === null
            ? null
            : 'held-by-another-print';
    }

    /**
     * Stores a new identity match, only for a print with no link at all.
     * False when nothing was written.
     */
    public function linkByIdentity(Card $card, IdentityOutcome $outcome): bool
    {
        if (CardTcgplayerLink::where('card_id', $card->id)->where('variant', $outcome->variant)->exists()
            || $this->identityRefusal($card, $outcome) !== null) {
            return false;
        }

        try {
            DB::transaction(fn () => CardTcgplayerLink::create([
                'card_id' => $card->id, 'variant' => $outcome->variant, 'product_id' => $outcome->productId,
                'sub_type' => $outcome->subType, 'group_id' => $outcome->groupId, 'method' => CardTcgplayerLink::IDENTITY,
                'verified_at' => now(), 'evidence' => $outcome->evidence,
            ]));
        } catch (UniqueConstraintViolationException) {
            Log::channel('tcgcsv')->warning('identity link refused: the write violates uniqueness', [
                'card' => $card->tcgdex_id, 'variant' => $outcome->variant, 'to' => [$outcome->productId, $outcome->subType],
            ]);

            return false;
        }

        Log::channel('tcgcsv')->info('identity link made', [
            'card' => $card->tcgdex_id, 'variant' => $outcome->variant, 'to' => [$outcome->productId, $outcome->subType],
        ]);

        return true;
    }

    /** Marks an identity link the matcher still agrees with; any other method's row is left alone. */
    public function confirmIdentity(Card $card, IdentityOutcome $outcome): void
    {
        CardTcgplayerLink::where('card_id', $card->id)->where('variant', $outcome->variant)
            ->where('method', CardTcgplayerLink::IDENTITY)->update(['verified_at' => now()]);
    }

    /**
     * Whether the matched print is stamped or foiled and nothing confirms the
     * product is that print rather than the plain one: every standard entry
     * behind the variant is stamped or foiled, or the card's only standard
     * entry is, and the matcher did not judge it as a lone stamped print.
     */
    public function stampedUnconfirmed(Card $card, IdentityOutcome $outcome): bool
    {
        if (($outcome->evidence['lone_stamped'] ?? false) === true) {
            return false;
        }

        $raw = is_array($card->raw) ? $card->raw : [];
        $entries = is_array($raw['variants_detailed'] ?? null) ? $raw['variants_detailed'] : [];
        $standard = array_filter($entries, fn ($e) => is_array($e) && ($e['size'] ?? 'standard') === 'standard');
        $plain = fn (array $e) => empty($e['stamp']) && empty($e['foil']);

        if (count($standard) === 1 && ! $plain(array_values($standard)[0])) {
            return true;
        }

        // The entries that are products of their own are not this base print.
        $special = array_column(CardVariants::specialPrints($raw), 'entry');
        $behind = array_filter($standard, fn (array $e) => CardVariants::baseKey((string) ($e['type'] ?? '')) === $outcome->variant && ! in_array($e, $special, true));

        return $behind !== [] && array_filter($behind, $plain) === [];
    }

    /**
     * The prices of a product in one of the extra groups (config
     * tcgcsv.extra_groups: groups of products that belong to many sets, such
     * as deck exclusives), only when its name and printed number are this
     * card's. A group's payload is otherwise never allowed to price another
     * set's card, and a product id tcgdex serves can be wrong.
     *
     * @param  array<int, array<int, array<string, TcgcsvPriceRow>>>  $prices
     * @param  array<int, array<int, array{name: string, number: ?string}>>  $identities
     * @return array<string, TcgcsvPriceRow>|null
     */
    private function extraGroupProduct(Card $card, int $productId, array $prices, array $identities): ?array
    {
        foreach (TcgcsvExtraGroups::ids() as $group) {
            $subTypes = $prices[$group][$productId] ?? null;
            $identity = $identities[$group][$productId] ?? null;

            if ($subTypes !== null && $identity !== null && $this->isPrintOf($card, $identity)) {
                return $subTypes;
            }
        }

        return null;
    }

    /**
     * Whether a product's printed number and name are the card's: the number
     * before the slash equals the card's local id, the total after it is the
     * set's printed total when the card says what that is, and the product's
     * name starts with the card's name as whole words ("Mew" is not "Mewtwo").
     *
     * @param  array{name: string, number: ?string}  $identity
     */
    private function isPrintOf(Card $card, array $identity): bool
    {
        if ($identity['number'] === null) {
            return false;
        }

        [$number, $total] = [...explode('/', $identity['number'], 2), ''];
        $printed = ltrim($number, '0');
        $official = is_array($card->raw) ? ($card->raw['set']['cardCount']['official'] ?? null) : null;
        $sameTotal = ! is_int($official) || $total === '' || ltrim($total, '0') === (string) $official;

        return $printed !== '' && $printed === ltrim($card->local_id, '0') && $sameTotal
            && self::isNameOf($card, $identity['name']);
    }

    /** Whether a product's name starts with the card's name as whole words. */
    public static function isNameOf(Card $card, string $productName): bool
    {
        $name = self::words($card->name);

        return $name !== '' && str_starts_with(self::words($productName).' ', $name.' ');
    }

    /**
     * Lower-cased words without accents, separated by single spaces, so
     * punctuation, spacing and accent differences (TCGplayer spells
     * "Flabébé" as "Flabebe") don't matter.
     */
    private static function words(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::ascii(mb_strtolower($text))));
    }

    /**
     * The fetched products this card may link to: those in its set's
     * groups, or in a group one of its links already points at.
     *
     * @param  array<int, array<int, array<string, TcgcsvPriceRow>>>  $prices
     * @return array<int, array<string, TcgcsvPriceRow>>
     */
    private function productsInGroupsOf(Card $card, array $prices): array
    {
        if (! isset($this->setGroups[$card->set_id])) {
            /** @var list<int> $ids set_tcgplayer_groups.group_id is an integer column */
            $ids = DB::table('set_tcgplayer_groups')->where('set_id', $card->set_id)->pluck('group_id')->all();
            $this->setGroups[$card->set_id] = $ids;
        }

        /** @var list<int> $linked card_tcgplayer_links.group_id is an integer column, nulls excluded */
        $linked = CardTcgplayerLink::where('card_id', $card->id)->whereNotNull('group_id')->pluck('group_id')->all();
        $groups = array_unique([...$this->setGroups[$card->set_id], ...$linked]);

        $products = [];
        foreach ($groups as $group) {
            $products += $prices[$group] ?? [];
        }

        return $products;
    }

    /**
     * Product ids per variant key, the more trusted method winning: what
     * tcgdex priced on TCGplayer, then what its catalog lists.
     *
     * The third element is whether the print is the card's plain `normal`
     * print on a product of its own (its cardmarket product differs from the
     * card's top-level one) — the only kind an extra group may link. The
     * fourth is whether it is the card's lone stamped print: its only
     * standard entry, stamped or foil, standing as the base `normal` or
     * `holofoil` print on the card's own cardmarket product, which may take
     * the only subtype its product has.
     *
     * The fifth element is the subtype a tcgdex price names in its `raw`
     * (`subType`, set when the price was filed under another print than its
     * subtype's), or null.
     *
     * @return array<string, array{int, string, bool, bool, ?string}>
     */
    private function candidates(Card $card): array
    {
        $candidates = [];
        /** @var array<int, true> $ownProducts the plain normal entries' own products, whichever method names them */
        $ownProducts = [];
        $raw = is_array($card->raw) ? $card->raw : [];
        // Matched by position, not by key: two entries can share a key.
        $specialPrints = CardVariants::specialPrints($raw);
        $specialEntries = array_column($specialPrints, 'entry');
        $entries = TcgdexPayload::map($raw, 'variants_detailed');
        $standardEntries = count(array_filter($entries, fn ($e) => is_array($e) && ($e['size'] ?? 'standard') === 'standard'));

        foreach ($entries as $entry) {
            $productId = TcgdexPayload::int(TcgdexPayload::map($entry, 'thirdParty'), 'tcgplayer');
            if (! is_array($entry) || $productId === null || ($entry['size'] ?? 'standard') !== 'standard') {
                continue;
            }

            $plain = empty($entry['foil']) && empty($entry['stamp']);
            $position = array_search($entry, $specialEntries, true);
            if ($position !== false) {
                $key = $specialPrints[$position]['key'];
            } else {
                // A plain entry, or a foil/stamped one specialPrints() treats as the base print.
                $key = $plain || CardVariants::keyFor($entry) !== null
                    ? CardVariants::baseKey(TcgdexPayload::string($entry, 'type') ?? '')
                    : null;
            }

            if (is_string($key)) {
                $cardmarketProduct = TcgdexPayload::int(TcgdexPayload::map($entry, 'thirdParty'), 'cardmarket');
                $mainProduct = TcgdexPayload::int(TcgdexPayload::map(TcgdexPayload::map($raw, 'pricing'), 'cardmarket'), 'idProduct');
                $ownProduct = $position === false && $plain && $key === 'normal'
                    && $cardmarketProduct !== null && $mainProduct !== null && $cardmarketProduct !== $mainProduct;

                $loneStamped = $standardEntries === 1 && $position === false && ! $plain
                    && in_array($key, ['normal', 'holofoil'], true)
                    && $cardmarketProduct !== null && $cardmarketProduct === $mainProduct;

                if ($ownProduct) {
                    $ownProducts[$productId] = true;
                }
                $candidates[$key] ??= [$productId, 'tcgdex-thirdparty', $ownProduct, $loneStamped, null];
            }
        }

        // The newest tcgdex-priced TCGplayer product per print — one row
        // each, not the card's whole price history.
        $priced = $card->priceSnapshots()
            ->where('source', 'tcgplayer')->where('origin', 'tcgdex')
            ->whereNotNull('raw->productId')
            ->selectRaw("DISTINCT ON (variant) variant, raw->>'productId' AS product_id, raw->>'subType' AS sub_type")
            ->orderBy('variant')->orderByDesc('captured_on')
            ->toBase()->get();

        foreach ($priced as $row) {
            if (is_numeric($row->product_id) && (int) $row->product_id > 0) {
                $candidates[(string) $row->variant] = [(int) $row->product_id, 'tcgdex-price', $row->variant === 'normal' && isset($ownProducts[(int) $row->product_id]), false, is_string($row->sub_type) && $row->sub_type !== '' ? $row->sub_type : null];
            }
        }

        return $candidates;
    }

    /**
     * The product's subtype that prices this print. A base print needs its
     * own subtype (Normal / Holofoil / Reverse Holofoil); a special print is
     * a product of its own, so its only subtype is it, and so is a lone
     * stamped print's (the product is that print, so its only subtype prices
     * it, whatever tcgdex calls the print). Null otherwise —
     * e.g. an old set's "1st Edition Holofoil", which this app has no key for.
     *
     * @param  array<string, TcgcsvPriceRow>  $subTypes
     */
    private function subTypeFor(string $variant, array $subTypes, bool $loneStamped = false): ?string
    {
        if ((CardVariants::isSpecial($variant) || $loneStamped) && count($subTypes) === 1) {
            return (string) array_key_first($subTypes);
        }

        $wanted = TcgcsvPriceParser::subTypeFor($variant);

        return $wanted !== null && isset($subTypes[$wanted]) ? $wanted : null;
    }

    /** @param  bool  $verified  the product's name and number were checked against the card's (an extra group's product) */
    private function store(Card $card, string $variant, int $productId, string $subType, int $groupId, string $method, bool $verified = false): void
    {
        $existing = CardTcgplayerLink::where('card_id', $card->id)->where('variant', $variant)->first();

        if ($existing !== null && (CardTcgplayerLink::TRUST[$existing->method] ?? 0) > CardTcgplayerLink::TRUST[$method]) {
            if ($existing->method === CardTcgplayerLink::IDENTITY && ($existing->product_id !== $productId || $existing->sub_type !== $subType)) {
                $this->disagreements[] = "{$card->tcgdex_id} {$variant} → {$productId} {$subType} (identity link: {$existing->product_id} {$existing->sub_type})";
            }

            return;
        }

        // One product and subtype prices one print: a second print on it
        // would be a second claim on the same price.
        $holder = CardTcgplayerLink::holderOf($productId, $subType, $card->id, $variant);

        if ($holder !== null) {
            $this->refuse($card, $variant, $productId, $subType, $holder);

            return;
        }

        if ($existing !== null && ($existing->product_id !== $productId || $existing->sub_type !== $subType)) {
            Log::channel('tcgcsv')->info('TCGplayer link changed', [
                'card' => $card->tcgdex_id, 'variant' => $variant,
                'from' => [$existing->product_id, $existing->sub_type, $existing->method],
                'to' => [$productId, $subType, $method],
            ]);
        }

        try {
            // Its own transaction (a savepoint inside another), so a refused
            // write leaves the connection usable.
            DB::transaction(fn () => CardTcgplayerLink::updateOrCreate(
                ['card_id' => $card->id, 'variant' => $variant],
                ['product_id' => $productId, 'sub_type' => $subType, 'group_id' => $groupId, 'method' => $method, 'verified_at' => $verified ? now() : null, 'evidence' => null],
            ));
        } catch (UniqueConstraintViolationException) {
            // Another writer took the product and subtype after the lookup.
            Log::channel('tcgcsv')->warning('TCGplayer link refused: the write violates uniqueness', [
                'card' => $card->tcgdex_id, 'variant' => $variant, 'to' => [$productId, $subType],
            ]);
            $this->crossCardConflicts[] = "{$card->tcgdex_id} {$variant} → {$productId} {$subType} (write refused)";
        }
    }

    private function refuse(Card $card, string $variant, int $productId, string $subType, CardTcgplayerLink $holder): void
    {
        $sameCard = $holder->card_id === $card->id;
        $heldBy = $sameCard ? $holder->variant : "{$holder->card?->tcgdex_id} {$holder->variant}";

        Log::channel('tcgcsv')->warning('TCGplayer link refused: product and subtype already linked to another print', [
            'card' => $card->tcgdex_id, 'variant' => $variant, 'to' => [$productId, $subType], 'held_by' => $heldBy,
        ]);

        $label = "{$card->tcgdex_id} {$variant} → {$productId} {$subType} (held by {$heldBy})";
        if ($sameCard) {
            $this->conflicts[] = $label;
        } else {
            $this->crossCardConflicts[] = $label;
        }
    }
}
