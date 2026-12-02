<?php

use App\Livewire\Auth\InviteRegistration;
use App\Models\User;
use App\Modules\Invites\Models\Invite;
use App\Notifications\VerifyEmailQueued;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

test('email verification screen can be rendered', function () {
    $user = User::factory()->unverified()->create();

    $response = $this->actingAs($user)->get('/verify-email');

    $response->assertStatus(200);
});

test('email can be verified', function () {
    $user = User::factory()->unverified()->create();

    Event::fake();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)]
    );

    $response = $this->actingAs($user)->get($verificationUrl);

    Event::assertDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $response->assertRedirect(route('dashboard', absolute: false).'?verified=1');
});

test('email is not verified with invalid hash', function () {
    $user = User::factory()->unverified()->create();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1('wrong-email')]
    );

    $this->actingAs($user)->get($verificationUrl);

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('a public signup queues the verification email and leaves the account unverified', function () {
    Notification::fake();
    $this->seed(PermissionSeeder::class);

    Livewire::test('pages.auth.register')
        ->set('name', 'New Person')
        ->set('username', 'newperson')
        ->set('email', 'new@example.com')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->set('birth_month', 1)
        ->set('birth_year', 1990)
        ->set('terms_accepted', true)
        ->call('register')
        ->assertHasNoErrors();

    $user = User::where('email', 'new@example.com')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmailQueued::class);
    expect(new VerifyEmailQueued)->toBeInstanceOf(ShouldQueue::class);
});

test('an invite signup is verified and gets no verification email', function () {
    Notification::fake();
    $this->seed(PermissionSeeder::class);
    $invite = Invite::factory()->create(['email' => 'invitee@example.com']);

    Livewire::test(InviteRegistration::class, ['invite' => $invite, 'hash' => sha1($invite->email)])
        ->set('name', 'Invitee')
        ->set('username', 'invitee')
        ->set('password', 'a-real-password')
        ->set('password_confirmation', 'a-real-password')
        ->set('birth_month', 1)
        ->set('birth_year', 1990)
        ->set('terms_accepted', true)
        ->call('register')
        ->assertHasNoErrors();

    expect(User::where('email', 'invitee@example.com')->firstOrFail()->hasVerifiedEmail())->toBeTrue();
    Notification::assertNothingSent();
});

test('changing the email unverifies the account and mails only the new address', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'old@example.com']);

    Livewire::actingAs($user)
        ->test('profile.update-profile-information-form')
        ->set('email', 'new@example.com')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();

    $user->refresh();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmailQueued::class, fn ($n, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === 'new@example.com');
    Notification::assertCount(1);
});

test('a link sent to the old address does not verify the new one', function () {
    $user = User::factory()->unverified()->create(['email' => 'new@example.com']);

    $oldLink = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1('old@example.com')]);

    $this->actingAs($user)->get($oldLink)->assertForbidden();

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});
