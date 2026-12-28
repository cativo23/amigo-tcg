import test from 'node:test';
import assert from 'node:assert/strict';
import { degradeThumb } from './activity-helpers.js';

const fakeImg = (src) => {
    let current = src;
    return {
        dataset: {},
        removed: false,
        getAttribute: (name) => (name === 'src' ? current : null),
        get src() { return current; },
        set src(value) { current = value; },
        remove() { this.removed = true; },
    };
};

test('a thumbnail that fails on low.webp is retried once as high.webp', () => {
    const img = fakeImg('https://assets.tcgdex.net/en/me/me05/116/low.webp');

    degradeThumb(img);

    assert.equal(img.src, 'https://assets.tcgdex.net/en/me/me05/116/high.webp');
    assert.equal(img.dataset.retried, '1');
    assert.equal(img.removed, false);
});

test('a thumbnail that fails again after its retry is removed', () => {
    const img = fakeImg('https://assets.tcgdex.net/en/me/me05/116/low.webp');

    degradeThumb(img);
    degradeThumb(img);

    assert.equal(img.removed, true);
    assert.equal(img.src, 'https://assets.tcgdex.net/en/me/me05/116/high.webp');
});

test('a thumbnail with no fallback address is removed straight away', () => {
    const high = fakeImg('https://assets.tcgdex.net/en/me/me05/116/high.webp');
    const elsewhere = fakeImg('https://example.test/card.webp');

    degradeThumb(high);
    degradeThumb(elsewhere);

    assert.equal(high.removed, true);
    assert.equal(elsewhere.removed, true);
    assert.equal(high.dataset.retried, undefined);
    assert.equal(elsewhere.dataset.retried, undefined);
});
