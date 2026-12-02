import test from 'node:test';
import assert from 'node:assert/strict';
import { zoomStep } from './zoom.js';

test('stepping forward and back moves one card and says what lies on either side', () => {
    assert.deepStrictEqual(zoomStep(5, 2, 1), { index: 3, hasPrev: true, hasNext: true });
    assert.deepStrictEqual(zoomStep(5, 2, -1), { index: 1, hasPrev: true, hasNext: true });
});

test('a step past either end stays on the end card', () => {
    assert.deepStrictEqual(zoomStep(5, 4, 1), { index: 4, hasPrev: true, hasNext: false });
    assert.deepStrictEqual(zoomStep(5, 0, -1), { index: 0, hasPrev: false, hasNext: true });
});

test('no step reports where the card stands', () => {
    assert.deepStrictEqual(zoomStep(5, 0, 0), { index: 0, hasPrev: false, hasNext: true });
    assert.deepStrictEqual(zoomStep(5, 4, 0), { index: 4, hasPrev: true, hasNext: false });
});

test('a list of one card has nowhere to go', () => {
    assert.deepStrictEqual(zoomStep(1, 0, 1), { index: 0, hasPrev: false, hasNext: false });
});

test('an index outside the list is brought back inside it', () => {
    assert.deepStrictEqual(zoomStep(3, 7, 0), { index: 2, hasPrev: true, hasNext: false });
    assert.deepStrictEqual(zoomStep(3, -4, 0), { index: 0, hasPrev: false, hasNext: true });
});

test('an empty list stays at 0 with nothing on either side', () => {
    assert.deepStrictEqual(zoomStep(0, 0, 1), { index: 0, hasPrev: false, hasNext: false });
});
