import test from 'node:test';
import assert from 'node:assert/strict';
import { createIndexLoader, IndexLoadError } from './index-loader.js';

const card = (n, s, c, k = 'T') => ({ n, f: n.toLowerCase(), s, c, i: '', k });
const cards = [card('Ultra Ball', 'MEG', '131'), card('Zorua', 'JTG', '097', 'P')];
const respond = (body, ok = true, status = 200) => async () => ({ ok, status, json: async () => body });

test('loads the index once and builds a lookup by set and number', async () => {
    let calls = 0;
    const loader = createIndexLoader(async () => { calls++; return { ok: true, status: 200, json: async () => cards }; });

    const first = await loader.load();
    const second = await loader.load();

    assert.equal(calls, 1);
    assert.strictEqual(first, second);
    assert.equal(first.lookup('MEG', '131').n, 'Ultra Ball');
    assert.equal(first.lookup('MEG', '999'), undefined);
    assert.equal(first.cards.length, 2);
});

test('two loads started together share one request', async () => {
    let calls = 0;
    const loader = createIndexLoader(async () => { calls++; return { ok: true, status: 200, json: async () => cards }; });

    await Promise.all([loader.load(), loader.load()]);

    assert.equal(calls, 1);
});

test('a failed request rejects with a retryable error, and the next load tries again', async () => {
    let calls = 0;
    const loader = createIndexLoader(async () => {
        calls++;
        if (calls === 1) throw new TypeError('network down');

        return { ok: true, status: 200, json: async () => cards };
    });

    await assert.rejects(loader.load(), (error) => error instanceof IndexLoadError && error.retryable === true);
    const index = await loader.load();

    assert.equal(calls, 2);
    assert.equal(index.cards.length, 2);
});

test('an HTTP error status rejects and is retryable', async () => {
    const loader = createIndexLoader(respond(null, false, 503));

    await assert.rejects(loader.load(), (error) => error instanceof IndexLoadError && error.status === 503 && error.retryable);
});

test('a malformed index is rejected whole, never partly used', async () => {
    for (const body of [{}, 'x', null, [card('Ok', 'A', '1'), { n: 'No set' }], [card('Bad kind', 'A', '1', 'X')], [{ ...card('Ok', 'A', '1'), s: 5 }]]) {
        const loader = createIndexLoader(respond(body));

        await assert.rejects(loader.load(), IndexLoadError);
    }
});

test('a body that is not JSON rejects and is retryable', async () => {
    const loader = createIndexLoader(async () => ({ ok: true, status: 200, json: async () => { throw new SyntaxError('bad'); } }));

    await assert.rejects(loader.load(), (error) => error instanceof IndexLoadError && error.retryable);
});
