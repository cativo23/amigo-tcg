import { addBlocked } from './editor-state.js';

// Stepping through the cards the zoom dialog was opened from, with no DOM: where a step lands, and whether there is
// a card before and after it (the page hides the previous and next controls at the ends).

/** @returns {{ index: number, hasPrev: boolean, hasNext: boolean }} */
export function zoomStep(length, index, delta) {
    const last = Math.max(length - 1, 0);
    const at = Math.min(Math.max(index + delta, 0), last);

    return { index: at, hasPrev: at > 0, hasNext: at < length - 1 };
}

/**
 * The copies control for the zoomed card, from the deck alone: the copies of this printing, whether remove has one
 * to take (at none it does nothing, rather than saving an unchanged deck), and why add is blocked, if it is.
 *
 * @returns {{ count: number, canRemove: boolean, blocked: 'copies' | 'total' | undefined }}
 */
export function zoomControls(cards, card, lookup) {
    const count = cards.find((e) => e.s === card.s && e.c === card.c)?.q ?? 0;

    return { count, canRemove: count > 0, blocked: addBlocked(cards, card, lookup) };
}
