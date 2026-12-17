<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;

function phantomRowCard(): Card
{
    $set = Set::create(['tcgdex_id' => '30th', 'name' => '30th']);
    $card = Card::create([
        'tcgdex_id' => '30th-001', 'set_id' => $set->id, 'local_id' => '001', 'name' => 'Exeggcute',
        'variants' => ['normal' => true, 'holo' => false, 'reverse' => false],
        'raw' => ['variants_detailed' => [['type' => 'normal', 'size' => 'standard', 'stamp' => ['30th-anniversary'], 'thirdParty' => ['tcgplayer' => 716435]]]],
    ]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'origin' => 'tcgdex', 'variant' => 'holofoil', 'captured_on' => '2026-12-15', 'market_minor' => 16, 'raw' => ['productId' => 716435]]);

    return $card;
}

test('the command is a dry run unless told to apply, and says what applying would do', function () {
    $card = phantomRowCard();

    $this->artisan('catalog:rekey-off-catalog-prices')
        ->expectsOutputToContain('Dry run')
        ->expectsOutputToContain('Rows moved to their print: 1')
        ->assertSuccessful();

    expect(CardPriceSnapshot::where('card_id', $card->id)->value('variant'))->toBe('holofoil');
});

test('with --apply it moves the rows and reminds to rebuild the price caches', function () {
    $card = phantomRowCard();

    $this->artisan('catalog:rekey-off-catalog-prices', ['--apply' => true])
        ->expectsOutputToContain('Rows moved to their print: 1')
        ->expectsOutputToContain('prices:bump-version')
        ->expectsOutputToContain('prices:refresh-week-baselines')
        ->assertSuccessful();

    expect(CardPriceSnapshot::where('card_id', $card->id)->value('variant'))->toBe('normal');
});
