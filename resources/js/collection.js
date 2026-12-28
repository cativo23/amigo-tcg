// Client-only behaviour of the collection page. Filtering, counts and batching are Livewire (server-side).
import { tabKeyTarget, nextTabIndex, revealScrollLeft, overflowsRight, overflowsLeft } from './collection-helpers.js';
import { mountCopyLink } from './copy-link.js';
import { degradeImage } from './dom-helpers.js';

const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/* ---------- copy link ---------- */
mountCopyLink({
    trigger: '[data-col-copy]', label: '.col-copy__label', status: '[data-col-copy-status]',
    url: () => location.origin + location.pathname,
});

/* ---------- set tabs: keyboard (manual activation), scroll into view, edge fade ---------- */
const reveal = (strip, tab) => {
    const to = revealScrollLeft({ tabLeft: tab.offsetLeft, tabWidth: tab.offsetWidth, scrollLeft: strip.scrollLeft, viewWidth: strip.clientWidth });
    if (to !== null) strip.scrollTo({ left: to, behavior: reduced() ? 'auto' : 'smooth' });
};

document.addEventListener('keydown', (event) => {
    const strip = event.target.closest?.('[data-col-tabs]');
    if (!strip) return;

    const tabs = [...strip.querySelectorAll('[role="tab"]')];
    const next = tabKeyTarget(event, tabs.indexOf(document.activeElement), tabs.length);
    if (next === null) return;

    event.preventDefault();
    tabs.forEach((tab, i) => { tab.tabIndex = i === next ? 0 : -1; });
    tabs[next].focus(); // Enter or Space then activates it, a Livewire round trip only when asked for
    reveal(strip, tabs[next]);
});

const syncEdge = () => document.querySelectorAll('[data-col-tabs-wrap]').forEach((wrap) => {
    const strip = wrap.querySelector('[data-col-tabs]');
    wrap.classList.toggle('is-more-left', overflowsLeft(strip.scrollLeft));
    wrap.classList.toggle('is-more-right', overflowsRight(strip.scrollLeft, strip.clientWidth, strip.scrollWidth));
});

const revealSelected = () => document.querySelectorAll('[data-col-tabs]').forEach((strip) => {
    const tab = strip.querySelector('[role="tab"][aria-selected="true"]');
    if (tab) reveal(strip, tab);
});

// scroll does not bubble, so listen in the capture phase
document.addEventListener('scroll', (event) => {
    if (event.target.matches?.('[data-col-tabs]')) syncEdge();
}, true);
window.addEventListener('resize', syncEdge);

/* ---------- image optional, data mandatory: a failed picture becomes the hatched face ---------- */
// `error` does not bubble on <img>: capture phase.
document.addEventListener('error', (event) => {
    if (event.target instanceof HTMLImageElement) degradeImage(event.target);
}, true);

const sweepBrokenImages = () => document.querySelectorAll('.col-pic img').forEach((img) => {
    if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) degradeImage(img);
});

/* ---------- re-apply after every Livewire morph (the server HTML resets all of the above) ---------- */
const refresh = () => {
    syncEdge();
    sweepBrokenImages();
};

// Same event app.js uses for its morph hook; Livewire is not guaranteed to exist when this module runs.
document.addEventListener('livewire:init', () => window.Livewire.hook('morphed', () => {
    refresh();
    revealSelected();
}));

refresh();
revealSelected();
if (document.fonts?.ready) document.fonts.ready.then(syncEdge);
window.addEventListener('load', syncEdge);
