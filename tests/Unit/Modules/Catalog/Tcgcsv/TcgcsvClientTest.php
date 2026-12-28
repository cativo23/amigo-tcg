<?php

declare(strict_types=1);

use App\Modules\Catalog\Tcgcsv\TcgcsvClient;
use App\Modules\Catalog\Tcgcsv\TcgcsvPriceParser;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

test('reads the build time tcgcsv publishes, identifying itself as tcgcsv asks', function () {
    Http::fake(['tcgcsv.com/last-updated.txt' => Http::response("2026-10-05T20:05:57+0000\n", 200)]);

    $built = app(TcgcsvClient::class)->lastUpdated();

    expect($built->toIso8601String())->toBe('2026-10-05T20:05:57+00:00');
    Http::assertSent(fn ($request) => str_starts_with($request->header('User-Agent')[0] ?? '', 'amigo-tcg/')
        && str_contains($request->header('User-Agent')[0], 'amigotcg.cativo.dev'));
});

test('fetches and parses one group\'s prices', function () {
    Http::fake(['tcgcsv.com/tcgplayer/3/24688/prices' => Http::response([
        'success' => true, 'errors' => [],
        'results' => [['productId' => 704873, 'lowPrice' => 150.0, 'marketPrice' => 160.63, 'subTypeName' => 'Holofoil']],
    ], 200)]);

    $rows = app(TcgcsvClient::class)->prices(24688);

    expect($rows)->toHaveCount(1);
    expect($rows[0]->marketMinor)->toBe(16063);
});

test('a server error surfaces instead of reading as an empty group', function () {
    Http::fake(['tcgcsv.com/tcgplayer/3/24688/prices' => Http::response('down', 503)]);

    expect(fn () => app(TcgcsvClient::class)->prices(24688))->toThrow(RequestException::class);
});

test('a build time in any other shape is rejected rather than read as now', function (string $body) {
    Http::fake(['tcgcsv.com/last-updated.txt' => Http::response($body, 200)]);

    expect(fn () => app(TcgcsvClient::class)->lastUpdated())->toThrow(UnexpectedValueException::class);
})->with(['', "not a date\nfake log line", '2026-10-05']);

test('a groups payload that is not a success is an error, not an empty list', function () {
    Http::fake(['tcgcsv.com/tcgplayer/3/groups' => Http::response(['success' => false], 200)]);

    expect(fn () => app(TcgcsvClient::class)->groups())->toThrow(UnexpectedValueException::class);
});

test('a response past the size cap is refused while reading, whatever its headers say', function () {
    Http::fake(['tcgcsv.com/tcgplayer/3/24688/prices' => Http::response(str_repeat(' ', 5_000_001), 200)]);

    expect(fn () => app(TcgcsvClient::class)->prices(24688))->toThrow(UnexpectedValueException::class);
});

test('only an https base URL is accepted', function () {
    expect(fn () => new TcgcsvClient('http://tcgcsv.com', 'ua', new TcgcsvPriceParser))
        ->toThrow(InvalidArgumentException::class);
});

test('group names and abbreviations are plain text, and a malformed abbreviation is dropped', function () {
    Http::fake(['tcgcsv.com/tcgplayer/3/groups' => Http::response(['success' => true, 'results' => [
        ['groupId' => 1, 'name' => "ME: Set\e]52;c;evil\x07", 'abbreviation' => ['not', 'a', 'string'], 'isSupplemental' => false],
    ]], 200)]);

    $groups = app(TcgcsvClient::class)->groups();

    expect($groups[0]['name'])->toBe('ME: Set]52;c;evil');
    expect($groups[0]['abbreviation'])->toBeNull();
});

test('a body that breaks mid-read is a connection failure, not a crash', function () {
    $broken = FnStream::decorate(Utils::streamFor('{"success":true'), [
        'isSeekable' => fn () => false,
        'eof' => fn () => false,
        'read' => fn () => throw new RuntimeException('Unable to read from stream'),
    ]);
    Http::fake(['tcgcsv.com/tcgplayer/3/24688/prices' => Http::response($broken, 200)]);

    expect(fn () => app(TcgcsvClient::class)->prices(24688))->toThrow(ConnectionException::class);
});

test('a body that stalls past the read deadline is a connection failure', function () {
    $stalled = FnStream::decorate(Utils::streamFor(''), [
        'isSeekable' => fn () => false,
        'eof' => fn () => false,
        'read' => fn () => '',
    ]);
    Http::fake(['tcgcsv.com/tcgplayer/3/24688/prices' => Http::response($stalled, 200)]);
    $client = new TcgcsvClient('https://tcgcsv.com', 'amigo-tcg/1', new TcgcsvPriceParser, bodyDeadlineSeconds: 0.0);

    expect(fn () => $client->prices(24688))->toThrow(ConnectionException::class);
});

test('reads a group\'s products as name and printed number by product id', function () {
    Http::fake(['tcgcsv.com/tcgplayer/3/1840/products' => Http::response([
        'success' => true, 'errors' => [],
        'results' => [
            ['productId' => 707025, 'name' => 'Bastiodon - 062/084 (Non-Holo)', 'extendedData' => [
                ['name' => 'Rarity', 'value' => 'Rare'],
                ['name' => 'Number', 'value' => '062/084'],
            ]],
            // Sealed product: no card number, so it can never identify a card.
            ['productId' => 700001, 'name' => 'Some Booster Box', 'extendedData' => []],
        ],
    ], 200)]);

    expect(app(TcgcsvClient::class)->products(1840))->toBe([
        707025 => ['name' => 'Bastiodon - 062/084 (Non-Holo)', 'number' => '062/084'],
        700001 => ['name' => 'Some Booster Box', 'number' => null],
    ]);
});

test('a product\'s name and number lose their control characters', function () {
    Http::fake(['tcgcsv.com/tcgplayer/3/1840/products' => Http::response(['success' => true, 'results' => [
        ['productId' => 707025, 'name' => "Flabébé\u{001B}[2J\u{009B}", 'extendedData' => [['name' => 'Number', 'value' => "062\u{0007}/084\u{009B}"]]],
    ]], 200)]);

    expect(app(TcgcsvClient::class)->products(1840))->toBe([707025 => ['name' => 'Flabébé[2J', 'number' => '062/084']]);
});

test('a malformed product rejects the whole group, so a schema change never reads as no identities', function (mixed $product) {
    Http::fake(['tcgcsv.com/tcgplayer/3/1840/products' => Http::response(['success' => true, 'results' => [
        ['productId' => 707025, 'name' => 'Bastiodon - 062/084 (Non-Holo)', 'extendedData' => [['name' => 'Number', 'value' => '062/084']]],
        $product,
    ]], 200)]);

    expect(fn () => app(TcgcsvClient::class)->products(1840))->toThrow(UnexpectedValueException::class);
})->with([
    'a string product id' => [['productId' => '707026', 'name' => 'Rampardos - 063/084']],
    'no name' => [['productId' => 707026]],
    'not an object' => ['junk'],
]);

test('a malformed products response surfaces instead of reading as an empty group', function () {
    Http::fake(['tcgcsv.com/tcgplayer/3/1840/products' => Http::response(['success' => false, 'results' => []], 200)]);

    expect(fn () => app(TcgcsvClient::class)->products(1840))->toThrow(UnexpectedValueException::class);
});
