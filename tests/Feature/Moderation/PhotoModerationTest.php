<?php

declare(strict_types=1);

use App\Models\ModerationAction;
use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\PhotoReport;
use App\Modules\Collection\Services\PhotoModeration;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;

/** A public collection owned by `owner` with one copy carrying `photo.jpg`. */
function reportedCopy(string $photo = 'photo.jpg'): CollectionItem
{
    $owner = User::factory()->create(['username' => 'owner-olga']);
    $collection = Collection::factory()->for($owner)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'sv01', 'name' => 'Scarlet & Violet', 'series' => 'Scarlet & Violet', 'card_count' => 200]);
    $card = Card::create(['tcgdex_id' => 'sv01-025', 'set_id' => $set->id, 'local_id' => '025', 'name' => 'Pikachu']);

    return CollectionItem::create([
        'collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'sv01-025',
        'condition' => 'NM', 'quantity' => 1, 'photo_path' => $photo,
    ]);
}

function reportOn(CollectionItem $item, array $attributes = []): PhotoReport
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

test('a report keeps the copy, the photo it saw, the reason, the note and the optional reporter', function () {
    $item = reportedCopy();
    $reporter = User::factory()->create();

    $report = reportOn($item, ['reason' => 'rights', 'note' => 'This is my photo', 'reporter_email' => 'me@example.com', 'reporter_user_id' => $reporter->id]);

    expect($report->fresh())
        ->collection_item_id->toBe($item->id)
        ->photo_path->toBe('photo.jpg')
        ->reason->toBe('rights')
        ->note->toBe('This is my photo')
        ->reporter_email->toBe('me@example.com')
        ->reporter_user_id->toBe($reporter->id)
        ->resolved_at->toBeNull();
});

test('every reason the form offers has a label and "other" is one of them', function () {
    expect(array_keys(PhotoReport::REASONS))->toBe([
        'minor', 'sexual', 'hate_violence', 'rights', 'personal_info', 'spam_scam', 'off_topic', 'other',
    ]);
});

test('deleting the copy deletes the reports about its photo', function () {
    $item = reportedCopy();
    reportOn($item);

    $item->delete();

    expect(PhotoReport::count())->toBe(0);
});

test('deleting the reporter keeps the report but forgets who sent it', function () {
    $item = reportedCopy();
    $reporter = User::factory()->create();
    $report = reportOn($item, ['reporter_user_id' => $reporter->id]);

    $reporter->delete();

    expect($report->fresh()->reporter_user_id)->toBeNull();
});

test('a decided report is pruned 90 days after the decision and an open one never is', function () {
    $item = reportedCopy();
    $old = reportOn($item, ['resolved_at' => now()->subDays(91), 'resolution' => 'dismissed']);
    $recent = reportOn($item, ['resolved_at' => now()->subDays(89), 'resolution' => 'dismissed']);
    $open = reportOn($item);
    $open->forceFill(['created_at' => now()->subYear()])->save();

    $this->artisan('model:prune', ['--model' => [PhotoReport::class]])->assertSuccessful();

    expect(PhotoReport::pluck('id')->sort()->values()->all())->toBe(collect([$recent->id, $open->id])->sort()->values()->all())
        ->and(PhotoReport::find($old->id))->toBeNull();
});

test('the daily prune includes photo reports', function () {
    $prune = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'model:prune'));

    expect($prune)->not->toBeNull()
        ->and((string) $prune->command)->toContain(PhotoReport::class);
});

test('removing a photo deletes the file, clears it from the copy, decides every open report and logs it for the owner', function () {
    Storage::disk('collection-photos')->put('photo.jpg', 'bytes');
    $item = reportedCopy();
    $first = reportOn($item);
    $second = reportOn($item, ['reason' => 'sexual']);
    $staff = User::factory()->create();

    $result = app(PhotoModeration::class)->remove($item, $staff);

    expect($result)->toBeTrue();
    Storage::disk('collection-photos')->assertMissing('photo.jpg');
    expect($item->fresh()->photo_path)->toBeNull()
        ->and($item->fresh()->quantity)->toBe(1);
    foreach ([$first, $second] as $report) {
        expect($report->fresh())
            ->resolution->toBe('removed')
            ->resolved_by->toBe($staff->id)
            ->resolved_at->not->toBeNull();
    }
    $owner = User::where('username', 'owner-olga')->value('id');
    expect(ModerationAction::where(['action' => 'photo_removed', 'member_id' => $owner, 'actor_id' => $staff->id])->count())->toBe(1);
});

test('removing a photo whose file is already gone still decides the reports', function () {
    $item = reportedCopy();
    $report = reportOn($item);

    expect(app(PhotoModeration::class)->remove($item, User::factory()->create()))->toBeTrue()
        ->and($report->fresh()->resolution)->toBe('removed');
});

test('a photo replaced since the report is not removed, and its reports stay open', function () {
    Storage::disk('collection-photos')->put('new.jpg', 'bytes');
    $item = reportedCopy('old.jpg');
    $report = reportOn($item);
    $item->update(['photo_path' => 'new.jpg']);

    expect(app(PhotoModeration::class)->remove($item, User::factory()->create()))->toBeFalse();

    Storage::disk('collection-photos')->assertExists('new.jpg');
    expect($item->fresh()->photo_path)->toBe('new.jpg')
        ->and($report->fresh()->resolved_at)->toBeNull()
        ->and(ModerationAction::count())->toBe(0);
});

test('dismissing keeps the photo and decides every open report as dismissed', function () {
    Storage::disk('collection-photos')->put('photo.jpg', 'bytes');
    $item = reportedCopy();
    $report = reportOn($item);
    $staff = User::factory()->create();

    app(PhotoModeration::class)->dismiss($item, $staff);

    Storage::disk('collection-photos')->assertExists('photo.jpg');
    expect($item->fresh()->photo_path)->toBe('photo.jpg')
        ->and($report->fresh())
        ->resolution->toBe('dismissed')
        ->resolved_by->toBe($staff->id);
});

test('a decision leaves earlier decided reports as they were', function () {
    $item = reportedCopy();
    $earlier = reportOn($item, ['resolved_at' => now()->subDays(3), 'resolution' => 'dismissed']);
    reportOn($item);

    app(PhotoModeration::class)->remove($item, User::factory()->create());

    expect($earlier->fresh()->resolution)->toBe('dismissed');
});

test('removing a replaced photo decides only the reports about it and leaves the ones about the earlier photo open', function () {
    Storage::disk('collection-photos')->put('new.jpg', 'bytes');
    $item = reportedCopy('old.jpg');
    $aboutOld = reportOn($item);
    $item->update(['photo_path' => 'new.jpg']);
    $aboutNew = reportOn($item->fresh());

    expect(app(PhotoModeration::class)->remove($item->fresh(), User::factory()->create()))->toBeTrue();

    expect($aboutNew->fresh()->resolution)->toBe('removed')
        ->and($aboutOld->fresh()->resolved_at)->toBeNull();
});
