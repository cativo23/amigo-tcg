<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->dataPath = sys_get_temp_dir().'/decks-index-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->dataPath);
    File::put($this->dataPath.'/standard-index.json', '[{"n":"Poké Pad","f":"poke pad","s":"POR","c":"081","i":"","k":"T"}]');
    File::put($this->dataPath.'/index-meta.json', '{"date":"2026-12-01","hash":"3938342b0a","count":1}');
    config(['decks.data_path' => $this->dataPath]);
});

afterEach(fn () => File::deleteDirectory($this->dataPath));

test('GET /decks/index.json returns the committed index with its hash as the ETag and a long cache', function () {
    $response = $this->get('/decks/index.json');

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeader('ETag', '"3938342b0a"');
    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=86400')
        ->and($response->getContent())->toBe(File::get($this->dataPath.'/standard-index.json'));
});

test('a matching If-None-Match gets a 304 with no body', function () {
    $this->get('/decks/index.json', ['If-None-Match' => '"3938342b0a"'])
        ->assertStatus(304)
        ->assertNoContent(304);
});

test('a stale If-None-Match gets the full index', function () {
    $this->get('/decks/index.json', ['If-None-Match' => '"deadbeef00"'])->assertOk();
});

test('the index response sets no cookie and starts no session, so it can be cached by anyone', function () {
    $response = $this->get('/decks/index.json');

    expect($response->headers->getCookies())->toBe([]);
});

test('with no index built the route is a 404, not an error page', function () {
    File::delete($this->dataPath.'/standard-index.json');

    $this->get('/decks/index.json')->assertNotFound();
});

test('the route is not read as a collector called decks with a set called index.json', function () {
    expect(route('decks.index-file', absolute: false))->toBe('/decks/index.json');
});
