// Limits shared by the store and the reducer.

export const ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;
export const MAX_NAME = 60;

/** Trims, collapses whitespace and cuts to MAX_NAME; a blank result becomes the fallback. */
export function cleanName(raw, fallback) {
    const name = String(raw).replace(/\s+/g, ' ').trim().slice(0, MAX_NAME).trim();

    return name || fallback;
}
