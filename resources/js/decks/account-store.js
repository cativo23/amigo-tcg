// Account mode: a signed-in visitor's decks live on the account. The browser keeps a per-user cache (its own key,
// never the anonymous decks) and the list of edits not yet sent, so an edit shows at once, survives a reload, and is
// sent again until the server takes it. Storage and fetch are injected; nothing here throws.
import { parse } from './store.js';

export const ACCOUNT_PREFIX = 'amigo-tcg-decks:account:';

export const cacheKey = (user) => `${ACCOUNT_PREFIX}${user}`;

const empty = () => ({ collection: { version: 1, decks: [] }, pending: { save: [], del: [] } });
const ids = (list) => (Array.isArray(list) ? list.filter((id) => typeof id === 'string') : []);

/** @returns {{ collection: object, pending: { save: string[], del: string[] } }} */
export function readCache(storage, user) {
    let raw = null;
    try {
        raw = storage ? storage.getItem(cacheKey(user)) : null;
    } catch {
        raw = null;
    }
    if (raw === null) return empty();

    const read = parse(raw);
    if (!read.ok) return empty();
    let pending = { save: [], del: [] };
    try {
        const stored = JSON.parse(raw).pending ?? {};
        pending = { save: ids(stored.save), del: ids(stored.del) };
    } catch {
        // parse() already read it, so this cannot fail; keep the empty queue if it ever does
    }

    return { collection: read.collection, pending };
}

/** @returns {boolean} whether the cache was written */
export function writeCache(storage, user, collection, pending) {
    try {
        storage?.setItem(cacheKey(user), JSON.stringify({ ...collection, pending }));

        return !!storage;
    } catch {
        return false;
    }
}

const sameDeck = (a, b) => a.name === b.name && JSON.stringify(a.cards) === JSON.stringify(b.cards);

/** Which decks an edit touched: new or changed ones to save, removed ones to delete. */
export function diffDecks(before, after) {
    const old = new Map(before.decks.map((d) => [d.id, d]));
    const now = new Set(after.decks.map((d) => d.id));

    return {
        save: after.decks.filter((d) => !old.has(d.id) || !sameDeck(old.get(d.id), d)).map((d) => d.id),
        del: before.decks.filter((d) => !now.has(d.id)).map((d) => d.id),
    };
}

/** Adds a diff to the queue; the latest edit of a deck decides whether it is saved or deleted. */
export function addPending(pending, diff) {
    const save = [...pending.save.filter((id) => !diff.del.includes(id))];
    for (const id of diff.save) if (!save.includes(id)) save.push(id);
    const del = [...pending.del.filter((id) => !diff.save.includes(id))];
    for (const id of diff.del) if (!del.includes(id)) del.push(id);

    return { save, del };
}

/** A server deck in the browser's shape (the server keeps no creation time; the edit time stands in). */
const fromServer = (d) => ({ id: d.id, name: d.name, cards: d.cards.map((e) => ({ s: e.s, c: e.c, q: e.q })), createdAt: d.updatedAt, updatedAt: d.updatedAt });

/** The account's decks, with the browser's version kept for every deck whose edit is still on its way. */
export function mergeAccount(serverDecks, cache) {
    const local = new Map(cache.collection.decks.map((d) => [d.id, d]));
    const waiting = new Set(cache.pending.save);
    const gone = new Set(cache.pending.del);

    const decks = serverDecks.filter((d) => !gone.has(d.id)).map((d) => (waiting.has(d.id) && local.has(d.id) ? local.get(d.id) : fromServer(d)));
    const onServer = new Set(serverDecks.map((d) => d.id));
    for (const id of cache.pending.save) if (!onServer.has(id) && local.has(id)) decks.push(local.get(id));

    return { version: 1, decks };
}

/**
 * Another tab of the same account wrote the cache. Its state is taken, except for this tab's own unsent edits:
 * a deck this tab still has to save keeps this tab's version, a deck it still has to delete stays out, and both
 * queues are kept, so neither tab's edits are lost.
 */
export function mergeCaches(mine, theirs) {
    const own = new Map(mine.collection.decks.map((d) => [d.id, d]));
    const waiting = mine.pending.save.filter((id) => own.has(id));
    const gone = new Set(mine.pending.del);

    const decks = theirs.collection.decks.filter((d) => !gone.has(d.id)).map((d) => (waiting.includes(d.id) ? own.get(d.id) : d));
    const present = new Set(decks.map((d) => d.id));
    for (const id of waiting) if (!present.has(id)) decks.push(own.get(id));

    return { collection: { ...theirs.collection, decks }, pending: addPending(theirs.pending, { save: waiting, del: [...gone] }) };
}

/**
 * @param {{ fetch: typeof fetch, csrf: string, base: string, timeoutMs?: number }} options base is the /decks URL;
 *   a request still open after timeoutMs is given up and counts as no connection
 */
export function createAccountClient({ fetch: fetchFn, csrf, base, timeoutMs = 15000 }) {
    const call = async (method, path, body) => {
        const abort = new AbortController();
        const timer = setTimeout(() => abort.abort(), timeoutMs);
        try {
            const response = await fetchFn(`${base}/${path}`, {
                method,
                signal: abort.signal,
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: body === undefined ? undefined : JSON.stringify(body),
            });
            let data = null;
            try {
                data = await response.json();
            } catch {
                data = null;
            }

            return { ok: response.ok, status: response.status, data };
        } catch {
            return { ok: false, status: 0, data: null };
        } finally {
            clearTimeout(timer);
        }
    };
    const path = (id) => `${encodeURIComponent(id)}.json`;

    return {
        list: () => call('GET', 'account.json'),
        save: (deck) => call('PUT', path(deck.id), { name: deck.name, cards: deck.cards.map((e) => ({ s: e.s, c: e.c, q: e.q })) }),
        remove: (id) => call('DELETE', path(id)),
        sync: (payload) => call('POST', 'sync.json', payload),
    };
}

/**
 * Sends the queue, deletes first. Stops at the first sign that trying again later is the only option (no network,
 * a busy server, an ended session) and keeps everything not yet taken. A save the server refuses stays queued so the
 * browser keeps that deck, and is reported.
 *
 * @returns {Promise<{ collection: object, pending: object, rejected: { id: string, message: string }[], error?: 'offline' | 'signed-out' }>}
 */
export async function flush(client, collection, pending) {
    let decks = collection.decks;
    const del = [...pending.del];
    const save = [...pending.save];
    const rejected = [];
    const stop = (status) => (status === 401 || status === 419 ? 'signed-out' : 'offline');

    while (del.length) {
        const result = await client.remove(del[0]);
        if (!result.ok && result.status !== 404) {
            return { collection: { ...collection, decks }, pending: { save, del }, rejected, error: stop(result.status) };
        }
        del.shift();
    }

    const keep = [];
    while (save.length) {
        const id = save[0];
        const deck = decks.find((d) => d.id === id);
        if (!deck) {
            save.shift();
            continue;
        }
        const result = await client.save(deck);
        if (result.ok) {
            const stamp = result.data?.updatedAt;
            if (typeof stamp === 'string') decks = decks.map((d) => (d.id === id ? { ...d, updatedAt: stamp } : d));
        } else if (result.status === 422 || result.status === 404) {
            keep.push(id);
            rejected.push({ id, message: typeof result.data?.message === 'string' ? result.data.message : '' });
        } else {
            return { collection: { ...collection, decks }, pending: { save: [...keep, ...save], del }, rejected, error: stop(result.status) };
        }
        save.shift();
    }

    return { collection: { ...collection, decks }, pending: { save: keep, del }, rejected };
}
