// The print sheet's island: wires the server-rendered shell (/decks/{id}/print) to the tested modules in ./decks/.
// It reads the deck where the editor keeps it (this browser's decks, or the account's cache when signed in) and
// never writes a deck, the cache or the send queue. The player details are typed here and kept only in this
// browser. Every visitor-typed or stored text is written with textContent, never as HTML.
import { createIndexLoader } from './decks/index-loader.js';
import { KEY } from './decks/store.js';
import { cacheKey } from './decks/account-store.js';
import { buildPrintModel, printState, printDeckFor } from './decks/print.js';
import { loadPlayer, savePlayer, clearPlayer, emptyPlayer, PLAYER_KEY } from './decks/player.js';
import { mountDatePicker } from './ui/date-picker.js';
import { validateDeck } from './decks/validate.js';
import { openDialog, closeDialog } from './decks/dialog.js';
import { fill } from './decks/copy.js';

const root = document.querySelector('[data-dk-page="print"]');
if (root) boot(root);

function boot(page) {
    const copy = JSON.parse(page.querySelector('[data-dk-copy]').textContent);
    const $ = (selector, within = page) => within.querySelector(selector);
    const $$ = (selector, within = page) => [...within.querySelectorAll(selector)];
    const plural = (pair, n) => fill(n === 1 ? pair.one : pair.other, { n });

    const storage = (() => {
        try {
            return window.localStorage;
        } catch {
            return null;
        }
    })();
    const user = page.dataset.account || null;
    const id = page.dataset.deckId;

    const live = $('[data-dk-live]');
    const announce = (text) => {
        live.textContent = '';
        requestAnimationFrame(() => { live.textContent = text; });
    };

    // ---- notices: the card list failing, and rule problems that warn without blocking
    const noticeBox = $('[data-dk-notices]');
    const notices = { index: false, issues: [] };
    const renderNotices = () => {
        const nodes = [];
        if (notices.index) nodes.push($('template[data-dk-notice="index-failed"]').content.cloneNode(true));
        if (notices.issues.length) {
            const node = $('template[data-dk-notice="issues"]').content.cloneNode(true);
            node.querySelector('[data-dk-msg]').textContent = copy.issuesTitle;
            const list = node.querySelector('[data-dk-issues]');
            for (const issue of notices.issues) {
                const li = document.createElement('li');
                li.textContent = issue.message;
                list.append(li);
            }
            nodes.push(node);
        }
        noticeBox.replaceChildren(...nodes);
    };

    // ---- the deck
    let deck = null;
    const readDeck = () => {
        const found = printDeckFor(storage, user, id);
        deck = found.found ? found.deck : null;
    };

    // ---- the card list
    const loader = createIndexLoader((url) => fetch(url, { credentials: 'omit' }), page.dataset.indexUrl);
    let index = null;
    let indexState = 'idle';
    const loadIndex = async () => {
        indexState = 'loading';
        notices.index = false;
        render();
        try {
            index = await loader.load();
            indexState = 'ready';
        } catch {
            index = null;
            indexState = 'failed';
            notices.index = true;
        }
        render();
    };
    page.addEventListener('click', (event) => {
        if (event.target.closest('[data-dk-retry]')) loadIndex();
    });

    // ---- rendering
    const sheetPage = $('[data-dk-sheet-page]');
    const missing = $('[data-dk-missing]');
    const printButton = $('[data-dk-print]');
    const reason = $('[data-dk-print-reason]');

    const boxes = (n) => Array.from({ length: n }, () => {
        const box = document.createElement('i');
        box.className = 'dk-box';

        return box;
    });

    const renderBlock = (kind, rows, total) => {
        const block = $(`[data-dk-s-block="${kind}"]`);
        const template = $(`template[data-dk-row-${kind}]`);
        block.hidden = kind !== 'pokemon' && rows.length === 0;
        $('[data-dk-s-total]', block).textContent = String(total);
        $('[data-dk-s-rows]', block).replaceChildren(...rows.map((row) => {
            const tr = template.content.firstElementChild.cloneNode(true);
            for (const cell of tr.querySelectorAll('[data-c]')) {
                const key = cell.dataset.c;
                if (key === 'boxes') cell.replaceChildren(...boxes(row.q));
                else cell.textContent = row[key] === undefined ? '' : String(row[key]);
            }

            return tr;
        }));
    };

    function render() {
        if (!deck) {
            missing.hidden = false;
            sheetPage.hidden = true;
            document.title = `Deck not found${copy.titleSuffix}`;
            renderNotices();

            return;
        }
        missing.hidden = true;
        sheetPage.hidden = false;
        $('[data-dk-title]').textContent = deck.name;
        document.title = `${deck.name}${copy.titleSuffix}`;

        const model = index ? buildPrintModel(deck.cards, index.lookup) : { pokemon: [], trainer: [], energy: [], totals: { pokemon: 0, trainer: 0, energy: 0, all: 0 } };
        renderBlock('pokemon', model.pokemon, model.totals.pokemon);
        renderBlock('trainer', model.trainer, model.totals.trainer);
        renderBlock('energy', model.energy, model.totals.energy);
        const empty = index !== null && model.totals.all === 0;
        $('[data-dk-s-empty]').hidden = !empty;
        $('[data-dk-s-cols]').hidden = empty || index === null;
        $('[data-dk-s-all-row]').hidden = empty || index === null;
        $('[data-dk-s-all]').textContent = String(model.totals.all);

        // The deck size is what the Print button's reason says; only the other rule problems need the warning.
        notices.issues = index ? validateDeck(deck.cards, index.lookup).filter((issue) => issue.code !== 'size') : [];
        renderNotices();

        const state = printState(indexState, model.totals.all);
        printButton.disabled = !state.ok;
        reason.textContent = state.ok ? copy.ready : (typeof copy[state.code] === 'string' ? copy[state.code] : plural(copy[state.code], state.n));
    }

    // ---- player details: typed here, shown on the sheet, kept only in this browser
    const form = $('[data-dk-player]');
    const fields = ['name', 'id', 'birthdate', 'division', 'comment'];
    const input = (field) => form.elements.namedItem(field);
    // The birthdate is the date picker: its hidden field holds MM/DD/YY only once the boxes form a real date.
    const birthdate = mountDatePicker($('[data-ui-date]', form));

    const showPlayer = (player) => {
        for (const field of ['name', 'id', 'birthdate', 'comment']) $(`[data-dk-s-${field}]`).textContent = player[field];
        for (const box of $$('[data-dk-s-division]')) box.classList.toggle('is-on', box.dataset.dkSDivision === player.division);
    };
    const fillForm = (stored, { keepTyping = false } = {}) => {
        // A stored birthdate that is not a real date (typed in the old free-text field) shows as not set. Another
        // tab's edit to other details leaves a date still being typed here alone: a partial date is never stored.
        const unchanged = keepTyping && stored.birthdate === input('birthdate').value;
        const player = { ...stored, birthdate: unchanged ? stored.birthdate : birthdate.set(stored.birthdate) };
        for (const field of fields) if (field !== 'birthdate') input(field).value = player[field];
        showPlayer(player);
    };
    const fromForm = () => Object.fromEntries(fields.map((field) => [field, input(field).value]));

    form.addEventListener('input', () => {
        const player = fromForm();
        savePlayer(storage, player);
        showPlayer(player);
    });

    const clearDialog = $('#dk-clear-player');
    $('[data-dk-player-clear]').addEventListener('click', (event) => openDialog(clearDialog, event.currentTarget));
    $('[data-dk-player-clear-confirm]').addEventListener('click', () => {
        clearPlayer(storage);
        fillForm(emptyPlayer());
        closeDialog(clearDialog);
        announce(copy.cleared);
    });

    printButton.addEventListener('click', () => {
        if (!printButton.disabled) window.print();
    });

    // Another tab edited the decks or the player details: show what storage holds now, never write back.
    window.addEventListener('storage', (event) => {
        if (event.storageArea !== storage) return;
        if (event.key === null || event.key === (user ? cacheKey(user) : KEY)) {
            readDeck();
            render();
            if (deck && indexState === 'idle') loadIndex();
        }
        if (event.key === null || event.key === PLAYER_KEY) fillForm(loadPlayer(storage), { keepTyping: true });
    });

    readDeck();
    fillForm(loadPlayer(storage));
    render();
    if (deck) loadIndex();
}
