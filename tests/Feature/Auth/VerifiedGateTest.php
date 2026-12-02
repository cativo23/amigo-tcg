<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;

function unverifiedGateMember(bool $verified = true): User
{
    $user = $verified ? User::factory()->create() : User::factory()->unverified()->create();
    $user->assignRole('user');

    return $user;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

test('an unverified member is sent to the verification notice from the collection pages', function (string $path) {
    $this->actingAs(unverifiedGateMember(verified: false))
        ->get($path)
        ->assertRedirect(route('verification.notice'));
})->with(['/admin', '/admin/add', '/admin/import', '/admin/sets', '/admin/export']);

test('an unverified staff member is sent to the verification notice from the staff pages', function (string $path) {
    $staff = User::factory()->unverified()->create();
    $staff->assignRole('super-admin');

    $this->actingAs($staff)->get($path)->assertRedirect(route('verification.notice'));
})->with(['/staff/invites', '/staff/settings', '/staff/members']);

test('a verified member still opens the collection', function () {
    $this->actingAs(unverifiedGateMember())->get('/admin')->assertOk();
});

test('an unverified member can still reach profile, the notice, log out and delete the account', function () {
    $user = unverifiedGateMember(verified: false);

    $this->actingAs($user)->get('/profile')->assertOk();
    $this->actingAs($user)->get(route('verification.notice'))->assertOk();

    Livewire::actingAs($user)->test('profile.delete-user-form')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertRedirect('/');

    expect(User::find($user->id))->toBeNull();
});

test('an unverified member can log out from the notice', function () {
    $user = unverifiedGateMember(verified: false);

    Livewire::actingAs($user)->test('pages.auth.verify-email')->call('logout');

    $this->assertGuest();
});

test('the verification gate is re-applied to component requests', function () {
    expect(Livewire::getPersistentMiddleware())->toContain(EnsureEmailIsVerified::class);
});

/**
 * One update request for the first component on a page opened while
 * verified. Livewire remembers the last route it applied middleware for
 * within a process, so each test sends exactly one update.
 */
function updateFirstComponentOn(string $html): TestResponse
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $match);

    // Sent the way the browser sends it: a JSON body without asking for
    // a JSON answer, so a refusal is a redirect the client follows.
    return test()->call('POST', EndpointResolver::updatePath(), server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LIVEWIRE' => 'true',
    ], content: json_encode([
        'components' => [[
            'snapshot' => html_entity_decode($match[1]),
            'updates' => (object) [],
            'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]],
        ]],
    ], JSON_THROW_ON_ERROR));
}

test('a component on a gated page still works for a verified member', function () {
    $html = $this->actingAs(unverifiedGateMember())->get('/admin')->assertOk()->getContent();

    updateFirstComponentOn($html)->assertOk();
});

test('a component already open on a gated page refuses an unverified member’s action', function () {
    $user = unverifiedGateMember();
    $html = $this->actingAs($user)->get('/admin')->assertOk()->getContent();

    $user->forceFill(['email_verified_at' => null])->save();

    updateFirstComponentOn($html)->assertRedirect(route('verification.notice'));
});
