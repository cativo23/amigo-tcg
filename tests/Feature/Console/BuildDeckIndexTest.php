<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\DeckVectors as V;
use Tests\Support\TcgdexSlice;

beforeEach(function () {
    $root = sys_get_temp_dir().'/decks-build-'.bin2hex(random_bytes(4));
    $this->dataPath = $root.'/data';
    $this->cachePath = $root.'/cache';
    File::ensureDirectoryExists($this->dataPath);
    File::copy(database_path('data/decks/set-rules.json'), $this->dataPath.'/set-rules.json');
    config(['decks.data_path' => $this->dataPath, 'decks.cache_path' => $this->cachePath, 'decks.backoff_ms' => 0]);
    $this->travelTo('2026-12-01 10:00:00');
    $this->root = $root;
});

afterEach(fn () => File::deleteDirectory($this->root));

function builtFiles(string $dataPath): array
{
    return [
        'index' => is_file($dataPath.'/standard-index.json') ? file_get_contents($dataPath.'/standard-index.json') : null,
        'meta' => is_file($dataPath.'/index-meta.json') ? file_get_contents($dataPath.'/index-meta.json') : null,
    ];
}

test('the builder reproduces the TypeScript builder\'s output on the tcgdex slice byte for byte', function () {
    TcgdexSlice::fake();

    $this->artisan('decks:build-index')->assertExitCode(0);

    $files = builtFiles($this->dataPath);
    expect($files['index'])->toBe(file_get_contents(base_path('tests/Fixtures/decks/builder/cards.json')));

    $expected = V::json('builder/index-meta.json');
    $meta = json_decode($files['meta'], true, 8, JSON_THROW_ON_ERROR);
    expect($meta['date'])->toBe($expected['date'])
        ->and($meta['hash'])->toBe($expected['hash'])
        ->and($meta['count'])->toBe($expected['count']);
});

test('a set with no mark and no rule stops the build and lists every such set', function () {
    TcgdexSlice::fake();
    $rules = json_decode(File::get($this->dataPath.'/set-rules.json'), true);
    unset($rules['me06']);
    File::put($this->dataPath.'/set-rules.json', json_encode($rules));

    $this->artisan('decks:build-index')
        ->expectsOutputToContain('Unknown legality for sets: me06 (30 cards)')
        ->assertExitCode(1);

    expect(builtFiles($this->dataPath))->toBe(['index' => null, 'meta' => null]);
});

test('tcgdex responses are cached on disk and a second run sends no request', function () {
    TcgdexSlice::fake();

    $this->artisan('decks:build-index')->assertExitCode(0);
    $sent = Http::recorded()->count();
    expect($sent)->toBeGreaterThan(0);

    File::delete($this->dataPath.'/standard-index.json');
    $this->artisan('decks:build-index')->assertExitCode(0);

    expect(Http::recorded()->count())->toBe($sent);
});

test('the output is sorted by folded name, set, number and carries a date and a hash', function () {
    TcgdexSlice::fake();
    $this->artisan('decks:build-index')->assertExitCode(0);

    $files = builtFiles($this->dataPath);
    $cards = json_decode($files['index'], true, 512, JSON_THROW_ON_ERROR);
    $sorted = $cards;
    usort($sorted, fn ($a, $b) => strcmp($a['f'], $b['f']) ?: strcmp($a['s'], $b['s']) ?: strcmp($a['c'], $b['c']));
    $meta = json_decode($files['meta'], true, 8, JSON_THROW_ON_ERROR);

    expect($cards)->toBe($sorted)
        ->and($meta['date'])->toBe('2026-12-01')
        ->and($meta['hash'])->toBe(substr(hash('sha256', $files['index']), 0, 10))
        ->and($meta['count'])->toBe(count($cards));
});

test('cards without an official set abbreviation stop the build', function () {
    TcgdexSlice::fake(['/sets/sv06.5' => function (array $set): array {
        $set['abbreviation'] = [];
        unset($set['tcgOnline']);

        return $set;
    }]);
    $expected = V::json('builder/failures.json')['noAbbreviation']['error'];

    $this->artisan('decks:build-index')
        ->expectsOutputToContain($expected)
        ->assertExitCode(1);

    expect(builtFiles($this->dataPath))->toBe(['index' => null, 'meta' => null]);
});

test('a card tcgdex has no detail for is skipped with a warning, not fatal', function () {
    TcgdexSlice::fake(['/sets/2024sv' => function (array $set): array {
        $set['cards'][] = ['id' => '2024sv-9999', 'localId' => '9999', 'name' => 'Ghost'];

        return $set;
    }]);

    $this->artisan('decks:build-index')
        ->expectsOutputToContain('Skipping card with no detail: 2024sv-9999')
        ->assertExitCode(0);
});

test('Pokémon TCG Pocket sets are not fetched', function () {
    TcgdexSlice::fake();
    $this->artisan('decks:build-index')->assertExitCode(0);

    $tcgp = collect(json_decode(File::get(base_path('tests/Fixtures/decks/tcgdex-slice/sets.json')), true))
        ->pluck('id')
        ->first(fn ($id) => json_decode(File::get(base_path("tests/Fixtures/decks/tcgdex-slice/sets/{$id}.json")), true)['serie']['id'] === 'tcgp');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/cards/'.$tcgp.'-'));
});

test('the index is written the way JavaScript writes JSON: unicode, slashes and line separators stay literal', function () {
    $setFile = json_decode(File::get(base_path('tests/Fixtures/decks/tcgdex-slice/sets/me06.json')), true);
    $cardId = $setFile['cards'][0]['id'];
    TcgdexSlice::fake(["/cards/{$cardId}" => function (array $card): array {
        $card['name'] = "Flabébé ’ex’ a/b\u{2028}\t\"q\"";

        return $card;
    }]);

    $this->artisan('decks:build-index')->assertExitCode(0);

    $json = File::get($this->dataPath.'/standard-index.json');
    expect($json)->toContain('"n":"Flabébé ’ex’ a/b'."\u{2028}".'\\t\\"q\\""')
        ->and($json)->toContain('"f":"flabebe \'ex\' a/b')
        ->and($json)->not->toContain('\\u00e9')
        ->and($json)->not->toContain('\\/');
});

test('--fresh re-reads the set list from tcgdex instead of the disk cache', function () {
    // The first registered fake wins, so one fake serves both phases and a flag changes what tcgdex "says".
    $dropped = false;
    TcgdexSlice::fake(['/sets' => function (array $sets) use (&$dropped): array {
        return $dropped ? array_values(array_filter($sets, fn (array $s): bool => $s['id'] !== 'me06')) : $sets;
    }]);

    $this->artisan('decks:build-index')->assertExitCode(0);
    $full = json_decode(File::get($this->dataPath.'/standard-index.json'), true);

    // tcgdex now lists one set fewer. Without --fresh the cached list wins, so nothing changes.
    $dropped = true;
    $this->artisan('decks:build-index')->assertExitCode(0);
    expect(json_decode(File::get($this->dataPath.'/standard-index.json'), true))->toHaveCount(count($full));

    $this->artisan('decks:build-index', ['--fresh' => true])->assertExitCode(0);
    $fresh = json_decode(File::get($this->dataPath.'/standard-index.json'), true);
    expect(count($fresh))->toBeLessThan(count($full))
        ->and(json_decode(File::get($this->dataPath.'/index-meta.json'), true)['sets'])->not->toContain('me06');
});

test('a malformed set rules file is reported, not a stack trace', function () {
    TcgdexSlice::fake();
    File::put($this->dataPath.'/set-rules.json', '{bad');

    $this->artisan('decks:build-index')
        ->expectsOutputToContain('not valid JSON')
        ->assertExitCode(1);
});

test('a card id with a trailing newline is malformed and skipped', function () {
    TcgdexSlice::fake(['/sets/2024sv' => function (array $set): array {
        $set['cards'][] = ['id' => "2024sv-1\n", 'localId' => '1', 'name' => 'Newline'];

        return $set;
    }]);

    $this->artisan('decks:build-index')
        ->expectsOutputToContain('Skipping malformed card id')
        ->assertExitCode(0);
});

test('writing the index leaves no temporary file behind', function () {
    TcgdexSlice::fake();
    $this->artisan('decks:build-index')->assertExitCode(0);

    $files = array_map('basename', glob($this->dataPath.'/*') ?: []);
    sort($files);

    expect($files)->toBe(['index-meta.json', 'set-rules.json', 'standard-index.json']);
});

test('a tcgdex entry without an id stops the build and says which field is missing', function () {
    TcgdexSlice::fake(['/sets' => function (array $sets): array {
        unset($sets[0]['id']);

        return $sets;
    }]);

    $this->artisan('decks:build-index')
        ->expectsOutputToContain('tcgdex sent no "id"')
        ->assertExitCode(1);

    expect(builtFiles($this->dataPath))->toBe(['index' => null, 'meta' => null]);
});
