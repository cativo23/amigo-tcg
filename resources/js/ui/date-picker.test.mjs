import test from 'node:test';
import assert from 'node:assert/strict';
import { advance, compose, split } from './date-picker.js';

const today = { y: 2026, m: 12, d: 2 };

test('choosing a month moves on, unless the month is being stepped with the keyboard', () => {
    assert.equal(advance('m', '3'), true);
    assert.equal(advance('m', ''), false);
    assert.equal(advance('m', '3', { keyboard: true }), false);
});

test('the day moves on at two digits, or at one digit that cannot start a two-digit day', () => {
    assert.equal(advance('d', '0'), false);
    assert.equal(advance('d', '1'), false);
    assert.equal(advance('d', '2'), false);
    assert.equal(advance('d', '3'), false);
    assert.equal(advance('d', '4'), true);
    assert.equal(advance('d', '9'), true);
    assert.equal(advance('d', '09'), true);
    assert.equal(advance('d', '31'), true);
    assert.equal(advance('d', ''), false);
});

test('the year moves on at four digits', () => {
    assert.equal(advance('y', '199'), false);
    assert.equal(advance('y', '1995'), true);
});

test('nothing typed is empty, and so is never a value', () => {
    assert.deepEqual(compose({ m: '', d: '', y: '' }, today), { value: '', state: 'empty' });
});

test('a date with a part missing is partial', () => {
    assert.equal(compose({ m: '3', d: '', y: '1995' }, today).state, 'partial');
    assert.equal(compose({ m: '', d: '9', y: '1995' }, today).state, 'partial');
    assert.equal(compose({ m: '3', d: '9', y: '' }, today).state, 'partial');
    assert.equal(compose({ m: '', d: '', y: '95' }, today).state, 'partial');
});

test('a month and day with a year short of four digits ask for the full year, and are never a value', () => {
    assert.deepEqual(compose({ m: '3', d: '9', y: '1' }, today), { value: '', state: 'year' });
    assert.deepEqual(compose({ m: '3', d: '9', y: '95' }, today), { value: '', state: 'year' });
    assert.deepEqual(compose({ m: '3', d: '9', y: '199' }, today), { value: '', state: 'year' });
});

test('a whole date is kept as MM/DD/YY', () => {
    assert.deepEqual(compose({ m: '3', d: '9', y: '1995' }, today), { value: '03/09/95', state: 'ok' });
    assert.deepEqual(compose({ m: '12', d: '31', y: '2001' }, today), { value: '12/31/01', state: 'ok' });
});

test('a day that month does not have is invalid', () => {
    assert.deepEqual(compose({ m: '2', d: '30', y: '1995' }, today), { value: '', state: 'invalid' });
    assert.equal(compose({ m: '2', d: '29', y: '1995' }, today).state, 'invalid');
    assert.equal(compose({ m: '2', d: '29', y: '2000' }, today).state, 'ok');
    assert.equal(compose({ m: '4', d: '31', y: '1995' }, today).state, 'invalid');
    assert.equal(compose({ m: '4', d: '0', y: '1995' }, today).state, 'invalid');
});

test('by default a date is in range from 99 years before this year up to today', () => {
    assert.deepEqual(compose({ m: '12', d: '31', y: '1926' }, today), { value: '', state: 'range' });
    assert.equal(compose({ m: '1', d: '1', y: '1927' }, today).state, 'ok');
    assert.equal(compose({ m: '12', d: '2', y: '2026' }, today).state, 'ok');
    assert.equal(compose({ m: '12', d: '3', y: '2026' }, today).state, 'range');
    assert.equal(compose({ m: '1', d: '1', y: '2027' }, today).state, 'range');
});

test('the earliest year can be set, and is itself in range', () => {
    assert.equal(compose({ m: '12', d: '31', y: '1959' }, today, 1960).state, 'range');
    assert.equal(compose({ m: '1', d: '1', y: '1960' }, today, 1960).state, 'ok');
});

test('every date in the default range reads back as the same date from its two-digit year', () => {
    for (const y of ['1927', '1999', '2000', '2026']) {
        const kept = compose({ m: '1', d: '1', y }, today).value;
        assert.deepEqual(split(kept, today.y), { m: '1', d: '01', y }, y);
    }
});

test('a stored MM/DD/YY fills the three boxes, with the same two-digit year rule as before', () => {
    assert.deepEqual(split('03/09/95', 2026), { m: '3', d: '09', y: '1995' });
    assert.deepEqual(split('12/31/01', 2026), { m: '12', d: '31', y: '2001' });
    assert.deepEqual(split('06/15/26', 2026), { m: '6', d: '15', y: '2026' });
    assert.deepEqual(split('06/15/27', 2026), { m: '6', d: '15', y: '1927' });
});

test('an empty or unreadable stored value leaves the boxes empty', () => {
    const none = { m: '', d: '', y: '' };
    assert.deepEqual(split('', 2026), none);
    assert.deepEqual(split('3/9/95', 2026), none);
    assert.deepEqual(split('02/30/95', 2026), none);
    assert.deepEqual(split(undefined, 2026), none);
});
