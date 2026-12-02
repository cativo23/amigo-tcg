import test from 'node:test';
import assert from 'node:assert/strict';
import { fold } from './fold.js';
import { vectors } from './vectors.mjs';

for (const { name, input, expected } of vectors('fold.json')) {
    test(`fold: ${name}`, () => {
        assert.equal(fold(input), expected);
    });
}
