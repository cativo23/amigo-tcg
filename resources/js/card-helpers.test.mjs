import test from 'node:test';
import assert from 'node:assert/strict';
import { shareUrl } from './card-helpers.js';

test('the shared link is the page with its variant, as the URL holds it, and nothing else', () => {
    assert.equal(shareUrl('https://x.test/demo/swsh7/215?range=3m&variant=holofoil&theme=dark#chart'), 'https://x.test/demo/swsh7/215?variant=holofoil');
    assert.equal(shareUrl('https://x.test/demo/swsh7/215?range=3m'), 'https://x.test/demo/swsh7/215');
    assert.equal(shareUrl('https://x.test/demo/swsh7/215?variant='), 'https://x.test/demo/swsh7/215');
    assert.equal(shareUrl('https://x.test/demo/sv08.5/059?variant=holofoil%3Acosmos%2Bplayer-rewards-program'), 'https://x.test/demo/sv08.5/059?variant=holofoil%3Acosmos%2Bplayer-rewards-program');
    assert.equal(shareUrl('https://x.test/demo/sv08.5/059?variant=holofoil:cosmos+player-rewards-program'), 'https://x.test/demo/sv08.5/059?variant=holofoil:cosmos+player-rewards-program');
});
