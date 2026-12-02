// The print sheet's logic, with no DOM and no wording: the page turns codes into the approved copy.
// The sheet lists the deck in the editor's order; entries the card list no longer has are not printed.
import { MAX_DECK } from './deck.js';
import { sortDeck, compareNames } from './order.js';
import { load } from './store.js';
import { readCache } from './account-store.js';
import { findDeck } from './editor-state.js';

const sum = (rows) => rows.reduce((n, r) => n + r.q, 0);

/** Printings of one name print as one row (the rules count copies by name), most copies first. */
function mergeByName(rows) {
    const byName = new Map();
    for (const row of rows) {
        const seen = byName.get(row.name);
        byName.set(row.name, seen ? { ...seen, q: seen.q + row.q } : row);
    }

    return [...byName.values()].sort((a, b) => b.q - a.q || compareNames(a.name, b.name));
}

/**
 * @param {{ s: string, c: string, q: number }[]} deck
 * @returns {{ pokemon: object[], trainer: object[], energy: object[], totals: { pokemon: number, trainer: number, energy: number, all: number } }}
 */
export function buildPrintModel(deck, lookup) {
    const sorted = sortDeck(deck, lookup);
    const pokemon = sorted.pokemon.map((e) => {
        const card = lookup(e.s, e.c);

        return { q: e.q, name: card.n, set: card.s, num: card.c, ...(card.m ? { mark: card.m } : {}) };
    });
    const nameOnly = (e) => ({ q: e.q, name: lookup(e.s, e.c).n });
    const trainer = mergeByName(sorted.trainer.map(nameOnly));
    const energy = mergeByName(sorted.energy.map(nameOnly));

    return {
        pokemon,
        trainer,
        energy,
        totals: { pokemon: sum(pokemon), trainer: sum(trainer), energy: sum(energy), all: sum(pokemon) + sum(trainer) + sum(energy) },
    };
}

/** Printing needs exactly 60 cards; other rule problems only warn. */
export function printReadiness(total) {
    if (total === MAX_DECK) return { ok: true };

    return total < MAX_DECK ? { ok: false, code: 'add', n: MAX_DECK - total } : { ok: false, code: 'remove', n: total - MAX_DECK };
}

/**
 * What the Print button says, given where the card list is ('idle' | 'loading' | 'failed' | 'ready') and the
 * printed total: a failed list is its own state, so the page never shows "loading" beside the retry notice.
 */
export function printState(indexState, total) {
    if (indexState === 'ready') return printReadiness(total);

    return { ok: false, code: indexState === 'failed' ? 'failed' : 'loading' };
}

/**
 * Finds the deck where the editor keeps it: this browser's own decks when signed out, the account's cache
 * (queued edits included) when signed in. Read only: the print page never writes a deck, the cache or the queue.
 * @returns {{ found: false } | { found: true, deck: object }}
 */
export function printDeckFor(storage, user, id) {
    const collection = user ? readCache(storage, user).collection : load(storage).collection;

    return findDeck(collection, id);
}
