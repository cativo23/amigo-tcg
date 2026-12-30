<?php

declare(strict_types=1);

namespace App\Modules\Collection\Support;

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Support\CardVariants;
use App\Modules\Catalog\Support\MasterPockets;
use App\Modules\Catalog\Support\PrintedStrip;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Services\Valuation;
use App\Support\Cast;
use Illuminate\Support\Str;

/**
 * A set laid out by print: its pockets in card order, and every figure a
 * master set shows, all derived from the same pockets so they cannot
 * disagree.
 *
 * @phpstan-type Pocket array{card: Card, variant: ?string, label: string, filled: bool, items: list<CollectionItem>, snapshot: ?CardPriceSnapshot}
 */
final readonly class MasterBinder
{
    /**
     * @param  list<Pocket>  $pockets
     * @param  list<array{number: ?string, state: 'owned'|'missing'|'absent'}>  $strip
     * @param  array<int, int>  $unfilled  card id => copies that fill no pocket
     */
    private function __construct(
        public array $pockets,
        public array $strip,
        public array $unfilled,
        public int $owned,
        public int $total,
        public int $missingTotal,
        public int $missingPriced,
    ) {}

    public function missing(): int
    {
        return $this->total - $this->owned;
    }

    /**
     * @param  iterable<int, Card>  $cards  every imported card of the set, in number order, with the
     *                                      collector's `collectionItems` and the deciding `priceSnapshots` loaded
     * @param  int  $setTotal  how many cards the set has
     * @param  bool  $priced  false for a page that shows counts only: no price row is needed or read
     * @param  array<int, list<string>>  $keys  card id => MasterPockets::keys(), when already worked out
     * @param  CardPriceResolver|null  $resolver  the page's own, so each card's history is indexed once
     */
    public static function of(iterable $cards, int $setTotal, bool $priced = true, array $keys = [], ?CardPriceResolver $resolver = null): self
    {
        $resolver ??= new CardPriceResolver;
        $valuation = new Valuation($resolver);

        $pockets = [];
        $unfilled = [];
        $byNumber = [];
        $imported = [];
        $missingTotal = 0;
        $missingPriced = 0;

        foreach ($cards as $card) {
            $prints = $keys[$card->id] ?? MasterPockets::keys($card->variants ?? [], $card->raw ?? [], $card->inferred_variants);
            $single = count($prints) < 2;
            $copies = array_values($card->collectionItems->all());
            $filled = MasterPockets::filled($prints, array_map(fn (CollectionItem $item): ?string => $item->variant, $copies));
            $placed = [];

            foreach ($filled as $position => $isFilled) {
                $variant = $prints[$position] ?? null;
                $items = $single
                    ? $copies
                    : array_values(array_filter($copies, fn (CollectionItem $item): bool => $item->variant === $variant));
                $placed = [...$placed, ...$items];

                $snapshot = match (true) {
                    ! $priced => null,
                    $single && $isFilled => $valuation->headlineSnapshot($card),
                    default => $resolver->resolveForVariant($card, $variant),
                };

                if (! $isFilled && $snapshot?->market_minor !== null) {
                    $missingTotal += $snapshot->market_minor;
                    $missingPriced++;
                }

                $pocket = [
                    'card' => $card,
                    'variant' => $variant,
                    'label' => ! $priced || $variant === null || $single ? '' : self::versionName($variant),
                    'filled' => $isFilled,
                    'items' => $items,
                    'snapshot' => $snapshot,
                ];
                $pockets[] = $pocket;
                $byNumber[self::numberKey((string) $card->local_id)][] = $pocket;
            }

            // Identical copies share a row, so copies are counted by quantity.
            $loose = self::quantity($copies) - self::quantity($placed);
            if ($loose > 0) {
                $unfilled[$card->id] = $loose;
            }

            $imported[] = ['number' => (string) $card->local_id, 'owned' => false];
        }

        $owned = count(array_filter($pockets, fn (array $pocket): bool => $pocket['filled']));
        // One empty pocket per number the catalogue has not imported.
        $absent = max(0, Cast::int($setTotal) - count($imported));

        return new self(
            $pockets,
            self::strip($imported, $byNumber, $setTotal, $absent),
            $unfilled,
            $owned,
            count($pockets) + $absent,
            $missingTotal,
            $missingPriced,
        );
    }

    /**
     * The printed strip's card positions, each opened into that number's
     * pockets. Exactly $absent grey slots: the printed rule's own count can
     * differ for lettered numbers, and the strip must match the total.
     *
     * @param  list<array{number: string, owned: bool}>  $imported
     * @param  array<string, list<Pocket>>  $byNumber
     * @return list<array{number: ?string, state: 'owned'|'missing'|'absent'}>
     */
    private static function strip(array $imported, array $byNumber, int $setTotal, int $absent): array
    {
        $grey = ['number' => null, 'state' => PrintedStrip::ABSENT];
        $slots = [];
        $used = 0;

        foreach (PrintedStrip::slots($imported, $setTotal) as $slot) {
            if ($slot['number'] === null) {
                if ($used < $absent) {
                    $slots[] = $grey;
                    $used++;
                }

                continue;
            }

            foreach ($byNumber[self::numberKey($slot['number'])] ?? [] as $pocket) {
                $slots[] = [
                    'number' => $slot['number'],
                    'state' => $pocket['filled'] ? PrintedStrip::OWNED : PrintedStrip::MISSING,
                ];
            }
        }

        return [...$slots, ...array_fill(0, $absent - $used, $grey)];
    }

    /** @param  array<int, CollectionItem>  $items */
    private static function quantity(array $items): int
    {
        return array_sum(array_map(fn (CollectionItem $item): int => $item->quantity ?? 1, $items));
    }

    /** The short name collectors use for a version: the pattern's own, else the base print's. */
    private static function versionName(string $key): string
    {
        return match ($key) {
            'normal' => 'Normal',
            'holofoil' => 'Holo',
            'reverse-holofoil' => 'Reverse',
            default => Str::after(CardVariants::label($key), ' · '),
        };
    }

    /** '3' and '003' are one position, as on the printed strip. */
    private static function numberKey(string $number): string
    {
        return ctype_digit($number) ? '#'.(int) $number : $number;
    }
}
