import test from 'node:test';
import assert from 'node:assert/strict';
import { buildPrintModel, printReadiness, printState, printDeckFor } from './print.js';
import { KEY } from './store.js';
import { cacheKey } from './account-store.js';

const cards = [
    { n: 'Dreepy', f: 'dreepy', s: 'TWM', c: '128', k: 'P', m: 'H' },
    { n: 'Drakloak', f: 'drakloak', s: 'TWM', c: '129', k: 'P', m: 'H', p: 'Dreepy' },
    { n: 'Dreepy', f: 'dreepy', s: 'PRE', c: '071', k: 'P' },
    { n: 'Ultra Ball', f: 'ultra ball', s: 'SVI', c: '196', k: 'T', m: 'G' },
    { n: 'Ultra Ball', f: 'ultra ball', s: 'PAF', c: '091', k: 'T', m: 'G' },
    { n: 'Arven', f: 'arven', s: 'OBF', c: '186', k: 'T', m: 'G' },
    { n: 'Basic Psychic Energy', f: 'basic psychic energy', s: 'SVE', c: '005', k: 'E' },
    { n: 'Basic Psychic Energy', f: 'basic psychic energy', s: 'MEE', c: '005', k: 'E' },
];
const byKey = new Map(cards.map((card) => [`${card.s}-${card.c}`, card]));
const lookup = (s, c) => byKey.get(`${s}-${c}`);

const deck = [
    { s: 'TWM', c: '129', q: 3 },
    { s: 'TWM', c: '128', q: 3 },
    { s: 'PRE', c: '071', q: 1 },
    { s: 'SVI', c: '196', q: 2 },
    { s: 'PAF', c: '091', q: 2 },
    { s: 'OBF', c: '186', q: 3 },
    { s: 'SVE', c: '005', q: 4 },
    { s: 'MEE', c: '005', q: 3 },
];

test('print: Pokémon rows carry quantity, name, set code, number and mark, one row per printing in deck order', () => {
    const model = buildPrintModel(deck, lookup);

    assert.deepStrictEqual(model.pokemon, [
        { q: 3, name: 'Dreepy', set: 'TWM', num: '128', mark: 'H' },
        { q: 1, name: 'Dreepy', set: 'PRE', num: '071' },
        { q: 3, name: 'Drakloak', set: 'TWM', num: '129', mark: 'H' },
    ]);
});

test('print: a Pokémon printing with no regulation mark has no mark field at all', () => {
    const row = buildPrintModel([{ s: 'PRE', c: '071', q: 1 }], lookup).pokemon[0];

    assert.equal('mark' in row, false);
});

test('print: Trainer and Energy rows have quantity and name only, printings of one name merged, by quantity then name', () => {
    const model = buildPrintModel(deck, lookup);

    assert.deepStrictEqual(model.trainer, [{ q: 4, name: 'Ultra Ball' }, { q: 3, name: 'Arven' }]);
    assert.deepStrictEqual(model.energy, [{ q: 7, name: 'Basic Psychic Energy' }]);
});

test('print: equal quantities order by name with the pinned collation', () => {
    const model = buildPrintModel([{ s: 'SVI', c: '196', q: 2 }, { s: 'OBF', c: '186', q: 2 }], lookup);

    assert.deepStrictEqual(model.trainer.map((r) => r.name), ['Arven', 'Ultra Ball']);
});

test('print: totals count every block and the whole deck', () => {
    assert.deepStrictEqual(buildPrintModel(deck, lookup).totals, { pokemon: 7, trainer: 7, energy: 7, all: 21 });
});

test('print: an entry no longer in the card list is not printed and not counted', () => {
    const model = buildPrintModel([...deck, { s: 'GONE', c: '001', q: 4 }], lookup);

    assert.equal(model.totals.all, 21);
    assert.equal([...model.pokemon, ...model.trainer, ...model.energy].some((r) => r.name === undefined), false);
});

test('print: an empty deck has empty blocks and zero totals', () => {
    assert.deepStrictEqual(buildPrintModel([], lookup), { pokemon: [], trainer: [], energy: [], totals: { pokemon: 0, trainer: 0, energy: 0, all: 0 } });
});

test('print readiness: exactly 60 cards can print', () => {
    assert.deepStrictEqual(printReadiness(60), { ok: true });
});

test('print readiness: fewer than 60 says how many to add', () => {
    assert.deepStrictEqual(printReadiness(57), { ok: false, code: 'add', n: 3 });
    assert.deepStrictEqual(printReadiness(0), { ok: false, code: 'add', n: 60 });
});

test('print readiness: more than 60 says how many to remove', () => {
    assert.deepStrictEqual(printReadiness(61), { ok: false, code: 'remove', n: 1 });
});

test('print state: while the card list has not arrived, printing waits and says it is loading', () => {
    assert.deepStrictEqual(printState('idle', 60), { ok: false, code: 'loading' });
    assert.deepStrictEqual(printState('loading', 60), { ok: false, code: 'loading' });
});

test('print state: a card list that failed to load blocks printing and says so, not "loading"', () => {
    assert.deepStrictEqual(printState('failed', 60), { ok: false, code: 'failed' });
});

test('print state: once the card list is in, the 60-card rule decides', () => {
    assert.deepStrictEqual(printState('ready', 60), { ok: true });
    assert.deepStrictEqual(printState('ready', 59), { ok: false, code: 'add', n: 1 });
});

// ---- where the print page finds the deck

const stored = (id, cardsList = [{ s: 'TWM', c: '128', q: 2 }]) => ({ id, name: `Deck ${id}`, cards: cardsList, createdAt: '2026-12-01T10:00:00.000Z', updatedAt: '2026-12-01T11:00:00.000Z' });

/** A storage that records every write, so a test can prove the print page never makes one. */
function spyStorage(data) {
    const writes = [];

    return {
        writes,
        getItem: (k) => (k in data ? data[k] : null),
        setItem: (k) => { writes.push(['set', k]); },
        removeItem: (k) => { writes.push(['remove', k]); },
    };
}

test('print deck: signed out, the deck comes from the browser\'s own decks', () => {
    const storage = spyStorage({ [KEY]: JSON.stringify({ version: 1, decks: [stored('mine')] }) });

    const found = printDeckFor(storage, null, 'mine');

    assert.equal(found.found, true);
    assert.equal(found.deck.name, 'Deck mine');
});

test('print deck: signed in, the deck comes from that account\'s cache, not the browser\'s own decks', () => {
    const storage = spyStorage({
        [KEY]: JSON.stringify({ version: 1, decks: [stored('anon')] }),
        [cacheKey('7')]: JSON.stringify({ version: 1, decks: [stored('acct', [{ s: 'TWM', c: '128', q: 4 }])], pending: { save: ['acct'], del: [] } }),
    });

    assert.equal(printDeckFor(storage, '7', 'anon').found, false);
    assert.deepStrictEqual(printDeckFor(storage, '7', 'acct').deck.cards, [{ s: 'TWM', c: '128', q: 4 }]);
});

test('print deck: an unknown id, unreadable storage or no storage is not found', () => {
    assert.equal(printDeckFor(spyStorage({ [KEY]: JSON.stringify({ version: 1, decks: [stored('mine')] }) }), null, 'other').found, false);
    assert.equal(printDeckFor(spyStorage({ [KEY]: '{oops' }), null, 'mine').found, false);
    assert.equal(printDeckFor(null, null, 'mine').found, false);
    assert.equal(printDeckFor({ getItem() { throw new Error('denied'); } }, '7', 'mine').found, false);
});

test('print deck: finding a deck never writes to storage, signed out or in, found or not', () => {
    const storage = spyStorage({
        [KEY]: '{unreadable',
        [cacheKey('7')]: JSON.stringify({ version: 1, decks: [stored('acct')], pending: { save: [], del: [] } }),
    });

    printDeckFor(storage, null, 'mine');
    printDeckFor(storage, '7', 'acct');
    printDeckFor(storage, '7', 'missing');

    assert.deepStrictEqual(storage.writes, []);
});
