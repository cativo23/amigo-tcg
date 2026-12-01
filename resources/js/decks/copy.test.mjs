import test from 'node:test';
import assert from 'node:assert/strict';
import { fill } from './copy.js';

test('fills each placeholder with its value', () => {
    assert.equal(fill('Add {name}, {set} {number}', { name: 'Ultra Ball', set: 'MEG', number: '131' }), 'Add Ultra Ball, MEG 131');
});

test('a placeholder with no value stays as it is, and a value is never read as a pattern', () => {
    assert.equal(fill('Hello {who}', {}), 'Hello {who}');
    assert.equal(fill('Card {name}', { name: '$& {name} $1' }), 'Card $& {name} $1');
});

test('numbers are written as text', () => {
    assert.equal(fill('{n} of 60 cards', { n: 57 }), '57 of 60 cards');
});
