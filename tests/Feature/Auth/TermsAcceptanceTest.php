<?php

declare(strict_types=1);

use App\Livewire\Auth\InviteRegistration;
use App\Models\User;
use App\Modules\Invites\Models\Invite;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function publicSignup(): Testable
{
    return Livewire::test('pages.auth.register')
        ->set('name', 'Terms Person')
        ->set('username', 'termsperson')
        ->set('email', 'terms@example.com')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->set('birth_month', 1)
        ->set('birth_year', 1990);
}

function inviteSignup(Invite $invite): Testable
{
    return Livewire::test(InviteRegistration::class, [
        'invite' => $invite,
        'hash' => sha1($invite->email),
    ])
        ->set('name', 'Invitee Person')
        ->set('username', 'invitee')
        ->set('password', 'a-real-password')
        ->set('password_confirmation', 'a-real-password')
        ->set('birth_month', 1)
        ->set('birth_year', 1990);
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config(['amigotcg.terms.version' => '2027-01']);
});

test('a public signup without the terms box creates no account', function () {
    publicSignup()
        ->call('register')
        ->assertHasErrors('terms_accepted');

    expect(User::where('email', 'terms@example.com')->exists())->toBeFalse();
    $this->assertGuest();
});

test('an invite signup without the terms box creates no account', function () {
    $invite = Invite::factory()->create(['email' => 'invitee@example.com']);

    inviteSignup($invite)
        ->call('register')
        ->assertHasErrors('terms_accepted');

    expect(User::where('email', 'invitee@example.com')->exists())->toBeFalse();
    expect($invite->fresh()->used_at)->toBeNull();
});

test('a public signup records the terms version, time and method signup', function () {
    Carbon::setTestNow('2026-12-05 10:00:00');

    publicSignup()
        ->set('terms_accepted', true)
        ->call('register')
        ->assertHasNoErrors();

    $user = User::where('email', 'terms@example.com')->firstOrFail();
    expect($user->terms_version)->toBe('2027-01')
        ->and($user->terms_accepted_via)->toBe('signup')
        ->and($user->terms_accepted_at?->toDateTimeString())->toBe('2026-12-05 10:00:00');
});

test('an invite signup records the terms version, time and method signup', function () {
    Carbon::setTestNow('2026-12-05 11:00:00');
    $invite = Invite::factory()->create(['email' => 'invitee@example.com']);

    inviteSignup($invite)
        ->set('terms_accepted', true)
        ->call('register')
        ->assertHasNoErrors();

    $user = User::where('email', 'invitee@example.com')->firstOrFail();
    expect($user->terms_version)->toBe('2027-01')
        ->and($user->terms_accepted_via)->toBe('signup')
        ->and($user->terms_accepted_at?->toDateTimeString())->toBe('2026-12-05 11:00:00');
});

test('the terms acceptance cannot be set through mass assignment', function () {
    $user = User::factory()->create();

    $user->fill([
        'terms_version' => 'forged',
        'terms_accepted_at' => now(),
        'terms_accepted_via' => 'signup',
    ])->save();

    expect($user->fresh()->terms_version)->toBeNull();
});

test('both signup forms show an unticked terms box linking the terms and the privacy policy', function () {
    $invite = Invite::factory()->create(['email' => 'invitee@example.com']);

    foreach ([publicSignup(), inviteSignup($invite)] as $form) {
        $form->assertSeeHtml('id="terms_accepted"')
            ->assertSeeHtml('href="'.route('terms').'"')
            ->assertSeeHtml('href="'.route('privacy').'"')
            ->assertSet('terms_accepted', false);
    }
});
