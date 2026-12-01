import test from 'node:test';
import assert from 'node:assert/strict';
import { KEY, load, save, emptyCollection } from './store.js';

const memory = (initial = {}) => {
    const data = { ...initial };

    return {
        data,
        getItem: (key) => (key in data ? data[key] : null),
        setItem: (key, value) => { data[key] = String(value); },
    };
};
const throwing = (error) => ({ getItem: () => { throw error; }, setItem: () => { throw error; } });
const deck = (over = {}) => ({ id: 'abc_123-XYZ', name: 'Zoroark', cards: [{ s: 'JTG', c: '097', q: 4 }], createdAt: '2026-12-01T10:00:00.000Z', updatedAt: '2026-12-01T11:00:00.000Z', ...over });

test('the storage key is amigo-tcg-decks', () => {
    assert.equal(KEY, 'amigo-tcg-decks');
});

test('an empty storage loads as an empty collection and is not an error', () => {
    const result = load(memory());

    assert.deepStrictEqual(result, { ok: true, collection: emptyCollection(), dropped: { decks: 0, cards: 0 } });
});

test('a saved collection round-trips', () => {
    const storage = memory();
    const collection = { version: 1, decks: [deck()] };

    assert.deepStrictEqual(save(storage, collection), { ok: true });
    assert.deepStrictEqual(load(storage).collection, collection);
});

test('unavailable storage loads as unavailable, with an empty collection, and never throws', () => {
    for (const storage of [null, undefined, throwing(new Error('SecurityError'))]) {
        const result = load(storage);

        assert.equal(result.ok, false);
        assert.equal(result.reason, 'unavailable');
        assert.deepStrictEqual(result.collection, emptyCollection());
    }
});

test('text that is not JSON, the wrong shape or the wrong version loads as unreadable', () => {
    for (const raw of ['{bad json', '[]', '"x"', 'null', JSON.stringify({ version: 2, decks: [] }), JSON.stringify({ version: 1 }), JSON.stringify({ version: 1, decks: {} })]) {
        const result = load(memory({ [KEY]: raw }));

        assert.equal(result.ok, false, raw);
        assert.equal(result.reason, 'unreadable', raw);
        assert.deepStrictEqual(result.collection, emptyCollection());
    }
});

test('loading never writes, so unreadable text is kept until the visitor edits', () => {
    const storage = memory({ [KEY]: '{bad json' });
    load(storage);

    assert.equal(storage.data[KEY], '{bad json');
});

test('unknown extra fields on a deck are ignored', () => {
    const storage = memory({ [KEY]: JSON.stringify({ version: 1, extra: 1, decks: [{ ...deck(), future: true }] }) });

    assert.deepStrictEqual(load(storage).collection, { version: 1, decks: [deck()] });
});

test('entries that break the card rules are dropped from memory and counted', () => {
    const cards = [
        { s: 'JTG', c: '097', q: 4 },
        { s: 'JTG', c: '098', q: 0 },
        { s: 'JTG', c: '099', q: 61 },
        { s: 'JTG', c: '100', q: 1.5 },
        { s: 5, c: '101', q: 1 },
        null,
        { s: 'JTG', c: '102', q: 2 },
    ];
    const result = load(memory({ [KEY]: JSON.stringify({ version: 1, decks: [deck({ cards })] }) }));

    assert.deepStrictEqual(result.collection.decks[0].cards, [{ s: 'JTG', c: '097', q: 4 }, { s: 'JTG', c: '102', q: 2 }]);
    assert.equal(result.ok, true);
    assert.deepStrictEqual(result.dropped, { decks: 0, cards: 5 });
});

test('two entries for one printing are merged, one entry per set and number', () => {
    const cards = [{ s: 'JTG', c: '097', q: 2 }, { s: 'JTG', c: '097', q: 1 }];
    const result = load(memory({ [KEY]: JSON.stringify({ version: 1, decks: [deck({ cards })] }) }));

    assert.deepStrictEqual(result.collection.decks[0].cards, [{ s: 'JTG', c: '097', q: 3 }]);
});

test('a deck with an id outside [A-Za-z0-9_-]{1,64}, a missing name or dates, or a repeated id is dropped and counted', () => {
    const decks = [
        deck(),
        deck({ id: 'has space' }),
        deck({ id: 'x'.repeat(65) }),
        deck({ id: 'index.json' }),
        deck({ id: 'ok2', name: 7 }),
        deck({ id: 'ok3', createdAt: undefined }),
        deck({ id: 'ok4', cards: 'nope' }),
        deck({ name: 'Same id again' }),
    ];
    const result = load(memory({ [KEY]: JSON.stringify({ version: 1, decks }) }));

    assert.deepStrictEqual(result.collection.decks.map((d) => d.id), ['abc_123-XYZ']);
    assert.deepStrictEqual(result.dropped, { decks: 7, cards: 0 });
});

test('a write that fails reports why and leaves the stored value as it was', () => {
    const storage = memory({ [KEY]: 'previous' });
    storage.setItem = () => { throw Object.assign(new Error('full'), { name: 'QuotaExceededError' }); };

    assert.deepStrictEqual(save(storage, { version: 1, decks: [] }), { ok: false, reason: 'full' });
    assert.equal(storage.data[KEY], 'previous');
});

test('a write to blocked storage reports unavailable', () => {
    assert.deepStrictEqual(save(throwing(new Error('SecurityError')), { version: 1, decks: [] }), { ok: false, reason: 'unavailable' });
    assert.deepStrictEqual(save(null, { version: 1, decks: [] }), { ok: false, reason: 'unavailable' });
});
