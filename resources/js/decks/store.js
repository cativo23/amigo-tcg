// The browser's saved decks. Storage is injected, so every failure mode can be tested, and nothing here
// throws: unavailable storage, a full disk and corrupt text all come back as a result the page can show.
import { MAX_DECK, normalizeDeck } from './deck.js';
import { ID_PATTERN, cleanName } from './limits.js';

export const KEY = 'amigo-tcg-decks';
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

/** @returns {{ ok: true } | { ok: false, reason: 'unavailable' | 'full' }} */
export function save(storage, collection) {
    if (!storage) return { ok: false, reason: 'unavailable' };
    try {
        storage.setItem(KEY, JSON.stringify(collection));

        return { ok: true };
    } catch (error) {
        return { ok: false, reason: error?.name === 'QuotaExceededError' ? 'full' : 'unavailable' };
    }
}
