// Loads the Standard card index once per page. The HTTP cache does the rest: the server sends the index with
// an ETag and a day of max-age (/decks/index.json), so a repeat visit costs one conditional request.

export const INDEX_URL = '/decks/index.json';

export class IndexLoadError extends Error {
    constructor(message, { status = null } = {}) {
        super(message);
        this.name = 'IndexLoadError';
        this.status = status;
        this.retryable = true;
    }
}

const validCard = (c) => !!c && typeof c.n === 'string' && typeof c.f === 'string' && typeof c.s === 'string'
    && typeof c.c === 'string' && ['P', 'T', 'E'].includes(c.k);

/**
 * @param {typeof fetch} fetchFn injected so tests need no network
 * @returns {{ load: () => Promise<{ cards: object[], lookup: (s: string, c: string) => object | undefined }> }}
 */
export function createIndexLoader(fetchFn, url = INDEX_URL) {
    let loaded = null;
    let inFlight = null;

    const fetchIndex = async () => {
        let response;
        try {
            response = await fetchFn(url);
        } catch {
            throw new IndexLoadError('The card list could not be loaded.');
        }
        if (!response.ok) throw new IndexLoadError('The card list could not be loaded.', { status: response.status });

        let body;
        try {
            body = await response.json();
        } catch {
            throw new IndexLoadError('The card list could not be read.');
        }
        if (!Array.isArray(body) || !body.every(validCard)) throw new IndexLoadError('The card list is not in the expected shape.');

        const bySetAndNumber = new Map(body.map((card) => [`${card.s}\u0000${card.c}`, card]));

        return { cards: body, lookup: (s, c) => bySetAndNumber.get(`${s}\u0000${c}`) };
    };

    return {
        load() {
            if (loaded) return Promise.resolve(loaded);
            inFlight ??= fetchIndex()
                .then((index) => { loaded = index; return index; })
                .finally(() => { inFlight = null; });

            return inFlight;
        },
    };
}
