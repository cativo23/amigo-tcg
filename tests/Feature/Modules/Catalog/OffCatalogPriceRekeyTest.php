<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\OffCatalogPriceRekey;
use Illuminate\Support\Facades\DB;

/** A card the catalog offers only `$offered`, whose single standard entry carries `$productId`. */
function rekeyCard(string $tcgdexId, string $entryType, int $productId, array $variants, array $extraEntries = []): Card
{
    $set = Set::firstOrCreate(['tcgdex_id' => explode('-', $tcgdexId)[0]], ['name' => 'Set']);

    return Card::create([
        'tcgdex_id' => $tcgdexId, 'set_id' => $set->id, 'local_id' => explode('-', $tcgdexId)[1], 'name' => 'Card',
        'variants' => $variants,
        'raw' => ['variants_detailed' => [
            ['type' => $entryType, 'size' => 'standard', 'stamp' => ['staff'], 'thirdParty' => ['tcgplayer' => $productId]],
            ...$extraEntries,
        ]],
    ]);
}

function rekeyRow(Card $card, string $variant, string $day, string $origin = 'tcgdex', int $minor = 16, string $source = 'tcgplayer', array $raw = []): void
{
    CardPriceSnapshot::create([
        'card_id' => $card->id, 'source' => $source, 'origin' => $origin, 'variant' => $variant,
        'captured_on' => $day, 'market_minor' => $minor, 'raw' => $raw,
    ]);
}

function rekeyVariants(Card $card): array
{
    return CardPriceSnapshot::where('card_id', $card->id)->orderBy('variant')->orderBy('captured_on')->get()
        ->map(fn ($r) => $r->variant.'|'.$r->origin.'|'.$r->captured_on->toDateString())->all();
}

test('a phantom row on a day the real print has its own row is deleted, and one on a day it has none moves to the print', function () {
    // 30th-001: the catalog offers normal; tcgdex's price was filed under holofoil.
    $card = rekeyCard('30th-001', 'normal', 716435, ['normal' => true, 'holo' => false, 'reverse' => false]);
    rekeyRow($card, 'normal', '2026-12-16', 'tcgcsv', raw: ['productId' => 716435, 'subType' => 'Holofoil']);
    rekeyRow($card, 'holofoil', '2026-12-16', raw: ['productId' => 716435]);
    rekeyRow($card, 'holofoil', '2026-12-15', raw: ['productId' => 716435]);

    $report = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(rekeyVariants($card))->toBe(['normal|tcgdex|2026-12-15', 'normal|tcgcsv|2026-12-16'])
        ->and(CardPriceSnapshot::where('captured_on', '2026-12-15')->value('raw'))->toEqual(['productId' => 716435, 'subType' => 'Holofoil'])
        ->and($report['rows_deleted'])->toBe(1)
        ->and($report['rows_rekeyed'])->toBe(1);
});

test('a card priced only under the label gets its rows and link on the print it offers', function () {
    // mep-004: the catalog offers holofoil; the price and the link sit on normal.
    $card = rekeyCard('mep-004', 'holo', 650001, ['normal' => false, 'holo' => true, 'reverse' => false]);
    rekeyRow($card, 'normal', '2026-12-16', raw: ['productId' => 650001]);
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'normal', 'product_id' => 650001, 'sub_type' => 'Normal', 'group_id' => 24451, 'method' => 'tcgdex-price']);

    $report = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(rekeyVariants($card))->toBe(['holofoil|tcgdex|2026-12-16'])
        ->and(CardPriceSnapshot::first()->raw)->toEqual(['productId' => 650001, 'subType' => 'Normal'])
        ->and(CardTcgplayerLink::where('card_id', $card->id)->get(['variant', 'sub_type'])->map->only(['variant', 'sub_type'])->all())
        ->toBe([['variant' => 'holofoil', 'sub_type' => 'Normal']])
        ->and($report['links_rekeyed'])->toBe(1);
});

test('an off-catalog link is deleted when the print it belongs to already has one', function () {
    $card = rekeyCard('mep-002', 'holo', 650002, ['normal' => false, 'holo' => true, 'reverse' => false]);
    foreach (['normal' => 'Normal', 'holofoil' => 'Holofoil'] as $variant => $subType) {
        CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => $variant, 'product_id' => 650002, 'sub_type' => $subType, 'group_id' => 24451, 'method' => 'tcgdex-price']);
    }
    rekeyRow($card, 'normal', '2026-12-16', raw: ['productId' => 650002]);

    $report = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(CardTcgplayerLink::where('card_id', $card->id)->pluck('variant')->all())->toBe(['holofoil'])
        ->and($report['links_deleted'])->toBe(1);
});

test('week baselines on a variant the card does not offer are removed', function () {
    $card = rekeyCard('30th-002', 'normal', 716436, ['normal' => true, 'holo' => false, 'reverse' => false]);
    rekeyRow($card, 'holofoil', '2026-12-16', raw: ['productId' => 716436]);
    foreach (['normal', 'holofoil'] as $variant) {
        DB::table('card_price_week_baselines')->insert(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => $variant, 'anchor_on' => '2026-12-16', 'baseline_id' => 1, 'baseline_on' => '2026-12-09', 'baseline_origin' => 'tcgdex', 'baseline_minor' => 10]);
    }

    $report = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(DB::table('card_price_week_baselines')->where('card_id', $card->id)->pluck('variant')->all())->toBe(['normal'])
        ->and($report['baselines_deleted'])->toBe(1);
});

test('rows on offered variants, hand prices and unresolvable products are left alone', function () {
    $healthy = rekeyCard('me05-116', 'holo', 704873, ['normal' => false, 'holo' => true, 'reverse' => false]);
    rekeyRow($healthy, 'holofoil', '2026-12-16', raw: ['productId' => 704873]);
    rekeyRow($healthy, 'normal', '2026-12-16', source: 'manual', raw: []);

    // Two entries carry the product: which print it prices cannot be told.
    $ambiguous = rekeyCard('xx01-001', 'normal', 700, ['normal' => true, 'holo' => true, 'reverse' => false], [
        ['type' => 'holo', 'size' => 'standard', 'stamp' => ['staff'], 'thirdParty' => ['tcgplayer' => 700]],
    ]);
    rekeyRow($ambiguous, 'reverse-holofoil', '2026-12-16', raw: ['productId' => 700]);

    $report = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(rekeyVariants($healthy))->toBe(['holofoil|tcgdex|2026-12-16', 'normal|tcgdex|2026-12-16'])
        ->and(rekeyVariants($ambiguous))->toBe(['reverse-holofoil|tcgdex|2026-12-16'])
        ->and($report['rows_unresolved'])->toBe(1)
        ->and($report['rows_deleted'] + $report['rows_rekeyed'])->toBe(0);
});

test('a dry run reports what it would do and changes nothing', function () {
    $card = rekeyCard('30th-001', 'normal', 716435, ['normal' => true, 'holo' => false, 'reverse' => false]);
    rekeyRow($card, 'normal', '2026-12-16', 'tcgcsv', raw: ['productId' => 716435, 'subType' => 'Holofoil']);
    rekeyRow($card, 'holofoil', '2026-12-16', raw: ['productId' => 716435]);
    rekeyRow($card, 'holofoil', '2026-12-15', raw: ['productId' => 716435]);

    $report = app(OffCatalogPriceRekey::class)->run(apply: false);

    expect(rekeyVariants($card))->toBe(['holofoil|tcgdex|2026-12-15', 'holofoil|tcgdex|2026-12-16', 'normal|tcgcsv|2026-12-16'])
        ->and($report['rows_deleted'])->toBe(1)
        ->and($report['rows_rekeyed'])->toBe(1);
});

test('a second run finds nothing left to do', function () {
    $card = rekeyCard('30th-001', 'normal', 716435, ['normal' => true, 'holo' => false, 'reverse' => false]);
    rekeyRow($card, 'holofoil', '2026-12-15', raw: ['productId' => 716435]);

    app(OffCatalogPriceRekey::class)->run(apply: true);
    $second = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(array_sum($second))->toBe(0);
});

test('every card is visited when there are more of them than one chunk', function () {
    foreach (range(1, 5) as $n) {
        $card = rekeyCard("30th-00{$n}", 'normal', 716400 + $n, ['normal' => true, 'holo' => false, 'reverse' => false]);
        rekeyRow($card, 'holofoil', '2026-12-15', raw: ['productId' => 716400 + $n]);
    }

    $report = app(OffCatalogPriceRekey::class)->run(apply: true, chunk: 2);

    expect($report['rows_rekeyed'])->toBe(5)
        ->and(CardPriceSnapshot::where('variant', 'normal')->count())->toBe(5);
});

test('a stray row is deleted only when the print\'s row that day is the same product', function () {
    // The block prices two different products under two labels: the stray is a real series, not a copy.
    $card = rekeyCard('xx02-001', 'normal', 716435, ['normal' => true, 'holo' => false, 'reverse' => false]);
    rekeyRow($card, 'normal', '2026-12-16', 'tcgcsv', raw: ['productId' => 111111]);
    rekeyRow($card, 'holofoil', '2026-12-16', raw: ['productId' => 716435]);

    $report = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(rekeyVariants($card))->toBe(['holofoil|tcgdex|2026-12-16', 'normal|tcgcsv|2026-12-16'])
        ->and($report['rows_deleted'])->toBe(0)
        ->and($report['rows_unresolved'])->toBe(1);
});

test('rows and links on a variant built by hand are never moved', function () {
    $card = rekeyCard('xx03-001', 'normal', 716436, ['normal' => true, 'holo' => false, 'reverse' => false]);
    foreach (['2026-12-15', '2026-12-16'] as $day) {
        rekeyRow($card, 'normal', $day, 'tcgcsv', raw: ['productId' => 716436]);
        rekeyRow($card, 'holofoil:cosmos+player-rewards-program', $day, 'tcgcsv', raw: ['productId' => 716436]);
    }
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'holofoil:cosmos+player-rewards-program', 'product_id' => 716436, 'sub_type' => 'Holofoil', 'group_id' => 22880, 'method' => 'admin']);

    $report = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(CardPriceSnapshot::where('variant', 'holofoil:cosmos+player-rewards-program')->count())->toBe(2)
        ->and(CardTcgplayerLink::where('card_id', $card->id)->pluck('variant')->all())->toBe(['holofoil:cosmos+player-rewards-program'])
        ->and(array_sum($report))->toBe(0);
});

test('when two links meet on one print the more trusted one is kept', function () {
    $card = rekeyCard('mep-005', 'holo', 650005, ['normal' => false, 'holo' => true, 'reverse' => false]);
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'normal', 'product_id' => 650005, 'sub_type' => 'Normal', 'group_id' => 24451, 'method' => 'admin']);
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 650005, 'sub_type' => 'Holofoil', 'group_id' => 24451, 'method' => 'tcgdex-thirdparty']);

    app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(CardTcgplayerLink::where('card_id', $card->id)->get(['variant', 'method'])->map->only(['variant', 'method'])->all())
        ->toBe([['variant' => 'holofoil', 'method' => 'admin']]);
});

test('two links to different products are left for a person to look at', function () {
    $card = rekeyCard('mep-006', 'holo', 650006, ['normal' => false, 'holo' => true, 'reverse' => false]);
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'normal', 'product_id' => 650006, 'sub_type' => 'Normal', 'group_id' => 24451, 'method' => 'tcgdex-price']);
    CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => 'holofoil', 'product_id' => 999999, 'sub_type' => 'Holofoil', 'group_id' => 24451, 'method' => 'tcgdex-price']);

    $report = app(OffCatalogPriceRekey::class)->run(apply: true);

    expect(CardTcgplayerLink::where('card_id', $card->id)->count())->toBe(2)
        ->and($report['links_unresolved'])->toBe(1)
        ->and($report['links_deleted'])->toBe(0);
});
