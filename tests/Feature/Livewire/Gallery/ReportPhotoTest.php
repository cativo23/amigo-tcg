<?php

declare(strict_types=1);

use App\Livewire\Gallery\ReportPhoto;
use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\PhotoReport;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/** A public card page at /olga/sv01/025 with one photographed copy. */
function photoPage(bool $public = true, ?string $photo = 'photo.jpg'): array
{
    $owner = User::factory()->create(['username' => 'olga', 'name' => 'Olga']);
    $collection = Collection::factory()->for($owner)->create(['is_public' => $public, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'sv01', 'name' => 'Scarlet & Violet', 'series' => 'Scarlet & Violet', 'card_count' => 200]);
    $card = Card::create(['tcgdex_id' => 'sv01-025', 'set_id' => $set->id, 'local_id' => '025', 'name' => 'Pikachu', 'official_image_url' => 'https://official.example/025/high.webp']);
    $item = CollectionItem::create([
        'collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'sv01-025',
        'condition' => 'NM', 'quantity' => 1, 'photo_path' => $photo,
    ]);

    return compact('owner', 'collection', 'card', 'item');
}

function reportForm(User $owner, CollectionItem ...$items)
{
    return Livewire::test(ReportPhoto::class, [
        'ownerId' => $owner->id,
        'photos' => array_map(fn (CollectionItem $item) => ['id' => $item->id, 'label' => 'NM'], $items),
    ]);
}

test('a visitor sees a report control on a public card with a photo', function () {
    photoPage();

    $this->get('/olga/sv01/025')->assertOk()->assertSee('Report photo')->assertSee('Report this photo');
});

test('there is no report control when the card has no photo', function () {
    photoPage(photo: null);

    $this->get('/olga/sv01/025')->assertOk()->assertDontSee('Report photo');
});

test('the owner does not get a report control on their own page', function () {
    ['owner' => $owner] = photoPage();

    $this->actingAs($owner)->get('/olga/sv01/025')->assertOk()->assertDontSee('Report photo');
});

test('with two photos each one gets its own control', function () {
    ['item' => $item] = photoPage();
    CollectionItem::create([
        'collection_id' => $item->collection_id, 'card_id' => $item->card_id, 'card_tcgdex_id' => 'sv01-025',
        'condition' => 'NM', 'grade_company' => 'PSA', 'grade_value' => '10', 'quantity' => 1, 'photo_path' => 'graded.jpg',
    ]);

    $this->get('/olga/sv01/025')->assertSee('Report photo: NM')->assertSee('Report photo: PSA 10');
});

test('a guest can report a photo and is thanked', function () {
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)
        ->set('itemId', $item->id)
        ->set('reason', 'off_topic')
        ->set('note', 'A picture of a cat')
        ->set('email', 'guest@example.com')
        ->call('send')
        ->assertHasNoErrors()
        ->assertSet('status', 'sent')
        ->assertSee('Thanks, your report was received');

    expect(PhotoReport::sole())
        ->collection_item_id->toBe($item->id)
        ->photo_path->toBe('photo.jpg')
        ->reason->toBe('off_topic')
        ->note->toBe('A picture of a cat')
        ->reporter_email->toBe('guest@example.com')
        ->reporter_user_id->toBeNull();
});

test('a signed-in reporter is recorded', function () {
    ['owner' => $owner, 'item' => $item] = photoPage();
    $reporter = User::factory()->create();
    $this->actingAs($reporter);

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'sexual')->call('send')->assertSet('status', 'sent');

    expect(PhotoReport::sole()->reporter_user_id)->toBe($reporter->id);
});

test('a photo that stopped being public cannot be reported', function (string $change) {
    ['owner' => $owner, 'collection' => $collection, 'item' => $item] = photoPage();
    $form = reportForm($owner, $item);

    match ($change) {
        'private' => $collection->update(['is_public' => false]),
        'suspended' => $owner->forceFill(['suspended_at' => now()])->save(),
        'removed' => $item->update(['photo_path' => null]),
        'deleted' => $item->delete(),
    };

    $form->set('itemId', $item->id)->set('reason', 'sexual')->call('send')
        ->assertSet('status', 'gone')
        ->assertSee('This photo is no longer shown');

    expect(PhotoReport::count())->toBe(0);
})->with(['private', 'suspended', 'removed', 'deleted']);

test('a copy that is not on the page cannot be reported by changing the id', function () {
    ['owner' => $owner, 'item' => $item] = photoPage();
    $other = CollectionItem::create([
        'collection_id' => $item->collection_id, 'card_id' => $item->card_id, 'card_tcgdex_id' => 'sv01-025',
        'condition' => 'LP', 'quantity' => 1, 'photo_path' => 'other.jpg',
    ]);

    reportForm($owner, $item)->set('itemId', $other->id)->set('reason', 'sexual')->call('send')->assertHasErrors('itemId');

    expect(PhotoReport::count())->toBe(0);
});

test('the list of photos on the page cannot be changed from the browser', function () {
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)->set('allowed', [999]);
})->throws(CannotUpdateLockedPropertyException::class);

test('the reason must be one the form offers', function () {
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'boring')->call('send')->assertHasErrors('reason');
    reportForm($owner, $item)->set('itemId', $item->id)->call('send')->assertHasErrors('reason');

    expect(PhotoReport::count())->toBe(0);
});

test('"something else" needs a note', function () {
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'other')->call('send')->assertHasErrors('note');

    expect(PhotoReport::count())->toBe(0);
});

test('the note is at most 1000 characters and the email must be an address', function () {
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'sexual')->set('note', str_repeat('a', 1001))->call('send')->assertHasErrors('note');
    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'sexual')->set('email', 'not an address')->call('send')->assertHasErrors('email');

    expect(PhotoReport::count())->toBe(0);
});

test('reports from one network address are limited per hour', function () {
    config(['amigotcg.moderation.reports_per_ip_hour' => 1]);
    ['owner' => $owner, 'item' => $item] = photoPage();
    $second = CollectionItem::create([
        'collection_id' => $item->collection_id, 'card_id' => $item->card_id, 'card_tcgdex_id' => 'sv01-025',
        'condition' => 'LP', 'quantity' => 1, 'photo_path' => 'second.jpg',
    ]);

    reportForm($owner, $item, $second)->set('itemId', $item->id)->set('reason', 'sexual')->call('send')->assertSet('status', 'sent');
    reportForm($owner, $item, $second)->set('itemId', $second->id)->set('reason', 'sexual')->call('send')
        ->assertHasErrors('form')
        ->assertSee('Too many reports from your network');

    expect(PhotoReport::count())->toBe(1);
});

test('reporting the same photo again is acknowledged without a second report or a second count', function () {
    config(['amigotcg.moderation.reports_per_ip_hour' => 1]);
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'sexual')->call('send')->assertSet('status', 'sent');
    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'sexual')->call('send')
        ->assertHasNoErrors()
        ->assertSet('status', 'duplicate')
        ->assertSee('You already reported this photo');

    expect(PhotoReport::count())->toBe(1);
});

test('each report alerts staff on Discord without the reporter, the note or the owner', function () {
    config(['services.discord.alert_webhook_url' => 'https://discord.example/hook']);
    Http::fake();
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'rights')->set('note', 'my secret note')->set('email', 'guest@example.com')->call('send');

    Http::assertSent(function ($request) {
        $content = (string) $request['content'];

        return str_contains($content, 'Photo report')
            && str_contains($content, PhotoReport::REASONS['rights'])
            && str_contains($content, '/staff/reports')
            && ! str_contains($content, 'guest@example.com')
            && ! str_contains($content, 'my secret note')
            && ! str_contains($content, 'olga');
    });
});

test('a failing Discord webhook still keeps the report', function () {
    config(['services.discord.alert_webhook_url' => 'https://discord.example/hook']);
    Http::fake(['*' => Http::response('down', 500)]);
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'rights')->call('send')->assertSet('status', 'sent');

    expect(PhotoReport::count())->toBe(1);
});

test('the owner cannot report their own photo even by sending the form', function () {
    ['owner' => $owner, 'item' => $item] = photoPage();
    $this->actingAs($owner);

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'sexual')->call('send')->assertSet('status', 'gone');

    expect(PhotoReport::count())->toBe(0);
});

test('a report refused by the hourly limit can be sent again once the limit clears', function () {
    config(['amigotcg.moderation.reports_per_ip_hour' => 0]);
    ['owner' => $owner, 'item' => $item] = photoPage();

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'sexual')->call('send')->assertHasErrors('form');

    config(['amigotcg.moderation.reports_per_ip_hour' => 10]);
    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'sexual')->call('send')->assertSet('status', 'sent');
});

test('the Discord alert counts photos waiting, as the navigation does', function () {
    config(['services.discord.alert_webhook_url' => 'https://discord.example/hook']);
    Http::fake();
    ['owner' => $owner, 'item' => $item] = photoPage();
    PhotoReport::create(['collection_item_id' => $item->id, 'photo_path' => 'photo.jpg', 'reason' => 'off_topic']);

    reportForm($owner, $item)->set('itemId', $item->id)->set('reason', 'rights')->call('send');

    Http::assertSent(fn ($request) => str_contains((string) $request['content'], '1 photo waiting'));
});
