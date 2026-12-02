// Test support: loads the parity vectors in tests/Fixtures/decks, the same JSON the Pest tests run.
import { readFileSync } from 'node:fs';

const read = (file) => JSON.parse(readFileSync(new URL(`../../../tests/Fixtures/decks/${file}`, import.meta.url), 'utf8'));

export const vectors = (file) => read(file);

let golden;
export const goldenCards = () => (golden ??= read('cards.json'));

/** Vectors name their cards inline, or 'golden' for the committed Standard index. */
export const cardsOf = (input) => (input.cards === 'golden' ? goldenCards() : input.cards ?? []);

export const lookupOf = (cards) => {
    const bySetAndNumber = new Map(cards.map((card) => [`${card.s}\u0000${card.c}`, card]));

    return (s, c) => bySetAndNumber.get(`${s}\u0000${c}`);
};
