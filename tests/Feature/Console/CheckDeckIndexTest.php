<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\TcgdexSlice;

beforeEach(function () {
    $root = sys_get_temp_dir().'/decks-check-'.bin2hex(random_bytes(4));
    $this->dataPath = $root.'/data';
    File::ensureDirectoryExists($this->dataPath);
    File::copy(database_path('data/decks/set-rules.json'), $this->dataPath.'/set-rules.json');
    File::put($this->dataPath.'/standard-index.json', '[]');
    $this->root = $root;
    config(['decks.data_path' => $this->dataPath, 'decks.backoff_ms' => 0]);

    $ids = collect(json_decode(File::get(base_path('tests/Fixtures/decks/tcgdex-slice/sets.json')), true))->pluck('id');
    $this->knownExceptNew = $ids->reject(fn ($id) => in_array($id, ['sv06.5'], true))->values()->all();
    $this->writeMeta = fn (array $sets) => File::put($this->dataPath.'/index-meta.json', json_encode(['date' => '2026-11-01', 'hash' => 'abc', 'count' => 0, 'sets' => $sets]));
});

afterEach(fn () => File::deleteDirectory($this->root));

test('decks:check-index reports a tcgdex set unknown to the rules file and writes nothing', function () {
    TcgdexSlice::fake();
    ($this->writeMeta)($this->knownExceptNew);
    $before = [md5_file($this->dataPath.'/index-meta.json'), md5_file($this->dataPath.'/standard-index.json'), md5_file($this->dataPath.'/set-rules.json')];

    $this->artisan('decks:check-index')
        ->expectsOutputToContain('sv06.5')
        ->expectsOutputToContain('decks:build-index --fresh')
        ->assertExitCode(1);

    expect([md5_file($this->dataPath.'/index-meta.json'), md5_file($this->dataPath.'/standard-index.json'), md5_file($this->dataPath.'/set-rules.json')])->toBe($before);
});

test('decks:check-index passes when every set was seen at the last build', function () {
    TcgdexSlice::fake();
    $all = collect(json_decode(File::get(base_path('tests/Fixtures/decks/tcgdex-slice/sets.json')), true))->pluck('id')->all();
    ($this->writeMeta)($all);

    $this->artisan('decks:check-index')->assertExitCode(0);
    Http::assertSentCount(1);
});

test('a new Pokémon TCG Pocket set is not reported', function () {
    TcgdexSlice::fake();
    $slice = json_decode(File::get(base_path('tests/Fixtures/decks/tcgdex-slice/sets.json')), true);
    $tcgp = collect($slice)->first(fn ($s) => json_decode(File::get(base_path("tests/Fixtures/decks/tcgdex-slice/sets/{$s['id']}.json")), true)['serie']['id'] === 'tcgp');
    ($this->writeMeta)(collect($slice)->pluck('id')->reject(fn ($id) => $id === $tcgp['id'])->all());

    $this->artisan('decks:check-index')->assertExitCode(0);
});

test('a new set that already has a rule is not reported', function () {
    TcgdexSlice::fake();
    $all = collect(json_decode(File::get(base_path('tests/Fixtures/decks/tcgdex-slice/sets.json')), true))->pluck('id');
    ($this->writeMeta)($all->reject(fn ($id) => $id === 'me06')->values()->all());

    $this->artisan('decks:check-index')->assertExitCode(0);
});

test('with no index built the check says so and fails', function () {
    TcgdexSlice::fake();

    $this->artisan('decks:check-index')->expectsOutputToContain('No index')->assertExitCode(1);
});
