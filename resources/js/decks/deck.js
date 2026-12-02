// Deck-editing rules. A deck is a list of { s: set code, c: collector number, q: quantity };
// a card is an index entry (short keys). Pure: no storage, no DOM.

export const MAX_DECK = 60;
export const MAX_COPIES = 4;

export function totalOf(deck) {
    return deck.reduce((n, e) => n + e.q, 0);
}

/** Copies of a card name across every printing in the deck. */
function copiesOf(deck, name, lookup) {
    return deck.reduce((n, e) => (lookup(e.s, e.c)?.n === name ? n + e.q : n), 0);
}

const same = (e, s, c) => e.s === s && e.c === c;

/** @returns {{ deck: object[], blocked?: 'total' | 'copies' }} */
export function addCard(deck, card, lookup) {
    if (totalOf(deck) >= MAX_DECK) return { deck, blocked: 'total' };
    if (!card.e && copiesOf(deck, card.n, lookup) >= MAX_COPIES) return { deck, blocked: 'copies' };

    const found = deck.some((e) => same(e, card.s, card.c));

    return {
        deck: found
            ? deck.map((e) => (same(e, card.s, card.c) ? { ...e, q: e.q + 1 } : e))
            : [...deck, { s: card.s, c: card.c, q: 1 }],
    };
}

export function removeOne(deck, s, c) {
    return deck.flatMap((e) => (same(e, s, c) ? (e.q > 1 ? [{ ...e, q: e.q - 1 }] : []) : [e]));
}

export function removeAll(deck, s, c) {
    return deck.filter((e) => !same(e, s, c));
}

/** Merges entries of the same printing, caps each quantity at MAX_DECK and drops anything below 1. */
export function normalizeDeck(deck) {
    const merged = new Map();
    for (const e of deck) {
        const key = `${e.s}\u0000${e.c}`;
        const found = merged.get(key);
        if (found) found.q += e.q;
        else merged.set(key, { s: e.s, c: e.c, q: e.q });
    }

    return [...merged.values()].map((e) => ({ ...e, q: Math.min(e.q, MAX_DECK) })).filter((e) => e.q >= 1);
}

/** Never throws: anything unreadable becomes an empty deck, and malformed entries are dropped. */
export function restoreDeck(raw) {
    if (!raw) return [];
    try {
        const parsed = JSON.parse(raw);
        if (!Array.isArray(parsed)) return [];

        return normalizeDeck(
            parsed
                .filter((e) => !!e && typeof e.s === 'string' && typeof e.c === 'string' && Number.isInteger(e.q) && e.q >= 1)
                .map((e) => ({ s: e.s, c: e.c, q: e.q })),
        );
    } catch {
        return [];
    }
}

/** True when one more copy of this card could be added right now. */
export const canAddCard = (deck, card, lookup) => !addCard(deck, card, lookup).blocked;

/** Sets a printing's quantity directly (typed by hand), cut down to what the rules allow. */
export function setQuantity(deck, s, c, wanted, lookup) {
    const current = deck.find((e) => same(e, s, c));
    const card = lookup(s, c);
    if (!current || !card || !Number.isFinite(wanted)) return { deck };

    let q = Math.floor(wanted);
    if (q <= 0) return { deck: removeAll(deck, s, c) };

    let blocked;
    if (!card.e) {
        const others = deck.reduce((n, e) => (!same(e, s, c) && lookup(e.s, e.c)?.n === card.n ? n + e.q : n), 0);
        if (q > MAX_COPIES - others) {
            q = Math.max(MAX_COPIES - others, 0);
            blocked = 'copies';
        }
    }

    const room = MAX_DECK - (totalOf(deck) - current.q);
    if (q > room) {
        q = Math.max(room, 0);
        blocked = 'total';
    }

    const next = q <= 0 ? removeAll(deck, s, c) : deck.map((e) => (same(e, s, c) ? { ...e, q } : e));

    return blocked ? { deck: next, blocked } : { deck: next };
}
