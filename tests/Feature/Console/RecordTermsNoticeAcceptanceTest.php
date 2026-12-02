<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function () {
    config([
        'amigotcg.terms.version' => '2027-01',
        'amigotcg.terms.effective_at' => '2027-01-05',
    ]);
});

function memberCreatedOn(string $date): User
{
    return User::factory()->create(['created_at' => $date]);
}

test('it refuses to record anything before the effective date', function () {
    Carbon::setTestNow('2027-01-04 23:59:00');
    $member = memberCreatedOn('2026-10-01');

    $this->artisan('terms:record-notice-acceptance')
        ->expectsOutputToContain('2027-01-05')
        ->assertFailed();

    expect($member->fresh()->terms_version)->toBeNull();
});

test('it refuses when no effective date is configured', function () {
    config(['amigotcg.terms.effective_at' => null]);
    $member = memberCreatedOn('2026-10-01');

    $this->artisan('terms:record-notice-acceptance')->assertFailed();

    expect($member->fresh()->terms_version)->toBeNull();
});

test('after the effective date it records acceptance by notice for members who joined before it', function () {
    Carbon::setTestNow('2027-01-06 09:00:00');
    $member = memberCreatedOn('2026-10-01');

    $this->artisan('terms:record-notice-acceptance')
        ->expectsOutput('Members recorded as accepting by notice: 1')
        ->assertSuccessful();

    $member->refresh();
    expect($member->terms_version)->toBe('2027-01')
        ->and($member->terms_accepted_via)->toBe('notice')
        ->and($member->terms_accepted_at?->toDateString())->toBe('2027-01-05');
});

test('it leaves members who already accepted, and members who joined after the date, unchanged', function () {
    Carbon::setTestNow('2027-01-06 09:00:00');
    $signedUp = memberCreatedOn('2026-12-20');
    $signedUp->forceFill([
        'terms_version' => '2026-12',
        'terms_accepted_at' => '2026-12-20 10:00:00',
        'terms_accepted_via' => 'signup',
    ])->save();
    $late = memberCreatedOn('2027-01-05 12:00:00');

    $this->artisan('terms:record-notice-acceptance')->assertSuccessful();

    expect($signedUp->fresh()->terms_version)->toBe('2026-12')
        ->and($signedUp->fresh()->terms_accepted_via)->toBe('signup')
        ->and($late->fresh()->terms_version)->toBeNull();
});

test('a second run changes nothing', function () {
    Carbon::setTestNow('2027-01-06 09:00:00');
    $member = memberCreatedOn('2026-10-01');

    $this->artisan('terms:record-notice-acceptance')->assertSuccessful();
    $first = $member->fresh()->only(['terms_version', 'terms_accepted_at', 'terms_accepted_via']);

    Carbon::setTestNow('2027-02-01 09:00:00');
    $this->artisan('terms:record-notice-acceptance')
        ->expectsOutput('Members recorded as accepting by notice: 0')
        ->assertSuccessful();

    expect($member->fresh()->only(['terms_version', 'terms_accepted_at', 'terms_accepted_via']))->toEqual($first);
});

test('the effective date starts at midnight: a member created just before it is included, one created at it is not', function () {
    Carbon::setTestNow('2027-01-05 00:00:00');
    $before = memberCreatedOn('2027-01-04 23:59:59');
    $at = memberCreatedOn('2027-01-05 00:00:00');

    $this->artisan('terms:record-notice-acceptance')
        ->expectsOutput('Members recorded as accepting by notice: 1')
        ->assertSuccessful();

    expect($before->fresh()->terms_accepted_via)->toBe('notice')
        ->and($at->fresh()->terms_version)->toBeNull();
});

test('a dry run reports the count and writes nothing', function () {
    Carbon::setTestNow('2027-01-06 09:00:00');
    $member = memberCreatedOn('2026-10-01');

    $this->artisan('terms:record-notice-acceptance', ['--dry-run' => true])
        ->expectsOutput('Members who would be recorded as accepting by notice: 1')
        ->assertSuccessful();

    expect($member->fresh()->terms_version)->toBeNull();
});

test('the output never names a member', function () {
    Carbon::setTestNow('2027-01-06 09:00:00');
    $member = User::factory()->create([
        'created_at' => '2026-10-01',
        'name' => 'Private Person',
        'email' => 'private@example.com',
    ]);

    $this->artisan('terms:record-notice-acceptance')
        ->doesntExpectOutputToContain('private@example.com')
        ->doesntExpectOutputToContain('Private Person')
        ->doesntExpectOutputToContain($member->username)
        ->assertSuccessful();
});
