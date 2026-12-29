<?php

declare(strict_types=1);

use App\Modules\Catalog\Contracts\CardCatalogProvider;
use App\Modules\Catalog\Contracts\CardImageFallback;
use App\Modules\Catalog\Contracts\LinkedCardImage;
use App\Modules\Catalog\Data\CardDetailData;
use App\Modules\Catalog\Data\PriceEntryData;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Services\CatalogSyncService;
use App\Modules\Catalog\Tcgcsv\TcgplayerProductImage;
use Illuminate\Support\Facades\Http;
use Spatie\LaravelData\DataCollection;

const CATALOG_PRODUCT_IMAGE = 'https://tcgplayer-cdn.tcgplayer.com/product/647306_in_1000x1000.jpg';

beforeEach(function () {
    $this->app->instance(LinkedCardImage::class, app(TcgplayerProductImage::class));
    Http::fake(['tcgplayer-cdn.tcgplayer.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg'])]);
    $this->set = Set::create(['tcgdex_id' => 'svp', 'name' => 'SVP Black Star Promos', 'variant_counts' => ['holo' => 1]]);
});

/** @param list<array<string, mixed>> $entries */
function unlinkedCard(Set $set, array $entries): Card
{
    return Card::create([
        'tcgdex_id' => 'svp-211', 'set_id' => $set->id, 'local_id' => '211', 'name' => 'Gothitelle',
        'raw' => ['variants_detailed' => $entries],
    ]);
}

/** @return array<string, mixed> */
function productEntry(int $productId, array $extra = []): array
{
    return ['type' => 'holo', 'size' => 'standard', 'thirdParty' => ['tcgplayer' => $productId], ...$extra];
}

test('a card with no link takes the image of the product tcgdex names for its plain print', function () {
    $card = unlinkedCard($this->set, [productEntry(647306), productEntry(999, ['stamp' => ['staff']])]);

    expect(app(LinkedCardImage::class)->resolve($card))->toBe(CATALOG_PRODUCT_IMAGE);
});

test('a card whose tcgdex entries do not settle on one plain product gets no image', function (array $entries) {
    expect(app(LinkedCardImage::class)->resolve(unlinkedCard($this->set, $entries)))->toBeNull();
})->with([
    'two plain products' => [[productEntry(1), productEntry(2, ['type' => 'normal'])]],
    'only a stamped print' => [[productEntry(1, ['stamp' => ['staff']])]],
    'only a foil print' => [[productEntry(1, ['foil' => 'cosmos'])]],
    'only a jumbo' => [[productEntry(1, ['size' => 'jumbo'])]],
]);

test('stored links still decide over the product tcgdex names', function () {
    $card = unlinkedCard($this->set, [productEntry(647306)]);
    foreach (['holofoil' => 1, 'normal' => 2] as $variant => $product) {
        CardTcgplayerLink::create(['card_id' => $card->id, 'variant' => $variant, 'product_id' => $product, 'sub_type' => 'Normal', 'group_id' => 1, 'method' => 'admin']);
    }

    expect(app(LinkedCardImage::class)->resolve($card))->toBeNull();
});

test('syncing a card tcgdex sends no image for stores the TCGplayer one', function () {
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'svp-211', setTcgdexId: 'svp', localId: '211', name: 'Gothitelle', rarity: 'Promo',
        variants: ['holo' => true], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []),
        raw: ['variants_detailed' => [productEntry(647306)]],
    ));
    unlinkedCard($this->set, []);

    $card = (new CatalogSyncService($provider))->syncCard('svp-211');

    expect($card->official_image_url)->toBe(CATALOG_PRODUCT_IMAGE)
        ->and($card->fresh()->official_image_url)->toBe(CATALOG_PRODUCT_IMAGE);
});

function syncedImagelessCard(int $productId): Card
{
    $provider = Mockery::mock(CardCatalogProvider::class);
    $provider->shouldReceive('findCard')->andReturn(new CardDetailData(
        tcgdexId: 'svp-211', setTcgdexId: 'svp', localId: '211', name: 'Gothitelle', rarity: 'Promo',
        variants: ['holo' => true], officialImageUrl: null,
        prices: new DataCollection(PriceEntryData::class, []),
        raw: ['variants_detailed' => [productEntry($productId)]],
    ));

    return (new CatalogSyncService($provider))->syncCard('svp-211');
}

test('a later sync replaces the TCGplayer image once tcgdex hosts its own', function () {
    unlinkedCard($this->set, [])->update(['official_image_url' => CATALOG_PRODUCT_IMAGE]);
    $this->app->instance(CardImageFallback::class, new class implements CardImageFallback
    {
        public function resolve(string $setTcgdexId, string $localId): ?string
        {
            return 'https://assets.tcgdex.net/en/sv/svp/211/high.webp';
        }
    });

    expect(syncedImagelessCard(647306)->official_image_url)->toBe('https://assets.tcgdex.net/en/sv/svp/211/high.webp');
});

test('a later sync follows the product when the card turns out to be another one', function () {
    unlinkedCard($this->set, [])->update(['official_image_url' => 'https://tcgplayer-cdn.tcgplayer.com/product/111_in_1000x1000.jpg']);

    expect(syncedImagelessCard(647306)->official_image_url)->toBe(CATALOG_PRODUCT_IMAGE);
});
