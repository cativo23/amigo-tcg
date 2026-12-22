<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;

/*
 * About 1,600 anonymous visitors a day each used to get a stored session and
 * a cookie they never used. A public page now starts a session only for a
 * visitor who already holds the session cookie (a signed-in member, or
 * someone mid-form); everything that writes, logs in or is behind a login
 * still starts one. The array driver sets no cookie, so these tests run on
 * the file driver, whose cookie is real.
 */
beforeEach(function () {
    $this->sessionPath = sys_get_temp_dir().'/guest-sessions-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->sessionPath);
    config(['session.driver' => 'file', 'session.files' => $this->sessionPath]);
    $this->cookieName = config('session.cookie');
});

afterEach(fn () => File::deleteDirectory($this->sessionPath));

function sessionCookies($response): array
{
    return collect($response->headers->getCookies())
        ->map(fn ($cookie) => $cookie->getName())
        ->all();
}

test('an anonymous visitor to a public page gets no cookie at all and no stored session', function (string $path) {
    $response = $this->get($path);

    expect($response->getStatusCode())->toBeLessThan(400)
        ->and(sessionCookies($response))->toBe([])
        ->and(File::files($this->sessionPath))->toBe([]);
})->with(['the home page' => '/', 'the privacy policy' => '/privacy', 'the deck list' => '/decks']);

test('an anonymous visitor to a collector gallery gets no session cookie', function () {
    User::factory()->create(['username' => 'ash']);

    foreach (['/ash', '/ash/sets', '/ash/activity'] as $path) {
        $response = $this->get($path);

        expect($response->getStatusCode())->toBeLessThan(400, $path)
            ->and(sessionCookies($response))->toBe([], $path);
    }
});

test('the login page still starts a session, because the form needs its token', function () {
    $response = $this->get('/login')->assertOk();

    expect(sessionCookies($response))->toContain($this->cookieName);
});

test('the sign-up and password-reset pages still start a session', function (string $path) {
    $response = $this->get($path);

    expect(sessionCookies($response))->toContain($this->cookieName);
})->with(['register' => '/register', 'forgot password' => '/forgot-password']);

test('a visitor who already holds the session cookie keeps a working session on a public page', function () {
    User::factory()->create(['username' => 'ash']);
    $user = User::where('username', 'ash')->firstOrFail();

    $store = app('session')->driver();
    $store->setId($id = str_repeat('a', 40));
    $store->put('login_web_'.sha1(SessionGuard::class), $user->getKey());
    $store->save();
    app('session')->forgetDrivers();

    $this->withCookie($this->cookieName, $id)->get('/privacy')->assertOk();

    // A member with the cookie is recognised: the home page sends them to their gallery.
    $this->withCookie($this->cookieName, $id)
        ->get('/')
        ->assertRedirect('/ash');
});

test('a write from an anonymous visitor still starts a session', function () {
    $response = $this->post(EndpointResolver::updatePath());

    expect(sessionCookies($response))->toContain($this->cookieName);
});

test('a member whose session expired but who holds the remember-me cookie still gets a session', function () {
    $recaller = Auth::guard('web')->getRecallerName();

    $response = $this->withCookie($recaller, '1|token|hash')->get('/privacy');

    expect(sessionCookies($response))->toContain($this->cookieName);
});
