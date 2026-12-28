// Pure helpers for the card page; no DOM access, so `npm run test:js` covers them.

/**
 * The address to share: the page itself plus the `variant=` pair exactly as the URL holds it (re-encoding it could
 * change what the server reads), never the range or display switches.
 */
export function shareUrl(href) {
    const url = new URL(href);
    const pair = url.search.slice(1).split('&').find((part) => part.startsWith('variant=') && part.length > 'variant='.length);
    return url.origin + url.pathname + (pair ? `?${pair}` : '');
}
