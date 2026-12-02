import test from 'node:test';
import assert from 'node:assert/strict';
import { promptFor, onDeviceOnly, keep, afterAdd, clearAccountCaches, syncPayload } from './sync.js';

const deck = (id) => ({ id, name: `Deck ${id}`, cards: [], createdAt: '2026-12-01T10:00:00.000Z', updatedAt: '2026-12-01T11:00:00.000Z' });
const col = (...ids) => ({ version: 1, decks: ids.map(deck) });

test('at login with browser decks the account lacks, the page asks once and offers exactly those decks', () => {
    const result = promptFor(col('a', 'b', 'c'), col('b'), null);

    assert.equal(result.ask, true);
    assert.deepEqual(result.offer.map((d) => d.id), ['a', 'c']);
});

test('no browser decks, or none the account lacks, means no question', () => {
    assert.equal(promptFor(col(), col('b'), null).ask, false);
    assert.equal(promptFor(col('b'), col('b'), null).ask, false);
});

test('Keep leaves the decks on the device and the same decks are not asked about again', () => {
    const asked = keep(null, col('a', 'c').decks);

    assert.deepEqual(asked, { kept: ['a', 'c'] });
    assert.equal(promptFor(col('a', 'c'), col(), asked).ask, false);
});

test('a deck made on the device after a Keep is asked about, and only it is new to the question', () => {
    const result = promptFor(col('a', 'c', 'd'), col(), { kept: ['a', 'c'] });

    assert.equal(result.ask, true);
    assert.deepEqual(result.offer.map((d) => d.id), ['a', 'c', 'd']);
});

test('the "On this device only" strip lists every browser deck the account lacks, kept or not', () => {
    assert.deepEqual(onDeviceOnly(col('a', 'b', 'c'), col('b')).map((d) => d.id), ['a', 'c']);
});

test('Add sends each offered deck as id, name, cards and edit time, and nothing else', () => {
    const payload = syncPayload([{ ...deck('a'), cards: [{ s: 'JTG', c: '097', q: 4 }] }]);

    assert.deepEqual(payload, { decks: [{ id: 'a', name: 'Deck a', cards: [{ s: 'JTG', c: '097', q: 4 }], updatedAt: '2026-12-01T11:00:00.000Z' }] });
});

test('after Add the synced decks leave the browser store (they live on the account), the rest stay', () => {
    assert.deepEqual(afterAdd(col('a', 'b', 'c'), ['a', 'c']).decks.map((d) => d.id), ['b']);
});

test('logout clears the browser cache of account decks and keeps anonymous ones', () => {
    const data = {
        'amigo-tcg-decks': 'anonymous',
        'amigo-tcg-decks:backup': 'backup',
        'amigo-tcg-decks:asked:7': '{"kept":[]}',
        'amigo-tcg-decks:account:7': 'cache seven',
        'amigo-tcg-decks:account:8': 'cache eight',
        'other-app': 'x',
    };
    const storage = {
        get length() { return Object.keys(data).length; },
        key: (i) => Object.keys(data)[i] ?? null,
        getItem: (k) => data[k] ?? null,
        removeItem: (k) => { delete data[k]; },
    };

    clearAccountCaches(storage);

    assert.deepEqual(Object.keys(data).sort(), ['amigo-tcg-decks', 'amigo-tcg-decks:asked:7', 'amigo-tcg-decks:backup', 'other-app']);
});

test('clearing caches never throws when storage is missing or refuses', () => {
    assert.doesNotThrow(() => clearAccountCaches(null));
    assert.doesNotThrow(() => clearAccountCaches({ get length() { throw new Error('denied'); } }));
});

test('clearing caches at logout leaves the player details, which belong to the device and not the account', () => {
    const data = { 'amigo-tcg-decks:player': '{"name":"Ash"}', 'amigo-tcg-decks:account:7': 'cache' };
    const storage = {
        get length() { return Object.keys(data).length; },
        key: (i) => Object.keys(data)[i] ?? null,
        getItem: (k) => data[k] ?? null,
        removeItem: (k) => { delete data[k]; },
    };

    clearAccountCaches(storage);

    assert.deepEqual(Object.keys(data), ['amigo-tcg-decks:player']);
});
