// The editor's logic, with no DOM and no wording: every result carries codes and data, and the page turns
// them into the approved copy. Each function takes the collection and returns a new one, never a changed one.
import { addCard, removeOne, removeAll, setQuantity, totalOf } from './deck.js';
import { setCards } from './reducer.js';
import { sortDeck } from './order.js';
import { validateDeck } from './validate.js';

/** @returns {{ found: false } | { found: true, deck: object }} */
export function findDeck(collection, id) {
    const deck = collection.decks.find((d) => d.id === id);

    return deck ? { found: true, deck } : { found: false };
}

/**
 * Adds one copy. A blocked add changes nothing and says why.
 * @returns {{ collection: object, blocked?: 'total' | 'copies', card?: object }}
 */
export function addToDeck(collection, deckId, card, lookup, now) {
    const found = findDeck(collection, deckId);
    if (!found.found) return { collection };

    const result = addCard(found.deck.cards, card, lookup);
    if (result.blocked) return { collection, blocked: result.blocked, card };

    return { collection: setCards(collection, deckId, result.deck, now) };
}

/** Removes one copy, or every copy of the printing with { all: true }. Cards the index lost are untouched. */
export function removeFromDeck(collection, deckId, s, c, now, { all = false } = {}) {
    const found = findDeck(collection, deckId);
    if (!found.found) return collection;

    const cards = all ? removeAll(found.deck.cards, s, c) : removeOne(found.deck.cards, s, c);

    return setCards(collection, deckId, cards, now);
}

/** Sets a typed quantity, cut to the rules. @returns {{ collection: object, blocked?: 'total' | 'copies' }} */
export function setQuantityIn(collection, deckId, s, c, wanted, lookup, now) {
    const found = findDeck(collection, deckId);
    if (!found.found) return { collection };

    const result = setQuantity(found.deck.cards, s, c, wanted, lookup);

    return { collection: setCards(collection, deckId, result.deck, now), ...(result.blocked ? { blocked: result.blocked } : {}) };
}

/**
 * Why one more copy of this card cannot go in, without adding it: the same rule addToDeck applies, so a control
 * drawn as disabled and the message on pressing it always agree.
 * @returns {'total' | 'copies' | undefined}
 */
export function addBlocked(cards, card, lookup) {
    return addCard(cards, card, lookup).blocked;
}

/**
 * The deck's one-line status: legal, or the first rule issue with the rest kept for a disclosure.
 * @returns {{ legal: true } | { legal: false, first: string, rest: string[] }}
 */
export function deckStatus(view) {
    if (view.legal) return { legal: true };
    const [first, ...rest] = view.issues.map((issue) => issue.message);

    return { legal: false, first, rest };
}

/** What the page shows for a deck: its cards in order, the rule issues, the card count and whether it is legal. */
export function deckView(cards, lookup) {
    const issues = validateDeck(cards, lookup);
    // Every entry counts, as the add rule counts it, so the number shown and "The deck already has 60 cards" agree.
    return { sorted: sortDeck(cards, lookup), issues, total: totalOf(cards), legal: issues.length === 0 };
}
