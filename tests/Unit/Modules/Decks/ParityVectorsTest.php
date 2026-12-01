<?php

declare(strict_types=1);

use App\Modules\Decks\Rules\DeckRules;
use App\Modules\Decks\Rules\DeckValidator;
use App\Modules\Decks\Rules\Fold;
use App\Modules\Decks\Rules\Legality;
use App\Modules\Decks\Rules\TcgLiveParser;
use Tests\Support\DeckVectors as V;

// Every vector is {name, input, expected, source}, generated once from
// Decklist's frozen TypeScript (scripts/decks/generate-vectors.mjs).

dataset('fold vectors', fn () => V::dataset('fold.json'));
dataset('deck vectors', fn () => V::dataset('deck.json'));
dataset('validate vectors', fn () => V::dataset('validate.json'));
dataset('legality vectors', fn () => V::dataset('legality.json'));
dataset('tcglive vectors', fn () => V::dataset('tcglive.json'));
dataset('mark vectors', fn () => V::dataset('normalize-mark.json'));

it('fold matches every Decklist fold vector', function (string $input, string $expected) {
    expect(Fold::fold($input))->toBe($expected);
})->with('fold vectors');

it('deck rules match every Decklist deck vector', function (array $input, mixed $expected) {
    /** @var list<array<string, mixed>> $cards */
    $cards = $input['cards'] ?? [];
    $lookup = V::lookup($cards);

    $actual = match ($input['op']) {
        'add' => DeckRules::addCard($input['deck'], $input['card'], $lookup),
        'removeOne' => DeckRules::removeOne($input['deck'], $input['s'], $input['c']),
        'removeAll' => DeckRules::removeAll($input['deck'], $input['s'], $input['c']),
        'setQuantity' => DeckRules::setQuantity($input['deck'], $input['s'], $input['c'], $input['wanted'], $lookup),
        'normalize' => DeckRules::normalizeDeck($input['deck']),
        'restore' => DeckRules::restoreDeck($input['raw']),
        default => throw new LogicException("Unknown deck vector op {$input['op']}"),
    };

    expect(V::canonical($actual))->toBe(V::canonical($expected));
})->with('deck vectors');

it('validation matches every Decklist validate vector, message text included', function (array $input, array $expected) {
    $actual = DeckValidator::validate($input['deck'], V::lookup(V::cardsOf($input)));

    expect(V::canonical($actual))->toBe(V::canonical($expected));
})->with('validate vectors');

it('legality matches every Decklist legality vector', function (array $input, array $expected) {
    $context = ['today' => $input['today'], 'setRules' => $input['setRules'], 'legalByMark' => $input['legalByMark']];

    try {
        $actual = ['legal' => Legality::isLegal($input['card'], $context)];
        expect(V::canonical($actual))->toBe(V::canonical($expected));
    } catch (DomainException $e) {
        // The wording names the file the rules live in, so only the set and the card must match.
        expect($expected)->toHaveKey('error')
            ->and($e->getMessage())->toContain($input['card']['setId'])
            ->and($e->getMessage())->toContain($input['card']['name']);
    }
})->with('legality vectors');

it('normalizeMark matches every Decklist mark vector', function (array $input, ?string $expected) {
    expect(Legality::normalizeMark($input['mark']))->toBe($expected);
})->with('mark vectors');

it('the importer matches every Decklist tcglive vector and never drops a line', function (array $input, array $expected) {
    $text = isset($input['repeat']) ? str_repeat($input['repeat']['unit'], $input['repeat']['count']) : $input['text'];
    $actual = TcgLiveParser::parse($text, V::cardsOf($input));

    expect(V::canonical($actual))->toBe(V::canonical($expected));
})->with('tcglive vectors');

it('the import summary uses the preview wording with accepted and requested totals', function () {
    $vector = collect(V::json('tcglive.json'))->firstWhere('name', 'summary counts accepted of requested');
    $preview = TcgLiveParser::parse($vector['input']['text'], $vector['input']['cards']);

    expect(TcgLiveParser::summary($preview))->toBe('Imported 4 of 5 cards matched');
});
