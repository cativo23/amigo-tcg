import test from 'node:test';
import assert from 'node:assert/strict';
import { newId, createDeck, renameDeck, duplicateDeck, deleteDeck, setCards, sortedByEdit } from './reducer.js';
import { ID_PATTERN, MAX_NAME, cleanName } from './limits.js';
import { emptyCollection } from './store.js';

const T1 = '2026-12-01T10:00:00.000Z';
const T2 = '2026-12-01T11:00:00.000Z';
const T3 = '2026-12-01T12:00:00.000Z';
const withDeck = (id = 'a', name = 'Zoroark', cards = [{ s: 'JTG', c: '097', q: 4 }]) => createDeck(emptyCollection(), { id, name, cards }, T1);

test('a new id matches the allowed pattern and does not repeat', () => {
    const ids = new Set(Array.from({ length: 2000 }, () => newId()));

    assert.equal(ids.size, 2000);
    for (const id of ids) assert.match(id, ID_PATTERN);
});

test('a name is whitespace-collapsed, trimmed and cut to 60 characters', () => {
    assert.equal(cleanName('  Zoroark   control  ', 'x'), 'Zoroark control');
    assert.equal(cleanName('a'.repeat(80), 'x').length, MAX_NAME);
    assert.equal(cleanName('a'.repeat(59) + ' bbb', 'x'), 'a'.repeat(59));
});

test('a name that is empty after trimming becomes the fallback', () => {
    assert.equal(cleanName('   ', 'New deck'), 'New deck');
    assert.equal(cleanName('', 'New deck'), 'New deck');
});

test('creating a deck adds it with the given id, a clean name and both dates', () => {
    const next = createDeck(emptyCollection(), { id: 'abc', name: '  My  deck ' }, T1);

    assert.deepStrictEqual(next.decks, [{ id: 'abc', name: 'My deck', cards: [], createdAt: T1, updatedAt: T1 }]);
});

test('creating a deck with a blank name names it New deck', () => {
    assert.equal(createDeck(emptyCollection(), { id: 'abc', name: ' ' }, T1).decks[0].name, 'New deck');
});

test('renaming trims the name and moves the edit date', () => {
    const next = renameDeck(withDeck(), 'a', '  Control  ', T2);

    assert.equal(next.decks[0].name, 'Control');
    assert.equal(next.decks[0].updatedAt, T2);
    assert.equal(next.decks[0].createdAt, T1);
});

test('a rename that is empty after trimming changes nothing', () => {
    const before = withDeck();

    assert.strictEqual(renameDeck(before, 'a', '   ', T2), before);
});

test('a rename longer than 60 characters is cut to 60', () => {
    assert.equal(renameDeck(withDeck(), 'a', 'z'.repeat(90), T2).decks[0].name.length, 60);
});

test('duplicating gives a new id, the name with (copy), the same cards and fresh dates', () => {
    const next = duplicateDeck(withDeck(), 'a', 'b', T2);

    assert.equal(next.decks.length, 2);
    assert.deepStrictEqual(next.decks[1], { id: 'b', name: 'Zoroark (copy)', cards: [{ s: 'JTG', c: '097', q: 4 }], createdAt: T2, updatedAt: T2 });
});

test('a duplicate does not share its card objects with the original', () => {
    const next = duplicateDeck(withDeck(), 'a', 'b', T2);
    next.decks[1].cards[0].q = 1;

    assert.equal(next.decks[0].cards[0].q, 4);
});

test('a duplicated name is cut to 60 characters', () => {
    const next = duplicateDeck(withDeck('a', 'n'.repeat(60)), 'a', 'b', T2);

    assert.equal(next.decks[1].name.length, 60);
});

test('deleting removes only that deck', () => {
    const two = duplicateDeck(withDeck(), 'a', 'b', T2);

    assert.deepStrictEqual(deleteDeck(two, 'a').decks.map((d) => d.id), ['b']);
});

test('setting the cards replaces them and moves the edit date', () => {
    const next = setCards(withDeck(), 'a', [{ s: 'MEG', c: '131', q: 2 }], T3);

    assert.deepStrictEqual(next.decks[0].cards, [{ s: 'MEG', c: '131', q: 2 }]);
    assert.equal(next.decks[0].updatedAt, T3);
});

test('replacing the cards with an import keeps the deck itself: its id, name and creation date', () => {
    const before = withDeck();
    const next = setCards(before, 'a', [{ s: 'JTG', c: '097', q: 4 }], T3);

    assert.equal(next.decks[0].id, before.decks[0].id);
    assert.equal(next.decks[0].name, before.decks[0].name);
    assert.equal(next.decks[0].createdAt, before.decks[0].createdAt);
});

test('every operation on an unknown id returns the collection unchanged', () => {
    const before = withDeck();

    assert.deepStrictEqual(renameDeck(before, 'nope', 'x', T2), before);
    assert.deepStrictEqual(duplicateDeck(before, 'nope', 'b', T2), before);
    assert.deepStrictEqual(deleteDeck(before, 'nope'), before);
    assert.deepStrictEqual(setCards(before, 'nope', [], T2), before);
});

test('no operation changes the collection it was given', () => {
    const before = withDeck();
    const snapshot = JSON.stringify(before);
    renameDeck(before, 'a', 'x', T2);
    duplicateDeck(before, 'a', 'b', T2);
    setCards(before, 'a', [], T2);
    deleteDeck(before, 'a');

    assert.equal(JSON.stringify(before), snapshot);
});

test('decks sort by last edit, newest first, and ties keep their stored order', () => {
    let c = createDeck(emptyCollection(), { id: 'old', name: 'Old' }, T1);
    c = createDeck(c, { id: 'new', name: 'New' }, T3);
    c = createDeck(c, { id: 'mid', name: 'Mid' }, T2);
    c = createDeck(c, { id: 'tie', name: 'Tie' }, T2);

    assert.deepStrictEqual(sortedByEdit(c).map((d) => d.id), ['new', 'mid', 'tie', 'old']);
});
