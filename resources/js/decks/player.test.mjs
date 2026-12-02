import test from 'node:test';
import assert from 'node:assert/strict';
import { PLAYER_KEY, emptyPlayer, loadPlayer, savePlayer, clearPlayer, parseBirthdate, isValidBirthdate } from './player.js';

function memoryStorage(initial = {}) {
    const data = { ...initial };

    return {
        data,
        getItem: (k) => (k in data ? data[k] : null),
        setItem: (k, v) => { data[k] = String(v); },
        removeItem: (k) => { delete data[k]; },
    };
}

const filled = { name: 'Ash K.', id: '1234567', birthdate: '05/22/97', division: 'Masters', comment: 'Table 4' };

test('player: the key lives under the deck pages\' namespace but outside the account caches logout clears', () => {
    assert.equal(PLAYER_KEY, 'amigo-tcg-decks:player');
});

test('player: nothing stored reads as five empty fields', () => {
    assert.deepStrictEqual(loadPlayer(memoryStorage()), { name: '', id: '', birthdate: '', division: '', comment: '' });
    assert.deepStrictEqual(emptyPlayer(), loadPlayer(memoryStorage()));
});

test('player: saved details come back as saved', () => {
    const storage = memoryStorage();
    savePlayer(storage, filled);

    assert.deepStrictEqual(loadPlayer(storage), filled);
});

test('player: unreadable or wrongly shaped stored text reads as empty, never as an error', () => {
    for (const raw of ['{oops', 'null', '"text"', '[1,2]', '42']) {
        assert.deepStrictEqual(loadPlayer(memoryStorage({ [PLAYER_KEY]: raw })), emptyPlayer(), raw);
    }
});

test('player: a field that is not a string reads as empty, and unknown keys are ignored', () => {
    const raw = JSON.stringify({ name: 42, id: '99', birthdate: null, comment: ['x'], extra: '<script>' });

    assert.deepStrictEqual(loadPlayer(memoryStorage({ [PLAYER_KEY]: raw })), { name: '', id: '99', birthdate: '', division: '', comment: '' });
});

test('player: a division other than Juniors, Seniors or Masters reads as none', () => {
    const raw = JSON.stringify({ division: 'Professors' });

    assert.equal(loadPlayer(memoryStorage({ [PLAYER_KEY]: raw })).division, '');
});

test('player: a stored field longer than its limit is cut to the limit', () => {
    const raw = JSON.stringify({ name: 'n'.repeat(80), id: '1'.repeat(20), birthdate: '01/01/990000', comment: 'c'.repeat(300) });
    const player = loadPlayer(memoryStorage({ [PLAYER_KEY]: raw }));

    assert.deepStrictEqual([player.name.length, player.id.length, player.birthdate.length, player.comment.length], [60, 12, 8, 200]);
});

test('player: saving all-empty details removes the key instead of storing blanks', () => {
    const storage = memoryStorage({ [PLAYER_KEY]: JSON.stringify(filled) });
    savePlayer(storage, emptyPlayer());

    assert.equal(PLAYER_KEY in storage.data, false);
});

test('player: saving stores the five fields and nothing else', () => {
    const storage = memoryStorage();
    savePlayer(storage, { ...filled, extra: 'no' });

    assert.deepStrictEqual(Object.keys(JSON.parse(storage.data[PLAYER_KEY])).sort(), ['birthdate', 'comment', 'division', 'id', 'name']);
});

test('player: clear removes the key', () => {
    const storage = memoryStorage({ [PLAYER_KEY]: JSON.stringify(filled) });
    clearPlayer(storage);

    assert.equal(PLAYER_KEY in storage.data, false);
});

test('player: blocked or missing storage never throws', () => {
    const refusing = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); }, removeItem() { throw new Error('denied'); } };

    assert.deepStrictEqual(loadPlayer(refusing), emptyPlayer());
    assert.doesNotThrow(() => savePlayer(refusing, filled));
    assert.doesNotThrow(() => clearPlayer(refusing));
    assert.deepStrictEqual(loadPlayer(null), emptyPlayer());
    assert.doesNotThrow(() => savePlayer(null, filled));
    assert.doesNotThrow(() => clearPlayer(null));
});

test('birthdate: empty is valid because the field is optional', () => {
    assert.equal(isValidBirthdate(''), true);
});

test('birthdate: a real MM/DD/YY date is valid', () => {
    assert.equal(isValidBirthdate('05/22/97'), true);
    assert.equal(isValidBirthdate('02/29/24'), true);
});

test('birthdate: an impossible or wrongly written date is invalid', () => {
    for (const value of ['13/01/99', '02/30/24', '02/29/23', '00/10/10', '2/3/24', '05-22-97', '05/22/1997']) {
        assert.equal(isValidBirthdate(value), false, value);
    }
});

test('birthdate: a two-digit year after the current year reads as 19xx, otherwise 20xx', () => {
    assert.deepStrictEqual(parseBirthdate('05/22/97', 2026), { y: 1997, m: 5, d: 22 });
    assert.deepStrictEqual(parseBirthdate('05/22/26', 2026), { y: 2026, m: 5, d: 22 });
    assert.deepStrictEqual(parseBirthdate('05/22/27', 2026), { y: 1927, m: 5, d: 22 });
});
