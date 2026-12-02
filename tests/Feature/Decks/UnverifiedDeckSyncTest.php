<?php

declare(strict_types=1);

use App\Models\User;

test('deck pages carry the account marker only for a verified member', function (string $path) {
    $verified = User::factory()->create();
    $unverified = User::factory()->unverified()->create();

    $this->actingAs($verified)->get($path)->assertOk()->assertSee('data-account="'.$verified->id.'"', false);
    $this->actingAs($unverified)->get($path)->assertOk()->assertDontSee('data-account=', false);
})->with(['/decks', '/decks/abc', '/decks/abc/print']);

test('an unverified member is told decks sync once the email is confirmed', function () {
    $this->actingAs(User::factory()->unverified()->create())
        ->get('/decks')
        ->assertSee('They are kept in this browser until you confirm your email address');
});

test('the account deck endpoints refuse an unverified member', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->getJson('/decks/account.json')->assertForbidden();
    $this->actingAs($user)->putJson('/decks/abc.json', [])->assertForbidden();
    $this->actingAs($user)->postJson('/decks/sync.json', [])->assertForbidden();
    $this->actingAs($user)->deleteJson('/decks/abc.json')->assertForbidden();
});

test('a verified member still reaches the account deck endpoints', function () {
    $this->actingAs(User::factory()->create())->getJson('/decks/account.json')->assertOk();
});

test('an unverified member is not asked to move browser decks to the account', function (string $path) {
    $this->actingAs(User::factory()->unverified()->create())->get($path)->assertDontSee('id="dk-ask"', false);
    $this->actingAs(User::factory()->create())->get($path)->assertSee('id="dk-ask"', false);
})->with(['/decks', '/decks/abc']);
