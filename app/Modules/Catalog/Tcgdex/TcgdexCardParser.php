<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Tcgdex;

use App\Modules\Catalog\Data\CardDetailData;
use App\Modules\Catalog\Data\PriceEntryData;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use Spatie\LaravelData\DataCollection;

/**
 * Turns a tcgdex card payload into a card. Its id, name, number and set id are
 * required; anything else that is of the wrong type is left empty. The payload
 * itself is kept untouched as the card's raw data.
 */
final class TcgdexCardParser
{
    public function __construct(private readonly TcgdexPricingParser $pricing = new TcgdexPricingParser) {}

    public function parse(string $requestedId, mixed $json): CardDetailData
    {
        if (! is_array($json)) {
            throw MalformedCatalogResponseException::forCard($requestedId, 'response body is not a JSON object.');
        }

        $required = fn (mixed $data, string $key, string $name): string => TcgdexPayload::string($data, $key)
            ?? throw MalformedCatalogResponseException::forCard($requestedId, "missing or non-string \"{$name}\".");

        $image = TcgdexPayload::string($json, 'image');

        return new CardDetailData(
            tcgdexId: $required($json, 'id', 'id'),
            name: $required($json, 'name', 'name'),
            localId: $required($json, 'localId', 'localId'), // never cast to int — zero-padding must survive
            setTcgdexId: $required(TcgdexPayload::map($json, 'set'), 'id', 'set.id'),
            rarity: TcgdexPayload::string($json, 'rarity'),
            variants: TcgdexPayload::map($json, 'variants'),
            officialImageUrl: $image === null ? null : "{$image}/high.webp",
            prices: new DataCollection(PriceEntryData::class, [
                ...$this->pricing->base($requestedId, $json),
                ...$this->pricing->special($requestedId, $json),
            ]),
            raw: $json,
        );
    }
}
