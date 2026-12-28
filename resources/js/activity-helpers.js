// Helpers for the activity page. They touch only the element-like object they are handed (dataset, getAttribute, src, remove), so `npm run test:js` covers them with plain objects.
import { fallbackSrc } from './collection-helpers.js';

/** A thumbnail that failed to load is retried once at its fallback address; a second failure, or no fallback to try, removes it. */
export function degradeThumb(img) {
    const retry = img.dataset.retried ? null : fallbackSrc(img.getAttribute('src'));
    if (retry) {
        img.dataset.retried = '1';
        img.src = retry;
        return;
    }

    img.remove();
}
