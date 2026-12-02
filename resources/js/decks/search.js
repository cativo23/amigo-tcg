import { fold } from './fold.js';

/** Search results are drawn this many at a time; the rest come in as the list is scrolled to its end. */
export const BATCH = 24;

/**
 * Substring search over folded names, every match; names that start with the query come first.
 * A kind ('P', 'T' or 'E') keeps only that kind; with an empty query it lists the whole kind in index order.
 * An empty query and no kind: nothing.
 */
export function searchCards(cards, query, { kind = '' } = {}) {
    const q = fold(query);
    if (!q && !kind) return [];
    if (!q) return cards.filter((card) => card.k === kind);

    const starts = [];
    const contains = [];
    for (const card of cards) {
        if (kind && card.k !== kind) continue;
        const at = card.f.indexOf(q);
        if (at === 0) starts.push(card);
        else if (at > 0) contains.push(card);
    }

    return [...starts, ...contains];
}

/**
 * How many matches a redraw should draw again: the depth already scrolled to for the same query and kind (the
 * index arrived again, another tab changed the decks), the first batch for anything new.
 */
export function keptDepth(drawn, next, shown) {
    return drawn && drawn.query === next.query && drawn.kind === next.kind ? shown : 0;
}

/** The next batch after the `shown` matches already drawn, and how many are left after it. */
export function nextBatch(found, shown, size = BATCH) {
    const items = found.slice(shown, shown + size);

    return { items, left: Math.max(0, found.length - shown - items.length) };
}
