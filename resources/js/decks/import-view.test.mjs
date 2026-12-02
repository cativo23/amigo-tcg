import test from 'node:test';
import assert from 'node:assert/strict';
import { goldenCards } from './vectors.mjs';
import { parseImport } from './ptcgl.js';
import { previewRows, confirmCopy } from './import-view.js';

const copy = { via: { set: 'by set', name: 'by name only', none: 'not matched' } };
const cards = goldenCards();

test('every line of the preview becomes one row, in order, so none can be hidden', () => {
    const preview = parseImport('Pokémon: 2\n4 N\'s Zorua JTG 97\n1 Not A Card XXX 9\n3 Ultra Ball', cards);
    const rows = previewRows(preview, copy);

    assert.equal(rows.length, preview.lines.length);
    assert.deepEqual(rows.map((r) => r.kind), ['set', 'none', 'name']);
});

test('a row says how a line matched and why one did not', () => {
    const [matched, lost] = previewRows(parseImport('4 N\'s Zorua JTG 97\n1 Not A Card XXX 9', cards), copy);

    assert.equal(matched.label, 'by set');
    assert.equal(matched.qty, '4');
    assert.match(lost.label, /^not matched\. No card/);
});

test('a line cut to the legal limit shows what was saved and what the file said', () => {
    const [row] = previewRows(parseImport('9 N\'s Zorua JTG 97', cards), copy);

    assert.equal(row.qty, '4 of 9');
    assert.match(row.label, /^by set\. File says 9, saved as 4/);
    assert.equal(row.state, 'capped');
});

test('a name-only match is flagged with its own state', () => {
    const [row] = previewRows(parseImport('3 Ultra Ball', cards), copy);

    assert.equal(row.state, 'name');
});

test('text with no card line gives no rows to create a deck from', () => {
    assert.deepEqual(previewRows(parseImport('', cards), copy), []);
});

const confirm = {
    nothing: 'Nothing matched.',
    button: { create: 'Create deck', replace: 'Replace deck' },
    replaces: { one: 'Replaces the {n} card in this deck.', other: 'Replaces the {n} cards in this deck.' },
};

test('creating a deck keeps the plain summary and the Create button', () => {
    const preview = parseImport('4 N\'s Zorua JTG 97', cards);

    assert.deepEqual(confirmCopy(preview, { mode: 'create', deckCards: 0 }, confirm), {
        summary: 'Imported 4 of 4 cards matched',
        button: 'Create deck',
    });
});

test('replacing a deck with cards says how many cards it replaces', () => {
    const preview = parseImport('4 N\'s Zorua JTG 97', cards);

    assert.deepEqual(confirmCopy(preview, { mode: 'replace', deckCards: 57 }, confirm), {
        summary: 'Imported 4 of 4 cards matched. Replaces the 57 cards in this deck.',
        button: 'Replace deck',
    });
    assert.equal(confirmCopy(preview, { mode: 'replace', deckCards: 1 }, confirm).summary, 'Imported 4 of 4 cards matched. Replaces the 1 card in this deck.');
});

test('replacing an empty deck says nothing about replaced cards', () => {
    const preview = parseImport('4 N\'s Zorua JTG 97', cards);

    assert.deepEqual(confirmCopy(preview, { mode: 'replace', deckCards: 0 }, confirm), {
        summary: 'Imported 4 of 4 cards matched',
        button: 'Replace deck',
    });
});

test('a preview where nothing matched says so, whatever the mode', () => {
    const preview = parseImport('1 Not A Card XXX 9', cards);

    assert.equal(confirmCopy(preview, { mode: 'replace', deckCards: 12 }, confirm).summary, 'Nothing matched.');
    assert.equal(confirmCopy(preview, { mode: 'create', deckCards: 0 }, confirm).summary, 'Nothing matched.');
});
