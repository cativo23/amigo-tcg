import { fold } from './fold.js';

/** Search results are drawn this many at a time; the rest come in as the list is scrolled to its end. */
export const BATCH = 24;

/** Substring search over folded names, every match; names that start with the query come first. Empty query: nothing. */
export function searchCards(cards, query) {
    const q = fold(query);
    if (!q) return [];

    const starts = [];
    const contains = [];
    for (const card of cards) {
        const at = card.f.indexOf(q);
        if (at === 0) starts.push(card);
        else if (at > 0) contains.push(card);
    }

    return [...starts, ...contains];
}

/** The next batch after the `shown` matches already drawn, and how many are left after it. */
export function nextBatch(found, shown, size = BATCH) {
    const items = found.slice(shown, shown + size);

    return { items, left: Math.max(0, found.length - shown - items.length) };
}
