<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Route;

test('the Breeze confirm-password page is gone, the live email verification stays', function () {
    expect(Route::has('password.confirm'))->toBeFalse()
        ->and(Route::has('verification.notice'))->toBeTrue()
        ->and(Route::has('verification.verify'))->toBeTrue();
});

test('the Breeze dashboard view and logo component are gone but the dashboard route still lands on admin', function () {
    expect(view()->exists('dashboard'))->toBeFalse()
        ->and(view()->exists('components.application-logo'))->toBeFalse();

    $this->actingAs(User::factory()->create())->get('/dashboard')->assertRedirect('/admin');
});

test('the confirm-password path stays reserved so nobody can claim it as a username', function () {
    expect(User::reservedUsernames())->toContain('confirm-password');
});
