import test from 'node:test';
import assert from 'node:assert/strict';
import { searchCards } from './search.js';
import { fold } from './fold.js';
import { goldenCards } from './vectors.mjs';

const mk = (n, s = 'TST', c = '001') => ({ n, f: fold(n), s, c, i: '', k: 'T' });
const cards = [mk('Ultra Ball'), mk('Poké Pad'), mk('N’s Zorua', 'JTG', '097'), mk('Pad Wrap'), mk('Buddy-Buddy Poffin')];

test('"poke pad" and "Poké Pad" both find Poké Pad', () => {
    assert.deepStrictEqual(searchCards(cards, 'poke pad').map((c) => c.n), ['Poké Pad']);
    assert.deepStrictEqual(searchCards(cards, 'Poké Pad').map((c) => c.n), ['Poké Pad']);
});

test('a straight apostrophe finds a curly-apostrophe name', () => {
    assert.deepStrictEqual(searchCards(cards, "n's zor").map((c) => c.n), ['N’s Zorua']);
});

test('names that start with the query come before names that merely contain it', () => {
    assert.deepStrictEqual(searchCards(cards, 'pad').map((c) => c.n), ['Pad Wrap', 'Poké Pad']);
});

test('the number of results is capped at the limit', () => {
    const many = Array.from({ length: 50 }, (_, i) => mk('Energy', 'TST', String(i)));

    assert.equal(searchCards(many, 'energy', 24).length, 24);
    assert.equal(searchCards(many, 'energy').length, 24);
});

test('an empty or blank query returns nothing', () => {
    assert.deepStrictEqual(searchCards(cards, ''), []);
    assert.deepStrictEqual(searchCards(cards, '   '), []);
});

test('a query nothing matches returns nothing', () => {
    assert.deepStrictEqual(searchCards(cards, 'zzzzzz'), []);
});

test('against the real index, "poke pad" finds Poké Pad without the accent', () => {
    const found = searchCards(goldenCards(), 'poke pad');

    assert.ok(found.length > 0);
    assert.ok(found.every((c) => c.f.startsWith('poke pad')));
});
