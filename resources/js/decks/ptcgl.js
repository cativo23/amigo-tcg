// Pokémon TCG Live text: import (this file) and export. The importer is held to the same vectors as the PHP
// TcgLiveParser (tests/Fixtures/decks/tcglive.json). It never throws and never drops a line: every line of the
// input comes back in `lines`, matched or with the reason it was not.
import { addCard } from './deck.js';
import { fold } from './fold.js';

export const MAX_IMPORT_CHARS = 100_000;

const MAX_RAW = 200;
const ENERGY_TYPES = { G: 'Grass', R: 'Fire', W: 'Water', L: 'Lightning', P: 'Psychic', F: 'Fighting', D: 'Darkness', M: 'Metal' };
const HEADER = /^(pokemon|trainer|energy)\s*:/;
const TOTAL = /^total cards\s*:/;
// A collector number may start with up to three letters (a gallery number such as TG25).
const CARD_LINE = /^(\d{1,3})\s+(.+?)(?:\s+([A-Z0-9:-]+)\s+([A-Za-z]{0,3}\d+[A-Za-z]*))?$/;
const GALLERY_NUMBER = /^([A-Za-z]{1,3})\d+[A-Za-z]*$/;

const empty = (error, lines = []) => (error
    ? { error, lines, deck: [], requestedTotal: 0, acceptedTotal: 0 }
    : { lines, deck: [], requestedTotal: 0, acceptedTotal: 0 });

/** Basic {D} Energy -> Basic Darkness Energy; other names pass through. */
const expandEnergy = (name) => name.replace(/\{([A-Z])\}/g, (m, type) => ENERGY_TYPES[type] ?? m);

/** The later of two printings of one name (the higher regulation mark; the later one in index order on a tie). */
const newer = (a, b) => (a.m ?? '') >= (b.m ?? '');

/**
 * @param {string} text what the game exports, or anything pasted
 * @param {object[]} cards the Standard index, in index order (the name tie-break depends on it)
 */
export function parseImport(text, cards) {
    if (typeof text !== 'string' || text.trim() === '') return empty('empty');
    if (text.length > MAX_IMPORT_CHARS) return empty('too-large');

    const bySet = new Map();
    const byName = new Map();
    for (const card of cards) {
        bySet.set(`${card.s}-${card.c}`, card);
        const best = byName.get(card.f);
        if (!best || newer(card, best)) byName.set(card.f, card);
    }
    const lookup = (s, c) => bySet.get(`${s}-${c}`);

    const lines = [];
    let deck = [];
    let sawCard = false;

    for (const rawLine of text.split(/\r\n|\r|\n/)) {
        const line = rawLine.replace(/[\t  -​ 　﻿]/g, ' ').replace(/ {2,}/g, ' ').trim();
        if (!line) continue;
        const folded = fold(line);
        if (HEADER.test(folded) || TOTAL.test(folded)) continue;

        const raw = line.length > MAX_RAW ? `${line.slice(0, MAX_RAW)}…` : line;
        const m = CARD_LINE.exec(line);
        if (!m) {
            lines.push({ raw, name: raw, requested: 0, accepted: 0, via: null, reason: 'Not a card line (expected "4 Card Name SET 123")' });
            continue;
        }
        sawCard = true;
        const requested = Number(m[1]);
        const name = expandEnergy(m[2].replace(/[‘’]/g, "'"));
        const set = m[3];
        const num = m[4];

        let card;
        let via = null;
        if (set && num) {
            card = bySet.get(`${set}-${/^\d+$/.test(num) ? num.padStart(3, '0') : num}`);
            // A gallery number ("TG25") belongs to the sub-set the index keeps under "SET:TG".
            const gallery = GALLERY_NUMBER.exec(num);
            if (!card && gallery) card = bySet.get(`${set}:${gallery[1].toUpperCase()}-${num}`);
            if (card) via = 'set';
        }
        if (!card) {
            card = byName.get(fold(name));
            if (card) via = 'name';
        }
        if (!card) {
            lines.push({ raw, name, requested, accepted: 0, via: null, reason: 'No card with this name or set and number in the Standard index' });
            continue;
        }

        let accepted = 0;
        for (let i = 0; i < requested; i++) {
            const result = addCard(deck, card, lookup);
            if (result.blocked) break;
            deck = result.deck;
            accepted++;
        }
        const out = { raw, name, requested, accepted, via, card };
        if (accepted < requested) out.reason = `File says ${requested}, saved as ${accepted} to respect the deck rules`;
        lines.push(out);
    }

    if (!sawCard) return empty('no-cards', lines);

    return {
        lines,
        deck,
        requestedTotal: lines.reduce((n, l) => n + l.requested, 0),
        acceptedTotal: lines.reduce((n, l) => n + l.accepted, 0),
    };
}

/** The one-line result of an import: "Imported X of Y cards matched". */
export const importSummary = (preview) => `Imported ${preview.acceptedTotal} of ${preview.requestedTotal} cards matched`;

/** Lines worth keeping in view after an import: unmatched ones and ones cut below the file's quantity. A name-only match shows as `via: 'name'`. */
export const importIssues = (preview) => preview.lines.filter((l) => l.via === null || l.accepted < l.requested);
