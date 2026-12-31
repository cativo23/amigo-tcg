import test from 'node:test';
import assert from 'node:assert/strict';
import { localDate, saleTotal } from './sale-form.js';

test('today is the local calendar date, not the UTC one', () => {
    process.env.TZ = 'America/El_Salvador';

    // 20:00 on the 31st in El Salvador is already January 1st in UTC.
    assert.equal(localDate(0, new Date('2027-01-01T02:00:00Z')), '2026-12-31');
});

test('yesterday crosses a month', () => {
    assert.equal(localDate(-1, new Date(2026, 2, 1, 9)), '2026-02-28');
});

test('the total is price times copies, or empty without a price', () => {
    assert.equal(saleTotal('4.50', 3), '$13.50');
    assert.equal(saleTotal('', 3), '');
    assert.equal(saleTotal('abc', 1), '');
});
