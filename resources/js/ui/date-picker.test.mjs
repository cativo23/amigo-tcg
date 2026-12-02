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

test('a date with a part missing, or a year short of four digits, is partial', () => {
    assert.equal(compose({ m: '3', d: '', y: '1995' }, today).state, 'partial');
    assert.equal(compose({ m: '', d: '9', y: '1995' }, today).state, 'partial');
    assert.equal(compose({ m: '3', d: '9', y: '95' }, today).state, 'partial');
    assert.equal(compose({ m: '3', d: '9', y: '95' }, today).value, '');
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

test('a date before 1920 or after today is out of range', () => {
    assert.deepEqual(compose({ m: '12', d: '31', y: '1919' }, today), { value: '', state: 'range' });
    assert.equal(compose({ m: '1', d: '1', y: '1920' }, today).state, 'ok');
    assert.equal(compose({ m: '12', d: '2', y: '2026' }, today).state, 'ok');
    assert.equal(compose({ m: '12', d: '3', y: '2026' }, today).state, 'range');
    assert.equal(compose({ m: '1', d: '1', y: '2027' }, today).state, 'range');
});

test('the earliest year can be set', () => {
    assert.equal(compose({ m: '1', d: '1', y: '1950' }, today, 1960).state, 'range');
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
