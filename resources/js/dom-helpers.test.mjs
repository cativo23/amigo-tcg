import test from 'node:test';
import assert from 'node:assert/strict';
import { degradeImage } from './dom-helpers.js';

const fakeImg = (attributes) => {
    const attrs = new Map(Object.entries(attributes));
    return {
        dataset: {},
        closest: () => ({ classList: { contains: () => false } }),
        hasAttribute: (name) => attrs.has(name),
        getAttribute: (name) => attrs.get(name) ?? null,
        removeAttribute: (name) => { attrs.delete(name); },
        set src(value) { attrs.set('src', value); },
    };
};

test('a picture that offered several sizes first falls back to its plain src', () => {
    const src = 'https://assets.tcgdex.net/en/me/me05/116/low.webp';
    const img = fakeImg({ src, srcset: `${src} 245w`, sizes: '200px' });

    degradeImage(img);

    assert.equal(img.hasAttribute('srcset'), false);
    assert.equal(img.hasAttribute('sizes'), false);
    assert.equal(img.getAttribute('src'), src);
    assert.equal(img.dataset.retried, undefined);
});
