<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Modules\Catalog\Contracts\CardCatalogProvider;
use App\Modules\Catalog\Contracts\CardImageFallback;
use App\Modules\Catalog\Contracts\LinkedCardImage;
use App\Modules\Catalog\Listeners\BumpPriceDataVersion;
use App\Modules\Catalog\Providers\TcgdexCardCatalogProvider;
use App\Modules\Catalog\Services\TcgdexImageFallback;
use App\Modules\Catalog\Services\TcgplayerDays;
use App\Modules\Catalog\Tcgcsv\TcgcsvClient;
use App\Modules\Catalog\Tcgcsv\TcgcsvPriceParser;
use App\Modules\Catalog\Tcgcsv\TcgplayerProductImage;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class CatalogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The listener runs on every query: build it once, not per statement.
        $this->app->singleton(BumpPriceDataVersion::class);

        // Per request (or queued job): it keeps the days it read for the rest of it.
        $this->app->scoped(TcgplayerDays::class);

        $this->app->singleton(
            CardImageFallback::class,
            fn () => new TcgdexImageFallback(config()->string('tcgdex.base_url')),
        );

        $this->app->singleton(LinkedCardImage::class, TcgplayerProductImage::class);

        $this->app->singleton(
            CardCatalogProvider::class,
            fn () => new TcgdexCardCatalogProvider(config()->string('tcgdex.base_url')),
        );

        $this->app->singleton(
            TcgcsvClient::class,
            fn () => new TcgcsvClient(
                config()->string('tcgcsv.base_url'),
                config()->string('tcgcsv.user_agent'),
                new TcgcsvPriceParser,
            ),
        );
    }

    public function boot(): void
    {
        Event::listen(QueryExecuted::class, BumpPriceDataVersion::class);
    }
}
