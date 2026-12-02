import test from 'node:test';
import assert from 'node:assert/strict';
import { sortDeck, compareNames } from './order.js';
import { vectors, cardsOf, lookupOf } from './vectors.mjs';

for (const { name, input, expected } of vectors('order.json')) {
    test(`order: ${name}`, () => {
        assert.deepStrictEqual(sortDeck(input.deck, lookupOf(cardsOf(input))), expected);
    });
}

test('order: every card name sorts as the pinned en-US collation, whatever the runtime locale', () => {
    const { names } = vectors('collation.json');
    const shuffled = [...names].reverse();

    assert.deepStrictEqual(shuffled.sort(compareNames), names);
});

test('order: an entry missing from the index stays in the unavailable group', () => {
    const gone = { s: 'GONE', c: '001', q: 2 };

    assert.deepStrictEqual(sortDeck([gone], () => undefined), { pokemon: [], trainer: [], energy: [], unavailable: [gone] });
});
