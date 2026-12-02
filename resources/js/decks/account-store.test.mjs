import test from 'node:test';
import assert from 'node:assert/strict';
import { cacheKey, readCache, writeCache, diffDecks, addPending, mergeAccount, mergeCaches, flush, createAccountClient } from './account-store.js';

const memory = (initial = {}) => {
    const data = { ...initial };

    return {
        data,
        get length() { return Object.keys(data).length; },
        key: (i) => Object.keys(data)[i] ?? null,
        getItem: (key) => (key in data ? data[key] : null),
        setItem: (key, value) => { data[key] = String(value); },
        removeItem: (key) => { delete data[key]; },
    };
};
const deck = (id, over = {}) => ({ id, name: `Deck ${id}`, cards: [{ s: 'JTG', c: '097', q: 4 }], createdAt: '2026-12-01T10:00:00.000Z', updatedAt: '2026-12-01T11:00:00.000Z', ...over });
const server = (id, over = {}) => ({ id, name: `Deck ${id}`, cards: [{ s: 'JTG', c: '097', q: 4 }], updatedAt: '2026-12-01T11:00:00.000Z', ...over });
const noPending = () => ({ save: [], del: [] });

test('the account cache has its own key per user, apart from the anonymous decks', () => {
    assert.equal(cacheKey(7), 'amigo-tcg-decks:account:7');
    assert.notEqual(cacheKey(7), cacheKey(8));
});

test('the cache round-trips with its pending edits, and a missing or broken cache reads as empty', () => {
    const storage = memory();
    writeCache(storage, 7, { version: 1, decks: [deck('a')] }, { save: ['a'], del: ['b'] });

    assert.deepEqual(readCache(storage, 7), { collection: { version: 1, decks: [deck('a')] }, pending: { save: ['a'], del: ['b'] } });
    assert.deepEqual(readCache(memory(), 7), { collection: { version: 1, decks: [] }, pending: noPending() });
    assert.deepEqual(readCache(memory({ [cacheKey(7)]: '{oops' }), 7), { collection: { version: 1, decks: [] }, pending: noPending() });
});

test('writing the cache never touches the anonymous decks', () => {
    const storage = memory({ 'amigo-tcg-decks': 'anonymous' });
    writeCache(storage, 7, { version: 1, decks: [deck('a')] }, noPending());

    assert.equal(storage.data['amigo-tcg-decks'], 'anonymous');
});

test('a diff lists the decks that changed or are new as saves, and the ones that went as deletes', () => {
    const before = { version: 1, decks: [deck('same'), deck('edited'), deck('gone')] };
    const after = { version: 1, decks: [deck('same'), deck('edited', { name: 'New name' }), deck('new')] };

    assert.deepEqual(diffDecks(before, after), { save: ['edited', 'new'], del: ['gone'] });
});

test('pending edits add up, and a later delete cancels a pending save of the same deck (and the other way round)', () => {
    let pending = addPending(noPending(), { save: ['a', 'b'], del: [] });
    pending = addPending(pending, { save: [], del: ['b'] });
    pending = addPending(pending, { save: ['c'], del: [] });

    assert.deepEqual(pending, { save: ['a', 'c'], del: ['b'] });
    assert.deepEqual(addPending({ save: [], del: ['x'] }, { save: ['x'], del: [] }), { save: ['x'], del: [] });
});

test('the account list wins, except for decks with an edit not yet sent, which keep the browser version', () => {
    const cache = { collection: { version: 1, decks: [deck('edited', { name: 'Local edit' }), deck('newLocal'), deck('deletedHere')] }, pending: { save: ['edited', 'newLocal'], del: ['deletedHere'] } };
    const merged = mergeAccount([server('edited'), server('deletedHere'), server('other')], cache);

    assert.deepEqual(merged.decks.map((d) => [d.id, d.name]), [['edited', 'Local edit'], ['other', 'Deck other'], ['newLocal', 'Deck newLocal']]);
    assert.ok(merged.decks.every((d) => typeof d.createdAt === 'string'));
});

const client = (answers) => {
    const calls = [];
    const fetchFn = async (url, init = {}) => {
        calls.push([init.method ?? 'GET', url, init.body ? JSON.parse(init.body) : undefined, init.headers]);
        const next = answers.shift();
        if (next instanceof Error) throw next;

        return { ok: next.status < 300, status: next.status, json: async () => next.body ?? {} };
    };

    return { api: createAccountClient({ fetch: fetchFn, csrf: 'token-1', base: '/decks' }), calls };
};

test('the client sends the session cookie and the CSRF token, and only a name and cards when saving', async () => {
    const { api, calls } = client([{ status: 200, body: server('a') }]);
    await api.save(deck('a'));

    const [method, url, body, headers] = calls[0];
    assert.equal(method, 'PUT');
    assert.equal(url, '/decks/a.json');
    assert.deepEqual(body, { name: 'Deck a', cards: [{ s: 'JTG', c: '097', q: 4 }] });
    assert.equal(headers['X-CSRF-TOKEN'], 'token-1');
    assert.equal(headers.Accept, 'application/json');
});

test('flush sends deletes and saves, clears what the server took, and keeps the server edit time', async () => {
    const { api, calls } = client([{ status: 200, body: { deleted: true } }, { status: 200, body: server('a', { updatedAt: '2026-12-01T12:00:00.000Z' }) }]);
    const result = await flush(api, { version: 1, decks: [deck('a')] }, { save: ['a'], del: ['b'] });

    assert.deepEqual(calls.map((c) => `${c[0]} ${c[1]}`), ['DELETE /decks/b.json', 'PUT /decks/a.json']);
    assert.deepEqual(result.pending, noPending());
    assert.equal(result.collection.decks[0].updatedAt, '2026-12-01T12:00:00.000Z');
    assert.equal(result.error, undefined);
});

test('a delete the server no longer has counts as done', async () => {
    const { api } = client([{ status: 404 }]);

    assert.deepEqual((await flush(api, { version: 1, decks: [] }, { save: [], del: ['b'] })).pending, noPending());
});

test('flush stops when the network fails and keeps every edit pending to retry', async () => {
    const { api } = client([new TypeError('Failed to fetch')]);
    const result = await flush(api, { version: 1, decks: [deck('a'), deck('b')] }, { save: ['a', 'b'], del: [] });

    assert.equal(result.error, 'offline');
    assert.deepEqual(result.pending, { save: ['a', 'b'], del: [] });
});

test('a save the server refuses stays pending, so the deck is never dropped, and is reported', async () => {
    const { api } = client([{ status: 422, body: { message: 'A deck holds at most 60 cards.' } }, { status: 200, body: server('b') }]);
    const result = await flush(api, { version: 1, decks: [deck('a'), deck('b')] }, { save: ['a', 'b'], del: [] });

    assert.deepEqual(result.pending.save, ['a']);
    assert.deepEqual(result.rejected, [{ id: 'a', message: 'A deck holds at most 60 cards.' }]);
});

test('a session that ended stops the flush and says so', async () => {
    const { api } = client([{ status: 401 }]);
    const result = await flush(api, { version: 1, decks: [deck('a')] }, { save: ['a'], del: [] });

    assert.equal(result.error, 'signed-out');
    assert.deepEqual(result.pending.save, ['a']);
});

test('a pending save for a deck no longer in the collection is dropped from the queue', async () => {
    const { api, calls } = client([]);
    const result = await flush(api, { version: 1, decks: [] }, { save: ['ghost'], del: [] });

    assert.equal(calls.length, 0);
    assert.deepEqual(result.pending, noPending());
});

test('another tab\'s cache is merged, not adopted: this tab\'s unsent edits survive and both queues are kept', () => {
    const mine = { collection: { version: 1, decks: [deck('a', { name: 'Mine, unsent' }), deck('b'), deck('gone')] }, pending: { save: ['a'], del: ['x'] } };
    const theirs = { collection: { version: 1, decks: [deck('a'), deck('b', { name: 'Theirs, unsent' }), deck('x'), deck('new')] }, pending: { save: ['b', 'new'], del: [] } };

    const merged = mergeCaches(mine, theirs);

    assert.deepEqual(merged.collection.decks.map((d) => [d.id, d.name]), [['a', 'Mine, unsent'], ['b', 'Theirs, unsent'], ['new', 'Deck new']]);
    assert.deepEqual(merged.pending, { save: ['b', 'new', 'a'], del: ['x'] });
});

test('a request that never answers is given up after the timeout and counts as offline', async () => {
    const hanging = (url, init) => new Promise((_, reject) => init.signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError'))));
    const api = createAccountClient({ fetch: hanging, csrf: 't', base: '/decks', timeoutMs: 20 });

    assert.deepEqual(await api.list(), { ok: false, status: 0, data: null });
});
