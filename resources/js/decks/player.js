// The player details printed on the deck sheet. They are kept only in this browser and never sent anywhere: a
// minor's birthdate must not reach the server. They belong to the device, so logging out leaves them.

export const PLAYER_KEY = 'amigo-tcg-decks:player';

export const DIVISIONS = ['Juniors', 'Seniors', 'Masters'];

/** Longest value each field keeps, the same limits the form's inputs set. */
export const PLAYER_LIMITS = { name: 60, id: 12, birthdate: 8, division: 7, comment: 200 };

const FIELDS = Object.keys(PLAYER_LIMITS);

export const emptyPlayer = () => ({ name: '', id: '', birthdate: '', division: '', comment: '' });

/** Keeps the five fields, as strings within their limits; a division outside the three reads as none. */
function clean(raw) {
    const player = emptyPlayer();
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return player;
    for (const field of FIELDS) {
        if (typeof raw[field] === 'string') player[field] = raw[field].slice(0, PLAYER_LIMITS[field]);
    }
    if (!DIVISIONS.includes(player.division)) player.division = '';

    return player;
}

export function loadPlayer(storage) {
    try {
        const raw = storage ? storage.getItem(PLAYER_KEY) : null;

        return raw === null ? emptyPlayer() : clean(JSON.parse(raw));
    } catch {
        return emptyPlayer();
    }
}

/** Stores the details, or removes the key when every field is empty: nothing to keep means nothing stored. */
export function savePlayer(storage, player) {
    const kept = clean(player);
    if (FIELDS.every((field) => kept[field] === '')) {
        clearPlayer(storage);

        return;
    }
    try {
        storage?.setItem(PLAYER_KEY, JSON.stringify(kept));
    } catch {
        // storage refused: the details stay on this page only
    }
}

export function clearPlayer(storage) {
    try {
        storage?.removeItem(PLAYER_KEY);
    } catch {
        // storage refused: there is nothing else to clear it with
    }
}

const daysInMonth = (y, m) => new Date(y, m, 0).getDate();

/** Reads MM/DD/YY. A two-digit year later than the current one is taken as 19xx, otherwise 20xx. */
export function parseBirthdate(value, currentYear = new Date().getFullYear()) {
    const match = /^(\d{2})\/(\d{2})\/(\d{2})$/.exec(value);
    if (!match) return null;
    const m = Number(match[1]);
    const d = Number(match[2]);
    const yy = Number(match[3]);
    const y = yy > currentYear % 100 ? 1900 + yy : 2000 + yy;
    if (m < 1 || m > 12 || d < 1 || d > daysInMonth(y, m)) return null;

    return { y, m, d };
}

/** Empty is fine (the field is optional); anything else must be a real calendar date. */
export const isValidBirthdate = (value) => !value || parseBirthdate(value) !== null;
