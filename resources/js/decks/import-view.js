// What the import preview shows for each line of the pasted text, and what its confirm step says. Pure: the page
// turns these into elements.
import { fill } from './copy.js';
import { importSummary } from './ptcgl.js';

/**
 * @param {{ lines: object[] }} preview the result of parseImport
 * @param {{ via: { set: string, name: string, none: string } }} copy
 * @returns {{ kind: 'set' | 'name' | 'none', state: 'set' | 'name' | 'capped' | 'none', qty: string, name: string, label: string }[]}
 */
export function previewRows(preview, copy) {
    return preview.lines.map((line) => {
        const kind = line.via ?? 'none';
        const capped = line.via !== null && line.accepted < line.requested;
        const qty = line.requested === 0 ? '' : (capped ? `${line.accepted} of ${line.requested}` : String(line.requested));

        return {
            kind,
            state: capped ? 'capped' : kind,
            qty,
            name: line.card?.n ?? line.name,
            label: line.reason ? `${copy.via[kind]}. ${line.reason}` : copy.via[kind],
        };
    });
}

/**
 * The summary above the confirm button and the button's label. The deck list creates a new deck; the editor
 * replaces the open deck's cards, so it says how many cards that throws away.
 *
 * @param {{ acceptedTotal: number, requestedTotal: number }} preview the result of parseImport
 * @param {{ mode: 'create' | 'replace', deckCards: number }} context
 * @param {{ nothing: string, button: { create: string, replace: string }, replaces: { one: string, other: string } }} copy
 * @returns {{ summary: string, button: string }}
 */
export function confirmCopy(preview, { mode, deckCards }, copy) {
    const button = copy.button[mode];
    if (preview.acceptedTotal === 0) return { summary: copy.nothing, button };
    const summary = importSummary(preview);
    if (mode !== 'replace' || deckCards === 0) return { summary, button };

    return { summary: `${summary}. ${fill(deckCards === 1 ? copy.replaces.one : copy.replaces.other, { n: deckCards })}`, button };
}
