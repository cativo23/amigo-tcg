import test from 'node:test';
import assert from 'node:assert/strict';
import { validateDeck } from './validate.js';
import { vectors, cardsOf, lookupOf, goldenCards } from './vectors.mjs';

for (const { name, input, expected } of vectors('validate.json')) {
    test(`validate: ${name}`, () => {
        assert.deepStrictEqual(validateDeck(input.deck, lookupOf(cardsOf(input))), expected);
    });
}

test('validate: the committed valid deck has no issues against the golden index', () => {
    assert.deepStrictEqual(validateDeck(vectors('valid-deck.json'), lookupOf(goldenCards())), []);
});
