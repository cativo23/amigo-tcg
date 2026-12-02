<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Captcha\CaptchaVerifier;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\FakeCaptchaVerifier;

function filledSignup(string $email = 'bot@example.com', string $username = 'botuser'): Testable
{
    return Livewire::test('pages.auth.register')
        ->set('name', 'Some Person')
        ->set('username', $username)
        ->set('email', $email)
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->set('birth_month', 1)
        ->set('birth_year', 1990)
        ->set('terms_accepted', true);
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config([
        'amigotcg.signup.attempts_per_ip_hour' => 5,
        'amigotcg.signup.forgot_per_ip_hour' => 5,
        'amigotcg.signup.min_fill_seconds' => 3,
    ]);
    Carbon::setTestNow('2026-12-05 10:00:00');
});

test('a human-paced signup still works', function () {
    $form = filledSignup();
    Carbon::setTestNow('2026-12-05 10:00:10');

    $form->call('register')->assertHasNoErrors();

    expect(User::where('email', 'bot@example.com')->exists())->toBeTrue();
});

test('a sixth signup attempt from one IP within the hour is refused with a retry time', function () {
    foreach (range(1, 5) as $i) {
        $form = filledSignup('person'.$i.'@example.com', 'person'.$i);
        Carbon::setTestNow(now()->addSeconds(10));
        $form->call('register');
        auth()->logout();
    }

    $form = filledSignup('sixth@example.com', 'sixth');
    Carbon::setTestNow(now()->addSeconds(10));
    $form->call('register')->assertHasErrors('form')->assertSee('Try again in');

    expect(User::where('email', 'sixth@example.com')->exists())->toBeFalse();
});

test('failed attempts count toward the IP limit too', function () {
    foreach (range(1, 5) as $_) {
        $form = filledSignup()->set('email', 'not-an-email');
        Carbon::setTestNow(now()->addSeconds(10));
        $form->call('register');
    }

    $form = filledSignup();
    Carbon::setTestNow(now()->addSeconds(10));
    $form->call('register')->assertHasErrors('form');

    expect(User::count())->toBe(0);
});

test('a filled hidden field creates no user and looks like an ordinary form error', function () {
    $form = filledSignup()->set('website', 'https://spam.example');
    Carbon::setTestNow(now()->addSeconds(10));

    $form->call('register')->assertHasErrors('form');
    expect(implode(' ', $form->errors()->get('form')))->not->toContain('website');

    expect(User::count())->toBe(0);
});

test('a submission faster than the minimum fill time creates no user', function () {
    $form = filledSignup();
    Carbon::setTestNow(now()->addSeconds(1));

    $form->call('register')->assertHasErrors('form');

    expect(User::count())->toBe(0);
});

test('the client cannot move the form start time', function () {
    filledSignup()->set('formStartedAt', 0);
})->throws(CannotUpdateLockedPropertyException::class);

test('a failed challenge creates no user', function () {
    app()->instance(CaptchaVerifier::class, $fake = new FakeCaptchaVerifier(pass: false));

    $form = filledSignup()->set('captchaToken', 'a-token');
    Carbon::setTestNow(now()->addSeconds(10));
    $form->call('register')->assertHasErrors('captcha');

    expect(User::count())->toBe(0)
        ->and($fake->calls)->toBe([['a-token', '127.0.0.1']]);
});

test('a passed challenge lets the signup through', function () {
    app()->instance(CaptchaVerifier::class, new FakeCaptchaVerifier(pass: true));

    $form = filledSignup()->set('captchaToken', 'a-token');
    Carbon::setTestNow(now()->addSeconds(10));
    $form->call('register')->assertHasNoErrors();

    expect(User::count())->toBe(1);
});

test('without challenge keys the form shows no challenge and signup works', function () {
    config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null]);

    $form = filledSignup()->assertDontSeeHtml('data-turnstile');
    Carbon::setTestNow(now()->addSeconds(10));
    $form->call('register')->assertHasNoErrors();
});

test('with a site key the form renders the challenge for that key', function () {
    config(['services.turnstile.site_key' => '1x00000000000000000000AA']);

    filledSignup()->assertSeeHtml('data-turnstile')->assertSeeHtml('1x00000000000000000000AA');
});

test('a refusal after a passed challenge clears the spent token and resets the widget', function () {
    app()->instance(CaptchaVerifier::class, new FakeCaptchaVerifier(pass: true));

    $form = filledSignup()->set('username', 'admin')->set('captchaToken', 'a-token');
    Carbon::setTestNow(now()->addSeconds(10));

    $form->call('register')
        ->assertHasErrors('username')
        ->assertSet('captchaToken', null)
        ->assertDispatched('signup-captcha-reset');
});

test('a secret without a site key says signup is unavailable instead of showing a check nobody can answer', function () {
    config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => 'a-secret']);

    filledSignup()
        ->assertDontSeeHtml('data-turnstile')
        ->assertSee('Signup is not available right now');
});
