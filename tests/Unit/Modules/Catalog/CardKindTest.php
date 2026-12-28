<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\Set;
use App\Modules\Catalog\Support\CardKind;

dataset('card kind payloads', [
    'basic' => [['category' => 'Pokemon', 'stage' => 'Basic'], 'pokemon-basic'],
    'stage 1 ex' => [['category' => 'Pokemon', 'stage' => 'Stage1', 'suffix' => 'ex'], 'pokemon-stage1'],
    'stage 2' => [['category' => 'Pokemon', 'stage' => 'Stage2'], 'pokemon-stage2'],
    'vmax' => [['category' => 'Pokemon', 'stage' => 'VMAX'], 'pokemon'],
    'pokemon with a trainer type' => [['category' => 'Pokemon', 'trainerType' => 'Item'], 'pokemon'],
    'supporter' => [['category' => 'Trainer', 'trainerType' => 'Supporter'], 'trainer-supporter'],
    'item' => [['category' => 'Trainer', 'trainerType' => 'Item'], 'trainer-item'],
    'tool' => [['category' => 'Trainer', 'trainerType' => 'Tool'], 'trainer-tool'],
    'stadium' => [['category' => 'Trainer', 'trainerType' => 'Stadium'], 'trainer-stadium'],
    'trainer without sub-kind' => [['category' => 'Trainer'], 'trainer'],
    'basic energy' => [['category' => 'Energy', 'energyType' => 'Normal'], 'energy-basic'],
    'special energy' => [['category' => 'Energy', 'energyType' => 'Special'], 'energy-special'],
    'no payload' => [null, null],
    'unknown category' => [['category' => 'Plushie'], null],
]);

test('a payload belongs to its most specific kind', function (?array $raw, ?string $kind) {
    expect(CardKind::of($raw))->toBe($kind);
})->with('card kind payloads');

test('only the kinds the cards hold are offered, grouped and in a fixed order', function () {
    $options = CardKind::options([
        ['category' => 'Energy', 'energyType' => 'Special'],
        ['category' => 'Trainer', 'trainerType' => 'Item'],
        ['category' => 'Pokemon', 'stage' => 'Stage2'],
        ['category' => 'Pokemon', 'stage' => 'Basic'],
    ]);

    expect($options)->toBe([
        'Pokémon' => ['pokemon' => 'All Pokémon', 'pokemon-basic' => 'Basic Pokémon', 'pokemon-stage2' => 'Stage 2 Pokémon'],
        'Trainer' => ['trainer' => 'All Trainers', 'trainer-item' => 'Items'],
        'Energy' => ['energy' => 'All Energy', 'energy-special' => 'Special Energy'],
    ]);
});

test('nothing is offered when the cards are all of one kind', function (array $payloads) {
    expect(CardKind::options($payloads))->toBe([]);
})->with([
    'no cards' => [[]],
    'one kind twice' => [[['category' => 'Trainer', 'trainerType' => 'Item'], ['category' => 'Trainer', 'trainerType' => 'Item']]],
    'no payloads' => [[null, null]],
]);

test('cards without a payload count as a kind of their own', function () {
    expect(CardKind::options([['category' => 'Trainer', 'trainerType' => 'Item'], null]))->not->toBe([]);
});

test('the query selects exactly the cards the classifier puts under each kind', function (array $payloads) {
    $set = Set::create(['tcgdex_id' => 'me05', 'name' => 'Pitch Black']);
    foreach ($payloads as $i => [$raw]) {
        Card::create(['tcgdex_id' => "me05-{$i}", 'set_id' => $set->id, 'local_id' => (string) $i, 'name' => "Card {$i}", 'raw' => $raw]);
    }
    $keys = ['pokemon', 'pokemon-basic', 'pokemon-stage1', 'pokemon-stage2', 'trainer', 'trainer-supporter', 'trainer-item', 'trainer-tool', 'trainer-stadium', 'energy', 'energy-basic', 'energy-special'];

    foreach ($keys as $key) {
        $query = Card::query()->select('cards.id')->join('sets', 'sets.id', '=', 'cards.set_id')->orderBy('cards.id');
        CardKind::apply($query, $key);
        $expected = Card::query()->orderBy('id')->get()
            ->filter(fn (Card $card) => ($kind = CardKind::of($card->raw)) === $key || str_starts_with((string) $kind, "{$key}-"))
            ->pluck('id')->values()->all();

        expect($query->pluck('cards.id')->all())->toBe($expected, $key);
    }
})->with(fn () => [[[
    [['category' => 'Pokemon', 'stage' => 'Basic']], [['category' => 'Pokemon', 'stage' => 'Stage1']],
    [['category' => 'Pokemon', 'stage' => 'Stage2']], [['category' => 'Pokemon', 'stage' => 'VMAX']],
    [['category' => 'Pokemon', 'trainerType' => 'Item']], [['category' => 'Trainer', 'trainerType' => 'Supporter']],
    [['category' => 'Trainer', 'trainerType' => 'Item']], [['category' => 'Trainer', 'trainerType' => 'Tool']],
    [['category' => 'Trainer', 'trainerType' => 'Stadium']], [['category' => 'Trainer']],
    [['category' => 'Energy', 'energyType' => 'Normal']], [['category' => 'Energy', 'energyType' => 'Special']],
    [null], [['category' => 'Plushie']],
]]]);
