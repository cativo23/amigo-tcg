// What the import preview shows for each line of the pasted text. Pure: the page turns these rows into elements.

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
