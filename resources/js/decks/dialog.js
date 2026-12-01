// A native <dialog> gives the focus trap and Escape (showModal); this adds what the platform does not do:
// return focus to the control that opened it, close on a close control or the backdrop, and still open and
// close in a browser without showModal.

const state = new WeakMap(); // dialog -> { opener }

const restoreFocus = (dialog) => {
    const opener = state.get(dialog)?.opener;
    if (opener && opener.isConnected !== false && typeof opener.focus === 'function') opener.focus();
};

function bind(dialog) {
    dialog.addEventListener('close', () => restoreFocus(dialog));
    dialog.addEventListener('click', (event) => {
        const target = event.target;
        if (target === dialog || target?.closest?.('[data-dialog-close]')) closeDialog(dialog);
    });
    if (typeof dialog.showModal !== 'function') {
        dialog.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') closeDialog(dialog);
        });
    }
}

/** Opens the dialog; `opener` is the control that gets focus back when it closes. */
export function openDialog(dialog, opener) {
    if (!state.has(dialog)) {
        state.set(dialog, { opener });
        bind(dialog);
    } else {
        state.get(dialog).opener = opener;
    }

    if (typeof dialog.showModal === 'function') dialog.showModal();
    else dialog.setAttribute('open', '');
}

export function closeDialog(dialog) {
    if (typeof dialog.close === 'function') {
        dialog.close();

        return;
    }
    if (dialog.hasAttribute('open')) {
        dialog.removeAttribute('open');
        restoreFocus(dialog);
    }
}
