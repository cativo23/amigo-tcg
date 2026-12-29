// Exit animation for an element that is about to be taken out of the page by someone else (a Livewire morph, an
// Alpine list): an inert copy stays behind and animates out, so neither the request nor the focus waits for it.

// Livewire's stylesheet hides loading, offline and dirty elements by their attribute, so those three stay.
const LIVE_ATTRIBUTE = /^(id$|data-toast$|wire:(?!loading|offline|dirty)|x-|@|:)/;
// Longer than any exit in the stylesheet: the copy goes even if its animation never ends (a hidden tab).
const MAX_MS = 400;

const disarm = (el) => {
    for (const { name } of [...el.attributes]) if (LIVE_ATTRIBUTE.test(name)) el.removeAttribute(name);
};

export function leaveGhost(el, {
    doc = document,
    reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches,
    pin = false,
} = {}) {
    if (reduced) return null;
    const box = pin ? el.getBoundingClientRect() : null;
    const ghost = el.cloneNode(true);
    [ghost, ...ghost.querySelectorAll('*')].forEach(disarm);
    // cloneNode keeps typed values, not the chosen option.
    const selects = ghost.querySelectorAll('select');
    el.querySelectorAll('select').forEach((select, i) => { selects[i].value = select.value; });
    ghost.setAttribute('x-ignore', '');
    ghost.setAttribute('inert', '');
    ghost.setAttribute('aria-hidden', 'true');
    ghost.classList.add('is-leaving');
    if (box) {
        Object.assign(ghost.style, {
            position: 'fixed', top: `${box.top}px`, left: `${box.left}px`, width: `${box.width}px`, margin: '0',
        });
    }
    ghost.addEventListener('animationend', (event) => { if (event.target === ghost) ghost.remove(); });
    setTimeout(() => ghost.remove(), MAX_MS);
    doc.body.append(ghost);
    // Only an element in the page can be scrolled; the panel is the one that scrolls.
    const panels = [el, ...el.querySelectorAll('.nw-drawer, .modal-in')];
    const copies = [ghost, ...ghost.querySelectorAll('.nw-drawer, .modal-in')];
    panels.forEach((panel, i) => { copies[i].scrollTop = panel.scrollTop; });

    return ghost;
}
