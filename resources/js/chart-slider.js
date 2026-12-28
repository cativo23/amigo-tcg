// Reading a chart drawn on the server: pointer, arrows, Home/End, Esc. The chart is a slider whose value is the index
// of the day being read and whose value text is that day's reading. Listeners are delegated from the document, so they
// survive Livewire re-rendering the chart.
import { nearestIndex, parsePoints, setValue, stepFromSlider, stopsReadingOnLeave } from './chart-helpers.js';

/**
 * @param {object} options
 * @param {string} options.chart selector of the slider element, which carries `data-points`
 * @param {(chart: Element) => Element} options.plot the box pointer positions are measured against
 * @param {(chart: Element) => ?Element} options.readout where the reading is written for the eye
 * @param {(chart: Element, point: {x: number, y: number}) => void} options.paint moves the crosshair and dot
 */
export function mountChartSlider({ chart: selector, plot, readout, paint }) {
    const pointsOf = (chart) => parsePoints(chart.dataset.points);
    const write = (chart, text) => {
        const out = readout(chart);
        if (out) out.textContent = text;
    };

    // `announce` is true for keyboard readings only: they move the slider's value, which a screen reader speaks once
    // per key press. Pointer readings never touch it, so a mouse sweep does not flood a screen reader.
    const readAt = (chart, index, announce = false) => {
        const point = pointsOf(chart)[index];
        if (!point) return;
        paint(chart, point);
        chart.classList.add('is-reading');
        write(chart, point.read);
        if (announce) setValue(chart, index, point.read);
    };

    // Leaving the chart puts the slider back on its resting value, the newest day.
    const stopReading = (chart) => {
        chart.classList.remove('is-reading');
        write(chart, '');
        const points = pointsOf(chart);
        const last = points.length - 1;
        if (last >= 0) setValue(chart, last, points[last].read);
    };

    document.addEventListener('pointermove', (event) => {
        const chart = event.target.closest?.(selector);
        if (!chart) return;
        const box = plot(chart).getBoundingClientRect();
        if (box.width === 0) return;
        const at = ((event.clientX - box.left) / box.width) * 100;
        readAt(chart, nearestIndex(pointsOf(chart).map((p) => p.x), at));
    });

    const leave = (event) => {
        const chart = event.target.closest?.(selector);
        if (!chart || chart.contains(event.relatedTarget)) return;
        if (stopsReadingOnLeave(event.type, document.activeElement === chart)) stopReading(chart);
    };
    document.addEventListener('pointerout', leave);
    document.addEventListener('focusout', leave);

    document.addEventListener('keydown', (event) => {
        const chart = event.target.matches?.(selector) ? event.target : null;
        if (!chart || event.altKey || event.ctrlKey || event.metaKey) return; // Alt+Left is the browser's Back
        if (event.key === 'Escape') {
            stopReading(chart);
            return;
        }
        const next = stepFromSlider(chart, event.key, pointsOf(chart).length);
        if (next === null) return;
        event.preventDefault();
        readAt(chart, next, true);
    });
}
