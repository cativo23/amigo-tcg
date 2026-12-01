// The deck order shown on screen and printed: Pokémon first with each evolution line kept together
// (basic first, lines by total copies), then Trainers, then Energy, then entries the index no longer
// has. Names compare with the en-US ICU collation pinned here, the same one the PHP rules use, so a
// deck is listed the same way on both sides whatever the browser's own locale is.

const collator = new Intl.Collator('en-US');

/** Compares two strings with the pinned collation. */
export const compareNames = (a, b) => collator.compare(a, b);

/** Copies per card name across every printing: the rules count by name, so the order does too. */
function nameTotals(items) {
    const totals = new Map();
    for (const i of items) totals.set(i.card.n, (totals.get(i.card.n) ?? 0) + i.entry.q);

    return totals;
}

/** Name total first (so printings of one name stay together), then the printing's own quantity. */
const byQuantityThenName = (totals) => (a, b) =>
    (totals.get(b.card.n) ?? 0) - (totals.get(a.card.n) ?? 0)
    || compareNames(a.card.n, b.card.n)
    || b.entry.q - a.entry.q
    || compareNames(a.card.s, b.card.s)
    || compareNames(a.card.c, b.card.c);

/** Pokémon: evolution lines kept together (basic first), lines ordered by total copies. */
function sortPokemon(items) {
    const present = new Set(items.map((i) => i.card.n));
    const firstOf = (name) => items.find((i) => i.card.n === name)?.card;

    const rootOf = (name, seen = new Set()) => {
        const card = firstOf(name);
        if (!card?.p || !present.has(card.p) || seen.has(card.p)) return name;
        seen.add(name);

        return rootOf(card.p, seen);
    };

    const depthOf = (name) => {
        let depth = 0;
        let current = name;
        const seen = new Set();
        while (!seen.has(current)) {
            seen.add(current);
            const parent = firstOf(current)?.p;
            if (!parent || !present.has(parent)) break;
            depth++;
            current = parent;
        }

        return depth;
    };

    const lines = new Map();
    for (const item of items) {
        const root = rootOf(item.card.n);
        lines.set(root, [...(lines.get(root) ?? []), item]);
    }

    const byName = byQuantityThenName(nameTotals(items));
    const total = (line) => line.reduce((n, i) => n + i.entry.q, 0);

    return [...lines.entries()]
        .sort(([ra, la], [rb, lb]) => total(lb) - total(la) || compareNames(ra, rb))
        .flatMap(([, line]) => line.sort((a, b) => depthOf(a.card.n) - depthOf(b.card.n) || byName(a, b)).map((i) => i.entry));
}

/**
 * @param {{ s: string, c: string, q: number }[]} deck
 * @returns {{ pokemon: object[], trainer: object[], energy: object[], unavailable: object[] }}
 */
export function sortDeck(deck, lookup) {
    const out = { pokemon: [], trainer: [], energy: [], unavailable: [] };
    const groups = { P: [], T: [], E: [] };
    for (const entry of deck) {
        const card = lookup(entry.s, entry.c);
        if (card) groups[card.k].push({ entry, card });
        else out.unavailable.push(entry);
    }

    out.pokemon = sortPokemon(groups.P);
    out.trainer = groups.T.sort(byQuantityThenName(nameTotals(groups.T))).map((i) => i.entry);
    out.energy = groups.E.sort(byQuantityThenName(nameTotals(groups.E))).map((i) => i.entry);

    return out;
}
