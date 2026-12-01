/** Lowercase, strip accents, unify curly quotes and collapse whitespace so names compare reliably. */
export function fold(input) {
    return input
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[‘’]/g, "'")
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}
