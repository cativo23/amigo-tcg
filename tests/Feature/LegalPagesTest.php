<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Invites\Models\Invite;
use App\Settings\RegistrationSettings;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

test('the privacy policy is public', function () {
    $this->get('/privacy')
        ->assertOk()
        ->assertSee('Privacy policy')
        ->assertSee('Hetzner')
        ->assertSee('Your rights');
});

test('the terms are public', function () {
    $this->get('/terms')
        ->assertOk()
        ->assertSee('Terms of use')
        ->assertSee('El Salvador');
});

test('the terms define prohibited content, reporting and takedown, and the removal right', function () {
    $this->get('/terms')
        ->assertOk()
        ->assertSee('What is not allowed')
        ->assertSee('Reporting content')
        ->assertSee('Removing content and accounts')
        ->assertSee('admin@cativo.dev');
});

test('the terms show the version in force and when it took effect', function () {
    config(['amigotcg.terms.version' => '2027-01', 'amigotcg.terms.effective_at' => '2027-01-05']);

    $this->get('/terms')
        ->assertSee('Version 2027-01')
        ->assertSee('5 January 2027');
});

test('the 2027-01 terms are in effect from 14 December 2026', function () {
    expect(config('amigotcg.terms.version'))->toBe('2027-01');

    $this->get('/terms')
        ->assertSee('Version 2027-01')
        ->assertSee('in effect from 14 December 2026');
});

test('the terms do not call the service invite-only', function () {
    $this->get('/terms')
        ->assertDontSee('invite-only')
        ->assertDontSee('private beta');
});

test('the public footer links to both pages', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee(route('privacy'))
        ->assertSee(route('terms'));
});

test('the login page links to both pages', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee(route('privacy'))
        ->assertSee(route('terms'));
});

test('nobody can claim privacy or terms as a username', function (string $username) {
    $this->actingAs(User::factory()->create(['username' => 'oldname']));

    Livewire::test('profile.update-profile-information-form')
        ->set('username', $username)
        ->call('updateProfileInformation')
        ->assertHasErrors('username');
})->with(['privacy', 'terms']);

test('the invite signup form asks to accept the terms', function () {
    $invite = Invite::factory()->create(['email' => 'invitee@example.com']);
    $url = URL::temporarySignedRoute('invite.accept', $invite->expires_at, [
        'invite' => $invite->id, 'hash' => sha1($invite->email),
    ]);

    $this->get($url)
        ->assertOk()
        ->assertSee('I accept the')
        ->assertSee(route('terms'))
        ->assertSee(route('privacy'));
});

test('the open signup form asks to accept the terms', function () {
    app(RegistrationSettings::class)->open = true;
    app(RegistrationSettings::class)->save();

    $this->get(route('register'))
        ->assertOk()
        ->assertSee('I accept the');
});

test('the terms and the privacy policy both state the minimum age', function () {
    $this->get('/terms')->assertSee('at least 13');
    $this->get('/privacy')->assertSee('at least 13');
});

test('the privacy policy explains the age check and its cookie', function () {
    $this->get('/privacy')
        ->assertSee('birth month and year')
        ->assertSee('not stored')
        ->assertSee('can’t sign up from that browser', false);
});

test('the privacy policy says typed passwords are masked in error and debug records', function () {
    $this->get('/privacy')
        ->assertSee('Passwords you type are masked before either record is kept.')
        ->assertDontSee('which can contain what you typed.');
});

test('the privacy policy no longer lists Google as a recipient', function () {
    $this->get('/privacy')
        ->assertDontSee('Google Fonts')
        ->assertDontSee('Google LLC');
});

test('the privacy policy says location data is removed from photos', function () {
    $this->get('/privacy')
        ->assertSee('are removed before the photo is stored; only its rotation and colour profile are kept.')
        ->assertDontSee('Photos are stored exactly as uploaded');
});

test('the privacy policy says how long invites and reset links are kept', function () {
    $this->get('/privacy')
        ->assertSee('An invite nobody accepted: deleted within 31 days of expiring or being revoked.')
        ->assertSee('Password reset links: expire after an hour and are deleted within a day.');
});

test('the privacy policy says moderation actions are recorded without the member’s name', function () {
    $this->get('/privacy')->assertSee('If staff remove a photo, or suspend or delete an account: a record of that, holding the account’s internal number but not its name or email, kept for a year.', false);
});

test('the privacy policy says backups keep deleted data for 5 days', function () {
    $this->get('/privacy')
        ->assertSee('Backups:')
        ->assertSee('kept on the same server for 5 days')
        ->assertSee('from the nightly backups within 5 days')
        ->assertDontSee('14 days');
});

test('the privacy policy says invites are emailed to the invited address', function () {
    $this->get('/privacy')
        ->assertDontSee('The app does not email invites')
        ->assertSee('The invited address receives the invite by email')
        ->assertSee('such as email address confirmations, password resets and invitations');
});

test('the privacy policy says how long the email provider keeps sent emails', function () {
    $this->get('/privacy')
        ->assertSee('Emails the app sends (invites, email address confirmations, password resets, feedback): the email provider keeps a copy for 30 days.', false);
});

test('the privacy policy lists the terms acceptance record and how long it is kept', function () {
    $this->get('/privacy')
        ->assertSee('Terms acceptance:')
        ->assertSee('which version of the terms of use you accepted, when, and whether at signup or by notice');
});

test('the privacy policy covers reports about content, from anyone', function () {
    $this->get('/privacy')
        ->assertSee('Reports about content:')
        ->assertSee('Reports and the emails about them: kept in my inbox for as long as needed to handle them and any objection.');
});

test('the terms only promise to restore what can be restored', function () {
    $this->get('/terms')
        ->assertDontSee('hidden at once')
        ->assertDontSee('restrict,')
        ->assertSee('I lift the suspension');
});

test('the privacy policy names the verification email among the emails the app sends', function () {
    $this->get('/privacy')
        ->assertSee('such as email address confirmations, password resets and invitations')
        ->assertSee('Emails the app sends (invites, email address confirmations, password resets, feedback)');
});

test('the privacy policy names the signup challenge and the short-lived use of the IP address', function () {
    $this->get('/privacy')
        ->assertSee('Cloudflare Turnstile')
        ->assertSee('Request limits:');
});

test('the privacy policy explains photo reports sent with the Report photo link', function () {
    $this->get('/privacy')
        ->assertSee('Report photo')
        ->assertSee('kept until 90 days after I decide on it')
        ->assertSee('The photo’s owner never sees who reported it')
        ->assertSee('signup, password-reset, confirmation-email and photo-report requests per IP address');
});

test('the terms say prices are TCGplayer market prices in US dollars', function () {
    $this->get('/terms')->assertOk()
        ->assertSee('Market prices are TCGplayer’s, in US dollars, read through tcgdex and tcgcsv or entered by hand', escape: false)
        ->assertDontSee('Cardmarket');
});

test('the privacy policy names the wishlist and who sees it', function () {
    $this->get('/privacy')->assertSee('the cards you mark as wanted, the print you chose and any target price you set.')
        ->assertSee('Your wishlist is private unless you publish it')
        ->assertSee('Target prices are never shown to anyone else.');
});

test('the privacy policy names the master set choice and who sees it', function () {
    $this->get('/privacy')->assertSee('which sets you count as master sets')
        ->assertSee('Your public set pages show it.')
        ->assertSee('pattern reverses in a master set');
});

test('the privacy policy covers the sales and trades log', function () {
    $this->get('/privacy')
        ->assertSeeText('Your sales and trades log:')
        ->assertSeeText('Sales and trades records: until you delete them or your account.')
        ->assertSeeText('“Export CSV” on Sales downloads your sales and trades records.')
        ->assertSeeText('your sales and trades log, and the invite you signed up with');
});
