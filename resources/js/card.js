// Client-only behaviour of the card page: Copy link, switching between the collector's photo and the official art,
// the range tabs' keyboard, and reading the price chart. Prices, variants and ranges stay server-side in the
// CardShow Livewire component.
import { tabKeyTarget } from './collection-helpers.js';
import { shareUrl } from './card-helpers.js';
import { mountChartSlider } from './chart-slider.js';
import { mountCopyLink } from './copy-link.js';
import { degradeImage } from './dom-helpers.js';
import './plate.js';

const root = document.documentElement;

/* ---------- entrances play once: the first interaction (or a quiet moment) settles the page ---------- */
const settle = () => root.classList.add('crd-settled');
['pointerdown', 'keydown'].forEach((type) => document.addEventListener(type, settle, { once: true, capture: true }));
window.addEventListener('load', () => setTimeout(settle, 1500));

/* ---------- copy link ---------- */
mountCopyLink({
    trigger: '[data-crd-copy]', label: '.crd-copy__label', status: '[data-crd-copy-status]',
    url: () => shareUrl(location.href),
});

/* ---------- the plate's views: the collector's photo or the official art ---------- */
// Said once per user action, never on load or resize.
const announce = (text) => {
    const status = document.querySelector('[data-crd-status]');
    if (!status) return;
    status.textContent = '';
    requestAnimationFrame(() => { status.textContent = text; });
};

const failedPlates = new WeakMap(); // hatched face -> the plate <img> it replaced

document.addEventListener('click', (event) => {
    const button = event.target.closest?.('[data-crd-view]');
    if (!button || button.getAttribute('aria-pressed') === 'true') return;

    const col = button.closest('.crd-plate-col');
    const plate = col?.querySelector('[data-crd-plate]');
    // A picture that failed became the hatched face: put its <img> back so the other view can try its own source.
    const failed = plate?.querySelector('.crd-noimg');
    if (failed && failedPlates.has(failed)) failed.replaceWith(failedPlates.get(failed));
    const img = plate?.querySelector('[data-crd-img]');
    if (!plate || !img) return;

    const kind = button.dataset.crdKind;
    col.querySelectorAll('[data-crd-view]').forEach((b) => b.setAttribute('aria-pressed', String(b === button)));
    img.dataset.crdKind = kind;
    img.classList.toggle('is-photo', kind === 'photo');
    img.alt = button.dataset.crdAlt || img.alt;
    img.src = button.dataset.crdView;
    plate.dataset.view = kind;
    const note = col.querySelector('[data-crd-note]');
    if (note) note.hidden = kind !== 'photo';
    announce(kind === 'photo' ? 'Showing your photo of this copy.' : 'Showing the official art.');
    plate.dispatchEvent(new CustomEvent('crd:view', { bubbles: true, detail: { kind } }));
});

/* ---------- range tabs: arrows move focus only, Enter or Space selects (one Livewire round trip) ---------- */
document.addEventListener('keydown', (event) => {
    const strip = event.target.closest?.('[data-crd-tabs]');
    if (!strip) return;

    const tabs = [...strip.querySelectorAll('[role="tab"]')];
    const next = tabKeyTarget(event, tabs.indexOf(document.activeElement), tabs.length);
    if (next === null) return;

    event.preventDefault();
    tabs.forEach((tab, i) => { tab.tabIndex = i === next ? 0 : -1; });
    tabs[next].focus(); // Enter or Space then activates it, a Livewire round trip only when asked for
});

/* ---------- reading the chart; the server re-renders it on every change ---------- */
mountChartSlider({
    chart: '[data-crd-chart]',
    plot: (chart) => chart.querySelector('.crd-plot'),
    readout: (chart) => chart.closest('.crd-chart-sheet')?.querySelector('[data-crd-chart-read]'),
    paint: (chart, point) => {
        chart.querySelector('[data-crd-cross]').style.left = `${point.x}%`;
        const dot = chart.querySelector('[data-crd-hover-dot]');
        dot.style.left = `${point.x}%`;
        dot.style.top = `${point.y}%`;
    },
});

/* ---------- images: optional, data mandatory ---------- */
// The plate's picture becomes the hatched face with the card's name; the face remembers its <img> so a view switch can restore it.
const plateFailed = (img) => {
    const face = document.createElement('div');
    face.className = 'crd-noimg';
    const name = document.createElement('b');
    name.textContent = img.dataset.name || '';
    const note = document.createElement('span');
    note.textContent = 'No image';
    face.append(name, note);
    failedPlates.set(face, img);
    img.replaceWith(face);
};

// `error` does not bubble on <img>: capture phase. The strip's tiles are the collection's (`.col-pic`); a view button's
// thumbnail just hides, so the button keeps its text label.
document.addEventListener('error', (event) => {
    const img = event.target;
    if (!(img instanceof HTMLImageElement)) return;
    if (img.matches('[data-crd-img]')) plateFailed(img);
    else if (img.matches('.crd-view img')) img.hidden = true;
    else degradeImage(img);
}, true);

const sweepBrokenImages = () => document.querySelectorAll('[data-crd-img], .col-pic img, .crd-view img').forEach((img) => {
    if (!(img.complete && img.naturalWidth === 0 && img.getAttribute('src'))) return;
    if (img.matches('[data-crd-img]')) plateFailed(img);
    else if (img.matches('.crd-view img')) img.hidden = true;
    else degradeImage(img);
});

// A Livewire morph restores the server's <img> in the strip; sweep again after each one.
document.addEventListener('livewire:init', () => window.Livewire.hook('morphed', sweepBrokenImages));
sweepBrokenImages();
