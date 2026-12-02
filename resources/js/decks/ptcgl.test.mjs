import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { vectors, cardsOf, goldenCards } from './vectors.mjs';
import { parseImport, importSummary, importIssues, exportText } from './ptcgl.js';
import { lookupOf } from './vectors.mjs';

const plain = (value) => JSON.parse(JSON.stringify(value));
const native = readFileSync(new URL('../../../tests/Fixtures/decks/native-ptcgl-2026-12-01.txt', import.meta.url), 'utf8');

// The same vectors the PHP importer runs, so the two cannot drift apart.
for (const vector of vectors('tcglive.json')) {
    test(`tcglive vector: ${vector.name}`, () => {
        const { input, expected } = vector;
        const text = input.repeat ? input.repeat.unit.repeat(input.repeat.count) : input.text;

        assert.deepStrictEqual(plain(parseImport(text, cardsOf(input))), plain(expected));
    });
}

test('the fresh native export reports all 25 lines and matches 60 of 60 cards by set', () => {
    const preview = parseImport(native, goldenCards());

    assert.equal(preview.lines.length, 25);
    assert.ok(preview.lines.every((line) => line.via === 'set'));
    assert.equal(preview.requestedTotal, 60);
    assert.equal(preview.acceptedTotal, 60);
    assert.equal(importSummary(preview), 'Imported 60 of 60 cards matched');
    assert.deepEqual(importIssues(preview), []);
});

test('a card the export repeats on two lines becomes one deck entry with the summed quantity', () => {
    const preview = parseImport(native, goldenCards());
    const gwynn = preview.deck.filter((e) => e.s === 'PBL' && e.c === '078');
    const energy = preview.deck.filter((e) => e.s === 'POR' && e.c === '088');

    assert.deepEqual(gwynn, [{ s: 'PBL', c: '078', q: 4 }]);
    assert.deepEqual(energy, [{ s: 'POR', c: '088', q: 4 }]);
    assert.equal(preview.deck.length, 23);
});

test('the hand-typed list without set codes is matched by name and every line is flagged', () => {
    const vector = vectors('tcglive.json').find((v) => v.name.startsWith('the hand-typed list without set codes'));
    const preview = parseImport(vector.input.text, goldenCards());

    assert.ok(preview.lines.length > 0);
    assert.ok(preview.lines.every((line) => line.via === 'name'));
});

test('a line that no card matches is kept in the preview with its reason and is listed as an issue', () => {
    const preview = parseImport('4 Zorua JTG 97\n1 Not A Real Card XXX 9', goldenCards());
    const lost = preview.lines.find((line) => line.via === null);

    assert.match(lost.reason, /No card/);
    assert.deepEqual(importIssues(preview).map((line) => line.raw), ['1 Not A Real Card XXX 9']);
});

// ---- export

const golden = goldenCards();
const lookup = lookupOf(golden);
const linesOf = (text) => text.split('\n');
const normalized = (deck) => [...deck].sort((a, b) => `${a.s}${a.c}`.localeCompare(`${b.s}${b.c}`)).map((e) => `${e.s} ${e.c} ${e.q}`);

test('the native export counts lines in its section headers and cards in its footer (the convention to copy)', () => {
    const rows = linesOf(native);
    const sections = {};
    let current;
    for (const row of rows) {
        const header = /^(Pok.mon|Trainer|Energy): (\d+)$/.exec(row);
        if (header) { current = header[1]; sections[current] = { said: Number(header[2]), lines: 0, cards: 0 }; continue; }
        const card = /^(\d+) /.exec(row);
        if (card && current) { sections[current].lines++; sections[current].cards += Number(card[1]); }
    }

    for (const section of Object.values(sections)) assert.equal(section.said, section.lines);
    assert.ok(Object.values(sections).some((section) => section.said !== section.cards));
    assert.match(native.trimEnd(), /Total Cards: 60$/);
});

test('export writes line-count headers and a card-count footer', () => {
    const { deck } = parseImport(native, golden);
    const { text, omitted } = exportText(deck, lookup);
    const rows = linesOf(text);

    assert.deepEqual(omitted, []);
    assert.ok(rows.includes('Pokémon: 11'));
    assert.ok(rows.includes('Trainer: 9'), 'the two Gwynn lines became one');
    assert.ok(rows.includes('Energy: 3'), 'the two Telepathic lines became one');
    assert.equal(rows.at(-1), 'Total Cards: 60');
});

test('export writes the game spelling: unpadded numbers and braces in energy names', () => {
    const { deck } = parseImport(native, golden);
    const rows = linesOf(exportText(deck, lookup).text);

    assert.ok(rows.includes('4 Poltchageist PBL 5'));
    assert.ok(rows.includes('3 Poké Pad POR 81'));
    assert.ok(rows.includes('4 Telepathic {P} Energy POR 88'));
    assert.ok(rows.includes('2 Basic {P} Energy MEE 13'));
    assert.ok(rows.includes('1 Legacy Energy TWM 167'));
});

test('export then import gives the same deck for the native export, the other fixtures and a gallery card', () => {
    const decks = [parseImport(native, golden).deck];
    for (const vector of vectors('tcglive.json')) {
        const text = vector.input.repeat ? '' : vector.input.text;
        if (text) decks.push(parseImport(text, cardsOf(vector.input)).deck);
    }
    decks.push([{ s: 'LOR:TG', c: 'TG25', q: 1 }, { s: 'SVP', c: '109', q: 2 }]);

    for (const deck of decks) {
        const { text } = exportText(deck, lookup);
        const again = text ? parseImport(text, golden).deck : [];
        const known = deck.filter((e) => lookup(e.s, e.c));

        assert.deepEqual(normalized(again), normalized(known));
    }
});

test('a card the index no longer has is left out of the text and returned in omitted, never dropped silently', () => {
    const { text, omitted } = exportText([{ s: 'JTG', c: '097', q: 4 }, { s: 'ZZZ', c: '001', q: 2 }], lookup);

    assert.deepEqual(omitted, [{ s: 'ZZZ', c: '001', q: 2 }]);
    assert.ok(!text.includes('ZZZ'));
    assert.match(text, /Total Cards: 4$/);
});

test('every exported card line starts with its quantity, so no deck text can read as a spreadsheet formula', () => {
    const { text } = exportText(parseImport(native, golden).deck, lookup);

    for (const row of linesOf(text)) {
        if (row === '' || /^(Pok.mon|Trainer|Energy|Total Cards): /.test(row)) continue;
        assert.match(row, /^\d+ /);
    }
});

test('an empty deck exports an empty text', () => {
    assert.deepEqual(exportText([], lookup), { text: '', omitted: [] });
});
