<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Tcgcsv\PrintedNumber;
use App\Modules\Catalog\Tcgcsv\TcgcsvGroupLookup;
use App\Modules\Catalog\Tcgcsv\TcgplayerLinkDiscovery;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Links one print to a TCGplayer product and price subtype by hand, as an
 * `admin` link, after checking both against the group's data from the nightly
 * pull. A dry run unless `--apply` is given. Without `--product` it lists the
 * group's products printed with the card's number. It asks tcgcsv for nothing.
 *
 * The nightly job accepts an admin link's first price without an older one to
 * compare against, so the checks here are what stands between a mistyped
 * product id and a wrong price on a public page.
 */
final class LinkTcgplayerProduct extends Command
{
    protected $signature = 'catalog:link-tcgplayer
        {--card= : The card\'s tcgdex id}
        {--variant= : The print\'s variant key}
        {--product= : The TCGplayer product id (left out, the group\'s products with the card\'s number are listed)}
        {--subtype= : The price subtype, such as Holofoil}
        {--group= : The TCGplayer group id}
        {--apply : Write the link (without it nothing is written)}
        {--replace : Change a link that names another product, subtype or group}
        {--allow-mismatch : Accept a product whose printed number is not the card\'s}
        {--allow-unlisted-variant : Accept a variant the card does not list and the app would not compose}';

    protected $description = 'Link a print to a TCGplayer product by hand, checked against the last nightly tcgcsv pull.';

    private const MAX_ID = 2_147_483_647;

    private const CHANGED = 'The link changed while running, rerun.';

    public function handle(TcgcsvGroupLookup $lookup): int
    {
        $listing = $this->text('product') === null;

        if ($listing) {
            $linkOnly = array_filter(
                ['subtype', 'apply', 'replace', 'allow-mismatch', 'allow-unlisted-variant'],
                fn (string $name) => (bool) $this->option($name),
            );

            if ($linkOnly !== []) {
                return $this->refuse('--'.reset($linkOnly).' needs --product.');
            }
        }

        foreach ($listing ? ['card', 'variant', 'group'] : ['card', 'variant', 'subtype', 'group'] as $name) {
            if ($this->text($name) === null) {
                return $this->refuse("Missing option --{$name}.");
            }
        }

        $productId = $listing ? null : $this->id('product');
        $groupId = $this->id('group');
        $subType = (string) $this->text('subtype');
        $variant = (string) $this->text('variant');

        if ((! $listing && $productId === null) || $groupId === null) {
            return $this->refuse('--'.($groupId === null ? 'group' : 'product').' must be a positive integer.');
        }

        if (! $listing && preg_match('/^[\p{L}\p{N} ._()\/-]{1,32}$/Du', $subType) !== 1) {
            return $this->refuse('--subtype must be 1 to 32 letters, digits, spaces or . _ ( ) / -');
        }

        if (! CardVariants::isValid($variant)) {
            return $this->refuse('--variant is not a variant key.');
        }

        $card = Card::where('tcgdex_id', $this->text('card'))->first();

        if ($card === null) {
            return $this->refuse("Unknown card {$this->text('card')}.");
        }

        if ($productId === null) {
            return $this->listProducts($lookup, $card, $groupId);
        }

        $existing = CardTcgplayerLink::where('card_id', $card->id)->where('variant', $variant)->first();
        $samePrice = $existing !== null && $existing->product_id === $productId
            && $existing->sub_type === $subType && $existing->group_id === $groupId;

        if ($samePrice && $existing->method === 'admin' && $existing->verified_at !== null) {
            $this->line("{$card->tcgdex_id} {$variant} is already linked, nothing to do.");

            return self::SUCCESS;
        }

        if ($existing !== null && ! $samePrice && ! $this->option('replace')) {
            return $this->refuse("{$card->tcgdex_id} {$variant} is already linked to {$this->describe($existing)}; pass --replace to change it.");
        }

        $action = match (true) {
            $existing === null => 'create',
            ! $samePrice => 'replace',
            $existing->method === 'admin' => 'stamp verified_at',
            default => 'raise trust',
        };

        // tcgdex leaves many stamped and foil prints off a card, so a key built
        // from known names passes unlisted; a misspelled one does not.
        if (! $this->option('allow-unlisted-variant') && ! CardVariants::isComposable($variant)
            && ! in_array($variant, CardVariants::available($card->variants ?? [], $card->raw ?? [], $card->inferred_variants), true)) {
            $hint = CardVariants::isSpecial($variant) ? ' Check the foil and stamp names, and that stamps are in alphabetical order.' : '';

            return $this->refuse("{$card->tcgdex_id} does not list the variant {$variant}; pass --allow-unlisted-variant to link it anyway.{$hint}");
        }

        $group = $lookup->get($groupId);

        if ($group === null) {
            return $this->refuse($this->notPulled($groupId));
        }

        $product = $group['products'][$productId] ?? null;

        if ($product === null) {
            return $this->refuse("Product {$productId} is not in group {$groupId}.");
        }

        $subTypes = $group['subTypes'][$productId] ?? [];

        if (! isset($subTypes[$subType])) {
            $offered = $subTypes === [] ? 'none' : implode(', ', array_keys($subTypes));

            return $this->refuse("Product {$productId} has no price for subtype {$subType}; it offers: {$offered}.");
        }

        if (! $this->option('allow-mismatch') && ! PrintedNumber::parse($product['number'])?->isNumber($card->local_id)) {
            $number = $product['number'] ?? 'missing';

            return $this->refuse("Product {$productId} ({$product['name']}) has the printed number {$number}, not the card's {$card->local_id}; pass --allow-mismatch to link it anyway.");
        }

        $holder = CardTcgplayerLink::holderOf($productId, $subType, $card->id, $variant);

        if ($holder !== null) {
            return $this->refuse($this->held($holder));
        }

        $this->show([
            'card' => "{$card->tcgdex_id} {$card->name} ({$card->local_id})",
            'variant' => $variant,
            'product' => (string) $productId,
            'product name' => $product['name'],
            'printed number' => $product['number'] ?? '—',
            'subtype' => $subType,
            'group' => (string) $groupId,
            'pulled build' => $group['build'],
            'market' => $this->money($subTypes[$subType]['market']),
            'low' => $this->money($subTypes[$subType]['low']),
            'existing link' => $existing === null ? 'none' : $this->describe($existing),
            'planned action' => $action,
        ]);

        foreach ($this->mismatches($card, $product) as $field) {
            $this->warn($this->safe($field === 'name'
                ? "Warning: the product name {$product['name']} does not match the card's {$card->name}."
                : "Warning: the printed total in {$product['number']} is not the set's {$this->officialCount($card)}."));
        }

        if (! $this->option('apply')) {
            $this->line('Dry run, nothing written.');

            return self::SUCCESS;
        }

        try {
            // Both checks again under a row lock: the nightly job's link
            // discovery writes this table too.
            $refusal = DB::transaction(function () use ($card, $variant, $productId, $subType, $groupId, $existing, $samePrice): ?string {
                $locked = CardTcgplayerLink::where('card_id', $card->id)->where('variant', $variant)->lockForUpdate()->first();

                if ($locked?->getAttributes() !== $existing?->getAttributes()) {
                    return self::CHANGED;
                }

                $holder = CardTcgplayerLink::holderOf($productId, $subType, $card->id, $variant);

                if ($holder !== null) {
                    return $this->held($holder);
                }

                $values = [
                    'product_id' => $productId, 'sub_type' => $subType, 'group_id' => $groupId,
                    'method' => 'admin', 'verified_at' => $samePrice ? ($locked->verified_at ?? now()) : now(),
                    'evidence' => null,
                ];

                // Not updateOrCreate: it answers a lost insert race by
                // overwriting the row that won.
                $locked === null
                    ? CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => $variant] + $values)
                    : $locked->update($values);

                return null;
            });
        } catch (UniqueConstraintViolationException) {
            $refusal = self::CHANGED;
        }

        if ($refusal !== null) {
            return $this->refuse($refusal);
        }

        Log::channel('tcgcsv')->info('TCGplayer link set by hand', [
            'card' => $card->tcgdex_id, 'variant' => $variant, 'action' => $action,
            'from' => $existing === null ? null : [$existing->product_id, $existing->sub_type, $existing->group_id, $existing->method],
            'to' => [$productId, $subType, $groupId, 'admin'],
        ]);
        $this->info('Linked.');

        return self::SUCCESS;
    }

    /** The group's products printed with the card's number, to pick `--product` from. Writes nothing. */
    private function listProducts(TcgcsvGroupLookup $lookup, Card $card, int $groupId): int
    {
        $group = $lookup->get($groupId);

        if ($group === null) {
            return $this->refuse($this->notPulled($groupId));
        }

        $rows = [];
        foreach ($group['products'] as $productId => $product) {
            if (PrintedNumber::parse($product['number'])?->isNumber($card->local_id)) {
                $subTypes = array_keys($group['subTypes'][$productId] ?? []);
                $rows[] = [
                    (string) $productId,
                    $this->safe($product['name']),
                    $this->safe((string) $product['number']),
                    $this->safe($subTypes === [] ? 'none' : implode(', ', $subTypes)),
                    implode(', ', array_map(fn (string $field) => "{$field} differs", $this->mismatches($card, $product))),
                ];
            }
        }

        $this->line($this->safe("Group {$groupId}, pulled build {$group['build']}."));

        if ($rows === []) {
            $this->line($this->safe("No product in group {$groupId} is numbered {$card->local_id}."));
        } else {
            $this->table(['product', 'name', 'number', 'subtypes', 'warning'], $rows);
        }

        return self::SUCCESS;
    }

    /**
     * Which of a product's printed total and name are not the card's. Neither
     * refuses a link: TCGplayer names and numbers some prints its own way.
     *
     * @param  array{name: string, number: ?string}  $product
     * @return list<'total'|'name'>
     */
    private function mismatches(Card $card, array $product): array
    {
        $official = $this->officialCount($card);

        return array_values(array_filter([
            $official !== null && PrintedNumber::parse($product['number'])?->isTotal($official) === false ? 'total' : null,
            TcgplayerLinkDiscovery::isNameOf($card, $product['name']) ? null : 'name',
        ]));
    }

    /** The set's printed card count, when the card says what it is. */
    private function officialCount(Card $card): ?int
    {
        $official = $card->raw['set']['cardCount']['official'] ?? null;

        return is_int($official) ? $official : null;
    }

    private function notPulled(int $groupId): string
    {
        return "Group {$groupId}: group not in a recent nightly pull.";
    }

    /** An option's value, or null when it was left out or empty. */
    private function text(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** An option that names a row of an integer column, or null when it cannot. */
    private function id(string $name): ?int
    {
        $value = (string) $this->text($name);

        return ctype_digit($value) && strlen($value) <= 10 && (int) $value > 0 && (int) $value <= self::MAX_ID
            ? (int) $value
            : null;
    }

    private function describe(CardTcgplayerLink $link): string
    {
        return "product {$link->product_id} {$link->sub_type}, group {$link->group_id} ({$link->method})";
    }

    private function held(CardTcgplayerLink $holder): string
    {
        return "Product {$holder->product_id} {$holder->sub_type} is already held by {$holder->card?->tcgdex_id} {$holder->variant}.";
    }

    private function money(?int $minor): string
    {
        return $minor === null ? '—' : 'USD '.number_format($minor / 100, 2);
    }

    /** @param  array<string, string>  $fields */
    private function show(array $fields): void
    {
        $this->table(['field', 'value'], array_map(
            fn (string $field, string $value) => [$field, $this->safe($value)],
            array_keys($fields),
            array_values($fields),
        ));
    }

    /** One line on stderr. It can quote tcgcsv and the operator. */
    private function refuse(string $message): int
    {
        $this->getOutput()->getErrorStyle()->writeln('<error>'.$this->safe($message).'</error>');

        return self::FAILURE;
    }

    /**
     * Text from outside the app as the terminal may print it: no control
     * characters, and console style tags render as text.
     */
    private function safe(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/\p{Cc}+/u', ' ', $text));
    }
}
