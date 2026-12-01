import { fold } from './fold.js';

/** Substring search over folded names; names that start with the query come first. Empty query: nothing. */
export function searchCards(cards, query, limit = 24) {
    const q = fold(query);
    if (!q) return [];

    const starts = [];
    const contains = [];
    for (const card of cards) {
        const at = card.f.indexOf(q);
        if (at === 0) starts.push(card);
        else if (at > 0) contains.push(card);
        if (starts.length >= limit) break;
    }

    return [...starts, ...contains].slice(0, limit);
}
