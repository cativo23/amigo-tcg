import test from 'node:test';
import assert from 'node:assert/strict';
import { vectors } from './vectors.mjs';

// The vectors are shared with the Pest tests. These floors catch a truncated file or a vector that
// lost its answer, which would otherwise let the rules pass by running fewer cases.
const FLOORS = { 'fold.json': 16, 'deck.json': 31, 'validate.json': 17, 'order.json': 74 };

for (const [file, floor] of Object.entries(FLOORS)) {
    test(`parity: ${file} still holds at least ${floor} vectors, each named, sourced and answered`, () => {
        const list = vectors(file);
        assert.ok(list.length >= floor, `${file} has ${list.length} vectors, expected at least ${floor}`);

        const names = list.map((v) => v.name);
        assert.equal(new Set(names).size, names.length, `${file} has a duplicate vector name`);
        for (const v of list) {
            assert.ok(v.source, `${file}: "${v.name}" names no source`);
            assert.notEqual(v.expected, undefined, `${file}: "${v.name}" has no expected answer`);
        }
    });
}
