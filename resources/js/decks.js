// The deck builder's island: wires the server-rendered shells (/decks, /decks/{id}) to the tested modules in
// ./decks/. Signed out, the decks live in this browser and nothing here talks to the server except the card index.
// Signed in (the page carries data-account), the decks live on the account: edits land in a per-user cache at once
// and a queue sends them; the browser's own decks are offered to the account once (D19).
// Every piece of text a visitor saved (a deck name) is written with textContent, never as HTML.
import { createIndexLoader } from './decks/index-loader.js';
import { load, update, stash, unstash, startState, shouldReloadOnStorage } from './decks/store.js';
import { newId, createDeck, renameDeck, duplicateDeck, deleteDeck, setCards, sortedByEdit } from './decks/reducer.js';
import { cleanName } from './decks/limits.js';
import { deckView, deckStatus, addBlocked, findDeck, addToDeck, removeFromDeck, setQuantityIn } from './decks/editor-state.js';
import { searchCards, nextBatch, keptDepth } from './decks/search.js';
import { zoomStep } from './decks/zoom.js';
import { openDialog, closeDialog } from './decks/dialog.js';
import { fill } from './decks/copy.js';
import { editedAgo } from './decks/time.js';
import { parseImport, importSummary, exportText } from './decks/ptcgl.js';
import { previewRows, confirmCopy } from './decks/import-view.js';
import { readCache, writeCache, diffDecks, addPending, mergeAccount, mergeCaches, flush, createAccountClient, cacheKey } from './decks/account-store.js';
import { promptFor, onDeviceOnly, keep, afterAdd, syncPayload } from './decks/sync.js';

const IMAGE_BASE = 'https://assets.tcgdex.net/en/';
const SAFE_IMAGE = /^[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/;

const root = document.querySelector('[data-dk-page]');
if (root) boot(root);

function boot(page) {
    const copy = JSON.parse(page.querySelector('[data-dk-copy]').textContent);
    const $ = (selector, within = page) => within.querySelector(selector);
    const now = () => new Date().toISOString();

    const storage = (() => {
        try {
            return window.localStorage;
        } catch {
            return null;
        }
    })();

    // Signed out, the account caches are left alone here: only the page after an explicit logout clears them
    // (app.js), so an expired session keeps the edits still waiting to be sent.
    const user = page.dataset.account || null;

    // ---- the decks: what storage holds, or what is in memory when it cannot hold them. Signed in: the account
    // cache, until the account itself has answered.
    const cached = user ? readCache(storage, user) : null;
    const first = user ? { ok: true, collection: cached.collection, dropped: { decks: 0, cards: 0 } } : load(storage);
    let memory = user ? { collection: cached.collection, saved: true } : startState(first, unstash(window));
    let pending = user ? cached.pending : null;

    // A hand-over means the last page could not save, so say so here as well until a save works.
    const notices = { load: first.ok ? null : first.reason, dropped: first.ok ? first.dropped.cards + first.dropped.decks : 0, save: memory.saved ? null : (first.ok ? 'unavailable' : null), index: false, account: null, messages: {} };
    const noticeBox = $('[data-dk-notices]');
    const renderNotices = () => {
        const keys = [];
        if (notices.load) keys.push(notices.load);
        else if (notices.dropped === 1) keys.push('dropped-one');
        else if (notices.dropped > 1) keys.push('dropped-many');
        if (notices.save && notices.save !== notices.load) keys.push(notices.save);
        if (notices.index) keys.push('index-failed');
        if (notices.account) keys.push(notices.account);
        if (notices.messages['account-message']) keys.push('account-message');

        noticeBox.replaceChildren(...keys.map((key) => {
            const node = $(`template[data-dk-notice="${key}"]`).content.cloneNode(true);
            const n = node.querySelector('[data-dk-n]');
            if (n) n.textContent = String(notices.dropped);
            const msg = node.querySelector('[data-dk-msg]');
            if (msg) msg.textContent = notices.messages[key] ?? '';

            return node;
        }));
    };

    /** Applies an edit to what storage holds now and keeps the in-memory copy in step. Returns whether it was saved. */
    const commit = (change) => {
        if (user) return commitToAccount(change);
        const result = update(storage, change, memory);
        memory = { collection: result.collection, saved: result.saved };
        notices.save = result.saved ? null : (result.reason === 'full' ? 'full' : 'unavailable');
        renderNotices();

        return result.saved;
    };

    const live = $('[data-dk-live]');
    const announce = (text) => {
        live.textContent = '';
        requestAnimationFrame(() => { live.textContent = text; });
    };
    const say = (key, text) => {
        notices.messages[key] = text;
        renderNotices();
    };

    // ---- account mode (signed in)
    const accountCopy = (() => {
        const el = page.querySelector('[data-dk-account-copy]');

        return el ? JSON.parse(el.textContent) : null;
    })();
    const api = user ? createAccountClient({ fetch: (...args) => window.fetch(...args), csrf: document.querySelector('meta[name="csrf-token"]')?.content ?? '', base: page.dataset.decksBase }) : null;
    let accountReady = !user;
    let pushTimer = null;
    let retryTimer = null;
    let pushing = false;
    const askedKey = `amigo-tcg-decks:asked:${user}`;
    const readAsked = () => {
        try {
            return JSON.parse(storage?.getItem(askedKey) ?? 'null');
        } catch {
            return null;
        }
    };
    const writeAsked = (value) => {
        try {
            storage?.setItem(askedKey, JSON.stringify(value));
        } catch {
            // the question may come back next time; nothing is lost
        }
    };
    const anonymous = () => load(storage).collection;
    const saveCache = () => writeCache(storage, user, memory.collection, pending);
    const plural = (pair, n) => fill(n === 1 ? pair.one : pair.other, { n });

    function commitToAccount(change) {
        const before = memory.collection;
        const after = change(before);
        pending = addPending(pending, diffDecks(before, after));
        memory = { collection: after, saved: true };
        // A result line from the last Add is about the past once the decks are edited.
        if (notices.messages['account-message']) say('account-message', '');
        saveCache();
        schedulePush();

        return true;
    }
    function schedulePush(delay = 400) {
        clearTimeout(pushTimer);
        pushTimer = setTimeout(push, delay);
    }
    async function push() {
        if (pushing) {
            schedulePush();

            return;
        }
        if (!pending.save.length && !pending.del.length) return;
        pushing = true;
        const sent = memory.collection;
        const result = await flush(api, sent, pending);
        pushing = false;
        // Edits made while the request was out are queued again, so none is lost.
        pending = addPending(result.pending, diffDecks(sent, memory.collection));
        saveCache();
        notices.account = result.error ? `account-${result.error}` : (result.rejected.length ? 'account-rejected' : null);
        notices.messages['account-rejected'] = result.rejected[0]?.message ?? '';
        renderNotices();
        clearTimeout(retryTimer);
        if (result.error === 'offline') retryTimer = setTimeout(push, 15000);
    }
    async function loadAccount() {
        notices.account = null;
        const result = await api.list();
        if (result.ok && Array.isArray(result.data?.decks)) {
            memory = { collection: mergeAccount(result.data.decks, { collection: memory.collection, pending }), saved: true };
            saveCache();
        } else {
            notices.account = result.status === 401 || result.status === 419 ? 'account-signed-out' : 'account-load';
        }
        accountReady = true;
        renderNotices();
        page.dispatchEvent(new CustomEvent('dk:reload'));
        if (result.ok) {
            askOnce();
            schedulePush(0);
        }
    }

    // Adds browser decks to the account in one request; on success they leave the browser's own store.
    async function addToAccount(decks) {
        const result = await api.sync(syncPayload(decks));
        if (!result.ok || !Array.isArray(result.data?.decks)) {
            say('account-message', result.status === 422 && typeof result.data?.message === 'string' ? result.data.message : accountCopy.addFailed);

            return false;
        }
        memory = { collection: mergeAccount(result.data.decks, { collection: memory.collection, pending }), saved: true };
        saveCache();
        update(storage, (c) => afterAdd(c, decks.map((d) => d.id)), null);
        const report = result.data.report ?? { added: [], earlierCopies: [] };
        const text = plural(accountCopy.added, report.added.length) + (report.earlierCopies.length ? plural(accountCopy.copies, report.earlierCopies.length) : '');
        say('account-message', text);
        announce(text);
        page.dispatchEvent(new CustomEvent('dk:reload'));

        return true;
    }

    // The question at login, once (D19): nothing is sent before the answer.
    const askDialog = $('#dk-ask');
    let offered = [];
    function askOnce() {
        if (!askDialog) return;
        const decision = promptFor(anonymous(), memory.collection, readAsked());
        if (!decision.ask) return;
        offered = decision.offer;
        $('[data-dk-ask-text]', askDialog).textContent = plural(accountCopy.ask, offered.length);
        $('[data-dk-ask-list]', askDialog).replaceChildren(...offered.map((d) => {
            const li = document.createElement('li');
            li.textContent = d.name;

            return li;
        }));
        openDialog(askDialog, document.activeElement);
    }
    if (askDialog) {
        const addButton = $('[data-dk-ask-add]', askDialog);
        addButton.addEventListener('click', async () => {
            addButton.disabled = true;
            await addToAccount(offered);
            addButton.disabled = false;
            closeDialog(askDialog);
        });
        $('[data-dk-ask-keep]', askDialog).addEventListener('click', () => {
            writeAsked(keep(readAsked(), offered));
            closeDialog(askDialog);
            announce(accountCopy.kept);
            page.dispatchEvent(new CustomEvent('dk:reload'));
        });
    }
    if (user) {
        page.addEventListener('click', (event) => {
            if (event.target.closest('[data-dk-account-retry]')) schedulePush(0);
            if (event.target.closest('[data-dk-account-reload]')) loadAccount();
        });
        window.addEventListener('online', () => schedulePush(0));
    }

    // ---- the card index
    const loader = createIndexLoader((url) => fetch(url, { credentials: 'omit' }), page.dataset.indexUrl);
    let index = null;
    let ready = false;
    const loadIndex = async () => {
        notices.index = false;
        try {
            index = await loader.load();
        } catch {
            index = null;
            notices.index = true;
        }
        renderNotices();
        page.dispatchEvent(new CustomEvent('dk:index'));
    };
    page.addEventListener('click', (event) => {
        if (event.target.closest('[data-dk-retry]')) loadIndex();
    });

    // ---- dialogs that rename (both pages)
    const renameDialog = $('#dk-rename');
    const renameForm = $('[data-dk-rename-form]', renameDialog);
    const renameInput = $('#dk-rename-name');
    const clearFieldError = () => {
        const field = $('[data-dk-rename-field] .ui-field', renameDialog);
        field.classList.remove('ui-field--invalid');
        field.querySelector('.ui-field__error')?.remove();
        renameInput.removeAttribute('aria-describedby');
        renameInput.removeAttribute('aria-invalid');
    };
    const showFieldError = (message) => {
        clearFieldError();
        const field = $('[data-dk-rename-field] .ui-field', renameDialog);
        const error = document.createElement('p');
        error.className = 'ui-field__error';
        error.id = 'dk-rename-name-error';
        error.setAttribute('role', 'alert');
        error.textContent = message;
        field.classList.add('ui-field--invalid');
        field.append(error);
        renameInput.setAttribute('aria-describedby', error.id);
        renameInput.setAttribute('aria-invalid', 'true');
    };
    renameInput.addEventListener('input', clearFieldError);
    let renaming = { id: null, done: () => {} };
    const askRename = (deck, opener, done) => {
        renaming = { id: deck.id, done };
        clearFieldError();
        renameInput.value = deck.name;
        openDialog(renameDialog, opener);
        renameInput.focus();
        renameInput.select();
    };
    renameForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const clean = cleanName(renameInput.value, '');
        if (!clean) {
            showFieldError(copy.nameEmpty);
            renameInput.focus();

            return;
        }
        commit((c) => renameDeck(c, renaming.id, clean, now()));
        closeDialog(renameDialog);
        renaming.done();
    });

    window.addEventListener('storage', (event) => {
        if (event.storageArea !== storage) return;
        if (user) {
            // Another tab of this account changed the cache: merge it, keeping this tab's unsent edits. A push in
            // flight re-queues anything that changed under it (push() diffs what it sent against memory).
            if (event.key === cacheKey(user)) {
                const theirs = readCache(storage, user);
                const merged = mergeCaches({ collection: memory.collection, pending }, theirs);
                memory = { collection: merged.collection, saved: true };
                pending = merged.pending;
                // Write back only what the other tab lacks, so two tabs never echo the same state at each other.
                if (JSON.stringify(merged) !== JSON.stringify(theirs)) saveCache();
                if (pending.save.length || pending.del.length) schedulePush();
                page.dispatchEvent(new CustomEvent('dk:reload'));
            }

            return;
        }
        if (!shouldReloadOnStorage(event.key, ready, memory.saved)) return;
        const again = load(storage);
        memory = { collection: again.collection, saved: again.ok };
        page.dispatchEvent(new CustomEvent('dk:reload'));
    });

    if (page.dataset.dkPage === 'list') list();
    else editor();
    ready = true;
    if (user) loadAccount();

    // ================= /decks =================
    /**
     * The import dialog (partials/import-dialog): paste, preview every line, confirm. The form's data-mode says
     * what confirming does: 'create' a new named deck on the list, 'replace' the open deck's cards in the editor.
     * Pasted text only reaches the page through textContent.
     */
    function wireImport({ deckCards, onConfirm }) {
        const dialog = $('#dk-import');
        const form = $('[data-dk-import-form]', dialog);
        const mode = form.dataset.mode;
        const text = $('#dk-import-text');
        const error = $('[data-dk-import-error]', dialog);
        const result = $('[data-dk-import-result]', dialog);
        const lines = $('[data-dk-import-lines]', dialog);
        const name = $('#dk-import-name');
        const confirm = $('[data-dk-import-confirm]', dialog);
        let preview = null;

        const fail = (message) => {
            error.textContent = message;
            error.hidden = false;
            result.hidden = true;
            preview = null;
        };
        const runPreview = () => {
            error.hidden = true;
            if (!index) {
                fail(copy.import.needIndex);

                return;
            }
            const parsed = parseImport(text.value, index.cards);
            if (parsed.error && parsed.lines.length === 0) {
                fail(copy.import.errors[parsed.error]);

                return;
            }
            preview = parsed;
            lines.replaceChildren(...previewRows(parsed, copy.import).map((row) => {
                const li = document.createElement('li');
                li.dataset.state = row.state;
                const qty = document.createElement('span');
                qty.className = 'dk-import-qty';
                qty.textContent = row.qty;
                const label = document.createElement('span');
                label.className = 'dk-import-name';
                label.textContent = row.name;
                const state = document.createElement('span');
                state.className = 'dk-import-state';
                state.textContent = row.label;
                li.append(qty, label, state);

                return li;
            }));
            const nothing = parsed.acceptedTotal === 0;
            const words = confirmCopy(parsed, { mode, deckCards: deckCards() }, copy.import.confirm);
            $('[data-dk-import-summary]', dialog).textContent = words.summary;
            confirm.textContent = words.button;
            confirm.hidden = nothing;
            if (name) name.closest('.ui-field').hidden = nothing;
            result.hidden = false;
            announce(copy.import.announce);
        };
        page.addEventListener('click', (event) => {
            const opener = event.target.closest('[data-dk-import]');
            if (!opener) return;
            text.value = '';
            error.hidden = true;
            result.hidden = true;
            if (name) name.value = copy.import.defaultName;
            preview = null;
            openDialog(dialog, opener);
            text.focus();
        });
        $('[data-dk-import-preview]', dialog).addEventListener('click', runPreview);
        text.addEventListener('input', () => {
            // A preview of text that has since changed would import a different deck from the one shown.
            preview = null;
            result.hidden = true;
        });
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            if (!preview || preview.acceptedTotal === 0) return;
            const confirmed = preview;
            closeDialog(dialog);
            onConfirm(confirmed, name ? name.value : '');
        });
    }

    function list() {
        const listEl = $('[data-dk-list]');
        const emptyEl = $('[data-dk-empty]');
        const headNew = $('.dk-head [data-dk-new]');
        const template = $('template[data-dk-row]');
        const newDialog = $('#dk-new');
        const newInput = $('#dk-new-name');
        const deleteDialog = $('#dk-delete');
        let deleting = null;

        const status = (deck) => {
            const span = document.createElement('span');
            span.className = 'dk-status';
            if (notices.index) return null;
            if (!index) {
                const skeleton = document.createElement('span');
                skeleton.className = 'dk-skel';
                skeleton.setAttribute('aria-hidden', 'true');
                const label = document.createElement('span');
                label.className = 'sr-only';
                label.textContent = copy.loading;
                span.append(skeleton, label);

                return span;
            }
            const view = deckView(deck.cards, index.lookup);
            if (view.legal) {
                span.textContent = copy.legal;
            } else {
                span.classList.add('dk-status--fix');
                span.textContent = fill(copy.toFix, { n: view.issues.length });
            }

            return span;
        };

        const rowFor = (deck) => {
            const li = template.content.firstElementChild.cloneNode(true);
            li.dataset.id = deck.id;
            const name = $('[data-dk-name]', li);
            name.textContent = deck.name;
            name.href = `${page.dataset.editorBase}/${encodeURIComponent(deck.id)}`;
            const total = deck.cards.reduce((n, e) => n + e.q, 0);
            $('[data-dk-cards]', li).textContent = fill(total === 1 ? copy.cardCount.one : copy.cardCount.other, { n: total });
            $('[data-dk-edited]', li).textContent = fill(copy.edited, { time: editedAgo(deck.updatedAt) });
            const slot = $('[data-dk-status]', li);
            const next = status(deck);
            if (next) slot.replaceWith(next);
            else slot.remove();

            return li;
        };

        const device = $('[data-dk-device]');
        const renderDevice = () => {
            if (!device) return;
            const decks = accountReady ? onDeviceOnly(anonymous(), memory.collection) : [];
            device.hidden = decks.length === 0;
            if (!decks.length) return;
            $('[data-dk-device-title]', device).textContent = plural(accountCopy.device, decks.length);
            $('[data-dk-device-list]', device).replaceChildren(...decks.map((d) => {
                const li = document.createElement('li');
                li.textContent = d.name;

                return li;
            }));
        };
        if (device) {
            const deviceAdd = $('[data-dk-device-add]', device);
            deviceAdd.addEventListener('click', async () => {
                deviceAdd.disabled = true;
                await addToAccount(onDeviceOnly(anonymous(), memory.collection));
                deviceAdd.disabled = false;
            });
        }

        const render = () => {
            renderDevice();
            const decks = sortedByEdit(memory.collection);
            headNew.hidden = decks.length === 0;
            emptyEl.hidden = decks.length > 0;
            listEl.hidden = decks.length === 0;
            listEl.replaceChildren(...decks.map(rowFor));
            document.title = copy.title;
        };
        render();
        loadIndex();
        page.addEventListener('dk:index', render);
        page.addEventListener('dk:reload', render);

        const focusRow = (id, selector) => (listEl.querySelector(`li[data-id="${CSS.escape(id)}"] ${selector}`) ?? headNew)?.focus();

        page.addEventListener('click', (event) => {
            const openNew = event.target.closest('[data-dk-new]');
            if (openNew) {
                newInput.value = copy.newDeckName;
                openDialog(newDialog, openNew);
                newInput.focus();
                newInput.select();

                return;
            }
            const row = event.target.closest('li[data-id]');
            if (!row) return;
            const deck = findDeck(memory.collection, row.dataset.id);
            if (!deck.found) return;

            if (event.target.closest('[data-dk-rename]')) {
                askRename(deck.deck, event.target.closest('button'), () => {
                    render();
                    announce(copy.announce.renamed);
                    focusRow(deck.deck.id, '[data-dk-rename]');
                });
            } else if (event.target.closest('[data-dk-duplicate]')) {
                commit((c) => duplicateDeck(c, deck.deck.id, newId(), now()));
                render();
                announce(copy.announce.duplicated);
                focusRow(deck.deck.id, '[data-dk-duplicate]');
            } else if (event.target.closest('[data-dk-delete]')) {
                deleting = deck.deck.id;
                $('[data-dk-delete-name]', deleteDialog).textContent = deck.deck.name;
                openDialog(deleteDialog, event.target.closest('button'));
            }
        });

        $('[data-dk-new-form]', newDialog).addEventListener('submit', (event) => {
            event.preventDefault();
            const id = newId();
            commit((c) => createDeck(c, { id, name: cleanName(newInput.value, copy.newDeckName) }, now()));
            closeDialog(newDialog);
            // Storage that cannot keep the deck still has to reach the editor page: hand it over.
            if (!memory.saved) stash(window, memory.collection);
            window.location.assign(`${page.dataset.editorBase}/${encodeURIComponent(id)}`);
        });

        // ---- import from Pokémon TCG Live: paste, preview every line, then create the deck
        wireImport({
            deckCards: () => 0,
            onConfirm: (preview, name) => {
                const id = newId();
                commit((c) => createDeck(c, { id, name: cleanName(name, copy.import.defaultName), cards: preview.deck }, now()));
                if (!memory.saved) stash(window, memory.collection);
                window.location.assign(`${page.dataset.editorBase}/${encodeURIComponent(id)}`);
            },
        });

        $('[data-dk-delete-confirm]', deleteDialog).addEventListener('click', () => {
            const rows = [...listEl.querySelectorAll('li[data-id]')];
            const at = rows.findIndex((r) => r.dataset.id === deleting);
            commit((c) => deleteDeck(c, deleting));
            closeDialog(deleteDialog);
            render();
            announce(copy.announce.deleted);
            const remaining = [...listEl.querySelectorAll('li[data-id]')];
            (remaining[Math.min(at, remaining.length - 1)]?.querySelector('[data-dk-name]') ?? $('[data-dk-new]:not([hidden])'))?.focus();
        });
    }

    // ================= /decks/{id} =================
    function editor() {
        const id = page.dataset.deckId;
        const missing = $('[data-dk-missing]');
        const editorEl = $('[data-dk-editor]');
        const title = $('[data-dk-title]');
        const count = $('[data-dk-count]');
        const tabCount = $('[data-dk-tab-count]');
        const ed = $('[data-dk-ed]');
        const input = $('#dk-q');
        const results = $('[data-dk-results]');
        const flash = $('[data-dk-flash]');
        const panel = $('#dk-panel-deck');
        const statusEl = $('[data-dk-status]');
        const statusText = $('[data-dk-status-text]');
        const statusMore = $('[data-dk-status-more]');
        const issuesEl = $('[data-dk-issues]');
        const strip = $('[data-dk-strip]');
        const dockStatus = $('[data-dk-dock-status]');
        const deckList = $('[data-dk-deck-list]');
        const groupsEl = $('[data-dk-groups]');
        const emptyEl = $('[data-dk-empty]');
        const actionsButton = $('[data-dk-actions]');
        const actionsList = $('[data-dk-actions-list]');
        const tileTemplate = $('template[data-dk-tile]');
        const deckTemplate = $('template[data-dk-deck-row]');
        const groupTemplate = $('template[data-dk-group]');
        const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
        let query = '';
        // The kind filter: '' for every kind, or 'P', 'T', 'E'.
        let kindFilter = '';
        let issuesOpen = false;
        // The printing just added, so its deck row can be shown and briefly marked.
        let addedKey = null;
        let flashTimer = null;
        let foundTimer = null;
        // Every match of the current query, and how many of them are drawn so far.
        let found = [];
        let shown = 0;
        let drawn = null;
        let moreObserver = null;
        // Deck sections the player folded away. Not kept between visits: every page load starts with all open.
        const collapsed = new Set();
        let focusSpec = null;

        const thumb = (el, card) => {
            el.replaceChildren();
            if (card?.i && SAFE_IMAGE.test(card.i)) {
                const img = document.createElement('img');
                img.alt = '';
                img.loading = 'lazy';
                img.decoding = 'async';
                img.src = `${IMAGE_BASE}${card.i}/low.webp`;
                img.addEventListener('error', () => {
                    img.remove();
                    el.textContent = copy.noImage;
                });
                el.append(img);
            } else {
                el.textContent = copy.noImage;
            }
        };
        const markAndCode = (li, card, entry) => {
            $('[data-dk-code]', li).textContent = `${entry.s} ${entry.c}`;
            const mark = $('[data-dk-mark]', li);
            if (card?.m) {
                mark.textContent = card.m;
                mark.hidden = false;
            }
        };
        const skeleton = () => {
            const wrap = document.createElement('div');
            wrap.setAttribute('aria-hidden', 'true');
            for (let i = 0; i < 3; i++) {
                const bar = document.createElement('div');
                bar.className = 'dk-ed-skel';
                wrap.append(bar);
            }
            const label = document.createElement('p');
            label.className = 'sr-only';
            label.textContent = copy.loading;

            return [wrap, label];
        };
        // The "cannot add" note floats at the foot of the search column, so it is seen from any depth of the results,
        // and goes away on its own; the live region has already read it out.
        const say = (message) => {
            clearTimeout(flashTimer);
            flash.replaceChildren();
            if (!message) return;
            const note = document.createElement('div');
            note.className = 'ui-notice ui-notice--warning';
            note.setAttribute('role', 'status');
            note.textContent = message;
            flash.append(note);
            flashTimer = setTimeout(() => flash.replaceChildren(), 3200);
        };
        const shake = (el) => {
            if (!el || reducedMotion.matches) return;
            el.classList.remove('dk-shake');
            void el.offsetWidth;
            el.classList.add('dk-shake');
        };
        const cardsOf = () => {
            const deck = findDeck(memory.collection, id);

            return deck.found ? deck.deck.cards : [];
        };
        const blockedMessage = (blocked, card) => fill(copy.blocked[blocked], { name: card?.n ?? '' });

        const deckRow = (entry, card) => {
            const li = deckTemplate.content.firstElementChild.cloneNode(true);
            li.dataset.key = `${entry.s}|${entry.c}`;
            const label = card ? card.n : `${entry.s} ${entry.c}`;
            $('[data-dk-card-name]', li).textContent = label;
            markAndCode(li, card, entry);
            const art = $('[data-dk-thumb]', li);
            thumb(art, card);
            if (card) {
                art.dataset.dkZoom = li.dataset.key;
                art.setAttribute('aria-label', fill(copy.zoomLabel, { name: card.n, set: card.s, number: card.c }));
            } else {
                // A card the index lost has nothing to show large: its art is a picture, not a control.
                const still = document.createElement('span');
                still.className = art.className;
                still.replaceChildren(...art.childNodes);
                art.replaceWith(still);
            }
            if (card) {
                const qty = $('[data-dk-qty-input]', li);
                qty.value = String(entry.q);
                qty.setAttribute('aria-label', fill(copy.copiesOf, { name: label }));
                $('[data-dk-minus]', li).setAttribute('aria-label', fill(copy.removeOne, { name: label }));
                $('[data-dk-plus]', li).setAttribute('aria-label', fill(copy.addOne, { name: label }));
            } else {
                $('[data-dk-qty]', li).hidden = true;
                const note = $('[data-dk-gone-note]', li);
                note.textContent = copy.unavailableCard;
                note.hidden = false;
                li.classList.add('dk-ed-gone');
                const remove = $('[data-dk-remove]', li);
                remove.textContent = copy.remove;
                remove.setAttribute('aria-label', fill(copy.removeUnavailable, { name: label }));
                remove.hidden = false;
            }

            return li;
        };

        const showTotal = (total) => {
            count.textContent = String(total);
            tabCount.textContent = String(total);
            strip.style.transform = `scaleX(${Math.min(total / 60, 1)})`;
            panel.classList.toggle('dk-panel--full', total === 60);
        };
        // One status line: legal, or the first issue with "+n" disclosing the rest. Hidden while the deck is empty
        // (the empty note says what to do) and while the card list is not there to check against.
        const showStatus = (status) => {
            statusEl.hidden = !status;
            dockStatus.dataset.state = status ? (status.legal ? 'ok' : 'warn') : '';
            if (!status) {
                issuesEl.hidden = true;

                return;
            }
            statusEl.dataset.state = status.legal ? 'ok' : 'warn';
            statusText.textContent = status.legal ? copy.legal : status.first;
            const rest = status.legal ? [] : status.rest;
            if (!rest.length) issuesOpen = false;
            statusMore.hidden = rest.length === 0;
            statusMore.textContent = fill(copy.statusMore, { n: rest.length });
            statusMore.setAttribute('aria-label', fill(copy.moreIssues, { n: rest.length }));
            statusMore.setAttribute('aria-expanded', String(issuesOpen));
            issuesEl.replaceChildren(...rest.map((message) => {
                const item = document.createElement('li');
                item.textContent = message;

                return item;
            }));
            issuesEl.hidden = !issuesOpen;
        };
        const fan = (el, entries) => {
            el.replaceChildren(...entries
                .map((entry) => index.lookup(entry.s, entry.c))
                .filter((card) => card?.i && SAFE_IMAGE.test(card.i))
                .slice(0, 3)
                .map((card) => {
                    const img = document.createElement('img');
                    img.alt = '';
                    img.loading = 'lazy';
                    img.decoding = 'async';
                    img.src = `${IMAGE_BASE}${card.i}/low.webp`;
                    img.addEventListener('error', () => img.remove());

                    return img;
                }));
        };

        const renderDeck = (deck) => {
            if (notices.index) {
                showStatus(null);
                groupsEl.replaceChildren();
                emptyEl.hidden = true;
                count.textContent = '';
                tabCount.textContent = '';

                return;
            }
            if (!index) {
                groupsEl.replaceChildren(...skeleton());
                emptyEl.hidden = true;
                showStatus(null);
                showTotal(deck.cards.reduce((n, e) => n + e.q, 0));

                return;
            }

            const view = deckView(deck.cards, index.lookup);
            showTotal(view.total);
            emptyEl.hidden = deck.cards.length > 0;
            showStatus(deck.cards.length ? deckStatus(view) : null);

            const groups = [['P', view.sorted.pokemon], ['T', view.sorted.trainer], ['E', view.sorted.energy], ['gone', view.sorted.unavailable]];
            // A section that empties forgets it was folded, so it comes back open.
            for (const [kind, entries] of groups) if (!entries.length) collapsed.delete(kind);
            groupsEl.replaceChildren(...groups.filter(([, entries]) => entries.length).map(([kind, entries]) => {
                const group = groupTemplate.content.firstElementChild.cloneNode(true);
                group.dataset.kind = kind;
                $('[data-dk-group-name]', group).textContent = copy.groups[kind];
                $('[data-dk-group-count]', group).textContent = String(entries.reduce((n, e) => n + e.q, 0));
                const list = $('[data-dk-group-list]', group);
                list.id = `dk-group-${kind}`;
                list.replaceChildren(...entries.map((entry) => deckRow(entry, index.lookup(entry.s, entry.c))));
                const toggle = $('[data-dk-group-toggle]', group);
                toggle.setAttribute('aria-controls', list.id);
                fan($('[data-dk-fan]', group), entries);
                showSection(group, !collapsed.has(kind));

                return group;
            }));

            // The row just added is brought into view inside the deck list and briefly marked.
            if (addedKey) {
                const row = [...groupsEl.querySelectorAll('li[data-key]')].find((r) => r.dataset.key === addedKey);
                addedKey = null;
                if (row) {
                    row.classList.add('dk-ed-row--added');
                    if (row.getClientRects().length) row.scrollIntoView({ block: 'nearest', behavior: reducedMotion.matches ? 'auto' : 'smooth' });
                }
            }
        };

        function showSection(group, open) {
            $('[data-dk-group-toggle]', group).setAttribute('aria-expanded', String(open));
            $('[data-dk-group-list]', group).hidden = !open;
        }

        const renderResults = () => {
            // A redraw of the same query and kind (the index arrived again, another tab changed the decks) keeps the
            // depth the player had scrolled to; a new query or kind starts at the first batch.
            const keep = keptDepth(drawn, { query, kind: kindFilter }, shown);
            moreObserver?.disconnect();
            found = [];
            shown = 0;
            drawn = null;
            if (notices.index) {
                results.replaceChildren();

                return;
            }
            if (!index) {
                results.replaceChildren(...skeleton());

                return;
            }
            if (query.trim() === '' && !kindFilter) {
                results.replaceChildren(...emptySearch());

                return;
            }
            found = searchCards(index.cards, query, { kind: kindFilter });
            drawn = { query, kind: kindFilter };
            if (!found.length) {
                const none = document.createElement('p');
                none.className = 'dk-ed-hint';
                none.textContent = fill(copy.noMatch, { query: query.trim() });
                results.replaceChildren(none);

                return;
            }
            const ul = document.createElement('ul');
            ul.className = 'dk-ed-grid';
            const more = document.createElement('button');
            more.type = 'button';
            more.className = 'dk-ed-more';
            more.dataset.dkMore = '';
            const status = document.createElement('p');
            status.className = 'sr-only';
            status.setAttribute('role', 'status');
            results.replaceChildren(status, ul, more);
            do drawMore(); while (shown < keep && shown < found.length);
            clearTimeout(foundTimer);
            const total = found.length;
            foundTimer = setTimeout(() => { status.textContent = fill(copy.found, { n: total }); }, 400);
        };

        // No query and no kind: say what to do and offer a few searches, three staples and up to three of the
        // deck's own names (another printing of a card already in the deck is a common look-up).
        const emptySearch = () => {
            const hint = document.createElement('p');
            hint.className = 'dk-ed-hint';
            hint.textContent = copy.typePrompt;
            const names = [...new Set(cardsOf().map((e) => index.lookup(e.s, e.c)?.n).filter(Boolean))].slice(0, 3);
            const tries = [...new Set([...copy.suggest, ...names])];
            const group = document.createElement('div');
            group.className = 'dk-ed-suggest';
            group.setAttribute('role', 'group');
            group.setAttribute('aria-label', copy.suggestLabel);
            group.append(...tries.map((name) => {
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'dk-chip';
                chip.dataset.dkTry = name;
                chip.textContent = name;

                return chip;
            }));

            return [hint, group];
        };

        // A tile's count, its remove control and whether add is allowed follow the deck; they are set in place so
        // an edit never redraws the results (that would drop the focus and announce the result count again).
        const syncTile = (li, cards) => {
            const card = index.lookup(li.dataset.s, li.dataset.c);
            if (!card) return;
            const q = cards.find((e) => e.s === card.s && e.c === card.c)?.q ?? 0;
            const badge = $('[data-dk-badge]', li);
            badge.hidden = q === 0;
            if (q) {
                const digits = document.createElement('span');
                digits.setAttribute('aria-hidden', 'true');
                digits.textContent = String(q);
                const said = document.createElement('span');
                said.className = 'sr-only';
                said.textContent = fill(copy.inDeck, { n: q });
                badge.replaceChildren(digits, said);
            }
            const sub = $('[data-dk-sub]', li);
            const add = $('[data-dk-add]', li);
            if (!q && document.activeElement === sub) add.focus();
            sub.hidden = q === 0;
            const blocked = addBlocked(cards, card, index.lookup);
            if (blocked) add.setAttribute('aria-disabled', 'true');
            else add.removeAttribute('aria-disabled');
            li.classList.toggle('dk-tile--maxed', blocked === 'copies');
        };
        const syncTiles = () => {
            if (!index) return;
            const cards = cardsOf();
            results.querySelectorAll('li[data-s]').forEach((li) => syncTile(li, cards));
        };

        const resultRow = (card) => {
            const li = tileTemplate.content.firstElementChild.cloneNode(true);
            li.dataset.s = card.s;
            li.dataset.c = card.c;
            $('[data-dk-card-name]', li).textContent = card.n;
            markAndCode(li, card, card);
            const art = $('[data-dk-thumb]', li);
            thumb(art, card);
            art.dataset.dkZoom = `${card.s}|${card.c}`;
            art.setAttribute('aria-label', fill(copy.zoomLabel, { name: card.n, set: card.s, number: card.c }));
            $('[data-dk-add]', li).setAttribute('aria-label', fill(copy.addLabel, { name: card.n, set: card.s, number: card.c }));
            $('[data-dk-sub]', li).setAttribute('aria-label', fill(copy.removeOne, { name: card.n }));
            syncTile(li, cardsOf());

            return li;
        };

        /**
         * Appends the next batch of matches to the drawn ones (rows already drawn, and the focus, stay put) and
         * updates the Show more button. The button loads a batch on its own when it scrolls into view.
         */
        function drawMore({ focusFirst = false } = {}) {
            const ul = $('.dk-ed-grid', results);
            const more = $('[data-dk-more]', results);
            if (!ul || !more) return;
            const { items, left } = nextBatch(found, shown);
            const rows = items.map(resultRow);
            ul.append(...rows);
            shown += items.length;
            more.textContent = fill(copy.showMore, { n: left });
            more.hidden = left === 0;
            if (focusFirst) $('[data-dk-add]', rows[0])?.focus();
            moreObserver?.disconnect();
            if (left > 0 && 'IntersectionObserver' in window) {
                moreObserver = new IntersectionObserver((entries) => {
                    if (entries.some((entry) => entry.isIntersecting)) drawMore();
                });
                moreObserver.observe(more);
            }
        }

        const restoreFocus = () => {
            if (!focusSpec) return;
            const { key, kind, at } = focusSpec;
            focusSpec = null;
            const rows = [...groupsEl.querySelectorAll('li[data-key]')];
            const row = rows.find((r) => r.dataset.key === key) ?? rows[Math.min(at, rows.length - 1)];
            const selector = { plus: '[data-dk-plus]', minus: '[data-dk-minus]', input: '[data-dk-qty-input]', remove: '[data-dk-remove]' }[kind];
            // A neighbour row may not have the same control (an unavailable card has no quantity), and a hidden
            // control cannot take focus, so land on the first one that is actually shown.
            const candidates = row ? [selector, '[data-dk-plus]', '[data-dk-remove]'].map((s) => row.querySelector(s)) : [];
            (candidates.find((el) => el && el.getClientRects().length) ?? input).focus();
        };

        // The result list does not depend on the deck, so an edit leaves it alone: rebuilding it would drop the
        // focus from the Add button just pressed and announce the result count again.
        const render = ({ results: rebuildResults = true } = {}) => {
            const deck = findDeck(memory.collection, id);
            if (!deck.found && !accountReady) {
                // Signed in, the account has not answered yet: the deck may still arrive.
                missing.hidden = true;
                editorEl.hidden = true;

                return;
            }
            missing.hidden = deck.found;
            editorEl.hidden = !deck.found;
            if (!deck.found) {
                document.title = $('h1', missing).textContent + copy.titleSuffix;

                return;
            }
            title.textContent = deck.deck.name;
            document.title = deck.deck.name + copy.titleSuffix;
            input.disabled = !index;
            renderDeck(deck.deck);
            if (rebuildResults) renderResults();
            else syncTiles();
            restoreFocus();
        };
        render();
        loadIndex();
        page.addEventListener('dk:index', () => render());
        page.addEventListener('dk:reload', () => render());

        const rowFocus = (li, kind) => {
            const rows = [...groupsEl.querySelectorAll('li[data-key]')];
            focusSpec = { key: li.dataset.key, kind, at: rows.indexOf(li) };
        };
        const afterEdit = (saved, blockedMessageText) => {
            say(blockedMessageText ?? '');
            // "Deck saved" would contradict the notice that nothing was kept.
            if (blockedMessageText || saved) announce(blockedMessageText ?? copy.saved);
            render({ results: false });
        };
        const add = (card, li = null, tile = null) => {
            // The card's section opens, so the change is in view.
            collapsed.delete(card.k);
            let blocked;
            const saved = commit((c) => {
                const result = addToDeck(c, id, card, index.lookup, now());
                blocked = result.blocked;

                return result.collection;
            });
            if (li) rowFocus(li, 'plus');
            if (blocked) shake(tile ?? li);
            else addedKey = `${card.s}|${card.c}`;
            afterEdit(saved, blocked ? blockedMessage(blocked, card) : null);

            return blocked;
        };

        // ---- the card zoom: the card large, stepping through the list it was opened from (the drawn results, or
        // the deck in its order), with the copies control. Edits redraw the panes behind it as usual.
        const zoomDialog = $('#dk-zoom');
        const zoomCard = $('[data-dk-zoom-card]', zoomDialog);
        const zoomTitle = $('[data-dk-zoom-title]', zoomDialog);
        const zoomMeta = $('[data-dk-zoom-meta]', zoomDialog);
        const zoomCount = $('[data-dk-zoom-count]', zoomDialog);
        const zoomMinus = $('[data-dk-zoom-minus]', zoomDialog);
        const zoomPlus = $('[data-dk-zoom-plus]', zoomDialog);
        const zoomNote = $('[data-dk-zoom-note]', zoomDialog);
        const zoomPrev = $('[data-dk-zoom-prev]', zoomDialog);
        const zoomNext = $('[data-dk-zoom-next]', zoomDialog);
        const zoomClose = $('[data-dialog-close]', zoomDialog);
        let zoomList = [];
        let zoomAt = 0;
        let zoomOpenerKey = null;
        let zoomOpenerPane = null;
        const keyOf = (card) => `${card.s}|${card.c}`;
        const highSrc = (card) => (card?.i && SAFE_IMAGE.test(card.i) ? `${IMAGE_BASE}${card.i}/high.webp` : null);

        const showZoomImage = (card) => {
            zoomCard.replaceChildren();
            if (!card.i || !SAFE_IMAGE.test(card.i)) {
                zoomCard.textContent = copy.noImage;

                return;
            }
            // The small image is in the cache already and shows at once; the large one replaces it when it arrives.
            const img = document.createElement('img');
            img.alt = card.n;
            img.decoding = 'async';
            img.src = `${IMAGE_BASE}${card.i}/low.webp`;
            img.addEventListener('error', () => { if (img.isConnected) zoomCard.textContent = copy.noImage; }, { once: true });
            zoomCard.append(img);
            const large = new Image();
            large.addEventListener('load', () => { if (img.isConnected && zoomList[zoomAt] === card) img.src = large.src; });
            large.src = highSrc(card);
        };

        const renderZoom = () => {
            const card = zoomList[zoomAt];
            if (!card) return;
            const { hasPrev, hasNext } = zoomStep(zoomList.length, zoomAt, 0);
            // Stepping to an end hides the button that was pressed, which would drop its focus: the focus moves to
            // the other one, else to Close.
            const active = document.activeElement;
            zoomPrev.toggleAttribute('data-dk-end', !hasPrev);
            zoomNext.toggleAttribute('data-dk-end', !hasNext);
            if ((active === zoomPrev || active === zoomNext) && active.hasAttribute('data-dk-end')) {
                const other = active === zoomPrev ? zoomNext : zoomPrev;
                (other.hasAttribute('data-dk-end') ? zoomClose : other).focus();
            }
            zoomTitle.textContent = card.n;
            const kind = document.createElement('span');
            kind.textContent = copy.groups[card.k] ?? '';
            const code = document.createElement('span');
            code.className = 'dk-mono';
            code.textContent = `${card.s} ${card.c}`;
            const parts = [kind, code];
            if (card.m) {
                const mark = document.createElement('span');
                mark.className = 'dk-ed-tag';
                mark.textContent = card.m;
                parts.push(mark);
            }
            zoomMeta.replaceChildren(...parts);
            const cards = cardsOf();
            const q = cards.find((e) => e.s === card.s && e.c === card.c)?.q ?? 0;
            zoomCount.textContent = String(q);
            zoomMinus.setAttribute('aria-label', fill(copy.zoomRemove, { name: card.n }));
            zoomPlus.setAttribute('aria-label', fill(copy.zoomAdd, { name: card.n }));
            if (q === 0) zoomMinus.setAttribute('aria-disabled', 'true');
            else zoomMinus.removeAttribute('aria-disabled');
            if (addBlocked(cards, card, index.lookup)) zoomPlus.setAttribute('aria-disabled', 'true');
            else zoomPlus.removeAttribute('aria-disabled');
        };

        const showZoomCard = (at) => {
            zoomAt = at;
            zoomNote.textContent = '';
            showZoomImage(zoomList[zoomAt]);
            renderZoom();
            for (const neighbour of [zoomList[zoomAt - 1], zoomList[zoomAt + 1]]) {
                const src = highSrc(neighbour);
                if (src) new Image().src = src;
            }
        };

        const openZoom = (art) => {
            const fromDeck = !!art.closest('[data-dk-groups]');
            zoomList = fromDeck
                ? (() => {
                    const view = deckView(cardsOf(), index.lookup);

                    return [...view.sorted.pokemon, ...view.sorted.trainer, ...view.sorted.energy].map((e) => index.lookup(e.s, e.c)).filter(Boolean);
                })()
                : found.slice(0, shown);
            const at = zoomList.findIndex((card) => keyOf(card) === art.dataset.dkZoom);
            if (at < 0) return;
            zoomOpenerKey = art.dataset.dkZoom;
            // The same printing can be a result tile and a deck row at once: the focus goes back to the pane it came from.
            zoomOpenerPane = art.closest('#dk-panel-deck, #dk-panel-search') ?? page;
            showZoomCard(at);
            openDialog(zoomDialog, art);
        };
        const stepZoom = (delta) => {
            const { index: at } = zoomStep(zoomList.length, zoomAt, delta);
            if (at !== zoomAt) showZoomCard(at);
        };

        zoomDialog.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                // With a modifier (Alt+← is Back) the key stays with the browser.
                if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
                event.preventDefault();
                stepZoom(event.key === 'ArrowRight' ? 1 : -1);
            }
        });
        // A deck row redrawn while the zoom was open is a new element, so the browser cannot return the focus to it
        // and leaves it on a control of the closed dialog (or the body): hand it to the redrawn art instead.
        zoomDialog.addEventListener('close', () => setTimeout(() => {
            const active = document.activeElement;
            if (active && active !== document.body && !zoomDialog.contains(active)) return;
            const again = [...(zoomOpenerPane ?? page).querySelectorAll('[data-dk-zoom]')].find((el) => el.dataset.dkZoom === zoomOpenerKey && el.getClientRects().length);
            (again ?? input).focus();
        }));

        // ---- the deck actions disclosure (import, export): choosing an item, Escape or a click elsewhere closes it
        // and focus goes back to its button. The item that opened a dialog is hidden by then, so when that dialog
        // closes the focus is put on the menu's button (a tick later, after the dialog has tried its opener).
        let actionsOpenedDialog = false;
        const setActions = (open, { focus = false } = {}) => {
            actionsList.hidden = !open;
            actionsButton.setAttribute('aria-expanded', String(open));
            if (!open && focus) actionsButton.focus();
        };
        for (const dialog of [$('#dk-import'), $('#dk-export')]) {
            dialog?.addEventListener('close', () => setTimeout(() => {
                if (!actionsOpenedDialog) return;
                actionsOpenedDialog = false;
                actionsButton.focus();
            }));
        }
        document.addEventListener('click', (event) => {
            if (!actionsList.hidden && !event.target.closest('.dk-menu') && !event.target.closest('dialog')) setActions(false);
        });
        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape' || actionsList.hidden || event.target.closest('dialog')) return;
            if (actionsList.contains(document.activeElement) || document.activeElement === actionsButton) setActions(false, { focus: true });
        });

        const chooseKind = (chip) => {
            kindFilter = chip.dataset.dkKind;
            page.querySelectorAll('[data-dk-kind]').forEach((b) => b.setAttribute('aria-pressed', String(b === chip)));
            renderResults();
            results.scrollTop = 0;
        };

        // Roving tabindex: the selected tab is the one stop in the tab order; arrows move between tabs.
        const tabEls = [...page.querySelectorAll('[data-dk-tab]')];
        const selectTab = (selected) => tabEls.forEach((b) => {
            b.setAttribute('aria-selected', String(b === selected));
            b.tabIndex = b === selected ? 0 : -1;
        });
        // The panels sit side by side from 900 px up, with the tabs hidden; only while the tabs show are they tab panels.
        const panels = [...page.querySelectorAll('[data-dk-ed] > section[id^="dk-panel-"]')];
        // Side by side, each panel keeps the label the markup gave it (the search's aria-label, the deck's h1).
        const ownLabel = new Map(panels.map((p) => [p, p.getAttribute('aria-labelledby')]));
        const narrow = window.matchMedia('(max-width: 899.98px)');
        const syncPanels = () => panels.forEach((p) => {
            if (narrow.matches) {
                p.setAttribute('role', 'tabpanel');
                p.setAttribute('aria-labelledby', p.id.replace('dk-panel-', 'dk-tab-'));
            } else {
                p.removeAttribute('role');
                if (ownLabel.get(p)) p.setAttribute('aria-labelledby', ownLabel.get(p));
                else p.removeAttribute('aria-labelledby');
            }
        });
        selectTab(tabEls.find((b) => b.getAttribute('aria-selected') === 'true') ?? tabEls[0]);
        syncPanels();
        narrow.addEventListener('change', syncPanels);

        page.addEventListener('click', (event) => {
            const toggle = event.target.closest('[data-dk-group-toggle]');
            if (toggle) {
                const group = toggle.closest('[data-kind]');
                const open = collapsed.has(group.dataset.kind);
                if (open) collapsed.delete(group.dataset.kind);
                else collapsed.add(group.dataset.kind);
                showSection(group, open);

                return;
            }
            if (event.target.closest('[data-dk-more]')) {
                drawMore({ focusFirst: true });

                return;
            }
            const tab = event.target.closest('[data-dk-tab]');
            if (tab) {
                ed.dataset.tab = tab.dataset.dkTab;
                selectTab(tab);

                return;
            }
            if (event.target.closest('[data-dk-rename]')) {
                const deck = findDeck(memory.collection, id);
                if (deck.found) askRename(deck.deck, event.target.closest('button'), () => { render(); announce(copy.saved); });

                return;
            }
            if (event.target.closest('[data-dk-actions]')) {
                setActions(actionsList.hidden);

                return;
            }
            // Import and export open their dialogs from their own listeners; the menu only closes here.
            if (event.target.closest('[data-dk-actions-list] [data-dk-import], [data-dk-actions-list] [data-dk-export]')) {
                actionsOpenedDialog = true;
                setActions(false, { focus: true });

                return;
            }
            if (event.target.closest('[data-dk-status-more]')) {
                issuesOpen = !issuesOpen;
                statusMore.setAttribute('aria-expanded', String(issuesOpen));
                issuesEl.hidden = !issuesOpen;

                return;
            }
            const chip = event.target.closest('[data-dk-kind]');
            if (chip) {
                chooseKind(chip);

                return;
            }
            const suggestion = event.target.closest('[data-dk-try]');
            if (suggestion) {
                input.value = query = suggestion.dataset.dkTry;
                renderResults();
                results.scrollTop = 0;
                input.focus();

                return;
            }
            if (!index) return;
            const art = event.target.closest('[data-dk-zoom]');
            if (art) {
                openZoom(art);

                return;
            }
            if (event.target.closest('[data-dk-zoom-prev]')) {
                stepZoom(-1);

                return;
            }
            if (event.target.closest('[data-dk-zoom-next]')) {
                stepZoom(1);

                return;
            }
            if (event.target.closest('[data-dk-zoom-plus]')) {
                const card = zoomList[zoomAt];
                const blocked = card ? add(card) : null;
                // The page behind a modal is inert, so the zoom says why in its own live region; it is emptied first
                // so the same reason, pressed again, is read out again.
                zoomNote.textContent = '';
                if (blocked) requestAnimationFrame(() => { zoomNote.textContent = blockedMessage(blocked, card); });
                renderZoom();

                return;
            }
            if (event.target.closest('[data-dk-zoom-minus]')) {
                if (zoomMinus.getAttribute('aria-disabled') === 'true') return;
                const card = zoomList[zoomAt];
                if (card) afterEdit(commit((all) => removeFromDeck(all, id, card.s, card.c, now())), null);
                zoomNote.textContent = '';
                renderZoom();

                return;
            }
            const result = event.target.closest('li[data-s]');
            if (result) {
                const card = index.lookup(result.dataset.s, result.dataset.c);
                if (!card) return;
                if (event.target.closest('[data-dk-add]')) add(card, null, result);
                else if (event.target.closest('[data-dk-sub]')) afterEdit(commit((all) => removeFromDeck(all, id, card.s, card.c, now())), null);

                return;
            }
            const li = event.target.closest('li[data-key]');
            if (!li) return;
            const [s, c] = li.dataset.key.split('|');
            if (event.target.closest('[data-dk-plus]')) {
                const card = index.lookup(s, c);
                if (card) add(card, li);
            } else if (event.target.closest('[data-dk-minus]')) {
                rowFocus(li, 'minus');
                afterEdit(commit((all) => removeFromDeck(all, id, s, c, now())), null);
            } else if (event.target.closest('[data-dk-remove]')) {
                rowFocus(li, 'remove');
                afterEdit(commit((all) => removeFromDeck(all, id, s, c, now(), { all: true })), null);
            }
        });

        page.addEventListener('change', (event) => {
            const field = event.target.closest('[data-dk-qty-input]');
            const li = field?.closest('li[data-key]');
            if (!li || !index) return;
            const [s, c] = li.dataset.key.split('|');
            const wanted = Number.parseInt(field.value, 10);
            if (Number.isNaN(wanted)) {
                render();

                return;
            }
            let blocked;
            let final;
            const saved = commit((all) => {
                const result = setQuantityIn(all, id, s, c, wanted, index.lookup, now());
                blocked = result.blocked;
                final = result.collection.decks.find((d) => d.id === id)?.cards.find((e) => e.s === s && e.c === c)?.q ?? 0;

                return result.collection;
            });
            rowFocus(li, 'input');
            const card = index.lookup(s, c);
            afterEdit(saved, blocked ? fill(copy.setTo, { q: final, reason: blockedMessage(blocked, card) }) : null);
        });

        input.addEventListener('input', () => {
            query = input.value;
            renderResults();
            // On a desktop the results scroll inside their own box: a new query starts at its top.
            results.scrollTop = 0;
        });

        // ---- import from Pokémon TCG Live: the text replaces every card in this deck; its name and link stay
        wireImport({
            deckCards: () => {
                const deck = findDeck(memory.collection, id);

                return deck.found ? deck.deck.cards.reduce((n, e) => n + e.q, 0) : 0;
            },
            onConfirm: (preview) => {
                const saved = commit((c) => setCards(c, id, preview.deck, now()));
                say('');
                render();
                // "Deck replaced" would contradict the notice that nothing was kept.
                if (saved) announce(copy.import.replaced);
            },
        });

        // ---- export for Pokémon TCG Live
        const exportDialog = $('#dk-export');
        const exportBox = $('[data-dk-export-text]', exportDialog);
        const exportNote = $('[data-dk-export-note]', exportDialog);
        page.addEventListener('click', (event) => {
            const opener = event.target.closest('[data-dk-export]');
            if (!opener) return;
            const deck = findDeck(memory.collection, id);
            if (!deck.found) return;
            if (!index) {
                say(copy.export.needIndex);

                return;
            }
            const { text, omitted } = exportText(deck.deck.cards, index.lookup);
            if (!text) {
                say(copy.export.empty);

                return;
            }
            say('');
            exportBox.value = text;
            const gone = omitted.reduce((n, e) => n + e.q, 0);
            exportNote.textContent = gone ? fill(copy.export.omitted, { n: gone }) : '';
            exportNote.hidden = gone === 0;
            openDialog(exportDialog, opener);
            exportBox.focus();
            exportBox.select();
        });
        $('[data-dk-export-copy]', exportDialog).addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(exportBox.value);
                announce(copy.export.copied);
            } catch {
                exportBox.focus();
                exportBox.select();
                announce(copy.export.selected);
            }
        });

        $('[role="tablist"]', editorEl).addEventListener('keydown', (event) => {
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
            const tabs = [...page.querySelectorAll('[data-dk-tab]')];
            const next = tabs[(tabs.indexOf(document.activeElement) + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
            next?.focus();
            next?.click();
        });
    }
}
