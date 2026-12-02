import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { vectors, cardsOf, goldenCards } from './vectors.mjs';
import { parseImport, importSummary, importIssues } from './ptcgl.js';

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
