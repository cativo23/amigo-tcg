// Pure helpers for the price and value charts. They touch only the element-like object they are handed, so
// `npm run test:js` covers them with plain objects.

/** The index of the reading nearest to x, or -1 when there is none. A tie keeps the earlier one. */
export function nearestIndex(xs, x) {
    let best = -1;
    let distance = Number.POSITIVE_INFINITY;
    xs.forEach((value, i) => {
        const d = Math.abs(value - x);
        if (d < distance) {
            distance = d;
            best = i;
        }
    });
    return best;
}

/**
 * The reading a key moves to: one day left or right (Up steps like Right and Down like Left, as a slider does),
 * Home and End for the ends; null for any other key or an empty chart. With no reading yet (current is null) an
 * arrow steps from the newest day, where the chart rests.
 */
export function stepReading(key, current, count) {
    if (count < 1) return null;
    if (key === 'Home') return 0;
    if (key === 'End') return count - 1;
    const delta = { ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1 }[key];
    if (delta === undefined) return null;
    const from = current ?? count - 1;
    return Math.max(0, Math.min(count - 1, from + delta));
}

/**
 * stepReading() from the value the slider announces. A pointer reading does not move that value, so the keyboard
 * carries on from what a screen reader last heard, not from wherever the mouse passed.
 */
export function stepFromSlider(slider, key, count) {
    const now = slider.getAttribute('aria-valuenow');
    return stepReading(key, now === null ? null : Number(now), count);
}

/**
 * Whether leaving the chart ends its reading. A pointer leaving a chart that still has keyboard focus keeps it, so a
 * keyboard reading survives a mouse moving away; losing focus always ends it.
 */
export function stopsReadingOnLeave(eventType, chartIsFocused) {
    return !(eventType === 'pointerout' && chartIsFocused);
}

/** Moves the chart slider: its value is the index of the day being read, its value text what the readout says. */
export function setValue(slider, index, text) {
    slider.setAttribute('aria-valuenow', String(index));
    slider.setAttribute('aria-valuetext', text);
}

/** The chart's points from its `data-points` attribute. */
export function parsePoints(json) {
    try {
        return JSON.parse(json || '[]');
    } catch {
        return [];
    }
}
