// Operations on the collection of saved decks. Pure: every function returns a new collection (or the same
// one when nothing applies), and the clock and new ids are passed in so tests control them.
import { cleanName } from './limits.js';

const ID_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

/** 12 URL-safe characters (a 64-letter alphabet, so each random byte maps without bias). */
export function newId() {
    const bytes = crypto.getRandomValues(new Uint8Array(12));

    return Array.from(bytes, (b) => ID_ALPHABET[b & 63]).join('');
}

const touch = (collection, id, change) => {
    if (!collection.decks.some((d) => d.id === id)) return collection;

    return { ...collection, decks: collection.decks.map((d) => (d.id === id ? change(d) : d)) };
};

export function createDeck(collection, { id, name, cards = [] }, now) {
    const deck = { id, name: cleanName(name, 'New deck'), cards, createdAt: now, updatedAt: now };

    return { ...collection, decks: [...collection.decks, deck] };
}

export function renameDeck(collection, id, name, now) {
    const clean = cleanName(name, '');
    if (!clean) return collection;

    return touch(collection, id, (d) => ({ ...d, name: clean, updatedAt: now }));
}

export function duplicateDeck(collection, id, newDeckId, now) {
    const source = collection.decks.find((d) => d.id === id);
    if (!source) return collection;

    const copy = {
        id: newDeckId,
        name: cleanName(`${source.name} (copy)`, 'New deck'),
        cards: source.cards.map((e) => ({ ...e })),
        createdAt: now,
        updatedAt: now,
    };

    return { ...collection, decks: [...collection.decks, copy] };
}

export const deleteDeck = (collection, id) => (collection.decks.some((d) => d.id === id)
    ? { ...collection, decks: collection.decks.filter((d) => d.id !== id) }
    : collection);

export const setCards = (collection, id, cards, now) => touch(collection, id, (d) => ({ ...d, cards, updatedAt: now }));

/** Newest first; Array.prototype.sort is stable, so ties keep their stored order. */
export const sortedByEdit = (collection) => [...collection.decks].sort((a, b) => (a.updatedAt < b.updatedAt ? 1 : a.updatedAt > b.updatedAt ? -1 : 0));
