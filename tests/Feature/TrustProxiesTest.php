<?php

declare(strict_types=1);

test('X-Forwarded-Proto is trusted, so the app knows a request behind Traefik was HTTPS', function () {
    $this->withHeaders(['X-Forwarded-Proto' => 'https'])->get('/up');

    expect(request()->isSecure())->toBeTrue();
});

/*
 * Every per-IP limit (signup, forgot-password, confirmation resend, photo
 * reports) keys on request()->ip(). Behind Traefik the direct peer is the
 * proxy, so the client is the right-most X-Forwarded-For entry: the one
 * Traefik writes. Anything a client puts in the header itself sits to its
 * left and must never be taken as its address.
 */
test('behind the proxy the client address is the one the proxy forwarded', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.7'])
        ->get('/up');

    expect(request()->ip())->toBe('203.0.113.7');
});

test('an address a client writes into X-Forwarded-For itself is not taken as its address', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.99, 203.0.113.7'])
        ->get('/up');

    expect(request()->ip())->toBe('203.0.113.7');
});

test('a private address a client writes into X-Forwarded-For is not taken as its address either', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->withHeaders(['X-Forwarded-For' => '10.0.0.1, 203.0.113.7'])
        ->get('/up');

    expect(request()->ip())->toBe('203.0.113.7');
});

test('a request that does not come through the proxy is taken at its own address', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.99'])
        ->get('/up');

    expect(request()->ip())->toBe('203.0.113.50');
});
