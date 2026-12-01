/**
 * One-off generator for tests/Fixtures/decks/collation.json: every distinct card name in the golden index,
 * sorted by the en-US ICU collator. The PHP order rule must reproduce this order exactly, so a different ICU
 * build or locale can never reorder a deck silently. Reads only this repo's own golden index.
 *
 * Usage: node scripts/decks/generate-collation-vector.mjs
 */
import { readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const dir = fileURLToPath(new URL('../../tests/Fixtures/decks/', import.meta.url))
const golden = JSON.parse(readFileSync(`${dir}cards.json`, 'utf8'))
const collator = new Intl.Collator('en-US')
const names = [...new Set(golden.map((card) => card.n))].sort(collator.compare)

writeFileSync(`${dir}collation.json`, JSON.stringify({ locale: 'en-US', names }, null, 1) + '\n')
console.error(`${names.length} names, ICU ${process.versions.icu}`)
