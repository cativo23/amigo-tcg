import test from 'node:test';
import assert from 'node:assert/strict';
import { editedAgo } from './time.js';

const NOW = Date.parse('2026-12-01T12:00:00.000Z');
const ago = (ms) => new Date(NOW - ms).toISOString();
const MIN = 60_000;
const HOUR = 60 * MIN;
const DAY = 24 * HOUR;

test('under a minute reads as just now', () => {
    assert.equal(editedAgo(ago(20_000), NOW), 'just now');
});

test('minutes, hours, yesterday, days and weeks read plainly', () => {
    assert.equal(editedAgo(ago(5 * MIN), NOW), '5 minutes ago');
    assert.equal(editedAgo(ago(1 * MIN), NOW), '1 minute ago');
    assert.equal(editedAgo(ago(2 * HOUR), NOW), '2 hours ago');
    assert.equal(editedAgo(ago(1 * DAY), NOW), 'yesterday');
    assert.equal(editedAgo(ago(3 * DAY), NOW), '3 days ago');
    assert.equal(editedAgo(ago(21 * DAY), NOW), '3 weeks ago');
});

test('months and years for old decks', () => {
    assert.equal(editedAgo(ago(60 * DAY), NOW), '2 months ago');
    assert.equal(editedAgo(ago(400 * DAY), NOW), 'last year');
});

test('a date in the future or text that is not a date does not throw', () => {
    assert.equal(editedAgo(new Date(NOW + HOUR).toISOString(), NOW), 'just now');
    assert.equal(editedAgo('not a date', NOW), '');
});
