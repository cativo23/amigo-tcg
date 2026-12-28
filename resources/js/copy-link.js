// A "Copy link" button with its feedback: the label changes for a moment and a status node announces the outcome.
import { copyOutcome, copyText } from './collection-helpers.js';
import { legacyCopy } from './dom-helpers.js';

const FEEDBACK_MS = 2600;

/**
 * @param {object} options selectors of the button, its label and the status node, and `url()`, the address to copy
 */
export function mountCopyLink({ trigger, label, status, url }) {
    let timer;
    document.addEventListener('click', async (event) => {
        const button = event.target.closest?.(trigger);
        if (!button) return;

        const ok = await copyText(url(), { clipboard: navigator.clipboard, secure: window.isSecureContext, legacy: legacyCopy });
        const text = button.querySelector(label);
        const live = document.querySelector(status);
        if (!text || !live) return; // the copy itself has run; without its feedback nodes there is nothing to update

        const outcome = copyOutcome(ok);
        button.classList.remove('is-done', 'is-failed');
        button.classList.add(outcome.state);
        text.textContent = outcome.label;
        // Clear first, then set on the next frame, so a repeat copy is announced again.
        live.textContent = '';
        requestAnimationFrame(() => { live.textContent = outcome.message; });

        clearTimeout(timer);
        timer = setTimeout(() => {
            button.classList.remove('is-done', 'is-failed');
            text.textContent = 'Copy link';
            live.textContent = '';
        }, FEEDBACK_MS);
    });
}
