<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Tcgdex;

use App\Modules\Catalog\Data\CardSummaryData;
use App\Modules\Catalog\Data\SetSummaryData;
use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Providers\TcgdexCardCatalogProvider;
use InvalidArgumentException;

/** Turns tcgdex's set, set listing and card search payloads into this app's data. */
final class TcgdexSetParser
{
    public function set(string $requestedId, mixed $json): SetSummaryData
    {
        if (! is_array($json)) {
            throw MalformedCatalogResponseException::forSet($requestedId, 'response body is not a JSON object.');
        }

        $required = fn (string $key): string => TcgdexPayload::string($json, $key)
            ?? throw MalformedCatalogResponseException::forSet($requestedId, "missing or non-string \"{$key}\".");

        try {
            $releasedOn = TcgdexPayload::timestamp($json, 'releaseDate');
        } catch (InvalidArgumentException) {
            throw MalformedCatalogResponseException::forSet($requestedId, '"releaseDate" is not a date.');
        }

        return new SetSummaryData(
            tcgdexId: $required('id'),
            name: $required('name'),
            series: TcgdexPayload::string(TcgdexPayload::map($json, 'serie'), 'name'),
            releasedOn: $releasedOn,
            cardCount: $this->cardCount($json),
            logoUrl: $this->logoUrl($json),
            // The collector shorthand printed on the card itself and used
            // across the hobby (e.g. "ASC" for Ascended Heroes) — not every
            // set has one (older/promo sets), so this stays null rather
            // than falling back to a made-up abbreviation.
            abbreviation: TcgdexPayload::string(TcgdexPayload::map($json, 'abbreviation'), 'official'),
            variantCounts: $this->variantCounts(TcgdexPayload::map($json, 'cardCount')),
        );
    }

    /**
     * The set listing reduced to what the picker uses, in a shape that
     * serializes into any cache store.
     *
     * @return list<array{id: string, name: string, cardCount: ?int, logoUrl: ?string}>
     */
    public function listing(mixed $json): array
    {
        if (! is_array($json) || ! array_is_list($json)) {
            throw MalformedCatalogResponseException::forSetListing('response body is not a JSON array.');
        }

        $rows = [];

        foreach ($json as $entry) {
            $id = TcgdexPayload::string($entry, 'id');
            $name = TcgdexPayload::string($entry, 'name');

            if ($id === null || $name === null) {
                continue;
            }

            $rows[] = [
                'id' => $id,
                'name' => $name,
                'cardCount' => $this->cardCount($entry),
                'logoUrl' => $this->logoUrl($entry),
            ];
        }

        if ($rows === []) {
            throw MalformedCatalogResponseException::forSetListing('no usable set entries.');
        }

        return $rows;
    }

    /**
     * The ids of the cards a set payload lists, none when it lists no cards.
     *
     * @return list<string>
     */
    public function cardIds(string $setId, mixed $json): array
    {
        if (! is_array($json) || ! array_key_exists('cards', $json)) {
            return [];
        }

        if (! is_array($json['cards'])) {
            throw MalformedCatalogResponseException::forSet($setId, '"cards" is not a list.');
        }

        return array_values(array_map(
            fn (mixed $card): string => TcgdexPayload::string($card, 'id')
                ?? throw MalformedCatalogResponseException::forSet($setId, 'a card is missing a string "id".'),
            $json['cards'],
        ));
    }

    /** @return list<CardSummaryData> */
    public function search(string $query, mixed $json): array
    {
        if (! is_array($json) || ! array_is_list($json)) {
            throw MalformedCatalogResponseException::forSearch($query, 'response body is not a JSON array.');
        }

        return array_map(function (mixed $card) use ($query): CardSummaryData {
            if (! is_array($card)) {
                throw MalformedCatalogResponseException::forSearch($query, 'a result entry is not a JSON object.');
            }

            $required = fn (string $key): string => TcgdexPayload::string($card, $key)
                ?? throw MalformedCatalogResponseException::forSearch($query, "a result is missing a non-string \"{$key}\".");

            $id = $required('id');
            $localId = $required('localId');
            $name = $required('name');
            $image = TcgdexPayload::string($card, 'image');

            if ($image === null && isset($card['image'])) {
                throw MalformedCatalogResponseException::forSearch($query, 'a result has a non-string "image".');
            }

            return new CardSummaryData(
                tcgdexId: $id,
                setTcgdexId: explode('-', $id)[0],
                localId: $localId,
                name: $name,
                imageUrl: $image === null ? null : "{$image}/high.webp",
            );
        }, $json);
    }

    /**
     * 'total' includes secret rares (ImportSetJob imports them in full);
     * 'official' is only the set's printed checklist number (every card,
     * secrets included, prints e.g. "116/084"), which would let a collector
     * hit "100%" while missing every secret rare.
     */
    private function cardCount(mixed $set): ?int
    {
        $counts = TcgdexPayload::map($set, 'cardCount');
        $total = $counts['total'] ?? $counts['official'] ?? null;

        if (is_float($total) && floor($total) === $total) {
            return (int) $total;
        }

        return is_int($total) ? $total : null;
    }

    /**
     * The set's print counts when the payload carries normal, holo and reverse
     * as non-negative integers, else null: a missing count is unknown, never
     * zero. Zero for all three is how tcgdex marks a set it has not filled in.
     *
     * @param  array<array-key, mixed>  $cardCount
     * @return array{normal: int, holo: int, reverse: int, firstEd: int}|null
     */
    private function variantCounts(array $cardCount): ?array
    {
        $normal = TcgdexPayload::int($cardCount, 'normal');
        $holo = TcgdexPayload::int($cardCount, 'holo');
        $reverse = TcgdexPayload::int($cardCount, 'reverse');

        if ($normal === null || $normal < 0 || $holo === null || $holo < 0 || $reverse === null || $reverse < 0) {
            return null;
        }

        return [
            'normal' => $normal,
            'holo' => $holo,
            'reverse' => $reverse,
            'firstEd' => max(0, TcgdexPayload::int($cardCount, 'firstEd') ?? 0),
        ];
    }

    /**
     * The png logo url for tcgdex's extension-less logo path, or null when
     * it is missing or not on tcgdex's own assets host: the value ends up
     * in an image src and a stored column, so a foreign host or scheme is
     * never passed along.
     */
    private function logoUrl(mixed $set): ?string
    {
        $logo = TcgdexPayload::string($set, 'logo');

        if ($logo === null || ! str_starts_with($logo, TcgdexCardCatalogProvider::LOGO_URL_PREFIX)) {
            return null;
        }

        return "{$logo}.png";
    }
}
