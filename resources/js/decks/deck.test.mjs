import test from 'node:test';
import assert from 'node:assert/strict';
import { addCard, removeOne, removeAll, setQuantity, normalizeDeck, restoreDeck } from './deck.js';
import { vectors, cardsOf, lookupOf } from './vectors.mjs';

const run = (input) => {
    const lookup = lookupOf(cardsOf(input));

    switch (input.op) {
        case 'add': return addCard(input.deck, input.card, lookup);
        case 'removeOne': return removeOne(input.deck, input.s, input.c);
        case 'removeAll': return removeAll(input.deck, input.s, input.c);
        case 'setQuantity': return setQuantity(input.deck, input.s, input.c, input.wanted, lookup);
        case 'normalize': return normalizeDeck(input.deck);
        case 'restore': return restoreDeck(input.raw);
        default: throw new Error(`Unknown deck vector op ${input.op}`);
    }
};

for (const { name, input, expected } of vectors('deck.json')) {
    test(`deck: ${name}`, () => {
        assert.deepStrictEqual(run(input), expected);
    });
}

test('a result that is not blocked carries no blocked key at all', () => {
    const card = { n: 'Ultra Ball', f: 'ultra ball', s: 'MEG', c: '131', i: '', k: 'T' };
    const result = addCard([], card, lookupOf([card]));

    assert.equal('blocked' in result, false);
});
