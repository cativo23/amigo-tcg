import test from 'node:test';
import assert from 'node:assert/strict';
import { openDialog, closeDialog } from './dialog.js';

/** A dialog element reduced to what the helper touches. */
class FakeDialog extends EventTarget {
    constructor({ modal = true } = {}) {
        super();
        this.attrs = new Map();
        this.isOpen = false;
        if (modal) {
            this.showModal = () => { this.isOpen = true; };
            this.close = () => { if (!this.isOpen) return; this.isOpen = false; this.dispatchEvent(new Event('close')); };
        }
    }
    setAttribute(name) { this.attrs.set(name, ''); if (name === 'open') this.isOpen = true; }
    removeAttribute(name) { this.attrs.delete(name); if (name === 'open') this.isOpen = false; }
    hasAttribute(name) { return this.attrs.has(name); }
}
const opener = () => { const o = { focused: 0 }; o.focus = () => { o.focused++; }; o.isConnected = true; return o; };
// Event.target is read-only and set by dispatch, so the click's target is shadowed on the instance.
const click = (target) => Object.defineProperty(new Event('click'), 'target', { value: target });
const key = (k) => Object.assign(new Event('keydown'), { key: k });

test('opening a dialog calls showModal', () => {
    const dialog = new FakeDialog();
    openDialog(dialog, opener());

    assert.equal(dialog.isOpen, true);
});

test('closing returns focus to the control that opened it', () => {
    const dialog = new FakeDialog();
    const button = opener();
    openDialog(dialog, button);
    closeDialog(dialog);

    assert.equal(dialog.isOpen, false);
    assert.equal(button.focused, 1);
});

test('the native close event (Escape) also returns focus', () => {
    const dialog = new FakeDialog();
    const button = opener();
    openDialog(dialog, button);
    dialog.close();

    assert.equal(button.focused, 1);
});

test('a click on a close control closes, and a click on the backdrop (the dialog itself) closes', () => {
    for (const makeTarget of [() => ({ closest: (selector) => (selector === '[data-dialog-close]' ? {} : null) }), null]) {
        const dialog = new FakeDialog();
        openDialog(dialog, opener());
        dialog.dispatchEvent(click(makeTarget ? makeTarget() : dialog));

        assert.equal(dialog.isOpen, false);
    }
});

test('a click on the dialog content leaves it open', () => {
    const dialog = new FakeDialog();
    openDialog(dialog, opener());
    dialog.dispatchEvent(click({ closest: () => null }));

    assert.equal(dialog.isOpen, true);
});

test('focus is not returned to a control that has left the page', () => {
    const dialog = new FakeDialog();
    const button = opener();
    openDialog(dialog, button);
    button.isConnected = false;
    closeDialog(dialog);

    assert.equal(button.focused, 0);
});

test('without showModal the dialog still opens and Escape closes it', () => {
    const dialog = new FakeDialog({ modal: false });
    const button = opener();
    openDialog(dialog, button);

    assert.equal(dialog.isOpen, true);
    dialog.dispatchEvent(key('Escape'));
    assert.equal(dialog.isOpen, false);
    assert.equal(button.focused, 1);
});

test('opening twice does not stack listeners: one close returns focus once', () => {
    const dialog = new FakeDialog();
    const button = opener();
    openDialog(dialog, button);
    closeDialog(dialog);
    openDialog(dialog, button);
    closeDialog(dialog);

    assert.equal(button.focused, 2);
});
