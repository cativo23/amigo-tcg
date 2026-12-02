import test from 'node:test';
import assert from 'node:assert/strict';
import { findDeck, addToDeck, removeFromDeck, setQuantityIn, deckView, addBlocked, deckStatus } from './editor-state.js';
import { createDeck } from './reducer.js';
import { emptyCollection } from './store.js';
import { lookupOf } from './vectors.mjs';

const NOW = '2026-12-01T12:00:00.000Z';
const card = (n, s, c, extra = {}) => ({ n, f: n.toLowerCase(), s, c, i: '', k: 'T', ...extra });
const ball = card('Ultra Ball', 'MEG', '131');
const ballB = card('Ultra Ball', 'SVI', '196');
const zorua = card('Zorua', 'JTG', '097', { k: 'P', b: 1 });
const energy = card('Basic Darkness Energy', 'MEE', '015', { k: 'E', e: 1 });
const lookup = lookupOf([ball, ballB, zorua, energy]);
const collectionWith = (cards = []) => createDeck(emptyCollection(), { id: 'd1', name: 'Test', cards }, '2026-12-01T10:00:00.000Z');

test('an unknown deck id is not found and nothing is created', () => {
    const collection = collectionWith();

    assert.deepStrictEqual(findDeck(collection, 'nope'), { found: false });
    assert.strictEqual(addToDeck(collection, 'nope', ball, lookup, NOW).collection, collection);
    assert.equal(collection.decks.length, 1);
});

test('a known deck is found', () => {
    assert.equal(findDeck(collectionWith(), 'd1').deck.name, 'Test');
});

test('adding a card puts it in the deck and moves the edit date', () => {
    const result = addToDeck(collectionWith(), 'd1', ball, lookup, NOW);

    assert.deepStrictEqual(result.collection.decks[0].cards, [{ s: 'MEG', c: '131', q: 1 }]);
    assert.equal(result.collection.decks[0].updatedAt, NOW);
    assert.equal(result.blocked, undefined);
});

test('adding at 60 cards is blocked as total and changes nothing', () => {
    const collection = collectionWith([{ s: 'MEE', c: '015', q: 60 }]);
    const result = addToDeck(collection, 'd1', ball, lookup, NOW);

    assert.equal(result.blocked, 'total');
    assert.strictEqual(result.collection, collection);
});

test('adding a fifth copy of a name across printings is blocked as copies and names the card', () => {
    const collection = collectionWith([{ s: 'MEG', c: '131', q: 3 }, { s: 'SVI', c: '196', q: 1 }]);
    const result = addToDeck(collection, 'd1', ballB, lookup, NOW);

    assert.equal(result.blocked, 'copies');
    assert.equal(result.card.n, 'Ultra Ball');
    assert.strictEqual(result.collection, collection);
});

test('Basic Energy is not limited to four', () => {
    const result = addToDeck(collectionWith([{ s: 'MEE', c: '015', q: 20 }]), 'd1', energy, lookup, NOW);

    assert.equal(result.blocked, undefined);
    assert.equal(result.collection.decks[0].cards[0].q, 21);
});

test('a card the index no longer has stays in the deck when other cards change', () => {
    const gone = { s: 'GONE', c: '001', q: 2 };
    const added = addToDeck(collectionWith([gone]), 'd1', zorua, lookup, NOW).collection;
    const removed = removeFromDeck(added, 'd1', 'JTG', '097', NOW, { all: true });

    assert.deepStrictEqual(added.decks[0].cards, [gone, { s: 'JTG', c: '097', q: 1 }]);
    assert.deepStrictEqual(removed.decks[0].cards, [gone]);
});

test('an unavailable card is listed as unavailable and reported, and still counts toward the 60 the add rule enforces', () => {
    const view = deckView([{ s: 'GONE', c: '001', q: 2 }, { s: 'JTG', c: '097', q: 1 }], lookup);

    assert.deepStrictEqual(view.sorted.unavailable, [{ s: 'GONE', c: '001', q: 2 }]);
    assert.equal(view.total, 3);
    assert.ok(view.issues.some((i) => i.code === 'unavailable'));
    assert.equal(view.legal, false);
});

test('removing one copy lowers the quantity and removing the last one removes the entry', () => {
    const one = removeFromDeck(collectionWith([{ s: 'MEG', c: '131', q: 2 }]), 'd1', 'MEG', '131', NOW);
    const none = removeFromDeck(one, 'd1', 'MEG', '131', NOW);

    assert.equal(one.decks[0].cards[0].q, 1);
    assert.deepStrictEqual(none.decks[0].cards, []);
});

test('typing a quantity is cut down to the rules and says which rule cut it', () => {
    const result = setQuantityIn(collectionWith([{ s: 'MEG', c: '131', q: 1 }]), 'd1', 'MEG', '131', 9, lookup, NOW);

    assert.equal(result.collection.decks[0].cards[0].q, 4);
    assert.equal(result.blocked, 'copies');
});

test('a deck of exactly 60 legal cards is legal and has no issues', () => {
    const deck = [{ s: 'JTG', c: '097', q: 4 }, { s: 'MEE', c: '015', q: 56 }];
    const view = deckView(deck, lookup);

    assert.equal(view.total, 60);
    assert.equal(view.legal, true);
    assert.deepStrictEqual(view.issues, []);
});

test('the view lists cards in the deck order', () => {
    const view = deckView([{ s: 'MEE', c: '015', q: 8 }, { s: 'MEG', c: '131', q: 2 }, { s: 'JTG', c: '097', q: 4 }], lookup);

    assert.deepStrictEqual(view.sorted.pokemon.map((e) => e.c), ['097']);
    assert.deepStrictEqual(view.sorted.trainer.map((e) => e.c), ['131']);
    assert.deepStrictEqual(view.sorted.energy.map((e) => e.c), ['015']);
});

test('a card with room says nothing blocks it, without changing the deck', () => {
    const cards = [{ s: 'MEG', c: '131', q: 3 }];

    assert.equal(addBlocked(cards, ball, lookup), undefined);
    assert.deepStrictEqual(cards, [{ s: 'MEG', c: '131', q: 3 }]);
});

test('a fourth copy by name across printings blocks a fifth as copies', () => {
    assert.equal(addBlocked([{ s: 'MEG', c: '131', q: 2 }, { s: 'SVI', c: '196', q: 2 }], ball, lookup), 'copies');
});

test('Basic Energy is never blocked by copies, only by the 60-card total', () => {
    assert.equal(addBlocked([{ s: 'MEE', c: '015', q: 20 }], energy, lookup), undefined);
    assert.equal(addBlocked([{ s: 'MEE', c: '015', q: 60 }], energy, lookup), 'total');
});

test('a full deck blocks every card as total', () => {
    assert.equal(addBlocked([{ s: 'MEE', c: '015', q: 60 }], zorua, lookup), 'total');
});

test('a legal deck has a legal status and nothing else to show', () => {
    const view = deckView([{ s: 'JTG', c: '097', q: 4 }, { s: 'MEE', c: '015', q: 56 }], lookup);

    assert.deepStrictEqual(deckStatus(view), { legal: true });
});

test('a deck with issues shows the first one and keeps the rest, in order', () => {
    const view = deckView([{ s: 'MEG', c: '131', q: 2 }], lookup);
    const status = deckStatus(view);

    assert.equal(status.legal, false);
    assert.equal(status.first, view.issues[0].message);
    assert.deepStrictEqual(status.rest, view.issues.slice(1).map((i) => i.message));
    assert.ok(status.rest.length >= 1);
});

test('a deck with one issue has nothing more to disclose', () => {
    const view = deckView([{ s: 'JTG', c: '097', q: 4 }, { s: 'MEE', c: '015', q: 50 }], lookup);

    assert.deepStrictEqual(deckStatus(view), { legal: false, first: view.issues[0].message, rest: [] });
});

test('the shown total and the add block agree: a deck that reads full cannot say it has room', () => {
    const full = [{ s: 'GONE', c: '001', q: 5 }, { s: 'JTG', c: '097', q: 4 }, ...Array.from({ length: 51 }, (_, i) => ({ s: 'BSE', c: String(i + 1), q: 1 }))];

    assert.equal(deckView(full, lookup).total, 60);
    assert.equal(addToDeck({ version: 1, decks: [{ id: 'a', name: 'x', cards: full, createdAt: 't', updatedAt: 't' }] }, 'a', { s: 'JTG', c: '098', n: 'Other', k: 'T' }, lookup, 't').blocked, 'total');
});
