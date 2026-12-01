import test from 'node:test';
import assert from 'node:assert/strict';
import { KEY, BACKUP_KEY, load, save, update, shouldReloadOnStorage, emptyCollection, stash, unstash, startState } from './store.js';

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

test('saving over text it could not read keeps a copy of that text first', () => {
    const storage = memory({ [KEY]: '{bad json' });

    assert.deepStrictEqual(save(storage, { version: 1, decks: [deck()] }), { ok: true });
    assert.equal(storage.data[BACKUP_KEY], '{bad json');
    assert.deepStrictEqual(load(storage).collection, { version: 1, decks: [deck()] });
});

test('saving over a readable collection makes no backup', () => {
    const storage = memory();
    save(storage, { version: 1, decks: [deck()] });
    save(storage, { version: 1, decks: [] });

    assert.equal(BACKUP_KEY in storage.data, false);
});

test('an edit is applied to what storage holds now, so a stale tab cannot erase another tab\'s deck', () => {
    const storage = memory();
    save(storage, { version: 1, decks: [deck({ id: 'from-other-tab' })] });
    const stale = { collection: { version: 1, decks: [] }, saved: true };

    const result = update(storage, (c) => ({ ...c, decks: [...c.decks, deck({ id: 'mine' })] }), stale);

    assert.deepStrictEqual(result.collection.decks.map((d) => d.id), ['from-other-tab', 'mine']);
    assert.equal(result.saved, true);
    assert.deepStrictEqual(load(storage).collection.decks.map((d) => d.id), ['from-other-tab', 'mine']);
});

test('after a failed save the in-memory collection is the base, so no deck is lost or re-created', () => {
    const storage = memory();
    storage.setItem = () => { throw Object.assign(new Error('full'), { name: 'QuotaExceededError' }); };
    const inMemory = { collection: { version: 1, decks: [deck({ id: 'kept' })] }, saved: false };

    const result = update(storage, (c) => ({ ...c, decks: [...c.decks, deck({ id: 'new' })] }), inMemory);

    assert.deepStrictEqual(result.collection.decks.map((d) => d.id), ['kept', 'new']);
    assert.equal(result.saved, false);
    assert.equal(result.reason, 'full');
});

test('when storage holds nothing readable the in-memory collection is the base', () => {
    const storage = memory({ [KEY]: '{bad json' });
    const inMemory = { collection: { version: 1, decks: [deck({ id: 'kept' })] }, saved: true };

    const result = update(storage, (c) => c, inMemory);

    assert.deepStrictEqual(result.collection.decks.map((d) => d.id), ['kept']);
    assert.equal(storage.data[BACKUP_KEY], '{bad json');
});

test('another tab\'s change reloads this tab only once loaded, only for the deck key, and never over unsaved memory', () => {
    assert.equal(shouldReloadOnStorage(KEY, true, true), true);
    assert.equal(shouldReloadOnStorage(null, true, true), true);
    assert.equal(shouldReloadOnStorage('amigo-tcg-theme', true, true), false);
    assert.equal(shouldReloadOnStorage(KEY, false, true), false);
    assert.equal(shouldReloadOnStorage(KEY, true, false), false);
});

const fakeWindow = (name = '') => ({ name });

test('a collection stashed for the next page comes back once, and the stash is cleared', () => {
    const win = fakeWindow();
    const collection = { version: 1, decks: [deck()] };
    stash(win, collection);

    assert.deepStrictEqual(unstash(win), collection);
    assert.equal(win.name, '');
    assert.equal(unstash(win), null);
});

test('a window name that is not our stash is left alone and reads as nothing', () => {
    const win = fakeWindow('some other page used this');

    assert.equal(unstash(win), null);
    assert.equal(win.name, 'some other page used this');
});

test('a corrupt stash reads as nothing and is cleared', () => {
    const win = fakeWindow('amigo-tcg-decks:{bad json');

    assert.equal(unstash(win), null);
    assert.equal(win.name, '');
});

test('a stash goes through the same rules as stored text: bad decks are dropped', () => {
    const win = fakeWindow();
    stash(win, { version: 1, decks: [deck(), deck({ id: 'has space' })] });

    assert.deepStrictEqual(unstash(win).decks.map((d) => d.id), ['abc_123-XYZ']);
});

const withSession = (name = '', fail = false) => {
    const data = {};
    const sessionStorage = fail
        ? { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); }, removeItem: () => { throw new Error('blocked'); } }
        : { getItem: (k) => (k in data ? data[k] : null), setItem: (k, v) => { data[k] = String(v); }, removeItem: (k) => { delete data[k]; } };

    return { name, sessionStorage, data };
};

test('the stash prefers session storage, which no other origin can read, and leaves the window name alone', () => {
    const win = withSession('keep me');
    const collection = { version: 1, decks: [deck()] };
    stash(win, collection);

    assert.equal(win.name, 'keep me');
    assert.ok(Object.keys(win.data).length === 1);
    assert.deepStrictEqual(unstash(win), collection);
    assert.deepStrictEqual(win.data, {});
    assert.equal(unstash(win), null);
});

test('when session storage is blocked the stash falls back to the window name', () => {
    const win = withSession('', true);
    const collection = { version: 1, decks: [deck()] };
    stash(win, collection);

    assert.ok(win.name.startsWith('amigo-tcg-decks:'));
    assert.deepStrictEqual(unstash(win), collection);
    assert.equal(win.name, '');
});

test('a corrupt session stash reads as nothing and is removed', () => {
    const win = withSession();
    win.sessionStorage.setItem('amigo-tcg-decks:handoff', '{bad');

    assert.equal(unstash(win), null);
    assert.deepStrictEqual(win.data, {});
});

test('a hand-off wins over what storage holds, and is never counted as saved', () => {
    const handed = { version: 1, decks: [deck()] };
    const readable = load(memory());

    assert.deepStrictEqual(startState(readable, handed), { collection: handed, saved: false });
    assert.deepStrictEqual(startState(load(null), handed), { collection: handed, saved: false });
});

test('with no hand-off the start is what storage holds, saved only when it was readable', () => {
    const storage = memory();
    save(storage, { version: 1, decks: [deck()] });

    assert.deepStrictEqual(startState(load(storage), null), { collection: load(storage).collection, saved: true });
    assert.deepStrictEqual(startState(load(null), null), { collection: emptyCollection(), saved: false });
});

test('a save that drops invalid entries first backs up the text it is about to rewrite', () => {
    const original = JSON.stringify({ version: 1, decks: [deck({ cards: [{ s: 'JTG', c: '097', q: 4 }, { s: 'JTG', c: '098', q: 99 }] })] });
    const storage = memory({ [KEY]: original });

    save(storage, load(storage).collection);

    assert.equal(storage.data[BACKUP_KEY], original);
});

test('a save that drops nothing leaves the backup alone', () => {
    const storage = memory({ [BACKUP_KEY]: 'older' });

    save(storage, { version: 1, decks: [deck()] });
    save(storage, load(storage).collection);

    assert.equal(storage.data[BACKUP_KEY], 'older');
});
