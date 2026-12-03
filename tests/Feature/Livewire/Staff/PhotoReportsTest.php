<?php

declare(strict_types=1);

use App\Livewire\Staff\PhotoReports;
use App\Models\ModerationAction;
use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\PhotoReport;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function moderator(): User
{
    Permission::findOrCreate('manage-members');
    $staff = User::factory()->create(['username' => 'staff-sue']);
    $staff->givePermissionTo('manage-members');

    return $staff;
}

/** One photographed copy of Pikachu in `olga`'s public collection. */
function queuedCopy(string $photo = 'photo.jpg', string $condition = 'NM'): CollectionItem
{
    $owner = User::firstWhere('username', 'olga') ?? User::factory()->create(['username' => 'olga', 'email' => 'olga@example.com']);
    $collection = Collection::withoutGlobalScopes()->firstWhere('user_id', $owner->id)
        ?? Collection::factory()->for($owner)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::firstOrCreate(['tcgdex_id' => 'sv01'], ['name' => 'Scarlet & Violet', 'series' => 'Scarlet & Violet', 'card_count' => 200]);
    $card = Card::firstOrCreate(['tcgdex_id' => 'sv01-025'], ['set_id' => $set->id, 'local_id' => '025', 'name' => 'Pikachu']);

    return CollectionItem::create([
        'collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'sv01-025',
        'condition' => $condition, 'quantity' => 1, 'photo_path' => $photo,
    ]);
}

function queuedReport(CollectionItem $item, array $attributes = []): PhotoReport
{
    return PhotoReport::create($attributes + [
        'collection_item_id' => $item->id,
        'photo_path' => (string) $item->photo_path,
        'reason' => 'off_topic',
    ]);
}

beforeEach(function () {
    Storage::fake('collection-photos');
});

test('a guest is sent to log in', function () {
    $this->get('/staff/reports')->assertRedirect('/login');
});

test('a member without the permission is forbidden, on the page and in the component', function () {
    $member = User::factory()->create();

    $this->actingAs($member)->get('/staff/reports')->assertForbidden();
    Livewire::actingAs($member)->test(PhotoReports::class)->assertForbidden();
});

test('staff with an unconfirmed email are sent to confirm it first', function () {
    $staff = moderator();
    $staff->forceFill(['email_verified_at' => null])->save();

    $this->actingAs($staff)->get('/staff/reports')->assertRedirect(route('verification.notice'));
});

test('each reported photo shows once with all its open reports, the owner and the reporters to write to', function () {
    $item = queuedCopy();
    queuedReport($item, ['note' => 'It is a cat', 'reporter_email' => 'first@example.com']);
    queuedReport($item, ['reason' => 'rights', 'note' => 'My photo']);

    $this->actingAs(moderator())->get('/staff/reports')
        ->assertOk()
        ->assertSee(Storage::disk('collection-photos')->url('photo.jpg'))
        ->assertSee('/olga/sv01/025')
        ->assertSee('olga@example.com')
        ->assertSee('It is a cat')
        ->assertSee('first@example.com')
        ->assertSee('My photo')
        ->assertSee('no email')
        ->assertSee(PhotoReport::REASONS['rights'])
        ->assertSee('2 reports');
});

test('reports about minors come first, then the oldest', function () {
    $old = queuedCopy('old.jpg', 'LP');
    $new = queuedCopy('new.jpg', 'MP');
    $minor = queuedCopy('minor.jpg', 'HP');
    queuedReport($old)->forceFill(['created_at' => now()->subDays(5)])->save();
    queuedReport($new)->forceFill(['created_at' => now()->subDay()])->save();
    queuedReport($minor, ['reason' => 'minor']);

    $this->actingAs(moderator())->get('/staff/reports')
        ->assertSeeInOrder(['minor.jpg', 'old.jpg', 'new.jpg']);
});

test('staff remove a reported photo from the queue', function () {
    Storage::disk('collection-photos')->put('photo.jpg', 'bytes');
    $item = queuedCopy();
    $report = queuedReport($item);
    $staff = moderator();

    Livewire::actingAs($staff)->test(PhotoReports::class)
        ->call('confirmRemove', $item->id)
        ->assertSee('Remove this photo? It cannot be recovered.')
        ->call('remove')
        ->assertHasNoErrors();

    Storage::disk('collection-photos')->assertMissing('photo.jpg');
    expect($item->fresh()->photo_path)->toBeNull()
        ->and($report->fresh()->resolution)->toBe('removed')
        ->and(ModerationAction::where('action', 'photo_removed')->count())->toBe(1);
});

test('staff dismiss the reports and the photo stays', function () {
    Storage::disk('collection-photos')->put('photo.jpg', 'bytes');
    $item = queuedCopy();
    $report = queuedReport($item);

    Livewire::actingAs(moderator())->test(PhotoReports::class)->call('dismiss', $item->id);

    Storage::disk('collection-photos')->assertExists('photo.jpg');
    expect($report->fresh()->resolution)->toBe('dismissed');
});

test('a photo replaced since the report can only be dismissed', function () {
    $item = queuedCopy('old.jpg');
    queuedReport($item);
    $item->update(['photo_path' => 'new.jpg']);

    Livewire::actingAs(moderator())->test(PhotoReports::class)
        ->assertSee('Photo replaced since the report')
        ->call('confirmRemove', $item->id)
        ->call('remove')
        ->assertHasErrors('reports');

    expect($item->fresh()->photo_path)->toBe('new.jpg');
});

test('a member who loses the permission cannot act through a page already open', function () {
    $item = queuedCopy();
    $report = queuedReport($item);
    $staff = moderator();
    $component = Livewire::actingAs($staff)->test(PhotoReports::class);

    $staff->revokePermissionTo('manage-members');
    $component->call('dismiss', $item->id)->assertForbidden();

    expect($report->fresh()->resolved_at)->toBeNull();
});

test('decisions of the last 90 days are listed with who to email, and can be marked notified', function () {
    $item = queuedCopy();
    $recent = queuedReport($item, ['reporter_email' => 'first@example.com', 'resolved_at' => now()->subDays(2), 'resolution' => 'removed']);
    $old = queuedReport(queuedCopy('old.jpg', 'LP'), ['reporter_email' => 'ancient@example.com', 'resolved_at' => now()->subDays(91), 'resolution' => 'dismissed']);
    $staff = moderator();

    $component = Livewire::actingAs($staff)->test(PhotoReports::class)
        ->assertSee('Decided')
        ->assertSee('first@example.com')
        ->assertSee('Removed')
        ->assertDontSee('ancient@example.com');

    $component->call('toggleNotified', $recent->id);
    expect($recent->fresh()->notified_at)->not->toBeNull();

    $component->call('toggleNotified', $recent->id);
    expect($recent->fresh()->notified_at)->toBeNull();
});

test('an open report cannot be marked notified', function () {
    $report = queuedReport(queuedCopy());

    Livewire::actingAs(moderator())->test(PhotoReports::class)->call('toggleNotified', $report->id);

    expect($report->fresh()->notified_at)->toBeNull();
});

test('the staff navigation links to the queue with the open count, only for moderators', function () {
    queuedReport(queuedCopy());
    queuedReport(queuedCopy('second.jpg', 'LP'));

    $this->actingAs(moderator())->get('/profile')->assertSee('Reports (2)');
    $this->actingAs(User::factory()->create())->get('/profile')->assertDontSee('Reports (');
});

test('removing a copy that is already gone tells staff and does not throw', function () {
    $item = queuedCopy();
    queuedReport($item);
    $component = Livewire::actingAs(moderator())->test(PhotoReports::class)->call('confirmRemove', $item->id);

    $item->delete();

    $component->call('remove')->assertHasNoErrors()->assertSee('That photo is already gone with its copy.');
});

test('removing a photo the owner already took off closes its reports without a removal record', function () {
    $item = queuedCopy();
    $report = queuedReport($item);
    $component = Livewire::actingAs(moderator())->test(PhotoReports::class)->call('confirmRemove', $item->id);

    $item->update(['photo_path' => null]);

    $component->call('remove')->assertHasNoErrors()->assertSee('The owner had already removed that photo');
    expect($report->fresh()->resolution)->toBe('dismissed')
        ->and(ModerationAction::count())->toBe(0);
});
