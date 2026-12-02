<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\ResetPasswordQueued;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    config(['amigotcg.signup.forgot_per_ip_hour' => 5]);
});

test('forgot-password is limited per IP across different addresses', function () {
    Notification::fake();
    foreach (range(1, 5) as $i) {
        User::factory()->create(['email' => "member{$i}@example.com"]);
    }

    foreach (range(1, 5) as $i) {
        Livewire::test('pages.auth.forgot-password')->set('email', "member{$i}@example.com")->call('sendPasswordResetLink');
    }

    Livewire::test('pages.auth.forgot-password')
        ->set('email', 'member1@example.com')
        ->call('sendPasswordResetLink')
        ->assertHasErrors('email')
        ->assertSee('Try again in');
});

test('a refused forgot-password request reads the same whether or not the address has an account', function () {
    Notification::fake();
    config(['amigotcg.signup.forgot_per_ip_hour' => 0]);
    User::factory()->create(['email' => 'known@example.com']);

    $known = Livewire::test('pages.auth.forgot-password')->set('email', 'known@example.com')->call('sendPasswordResetLink')->errors()->get('email');
    $unknown = Livewire::test('pages.auth.forgot-password')->set('email', 'nobody@example.com')->call('sendPasswordResetLink')->errors()->get('email');

    expect($known)->toEqual($unknown);
});

test('forgot-password answers the same for an unknown address, a known one and one asked twice', function () {
    Notification::fake();
    User::factory()->create(['email' => 'known@example.com']);

    $answer = fn (string $email) => Livewire::test('pages.auth.forgot-password')
        ->set('email', $email)
        ->call('sendPasswordResetLink')
        ->assertHasNoErrors()
        ->assertDontSee('can’t find', false)
        ->assertDontSee("can't find", false);

    $answer('known@example.com')->assertSee('If an account uses that address');
    $answer('nobody@example.com')->assertSee('If an account uses that address');
    $answer('known@example.com')->assertSee('If an account uses that address');
});

test('the reset email is sent from the queue, so a known address answers as fast as an unknown one', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'known@example.com']);

    Livewire::test('pages.auth.forgot-password')->set('email', 'known@example.com')->call('sendPasswordResetLink');

    Notification::assertSentTo($user, ResetPasswordQueued::class);
    expect(new ResetPasswordQueued('token'))->toBeInstanceOf(ShouldQueue::class);
});
