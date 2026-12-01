const MINUTE = 60_000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;
const rtf = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

/** "just now", "5 minutes ago", "yesterday", "3 weeks ago"; empty when the text is not a date. */
export function editedAgo(iso, now = Date.now()) {
    const then = Date.parse(iso);
    if (Number.isNaN(then)) return '';

    const age = now - then;
    if (age < MINUTE) return 'just now';
    if (age < HOUR) return rtf.format(-Math.floor(age / MINUTE), 'minute');
    if (age < DAY) return rtf.format(-Math.floor(age / HOUR), 'hour');
    if (age < 7 * DAY) return rtf.format(-Math.floor(age / DAY), 'day');
    if (age < 30 * DAY) return rtf.format(-Math.floor(age / (7 * DAY)), 'week');
    if (age < 365 * DAY) return rtf.format(-Math.floor(age / (30 * DAY)), 'month');

    return rtf.format(-Math.floor(age / (365 * DAY)), 'year');
}
