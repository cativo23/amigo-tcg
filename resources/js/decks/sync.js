// Signing in with decks in this browser (D19): ask once, add by deck id, lose nothing. Pure, apart from clearing
// the account caches from a storage that is passed in.
import { ACCOUNT_PREFIX } from './account-store.js';

const notOn = (anonymous, account) => {
    const held = new Set(account.decks.map((d) => d.id));

    return anonymous.decks.filter((d) => !held.has(d.id));
};

/**
 * The question at login: asked when the browser holds a deck the account lacks that the person has not already
 * chosen to keep on this device. The offer is every such deck, so one Add brings them all.
 *
 * @param {{ kept?: string[] } | null} asked what this browser recorded for this account
 */
export function promptFor(anonymous, account, asked) {
    const offer = notOn(anonymous, account);
    const kept = new Set(asked?.kept ?? []);

    return { ask: offer.some((d) => !kept.has(d.id)), offer };
}

/** The decks the "On this device only (N)" strip lists. */
export const onDeviceOnly = (anonymous, account) => notOn(anonymous, account);

/** Keep on this device: remember these decks so the question is not asked about them again. */
export function keep(asked, offer) {
    const kept = new Set(asked?.kept ?? []);
    for (const d of offer) kept.add(d.id);

    return { kept: [...kept] };
}

/** What Add sends: each deck's id, name, cards and edit time. Creation times and anything else stay here. */
export const syncPayload = (decks) => ({
    decks: decks.map((d) => ({ id: d.id, name: d.name, cards: d.cards.map((e) => ({ s: e.s, c: e.c, q: e.q })), updatedAt: d.updatedAt })),
});

/** Once the account holds them, the added decks leave the browser's own store, so a later visitor cannot see them. */
export const afterAdd = (anonymous, sentIds) => ({ ...anonymous, decks: anonymous.decks.filter((d) => !sentIds.includes(d.id)) });

/** Signed out: every account cache goes; the anonymous decks, their backup and the asked records stay. */
export function clearAccountCaches(storage) {
    try {
        if (!storage) return;
        const doomed = [];
        for (let i = 0; i < storage.length; i++) {
            const key = storage.key(i);
            if (typeof key === 'string' && key.startsWith(ACCOUNT_PREFIX)) doomed.push(key);
        }
        for (const key of doomed) storage.removeItem(key);
    } catch {
        // storage refused: there is nothing else to clear it with
    }
}
