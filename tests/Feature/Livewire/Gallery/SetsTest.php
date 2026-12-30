<?php

declare(strict_types=1);

use App\Livewire\Gallery\Sets;
use App\Models\User;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\Set;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Services\MasterSets;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\PriceRowReads;
use Tests\Support\RevampHtml;

/**
 * A demo-shaped collection over two sets. Prismatic Evolutions (older, no
 * logo, no abbreviation, unpriced) is created first, so newest-first is not
 * insertion order. Pitch Black is coded PBL and holds a third catalogue card
 * the collector does not own (imported, missing). Only Mega Darkrai ex is
 * priced: two copies at $12.50.
 */
function seedSetsShelf(): void
{
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $prismatic = Set::create(['tcgdex_id' => 'sv08.5', 'name' => 'Prismatic Evolutions', 'series' => 'Scarlet & Violet', 'card_count' => 180, 'released_on' => '2025-01-17']);
    $pitch = Set::create(['tcgdex_id' => 'me05', 'abbreviation' => 'PBL', 'name' => 'Pitch Black', 'series' => 'Mega Evolution', 'card_count' => 120, 'released_on' => '2026-07-17', 'logo_url' => 'https://assets.tcgdex.net/en/me/me05/logo.png']);

    foreach ([
        [$pitch, 'me05-116', '116', 'Mega Darkrai ex', 2],
        [$pitch, 'me05-003', '003', 'Fomantis', 1],
        [$prismatic, 'sv08.5-001', '001', 'Exeggcute', 1],
        [$prismatic, 'sv08.5-002', '002', 'Exeggutor', 1],
    ] as [$set, $tcgdexId, $localId, $name, $quantity]) {
        $card = Card::create(['tcgdex_id' => $tcgdexId, 'set_id' => $set->id, 'local_id' => $localId, 'name' => $name]);
        CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => $tcgdexId, 'variant' => 'normal', 'condition' => 'NM', 'quantity' => $quantity]);
    }
    Card::create(['tcgdex_id' => 'me05-004', 'set_id' => $pitch->id, 'local_id' => '004', 'name' => 'Lurantis']);

    CardPriceSnapshot::create(['card_id' => Card::where('tcgdex_id', 'me05-116')->value('id'), 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'market_minor' => 1250]);
}

/**
 * Visible text of every element carrying $class, in document order,
 * whitespace collapsed.
 *
 * @return list<string>
 */
function stsTexts(string $html, string $class): array
{
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument;
    $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $texts = [];
    foreach ((new DOMXPath($doc))->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')]") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
    }

    return $texts;
}

test('lists sets the user has at least one card from, with correct completion counts', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);

    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'card_count' => 120]);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    $card2 = Card::create(['tcgdex_id' => 'me05-003', 'set_id' => $set->id, 'local_id' => '003', 'name' => 'Fomantis']);

    // two rows for the same card (different condition) must count once
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 1]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'LP', 'quantity' => 1]);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card2->id, 'card_tcgdex_id' => 'me05-003', 'condition' => 'NM', 'quantity' => 1]);

    $response = $this->get('/carlos/sets');

    $response->assertOk();
    $response->assertSee('Pitch Black');
    $response->assertSee('2 / 120'); // 2 distinct cards owned, out of the set's total
});

test('owning even one card out of a huge set never rounds the completion down to 0%', function () {
    // 1/217 is 0.46%: shown as 0% it would read as owning nothing at all.
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me02.5', 'name' => 'Ascended Heroes', 'card_count' => 217]);
    $card = Card::create(['tcgdex_id' => 'me02.5-123', 'set_id' => $set->id, 'local_id' => '123', 'name' => 'Gastly']);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me02.5-123', 'condition' => 'NM', 'quantity' => 1]);

    $response = $this->get('/carlos/sets');

    $response->assertOk();
    $response->assertSee('1 / 217');
    $response->assertSee('<small>1%</small>', false);
});

test('a set the user has no cards from does not appear', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);

    Set::create(['tcgdex_id' => 'untouched', 'name' => 'Never Added']);

    $response = $this->get('/carlos/sets');

    $response->assertOk();
    $response->assertDontSee('Never Added');
});

test('a nonexistent username 404s, not an empty page', function () {
    $response = $this->get('/nobody-here/sets');

    $response->assertNotFound();
});

test('a private (non-public) collection contributes nothing to the gallery', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => false, 'slug' => 'private']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'card_count' => 120]);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 1]);

    $response = $this->get('/carlos/sets');

    $response->assertOk();
    $response->assertDontSee('Pitch Black');
});

test('the sets route requires no authentication', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);

    // Explicitly NOT calling $this->actingAs(...) — a guest must be able to load this.
    $response = $this->get('/carlos/sets');

    $response->assertOk();
});

test('falls back to the local card count when tcgdex reports zero', function () {
    $user = User::factory()->create(['username' => 'carlos']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'card_count' => 0]);
    $owned = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    Card::create(['tcgdex_id' => 'me05-003', 'set_id' => $set->id, 'local_id' => '003', 'name' => 'Fomantis']);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $owned->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 1]);

    $this->get('/carlos/sets')
        ->assertOk()
        ->assertSee('1 / 2')
        ->assertDontSee('1 / 0')
        // Two cards, two slots: 003 is out of the two-card total, so both sit after the (empty) numbered run.
        ->assertSee('<span class="sts-strip"><i class="sts-miss" style="left: 0%; width: 50%"></i><i class="sts-own" style="left: 50%; width: 50%"></i></span>', false);
});

test('the sets page reads the same number of queries however many sets it lists', function () {
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $addSets = function (int $from, int $to) use ($collection): void {
        foreach (range($from, $to) as $n) {
            $set = Set::create(['tcgdex_id' => "s{$n}", 'name' => "Set {$n}", 'card_count' => 10, 'released_on' => today()->subYears($n), 'logo_url' => "https://assets.tcgdex.net/en/s/s{$n}/logo.png"]);
            foreach (['001', '002'] as $localId) {
                $card = Card::create(['tcgdex_id' => "s{$n}-{$localId}", 'set_id' => $set->id, 'local_id' => $localId, 'name' => "Card {$n}-{$localId}"]);
                CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'market_minor' => 100 * $n]);
                CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => "s{$n}-{$localId}", 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1]);
            }
            // Imported but not owned: its number must reach the page without a query of its own.
            Card::create(['tcgdex_id' => "s{$n}-003", 'set_id' => $set->id, 'local_id' => '003', 'name' => "Card {$n}-003"]);
        }
    };
    // Cold both times (cache flushed), so the deciding price-row query is counted on each side.
    $queriesFor = function (): int {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/demo/sets')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $addSets(1, 2);
    $few = $queriesFor();
    $addSets(3, 8);
    $many = $queriesFor();

    // One of them is the TCGplayer days the staleness anchors come from, read once per price-data version,
    // and one asks which sets the collector counts as master sets.
    expect($few)->toBe(9)
        ->and($many)->toBe($few);
});

test('the page gets each set\'s strip as runs, from the imported and owned card numbers in the sets query', function () {
    seedSetsShelf();
    $ids = Set::pluck('id', 'tcgdex_id');

    $strips = Livewire::test(Sets::class, ['username' => 'demo'])->viewData('strips');

    expect($strips)->toBeInstanceOf(SupportCollection::class)
        ->and($strips->get($ids['me05']))->toBe([
            ['state' => 'owned', 'left' => 1.6667, 'width' => 0.8333],
            ['state' => 'missing', 'left' => 2.5, 'width' => 0.8333],
            ['state' => 'owned', 'left' => 95.8333, 'width' => 0.8333],
        ])
        ->and($strips->get($ids['sv08.5']))->toBe([['state' => 'owned', 'left' => 0.0, 'width' => 1.1111]]);
});

test('a card owned past the 600-card value bound still shows as owned on its strip', function () {
    // 601 owned cards in one set: with ownership read from the bounded card load, the last one would be hollow.
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'big', 'name' => 'Big Set', 'card_count' => 601]);
    $now = now();
    Card::insert(array_map(fn (int $n) => [
        'tcgdex_id' => "big-{$n}", 'set_id' => $set->id, 'local_id' => (string) $n, 'name' => "Card {$n}", 'created_at' => $now, 'updated_at' => $now,
    ], range(1, 601)));
    CollectionItem::insert(Card::where('set_id', $set->id)->get(['id', 'tcgdex_id'])->map(fn (Card $card) => [
        'collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => $card->tcgdex_id, 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
    ])->all());

    $strips = Livewire::test(Sets::class, ['username' => 'demo'])->viewData('strips');

    expect($strips->get($set->id))->toBe([['state' => 'owned', 'left' => 0.0, 'width' => 100.0]]);
});

test('the strip counts only public ownership, and a card held in several variants and conditions as one owned slot', function () {
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    $public = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $private = Collection::factory()->for($user)->create(['is_public' => false, 'slug' => 'vault']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'card_count' => 5]);
    $cards = [];
    foreach (['001', '002', '003', '004'] as $localId) {
        $cards[$localId] = Card::create(['tcgdex_id' => "me05-{$localId}", 'set_id' => $set->id, 'local_id' => $localId, 'name' => "Card {$localId}"]);
    }
    foreach ([[$public, '001', 'normal', 'NM'], [$public, '001', 'holo', 'LP'], [$private, '002', 'normal', 'NM']] as [$collection, $localId, $variant, $condition]) {
        CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $cards[$localId]->id, 'card_tcgdex_id' => "me05-{$localId}", 'variant' => $variant, 'condition' => $condition, 'quantity' => 1]);
    }

    $strips = Livewire::test(Sets::class, ['username' => 'demo'])->viewData('strips');

    // 001 owned; 002 (private only) is missing like the unowned 003 and 004; the fifth slot is not imported.
    expect($strips->get($set->id))->toBe([
        ['state' => 'owned', 'left' => 0.0, 'width' => 20.0],
        ['state' => 'missing', 'left' => 20.0, 'width' => 60.0],
    ]);
});

test('sets released on the same day are listed by name', function () {
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    foreach (['Beta', 'Alpha'] as $name) {
        $set = Set::create(['tcgdex_id' => strtolower($name), 'name' => $name, 'card_count' => 10, 'released_on' => '2025-01-17']);
        $card = Card::create(['tcgdex_id' => strtolower($name).'-001', 'set_id' => $set->id, 'local_id' => '001', 'name' => "{$name} card"]);
        CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => strtolower($name).'-001', 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1]);
    }

    $sets = Livewire::test(Sets::class, ['username' => 'demo'])->viewData('sets');

    expect($sets->pluck('name')->all())->toBe(['Alpha', 'Beta']);
});

test('the sets page sits on the revamp shell: its own stylesheet only, Sets current, no client-side navigation, indexable, same title and description', function () {
    seedSetsShelf();

    $html = $this->get('/demo/sets')->assertOk()->getContent();
    $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);

    // app.css first: on the old page this is the assertion that fails.
    expect($html)->not->toContain($manifest['resources/css/app.css']['file'])
        ->and($html)->toContain($manifest['resources/css/revamp.css']['file'])
        ->and($html)->toContain($manifest['resources/css/sets.css']['file'])
        ->and($html)->not->toContain($manifest['resources/css/collection.css']['file'])
        ->and(RevampHtml::currentNav($html))->toBe('Sets')
        ->and($html)->toContain('<nav class="bar-nav" aria-label="Gallery">')
        ->and($html)->not->toContain('wire:navigate')
        ->and($html)->not->toContain('noindex')
        ->and($html)->not->toContain('class="nw-')
        ->and($html)->toContain('<title>Sets · Demo&#039;s collection · AMIGO TCG</title>')
        ->and($html)->toContain('<meta name="description" content="The 2 Pokémon TCG sets in Demo&#039;s collection, with completion and owned value per set.">');
});

test('the owner keeps the Manage collection link on their own sets page, a guest does not get it', function () {
    seedSetsShelf();

    $this->get('/demo/sets')->assertOk()->assertDontSee('Manage collection');

    $this->actingAs(User::where('username', 'demo')->firstOrFail());

    $this->get('/demo/sets')->assertOk()
        ->assertSee('href="'.route('admin.collection.index').'"', false)
        ->assertSee('Manage collection');
});

test('the head is the word Sets and one summary line, with no eyebrow', function () {
    seedSetsShelf();

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect(stsTexts($html, 'sts-title'))->toBe(['Sets'])
        ->and(stsTexts($html, 'sts-summary'))->toBe(['2 sets · by value'])
        ->and($html)->not->toContain('by official set');
});

test('one set reads in the singular', function () {
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black', 'card_count' => 120]);
    $card = Card::create(['tcgdex_id' => 'me05-116', 'set_id' => $set->id, 'local_id' => '116', 'name' => 'Mega Darkrai ex']);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => 'me05-116', 'condition' => 'NM', 'quantity' => 1]);

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect(stsTexts($html, 'sts-summary'))->toBe(['1 set · by value']);
});

test('each set is one divider, newest release first: tab (abbreviation, else tcgdex id), name, series line, completion and owned value', function () {
    seedSetsShelf();

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect($html)->toContain('<ol class="sts-shelf" role="list">')
        ->and(stsTexts($html, 'sts-name'))->toBe(['Pitch Black', 'Prismatic Evolutions'])
        ->and(stsTexts($html, 'sts-tab'))->toBe(['PBL 2026', 'SV08.5 2025'])
        ->and(stsTexts($html, 'sts-series'))->toBe(['Mega Evolution · PBL · 2026', 'Scarlet & Violet · SV08.5 · 2025'])
        ->and(stsTexts($html, 'sts-row'))->toBe(['Completed 2 / 120 2% Owned value $25.00', 'Completed 2 / 180 1% Owned value —']);
});

test('only numerals use the mono face: the set code is set in the body face, the set count and the release year in mono', function () {
    seedSetsShelf();

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect(stsTexts($html, 'sts-mono'))->toBe(['2', '2026', '2025']);
});

test('hover and focus motion on the sets page stays at the base duration or faster', function () {
    // design.md: app pages use --dur-fast/--dur-base for hover, focus and state changes; --dur-slow is for entrances.
    $css = (string) file_get_contents(resource_path('css/sets.css'));

    preg_match_all('/transition:[^;]*;/', $css, $transitions);

    expect($transitions[0])->not->toBeEmpty()
        ->and(implode("\n", $transitions[0]))->not->toContain('--dur-slow');
});

test('each set logo sits straight on its sheet, not in a tray of its own', function () {
    seedSetsShelf();

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect(substr_count($html, '<span class="sts-logo">'))->toBe(2)
        ->and($html)->not->toContain('sts-tray');
});

test('the set logo block has no fill or frame of its own', function () {
    // design.md, Sets list: the logo sits on the set's sheet; a framed tray inside the sheet was a box inside a box.
    $css = (string) file_get_contents(resource_path('css/sets.css'));

    expect(preg_match('/^\.sts-logo \{([^}]*)\}/m', $css, $rule))->toBe(1)
        ->and($rule[1])->not->toContain('background')
        ->and($rule[1])->not->toContain('box-shadow')
        ->and($rule[1])->not->toContain('border')
        ->and($css)->not->toContain('sts-tray');
});

test('a set with no release date or series shows its code alone on the tab and the catalogue name in the series line', function () {
    seedSetsShelf();
    Set::where('tcgdex_id', 'sv08.5')->update(['released_on' => null, 'series' => null]);

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect(stsTexts($html, 'sts-tab'))->toContain('SV08.5')
        ->and(stsTexts($html, 'sts-series'))->toContain('Pokémon TCG · SV08.5');
});

test('the logo block shows the tcgdex logo with the code as its fallback, and only the code when there is no usable logo', function () {
    seedSetsShelf();
    Set::where('tcgdex_id', 'sv08.5')->update(['logo_url' => 'https://example.com/logo.png']);

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect($html)->toContain('<img src="https://assets.tcgdex.net/en/me/me05/logo.png" alt="" loading="lazy" decoding="async" data-optional>')
        ->and(substr_count($html, 'data-optional'))->toBe(1)
        ->and($html)->not->toContain('example.com/logo.png')
        ->and(stsTexts($html, 'sts-code'))->toBe(['PBL', 'SV08.5']);
});

test('the mini printed strip draws owned runs, missing runs and leaves unimported slots as the grey track', function () {
    seedSetsShelf();

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect($html)->toContain('<span class="sts-strip"><i class="sts-own" style="left: 1.6667%; width: 0.8333%"></i><i class="sts-miss" style="left: 2.5%; width: 0.8333%"></i><i class="sts-own" style="left: 95.8333%; width: 0.8333%"></i></span>')
        ->and($html)->toContain('<span class="sts-strip"><i class="sts-own" style="left: 0%; width: 1.1111%"></i></span>');
});

test('each divider is one plain link to its set page, named for screen readers', function () {
    seedSetsShelf();

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect($html)->toContain('<a class="sts-card" href="'.route('gallery.show', ['username' => 'demo', 'setTcgdexId' => 'me05']).'" aria-label="Pitch Black, 2 of 120 cards, 2% collected, $25.00 owned">')
        ->and($html)->toContain('<a class="sts-card" href="'.route('gallery.show', ['username' => 'demo', 'setTcgdexId' => 'sv08.5']).'" aria-label="Prismatic Evolutions, 2 of 180 cards, 1% collected">')
        ->and(substr_count($html, '<span class="sts-info" aria-hidden="true">'))->toBe(2);
});

test('a collection with no public sets keeps the empty state wording, with no summary line', function () {
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);

    $html = $this->get('/demo/sets')->assertOk()->getContent();

    expect(stsTexts($html, 'sts-empty-t'))->toBe(['No sets yet'])
        ->and($html)->toContain('<p>Sets appear here once at least one card from them is in the public collection.</p>')
        ->and($html)->toContain('<div class="sts-pockets" aria-hidden="true"><i></i><i></i><i></i></div>')
        ->and(stsTexts($html, 'sts-summary'))->toBe([])
        ->and($html)->not->toContain('class="sts-shelf"');
});

test('the Sets head says once that the owned values are approximate, and only when one is priced', function () {
    seedSetsShelf();

    expect(stsTexts($this->get('/demo/sets')->assertOk()->getContent(), 'sts-note'))->toBe(['Approx. TCGplayer market prices.']);

    CardPriceSnapshot::query()->delete();

    expect(stsTexts($this->get('/demo/sets')->assertOk()->getContent(), 'sts-note'))->toBe([]);
});

/**
 * Three priced sets whose value, release and completion orders all differ:
 * Old Gold ($50, 2020, 1 of 100), Mid Silver ($20, 2023, 1 of 4), New Dud ($5, 2026, 2 of 4).
 */
function seedSetsInThreeOrders(): void
{
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);

    foreach ([
        ['old', 'Old Gold', '2020-01-01', 100, 5000, 1],
        ['mid', 'Mid Silver', '2023-01-01', 4, 2000, 1],
        ['new', 'New Dud', '2026-01-01', 4, 250, 2],
    ] as [$id, $name, $released, $count, $minor, $owned]) {
        $set = Set::create(['tcgdex_id' => $id, 'name' => $name, 'card_count' => $count, 'released_on' => $released]);

        for ($n = 1; $n <= $owned; $n++) {
            $card = Card::create(['tcgdex_id' => "{$id}-{$n}", 'set_id' => $set->id, 'local_id' => (string) $n, 'name' => "{$name} {$n}"]);
            CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => "{$id}-{$n}", 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1]);
            CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'market_minor' => $minor]);
        }
    }
}

test('sorts by value by default, with newest and completion still available through the sort query', function () {
    seedSetsInThreeOrders();

    expect(stsTexts($this->get('/demo/sets')->getContent(), 'sts-name'))->toBe(['Old Gold', 'Mid Silver', 'New Dud'])
        ->and(stsTexts($this->get('/demo/sets?sort=value')->getContent(), 'sts-name'))->toBe(['Old Gold', 'Mid Silver', 'New Dud'])
        ->and(stsTexts($this->get('/demo/sets?sort=newest')->getContent(), 'sts-name'))->toBe(['New Dud', 'Mid Silver', 'Old Gold'])
        ->and(stsTexts($this->get('/demo/sets?sort=completion')->getContent(), 'sts-name'))->toBe(['New Dud', 'Mid Silver', 'Old Gold']);
});

test('an unknown sort falls back to value', function () {
    seedSetsInThreeOrders();

    expect(stsTexts($this->get('/demo/sets?sort=bogus')->getContent(), 'sts-name'))->toBe(['Old Gold', 'Mid Silver', 'New Dud']);
});

test('the head offers the three sorts as plain links and marks the current one', function () {
    seedSetsInThreeOrders();

    $html = $this->get('/demo/sets?sort=newest')->getContent();

    expect(stsTexts($html, 'sts-summary'))->toBe(['3 sets · newest first'])
        ->and($html)->toContain('/demo/sets?sort=completion"')
        ->and($html)->toMatch('#href="[^"]*/demo/sets"#')
        ->and($html)->toMatch('/aria-current="true"[^>]*>\s*Newest/');
});

/**
 * One owned, USD-priced card per set, one set per entry of $dollars (whole dollars), newest last.
 *
 * @param  list<int>  $dollars
 */
function seedSetsWorth(array $dollars): void
{
    $user = User::factory()->create(['username' => 'demo', 'name' => 'Demo']);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);

    foreach ($dollars as $i => $dollar) {
        $set = Set::create(['tcgdex_id' => "s{$i}", 'name' => "Set {$i}", 'card_count' => 10, 'released_on' => now()->subDays(100 - $i)]);
        $card = Card::create(['tcgdex_id' => "s{$i}-1", 'set_id' => $set->id, 'local_id' => '1', 'name' => "Card {$i}"]);
        CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => "s{$i}-1", 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1]);
        CardPriceSnapshot::create(['card_id' => $card->id, 'source' => 'tcgplayer', 'variant' => 'normal', 'captured_on' => today(), 'market_minor' => $dollar * 100]);
    }
}

test('shows each set share of the collection value, and none for a set TCGplayer does not price', function () {
    seedSetsInThreeOrders();
    // A set with no price row is unpriced: it has no share and takes none of the others'.
    $bare = Set::create(['tcgdex_id' => 'bare', 'name' => 'Unpriced', 'card_count' => 10, 'released_on' => '2024-01-01']);
    $card = Card::create(['tcgdex_id' => 'bare-1', 'set_id' => $bare->id, 'local_id' => '1', 'name' => 'Unpriced Card']);
    CollectionItem::create(['collection_id' => CollectionItem::query()->value('collection_id'), 'card_id' => $card->id, 'card_tcgdex_id' => 'bare-1', 'variant' => 'normal', 'condition' => 'NM', 'quantity' => 1]);

    $html = $this->get('/demo/sets')->getContent();

    expect(stsTexts($html, 'sts-share'))->toBe(['67% of value', '27% of value', '7% of value']);
});

test('lists the sets holding most of the value as cards and the rest as a compact table', function () {
    // 100 of 193 is 52%; two sets reach 78%, past 75%, but three cards is the floor.
    seedSetsWorth([1, 1, 1, 2, 3, 5, 10, 20, 50, 100]);

    $html = $this->get('/demo/sets')->getContent();

    expect(stsTexts($html, 'sts-name'))->toBe(['Set 9', 'Set 8', 'Set 7'])
        ->and(stsTexts($html, 'sts-trow-name'))->toBe(['Set 6', 'Set 5', 'Set 4', 'Set 3', 'Set 2', 'Set 1', 'Set 0']);
});

test('caps the value cards at six however evenly the value is spread', function () {
    seedSetsWorth([10, 10, 10, 10, 10, 10, 10, 10]);

    $html = $this->get('/demo/sets')->getContent();

    expect(stsTexts($html, 'sts-name'))->toHaveCount(6)
        ->and(stsTexts($html, 'sts-trow-name'))->toHaveCount(2);
});

test('the newest and completion sorts list every set as a card, with no table', function () {
    seedSetsWorth([1, 1, 1, 2, 3, 5, 10, 20, 50, 100]);

    $html = $this->get('/demo/sets?sort=newest')->getContent();

    expect(stsTexts($html, 'sts-name'))->toHaveCount(10)
        ->and(stsTexts($html, 'sts-trow-name'))->toBe([]);
});

test('states one fact about where the value sits', function () {
    seedSetsInThreeOrders();

    expect(stsTexts($this->get('/demo/sets')->getContent(), 'sts-callout'))->toBe(['Old Gold holds 67% of the value.']);
});

test('states no fact when only one set carries a price', function () {
    seedSetsWorth([40]);

    expect(stsTexts($this->get('/demo/sets')->getContent(), 'sts-callout'))->toBe([]);
});

test('ranking by value adds no price read: one deciding query, nothing stray, in every sort', function () {
    seedSetsWorth([1, 1, 1, 2, 3, 5, 10, 20, 50, 100]);

    foreach (['value', 'newest', 'completion'] as $sort) {
        // Cold: a warm price cache would read nothing and hide a regression.
        Cache::flush();
        $reads = PriceRowReads::during(fn () => $this->get("/demo/sets?sort={$sort}")->assertOk());

        expect($reads->deciding)->toHaveCount(1, "sort={$sort}")
            ->and($reads->stray)->toBe([], "sort={$sort}");
    }
});

/** A public collector holding one Budew version in a two-number set marked master, beside a plain set. */
function masterShelfFixture(): User
{
    $user = User::factory()->create(['username' => 'demo']);
    $card = budewCard();
    $card->set->update(['card_count' => 2]);
    $collection = Collection::factory()->for($user)->create(['is_public' => true, 'slug' => 'main']);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $card->id, 'card_tcgdex_id' => $card->tcgdex_id, 'condition' => 'NM', 'quantity' => 1, 'variant' => 'normal']);

    $plain = Set::create(['tcgdex_id' => 'plain', 'name' => 'Plain', 'card_count' => 4]);
    $other = Card::create(['tcgdex_id' => 'plain-1', 'set_id' => $plain->id, 'local_id' => '1', 'name' => 'A']);
    CollectionItem::create(['collection_id' => $collection->id, 'card_id' => $other->id, 'card_tcgdex_id' => 'plain-1', 'condition' => 'NM', 'quantity' => 1]);

    app(MasterSets::class)->mark($user->id, $card->set_id, true);

    return $user;
}

test('the sets list counts a master set by version, like its set page', function () {
    masterShelfFixture();

    Livewire::test(Sets::class, ['username' => 'demo'])
        ->assertSee('Master set')
        ->assertSee('Prismatic Evolutions, master set, 1 of 5 versions, 20% collected', false)
        ->assertSee('Plain, 1 of 4 cards, 25% collected', false);
});

test('sorting by completion goes by the percentage each set shows', function () {
    masterShelfFixture();

    Livewire::withQueryParams(['sort' => 'completion'])->test(Sets::class, ['username' => 'demo'])
        ->assertSeeInOrder(['Plain,', 'Prismatic Evolutions,']);
});

test('a private copy of a missing version fills no pocket in the list', function () {
    $user = masterShelfFixture();
    $card = Card::where('tcgdex_id', 'sv08.5-004')->firstOrFail();
    $private = Collection::factory()->for($user)->create(['is_public' => false, 'slug' => 'private']);
    CollectionItem::create(['collection_id' => $private->id, 'card_id' => $card->id, 'card_tcgdex_id' => $card->tcgdex_id, 'condition' => 'NM', 'quantity' => 1, 'variant' => 'reverse-holofoil']);

    Livewire::test(Sets::class, ['username' => 'demo'])->assertSee('1 of 5 versions', false);
});

test('any number of master sets costs the sets page the same queries', function () {
    $user = masterShelfFixture();
    $queries = function (): int {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->get('/demo/sets')->assertOk();

        return count(DB::getQueryLog());
    };

    $one = $queries();
    app(MasterSets::class)->mark($user->id, Set::where('tcgdex_id', 'plain')->value('id'), true);

    expect($queries())->toBe($one);
});
