import test from 'node:test';
import assert from 'node:assert/strict';
import { leaveGhost } from './exit.js';

/** An element reduced to what the helper touches. */
class FakeEl extends EventTarget {
    constructor(attrs = {}, children = [], tag = 'div') {
        super();
        this.tag = tag;
        this.value = '';
        this.attrs = new Map(Object.entries(attrs));
        this.children = children;
        this.style = {};
        this.scrollTop = 0;
        this.removed = false;
        this.classes = new Set();
        this.classList = { add: (name) => this.classes.add(name) };
    }
    get attributes() { return [...this.attrs].map(([name, value]) => ({ name, value })); }
    setAttribute(name, value) { this.attrs.set(name, value); }
    removeAttribute(name) { this.attrs.delete(name); }
    matches(selector) {
        return selector.split(', ').some((one) => one === '*' || one === this.tag
            || (this.attrs.get('class') ?? '').split(' ').includes(one.slice(1)));
    }
    querySelectorAll(selector) {
        return this.children.flatMap((child) => [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]);
    }
    cloneNode() {
        return new FakeEl(Object.fromEntries(this.attrs), this.children.map((child) => child.cloneNode()), this.tag);
    }
    getBoundingClientRect() { return { top: 10, left: 20, width: 300 }; }
    remove() { this.removed = true; }
}
const fakeDoc = () => { const added = []; return { added, body: { append: (el) => added.push(el) } }; };

test('leaves an inert copy, hidden from assistive technology, that plays the exit', () => {
    const doc = fakeDoc();
    const ghost = leaveGhost(new FakeEl(), { doc, reduced: false });

    assert.deepEqual(doc.added, [ghost]);
    assert.equal(ghost.attrs.has('inert'), true);
    assert.equal(ghost.attrs.get('aria-hidden'), 'true');
    assert.equal(ghost.classes.has('is-leaving'), true);
});

test('the copy carries nothing Alpine or Livewire would start again, and no duplicate ids', () => {
    const child = new FakeEl({ id: 'title', 'wire:click': 'close', 'x-on:keydown': 'x', ':class': 'y', '@click': 'z', class: 'kept' });
    const ghost = leaveGhost(new FakeEl({ 'x-data': 'focusTrap', 'data-toast': '1' }, [child]), { doc: fakeDoc(), reduced: false });

    assert.equal(ghost.attrs.has('x-ignore'), true);
    assert.equal(ghost.attrs.has('x-data'), false);
    assert.equal(ghost.attrs.has('data-toast'), false);
    assert.deepEqual([...ghost.children[0].attrs.keys()], ['class']);
});

test('the copy goes when its own animation ends, not when a child animation ends', () => {
    const ghost = leaveGhost(new FakeEl(), { doc: fakeDoc(), reduced: false });
    const end = (target) => Object.defineProperty(new Event('animationend'), 'target', { value: target });

    ghost.dispatchEvent(end(new FakeEl()));
    assert.equal(ghost.removed, false);
    ghost.dispatchEvent(end(ghost));
    assert.equal(ghost.removed, true);
});

test('the copy goes even if no animation ever ends', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const ghost = leaveGhost(new FakeEl(), { doc: fakeDoc(), reduced: false });

    t.mock.timers.tick(400);
    assert.equal(ghost.removed, true);
});

test('the copy keeps the scroll position, and can be pinned where the original was', () => {
    const el = new FakeEl();
    el.scrollTop = 120;
    const ghost = leaveGhost(el, { doc: fakeDoc(), reduced: false, pin: true });

    assert.equal(ghost.scrollTop, 120);
    assert.deepEqual(ghost.style, { position: 'fixed', top: '10px', left: '20px', width: '300px', margin: '0' });
});

test('reduced motion leaves no copy', () => {
    const doc = fakeDoc();

    assert.equal(leaveGhost(new FakeEl(), { doc, reduced: true }), null);
    assert.deepEqual(doc.added, []);
});

test('what Livewire keeps hidden by its attribute stays hidden in the copy', () => {
    const spinner = new FakeEl({ 'wire:loading': '', 'wire:target': 'search' });
    const offline = new FakeEl({ 'wire:offline.class': 'x' });
    const ghost = leaveGhost(new FakeEl({}, [spinner, offline]), { doc: fakeDoc(), reduced: false });

    assert.deepEqual([...ghost.children[0].attrs.keys()], ['wire:loading']);
    assert.deepEqual([...ghost.children[1].attrs.keys()], ['wire:offline.class']);
});

test('the copy shows the option each select had chosen', () => {
    const select = new FakeEl({}, [], 'select');
    select.value = 'HP';
    const ghost = leaveGhost(new FakeEl({}, [select]), { doc: fakeDoc(), reduced: false });

    assert.equal(ghost.children[0].value, 'HP');
});

test('the centred editor keeps its scroll position too', () => {
    const panel = new FakeEl({ class: 'nw-card modal-in' });
    panel.scrollTop = 80;
    const ghost = leaveGhost(new FakeEl({}, [panel]), { doc: fakeDoc(), reduced: false });

    assert.equal(ghost.children[0].scrollTop, 80);
});
