// x-ui.date-picker: a date as a month list plus a typed day and four-digit year (the pattern form guides
// recommend for birthdates). Finishing a box moves the cursor to the next one, Backspace in an empty box goes back,
// and the hidden input carries the date as MM/DD/YY only once the three boxes form a real date in range. With
// nothing typed, today shows as a hint and is never a value.
import { parseBirthdate } from '../decks/player.js';

const EMPTY = { m: '', d: '', y: '' };
const pad = (n) => String(n).padStart(2, '0');
const daysIn = (y, m) => new Date(y, m, 0).getDate();

/**
 * Whether finishing this box should move the cursor on. A month stepped with the keyboard's arrows is still being
 * chosen; a day of 4 to 9 cannot grow into a two-digit day.
 */
export function advance(part, raw, { keyboard = false } = {}) {
    if (part === 'm') return raw !== '' && !keyboard;
    if (part === 'd') return raw.length >= 2 || /^[4-9]$/.test(raw);

    return raw.length >= 4;
}

/**
 * The value the three boxes stand for. Only a real date from January 1 of the earliest year up to today is a value.
 * The earliest year defaults to 99 years before this one: a two-digit year then names exactly one date in range, so
 * a kept MM/DD/YY always reads back as the same century.
 *
 * @param {{ m: string, d: string, y: string }} parts
 * @param {{ y: number, m: number, d: number }} today
 * @returns {{ value: string, state: 'empty' | 'partial' | 'year' | 'invalid' | 'range' | 'ok' }}
 */
export function compose({ m, d, y }, today, minYear = today.y - 99) {
    if (m === '' && d === '' && y === '') return { value: '', state: 'empty' };
    if (m === '' || d === '' || y === '') return { value: '', state: 'partial' };
    // A two-digit year would read as either century: the boxes ask for all four digits rather than guess.
    if (y.length < 4) return { value: '', state: 'year' };

    const month = Number(m);
    const day = Number(d);
    const year = Number(y);
    if (day < 1 || day > daysIn(year, month)) return { value: '', state: 'invalid' };

    const key = (yy, mm, dd) => yy * 10000 + mm * 100 + dd;
    if (year < minYear || key(year, month, day) > key(today.y, today.m, today.d)) return { value: '', state: 'range' };

    return { value: `${pad(month)}/${pad(day)}/${pad(year % 100)}`, state: 'ok' };
}

/** The boxes for a stored MM/DD/YY; anything that is not a real date leaves them empty. */
export function split(value, currentYear) {
    const date = typeof value === 'string' ? parseBirthdate(value, currentYear) : null;

    return date ? { m: String(date.m), d: pad(date.d), y: String(date.y) } : { ...EMPTY };
}

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const STEP_KEYS = new Set(['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown']);

/**
 * Wires one [data-ui-date] fieldset. The hidden [data-ui-date-value] input holds MM/DD/YY or '' and sends a bubbling
 * `input` event whenever that changes, so a form listening for input sees it like any other field.
 *
 * @param {HTMLElement} root
 * @param {{ today?: Date }} options
 * @returns {{ set: (value: string) => string }} set() fills the boxes from a stored value without sending an event
 *   and returns the value it kept ('' when the stored text is not a real date)
 */
export function mountDatePicker(root, { today: now = new Date() } = {}) {
    const today = { y: now.getFullYear(), m: now.getMonth() + 1, d: now.getDate() };
    const minYear = Number(root.dataset.minYear) || today.y - 99;
    const boxes = {
        m: root.querySelector('[data-ui-date-part="m"]'),
        d: root.querySelector('[data-ui-date-part="d"]'),
        y: root.querySelector('[data-ui-date-part="y"]'),
    };
    const order = ['m', 'd', 'y'];
    const hidden = root.querySelector('[data-ui-date-value]');
    const hint = root.querySelector('[data-ui-date-hint]');
    const next = root.dataset.next ? root.ownerDocument.getElementById(root.dataset.next) : null;

    // Today as the hint: the month list's empty choice reads the current month, the boxes show today's day and year.
    boxes.m.options[0].textContent = `${MONTHS[today.m - 1]} (today)`;
    boxes.d.placeholder = pad(today.d);
    boxes.y.placeholder = String(today.y);

    const parts = () => ({ m: boxes.m.value, d: boxes.d.value, y: boxes.y.value });
    const show = (state) => {
        boxes.m.classList.toggle('is-hint', boxes.m.value === '');
        const warn = state === 'invalid' || state === 'range';
        const text = { invalid: root.dataset.hintInvalid, range: root.dataset.hintRange, year: root.dataset.hintYear };
        hint.textContent = text[state] ?? root.dataset.hintExample;
        hint.classList.toggle('ui-date__hint--warn', warn);
        for (const box of Object.values(boxes)) box.setAttribute('aria-invalid', warn ? 'true' : 'false');
    };
    const update = () => {
        const { value, state } = compose(parts(), today, minYear);
        show(state);
        if (hidden.value === value) return;
        hidden.value = value;
        hidden.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const moveOn = (part) => {
        const at = order.indexOf(part);
        const target = at < order.length - 1 ? boxes[order[at + 1]] : next;
        target?.focus();
    };

    let keyed = false;
    boxes.m.addEventListener('keydown', (event) => {
        keyed = STEP_KEYS.has(event.key) || event.key.length === 1;
        // Enter confirms the month: after the browser has handled it, so a choice made in an open list lands first.
        if (event.key === 'Enter') setTimeout(() => { if (boxes.m.value !== '') moveOn('m'); });
    });
    boxes.m.addEventListener('pointerdown', () => { keyed = false; });
    boxes.m.addEventListener('change', () => {
        update();
        if (advance('m', boxes.m.value, { keyboard: keyed })) moveOn('m');
        keyed = false;
    });

    // The boxes' own input events reach an enclosing form too; the hidden field's event is the one carrying the value.
    for (const part of ['d', 'y']) {
        const box = boxes[part];
        // A full box would ignore typing (maxlength), so arriving in one selects what it holds: typing replaces it.
        // After the frame, because a click places the caret once focus has landed.
        box.addEventListener('focus', () => requestAnimationFrame(() => {
            if (box.ownerDocument.activeElement === box) box.select();
        }));
        box.addEventListener('input', () => {
            const digits = box.value.replace(/\D/g, '');
            if (digits !== box.value) box.value = digits;
            update();
            if (advance(part, digits)) moveOn(part);
        });
        box.addEventListener('keydown', (event) => {
            if (event.key !== 'Backspace' || box.value !== '') return;
            event.preventDefault();
            boxes[order[order.indexOf(part) - 1]].focus();
        });
    }

    const set = (value) => {
        const filled = split(value, today.y);
        boxes.m.value = filled.m;
        boxes.d.value = filled.d;
        boxes.y.value = filled.y;
        const { value: kept, state } = compose(filled, today, minYear);
        hidden.value = kept;
        show(state);

        return kept;
    };
    set(hidden.value);

    return { set };
}
