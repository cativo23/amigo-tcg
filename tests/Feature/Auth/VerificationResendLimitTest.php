<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\VerifyEmailQueued;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

test('resending is limited per member and says when to retry', function () {
    Notification::fake();
    config(['amigotcg.verification.resend_per_minute' => 1, 'amigotcg.verification.resend_per_hour' => 6]);
    $user = User::factory()->unverified()->create();

    $page = Livewire::actingAs($user)->test('pages.auth.verify-email');
    $page->call('sendVerification');
    $page->call('sendVerification')->assertHasErrors('resend')->assertSee('Try again in');

    Notification::assertSentToTimes($user, VerifyEmailQueued::class, 1);
});

test('resending is limited per member across the hour', function () {
    Notification::fake();
    config(['amigotcg.verification.resend_per_minute' => 100, 'amigotcg.verification.resend_per_hour' => 3]);
    $user = User::factory()->unverified()->create();

    $page = Livewire::actingAs($user)->test('pages.auth.verify-email');
    foreach (range(1, 5) as $_) {
        $page->call('sendVerification');
    }

    Notification::assertSentToTimes($user, VerifyEmailQueued::class, 3);
});

test('resending is limited per IP across members', function () {
    Notification::fake();
    config(['amigotcg.verification.resend_per_minute' => 100, 'amigotcg.verification.resend_per_hour' => 100, 'amigotcg.verification.resend_per_ip_hour' => 2]);

    foreach (User::factory()->unverified()->count(4)->create() as $user) {
        Livewire::actingAs($user)->test('pages.auth.verify-email')->call('sendVerification');
    }

    Notification::assertCount(2);
});

test('the profile form’s resend shares the same limit', function () {
    Notification::fake();
    config(['amigotcg.verification.resend_per_minute' => 1]);
    $user = User::factory()->unverified()->create();

    Livewire::actingAs($user)->test('pages.auth.verify-email')->call('sendVerification');
    Livewire::actingAs($user)->test('profile.update-profile-information-form')->call('sendVerification');

    Notification::assertSentToTimes($user, VerifyEmailQueued::class, 1);
});
