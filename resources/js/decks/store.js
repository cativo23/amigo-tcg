// The browser's saved decks. Storage is injected, so every failure mode can be tested, and nothing here
// throws: unavailable storage, a full disk and corrupt text all come back as a result the page can show.
import { MAX_DECK, normalizeDeck } from './deck.js';
import { ID_PATTERN, cleanName } from './limits.js';

export const KEY = 'amigo-tcg-decks';
export const BACKUP_KEY = 'amigo-tcg-decks:backup';
const VERSION = 1;

export const emptyCollection = () => ({ version: VERSION, decks: [] });

const validEntry = (e) => !!e && typeof e.s === 'string' && typeof e.c === 'string' && Number.isInteger(e.q) && e.q >= 1 && e.q <= MAX_DECK;

/** Returns the deck as the page keeps it, or null when it breaks the rules. Counts dropped card entries. */
function readDeck(raw, tally) {
    if (!raw || typeof raw.id !== 'string' || !ID_PATTERN.test(raw.id)) return null;
    if (typeof raw.name !== 'string' || typeof raw.createdAt !== 'string' || typeof raw.updatedAt !== 'string') return null;
    if (!Array.isArray(raw.cards)) return null;

    const good = raw.cards.filter(validEntry).map((e) => ({ s: e.s, c: e.c, q: e.q }));
    tally.cards += raw.cards.length - good.length;

    return { id: raw.id, name: cleanName(raw.name, 'New deck'), cards: normalizeDeck(good), createdAt: raw.createdAt, updatedAt: raw.updatedAt };
}

/** Reads stored text through the collection rules. Same result shape as load, minus the storage failure. */
function parse(raw) {
    let parsed;
    try {
        parsed = JSON.parse(raw);
    } catch {
        return { ok: false, reason: 'unreadable', collection: emptyCollection() };
    }
    if (!parsed || typeof parsed !== 'object' || parsed.version !== VERSION || !Array.isArray(parsed.decks)) {
        return { ok: false, reason: 'unreadable', collection: emptyCollection() };
    }

    const tally = { decks: 0, cards: 0 };
    const seen = new Set();
    const decks = [];
    for (const rawDeck of parsed.decks) {
        const deck = readDeck(rawDeck, tally);
        if (!deck || seen.has(deck.id)) {
            tally.decks++;
            continue;
        }
        seen.add(deck.id);
        decks.push(deck);
    }

    return { ok: true, collection: { version: VERSION, decks }, dropped: tally };
}

/**
 * @returns {{ ok: true, collection: object, dropped: { decks: number, cards: number } }
 *   | { ok: false, reason: 'unavailable' | 'unreadable', collection: object }}
 */
export function load(storage) {
    let raw;
    try {
        raw = storage ? storage.getItem(KEY) : undefined;
    } catch {
        raw = undefined;
    }
    if (raw === undefined) return { ok: false, reason: 'unavailable', collection: emptyCollection() };
    if (raw === null) return { ok: true, collection: emptyCollection(), dropped: { decks: 0, cards: 0 } };

    return parse(raw);
}

/** Whether rewriting what storage holds now would destroy something: text it cannot read, or entries it drops. */
function losesData(storage) {
    const stored = load(storage);

    return !stored.ok ? stored.reason === 'unreadable' : stored.dropped.decks + stored.dropped.cards > 0;
}

/**
 * Where a page starts: a collection handed over from the previous page (it holds changes storage could not keep,
 * and is based on what storage held then) wins, and counts as unsaved; otherwise what storage holds.
 */
export function startState(first, handedOver) {
    if (handedOver) return { collection: handedOver, saved: false };

    return { collection: first.collection, saved: first.ok };
}

const readRaw = (storage) => {
    try {
        return storage ? storage.getItem(KEY) : null;
    } catch {
        return null;
    }
};

/**
 * Writes the collection. Text it could not read is copied to the backup key first, so an edit never destroys it.
 * @returns {{ ok: true } | { ok: false, reason: 'unavailable' | 'full' }}
 */
export function save(storage, collection) {
    if (!storage) return { ok: false, reason: 'unavailable' };
    try {
        const current = readRaw(storage);
        if (current !== null && losesData(storage)) storage.setItem(BACKUP_KEY, current);
        storage.setItem(KEY, JSON.stringify(collection));

        return { ok: true };
    } catch (error) {
        return { ok: false, reason: error?.name === 'QuotaExceededError' ? 'full' : 'unavailable' };
    }
}

/**
 * Applies an edit to what storage holds now, so a stale tab cannot erase another tab's decks. `memory` is the
 * caller's own { collection, saved }: after a failed save, or when storage holds nothing readable, it is the base
 * instead, so decks are never lost or re-created.
 * @returns {{ collection: object, saved: boolean, reason?: string }}
 */
export function update(storage, change, memory) {
    const stored = load(storage);
    const base = memory && (!memory.saved || !stored.ok) ? memory.collection : stored.collection;
    const collection = change(base);
    const result = save(storage, collection);

    return result.ok ? { collection, saved: true } : { collection, saved: false, reason: result.reason };
}

/**
 * Whether a `storage` event from another tab should make this tab reload its decks: only the deck key (or a full
 * clear), only once loaded, and never while memory holds changes that could not be saved.
 */
export const shouldReloadOnStorage = (key, ready, saved) => ready && saved && (key === null || key === KEY);

const STASH_PREFIX = `${KEY}:`;
const STASH_KEY = `${KEY}:handoff`;

const session = (win) => {
    try {
        return win.sessionStorage ?? null;
    } catch {
        return null;
    }
};

/**
 * Hands the decks to the next page of this tab for when storage cannot keep them (private mode): the editor then
 * still finds the deck the list just made. Session storage is scoped to this origin and tab, so it goes first;
 * window.name is the fallback when that is blocked too, and is cleared as soon as the next page reads it.
 */
export function stash(win, collection) {
    const text = JSON.stringify(collection);
    try {
        const store = session(win);
        if (store) {
            store.setItem(STASH_KEY, text);

            return;
        }
    } catch {
        // fall through to the window name
    }
    win.name = STASH_PREFIX + text;
}

/** Takes back a stash, once. Another page's window name is left alone; a corrupt stash reads as nothing. */
export function unstash(win) {
    let text = null;
    try {
        const store = session(win);
        if (store) {
            text = store.getItem(STASH_KEY);
            store.removeItem(STASH_KEY);
        }
    } catch {
        text = null;
    }
    if (text === null && typeof win.name === 'string' && win.name.startsWith(STASH_PREFIX)) {
        text = win.name.slice(STASH_PREFIX.length);
        win.name = '';
    }
    if (text === null) return null;

    const result = parse(text);

    return result.ok ? result.collection : null;
}
