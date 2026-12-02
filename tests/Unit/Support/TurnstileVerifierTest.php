<?php

declare(strict_types=1);

use App\Support\Captcha\CaptchaVerifier;
use App\Support\Captcha\PassThroughCaptchaVerifier;
use App\Support\Captcha\TurnstileVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

const TURNSTILE_SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

function turnstileWithTestSecret(): TurnstileVerifier
{
    return new TurnstileVerifier('test-secret');
}

test('a token Cloudflare accepts passes, and the secret, token and IP are sent', function () {
    Http::fake([TURNSTILE_SITEVERIFY_URL => Http::response(['success' => true, 'error-codes' => []])]);

    expect(turnstileWithTestSecret()->verify('a-token', '203.0.113.7'))->toBeTrue();

    Http::assertSent(fn ($request) => $request->url() === TURNSTILE_SITEVERIFY_URL
        && $request->method() === 'POST'
        && $request['secret'] === 'test-secret'
        && $request['response'] === 'a-token'
        && $request['remoteip'] === '203.0.113.7');
});

test('a token Cloudflare rejects fails', function () {
    Http::fake([TURNSTILE_SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

    expect(turnstileWithTestSecret()->verify('a-token', '203.0.113.7'))->toBeFalse();
});

test('anything but a strict true fails closed', function (mixed $body) {
    Http::fake([TURNSTILE_SITEVERIFY_URL => Http::response($body)]);

    expect(turnstileWithTestSecret()->verify('a-token', '203.0.113.7'))->toBeFalse();
})->with([
    'string true' => [['success' => 'true']],
    'one' => [['success' => 1]],
    'missing' => [['error-codes' => []]],
    'not json' => ['<html>oops</html>'],
]);

test('an error status fails closed', function () {
    Http::fake([TURNSTILE_SITEVERIFY_URL => Http::response(['success' => true], 500)]);

    expect(turnstileWithTestSecret()->verify('a-token', '203.0.113.7'))->toBeFalse();
});

test('an unreachable Cloudflare fails closed', function () {
    Http::fake([TURNSTILE_SITEVERIFY_URL => fn () => throw new ConnectionException('timed out')]);

    expect(turnstileWithTestSecret()->verify('a-token', '203.0.113.7'))->toBeFalse();
});

test('a missing, empty or over-long token fails without calling Cloudflare', function (?string $token) {
    Http::fake();

    expect(turnstileWithTestSecret()->verify($token, '203.0.113.7'))->toBeFalse();

    Http::assertNothingSent();
})->with([
    'missing' => [null],
    'empty' => [''],
    'too long' => [str_repeat('a', 2049)],
]);

test('the verifier is Turnstile when both keys are configured, and passes everything when none is', function () {
    config(['services.turnstile.site_key' => 'a-site-key', 'services.turnstile.secret_key' => 'a-secret']);
    app()->forgetInstance(CaptchaVerifier::class);
    expect(app(CaptchaVerifier::class))->toBeInstanceOf(TurnstileVerifier::class);

    config(['services.turnstile.secret_key' => null]);
    app()->forgetInstance(CaptchaVerifier::class);
    expect(app(CaptchaVerifier::class))->toBeInstanceOf(PassThroughCaptchaVerifier::class)
        ->and(app(CaptchaVerifier::class)->verify(null, '203.0.113.7'))->toBeTrue();
});

test('a secret without a site key leaves the challenge off, since no widget could produce a token', function () {
    config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => 'a-secret']);
    app()->forgetInstance(CaptchaVerifier::class);

    expect(app(CaptchaVerifier::class))->toBeInstanceOf(PassThroughCaptchaVerifier::class);
});
