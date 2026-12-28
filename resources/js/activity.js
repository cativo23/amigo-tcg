// Client-only behaviour of the activity page. The range itself, the chart and the feed are Livewire (server-side).
import { tabKeyTarget } from './collection-helpers.js';
import { degradeThumb } from './activity-helpers.js';
import { mountChartSlider } from './chart-slider.js';

/* ---------- range tabs: keyboard with manual activation ---------- */
document.addEventListener('keydown', (event) => {
    const strip = event.target.closest?.('[data-act-tabs]');
    if (!strip) return;

    const tabs = [...strip.querySelectorAll('[role="tab"]')];
    const next = tabKeyTarget(event, tabs.indexOf(document.activeElement), tabs.length);
    if (next === null) return;

    event.preventDefault();
    tabs.forEach((tab, i) => { tab.tabIndex = i === next ? 0 : -1; });
    tabs[next].focus(); // Enter or Space then selects it: a Livewire round trip only when asked for
});

/* ---------- reading the chart ---------- */
mountChartSlider({
    chart: '[data-act-chart]',
    plot: (chart) => chart,
    readout: (chart) => chart.closest('[data-act-history]')?.querySelector('[data-act-read]'),
    paint: (chart, point) => {
        chart.style.setProperty('--act-rx', `${point.x}%`);
        chart.style.setProperty('--act-ry', `${point.y}%`);
    },
});

/* ---------- thumbnails: this script owns the whole failure path ---------- */
// The pictures are not `data-optional`, so app.js leaves them alone: degradeThumb retries a missing low.webp once as
// high.webp, and a second failure, or no fallback to try, removes the picture and the paper frame stays.
// `error` does not bubble on <img>: capture phase.
document.addEventListener('error', (event) => {
    if (event.target instanceof HTMLImageElement && event.target.matches('.act-thumb img')) degradeThumb(event.target);
}, true);

// Pictures that failed before this deferred module ran never raised an event it could see.
document.querySelectorAll('.act-thumb img').forEach((img) => {
    if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) degradeThumb(img);
});

/* ---------- the draw-in plays once per page load ---------- */
// <html> is never morphed by Livewire, so a range change keeps this class and does not replay the cover.
document.addEventListener('animationend', (event) => {
    if (event.target.classList?.contains('act-cover')) document.documentElement.classList.add('act-drawn');
});
