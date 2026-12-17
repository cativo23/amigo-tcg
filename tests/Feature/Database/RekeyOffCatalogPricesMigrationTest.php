<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;

test('the migration moves a phantom row onto the print the card offers and cannot be undone', function () {
    $set = Set::create(['tcgdex_id' => '30th', 'name' => '30th']);
    $card = Card::create([
        'tcgdex_id' => '30th-001', 'set_id' => $set->id, 'local_id' => '001', 'name' => 'Exeggcute',
        'variants' => ['normal' => true, 'holo' => false, 'reverse' => false],
        'raw' => ['variants_detailed' => [['type' => 'normal', 'size' => 'standard', 'stamp' => ['30th-anniversary'], 'thirdParty' => ['tcgplayer' => 716435]]]],
    ]);
    CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'origin' => 'tcgdex', 'variant' => 'holofoil', 'captured_on' => '2026-12-15', 'market_minor' => 16, 'raw' => ['productId' => 716435]]);

    $migration = require database_path('migrations/2026_12_18_000001_rekey_off_catalog_tcgplayer_prices.php');
    $migration->up();

    expect(CardPriceSnapshot::where('card_id', $card->id)->value('variant'))->toBe('normal');

    $migration->down();

    expect(CardPriceSnapshot::where('card_id', $card->id)->value('variant'))->toBe('normal');
});
