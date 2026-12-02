import test from 'node:test';
import assert from 'node:assert/strict';
import { searchCards, nextBatch, keptDepth } from './search.js';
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

test('every match is returned, however many there are', () => {
    const many = Array.from({ length: 50 }, (_, i) => mk('Energy', 'TST', String(i)));

    assert.equal(searchCards(many, 'energy').length, 50);
});

test('names that start with the query still come first when more than 24 of them do', () => {
    const starts = Array.from({ length: 30 }, (_, i) => mk(`Energy ${i}`, 'TST', String(i)));
    const contains = [mk('Basic Energy', 'TST', '900'), mk('Telepathic Energy', 'TST', '901')];
    const found = searchCards([contains[0], ...starts, contains[1]], 'energy');

    assert.equal(found.length, 32);
    assert.ok(found.slice(0, 30).every((c) => c.f.startsWith('energy')));
    assert.deepStrictEqual(found.slice(30).map((c) => c.n), ['Basic Energy', 'Telepathic Energy']);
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

const list = Array.from({ length: 60 }, (_, i) => i);

test('the first batch is the first 24 matches, with the rest counted as left', () => {
    assert.deepStrictEqual(nextBatch(list, 0), { items: list.slice(0, 24), left: 36 });
});

test('a later batch continues where the shown ones end', () => {
    assert.deepStrictEqual(nextBatch(list, 24), { items: list.slice(24, 48), left: 12 });
});

test('the last batch can be short, and then nothing is left', () => {
    assert.deepStrictEqual(nextBatch(list, 48), { items: list.slice(48), left: 0 });
    assert.deepStrictEqual(nextBatch(list, 60), { items: [], left: 0 });
});

test('fewer matches than a batch come in one, and none come as none', () => {
    assert.deepStrictEqual(nextBatch([1, 2, 3], 0), { items: [1, 2, 3], left: 0 });
    assert.deepStrictEqual(nextBatch([], 0), { items: [], left: 0 });
});

test('the batch size can be set', () => {
    assert.deepStrictEqual(nextBatch(list, 0, 10), { items: list.slice(0, 10), left: 50 });
});

test('a redraw of the same query and kind keeps the depth already drawn', () => {
    assert.equal(keptDepth({ query: 'zoro', kind: 'P' }, { query: 'zoro', kind: 'P' }, 48), 48);
});

test('a new query, or the same query with another kind, starts at the first batch', () => {
    assert.equal(keptDepth({ query: 'zoro', kind: '' }, { query: 'zor', kind: '' }, 48), 0);
    assert.equal(keptDepth({ query: 'zoro', kind: '' }, { query: 'zoro', kind: 'P' }, 48), 0);
    assert.equal(keptDepth({ query: '', kind: 'T' }, { query: '', kind: 'E' }, 72), 0);
});

test('nothing drawn yet keeps nothing', () => {
    assert.equal(keptDepth(null, { query: 'zoro', kind: '' }, 24), 0);
});

const kinds = [
    { ...mk('Ultra Ball', 'AAA', '001'), k: 'T' },
    { ...mk('Zoroark', 'AAA', '002'), k: 'P' },
    { ...mk('Darkness Energy', 'AAA', '003'), k: 'E' },
    { ...mk('Zorua', 'AAA', '004'), k: 'P' },
    { ...mk('Zoro Ball', 'AAA', '005'), k: 'T' },
];

test('a kind narrows the matches to that kind and keeps the starts-first order', () => {
    assert.deepStrictEqual(searchCards(kinds, 'zor', { kind: 'P' }).map((c) => c.n), ['Zoroark', 'Zorua']);
    assert.deepStrictEqual(searchCards(kinds, 'ball', { kind: 'T' }).map((c) => c.n), ['Ultra Ball', 'Zoro Ball']);
});

test('an empty query with a kind lists every card of that kind in index order', () => {
    assert.deepStrictEqual(searchCards(kinds, '', { kind: 'P' }).map((c) => c.n), ['Zoroark', 'Zorua']);
    assert.deepStrictEqual(searchCards(kinds, '  ', { kind: 'E' }).map((c) => c.n), ['Darkness Energy']);
});

test('no kind filters nothing; an empty query with no kind, or an unknown kind, finds nothing', () => {
    assert.equal(searchCards(kinds, 'zor', { kind: '' }).length, 3);
    assert.equal(searchCards(kinds, 'zor', {}).length, 3);
    assert.deepStrictEqual(searchCards(kinds, '', { kind: '' }), []);
    assert.deepStrictEqual(searchCards(kinds, '', { kind: 'X' }), []);
});
