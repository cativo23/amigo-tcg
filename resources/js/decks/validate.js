import { MAX_COPIES, MAX_DECK } from './deck.js';

const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;

/**
 * Checks a deck against the Standard deck-building rules; an empty result means the deck is legal.
 * @returns {{ code: string, severity: string, message: string, names?: string[] }[]}
 */
export function validateDeck(deck, lookup) {
    const issues = [];
    const missing = deck.filter((e) => !lookup(e.s, e.c));
    if (missing.length) {
        issues.push({
            code: 'unavailable',
            severity: 'error',
            message: `${plural(missing.length, 'card')} no longer in the card list: ${missing.map((e) => `${e.s}-${e.c}`).join(', ')}. Remove or replace.`,
        });
    }

    const known = deck.flatMap((e) => {
        const card = lookup(e.s, e.c);

        return card ? [{ card, q: e.q }] : [];
    });

    const total = known.reduce((n, x) => n + x.q, 0);
    if (total < MAX_DECK) {
        issues.push({ code: 'size', severity: 'error', message: `Add ${plural(MAX_DECK - total, 'more card')} (${total} of ${MAX_DECK}).` });
    } else if (total > MAX_DECK) {
        issues.push({ code: 'size', severity: 'error', message: `Remove ${plural(total - MAX_DECK, 'card')} (${total} of ${MAX_DECK}).` });
    }

    const byName = new Map();
    for (const { card, q } of known) if (!card.e) byName.set(card.n, (byName.get(card.n) ?? 0) + q);
    const over = [...byName].filter(([, n]) => n > MAX_COPIES).map(([name]) => name);
    if (over.length) {
        issues.push({ code: 'copies', severity: 'error', message: `More than ${MAX_COPIES} copies of: ${over.join(', ')}.`, names: over });
    }

    if (!known.some(({ card }) => card.b)) {
        issues.push({ code: 'no-basic', severity: 'error', message: 'Add at least 1 Basic Pokémon.' });
    }
    if (known.filter(({ card }) => card.a).reduce((n, x) => n + x.q, 0) > 1) {
        issues.push({ code: 'ace-spec', severity: 'error', message: 'Only 1 ACE SPEC card is allowed in a deck.' });
    }
    if (known.filter(({ card }) => card.r).reduce((n, x) => n + x.q, 0) > 1) {
        issues.push({ code: 'radiant', severity: 'error', message: 'Only 1 Radiant Pokémon is allowed in a deck.' });
    }
    const prismOver = [...new Set(known.filter(({ card, q }) => card.x && (byName.get(card.n) ?? 0) > 1 && q > 0).map(({ card }) => card.n))];
    if (prismOver.length) {
        issues.push({ code: 'prism', severity: 'error', message: `Only 1 copy of each Prism Star card: ${prismOver.join(', ')}.`, names: prismOver });
    }

    return issues;
}
