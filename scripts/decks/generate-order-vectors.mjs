/**
 * One-off generator for the deck-order parity vectors (tests/Fixtures/decks/order.json).
 *
 * Runs Decklist's frozen TypeScript `sortDeck` over hand cases and seeded random decks built from the
 * golden index, and writes input and expected output. It also reports to stderr whether replacing
 * localeCompare with a code-point comparison changes any answer, which decides the collation rule the
 * PHP and JS ports use. Decklist's files are only read.
 *
 * Usage (from the workspace root, with decklist/node_modules installed):
 *   cd decklist && node_modules/.bin/vite-node ../amigo-tcg/scripts/decks/generate-order-vectors.mjs
 */
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const DECKLIST = resolve(process.cwd())
const OUT = resolve(here, '../../tests/Fixtures/decks/order.json')

if (!existsSync(join(DECKLIST, 'app/utils/order.ts'))) throw new Error(`Run this from the decklist/ folder (cwd: ${DECKLIST})`)

const { sortDeck } = await import(join(DECKLIST, 'app/utils/order.ts'))
const { fold } = await import(join(DECKLIST, 'app/utils/fold.ts'))
const golden = JSON.parse(readFileSync(join(DECKLIST, 'public/cards.json'), 'utf8'))

const lookupOf = (cards) => {
  const map = new Map(cards.map((c) => [`${c.s}\u0000${c.c}`, c]))
  return (s, c) => map.get(`${s}\u0000${c}`)
}
const mk = (n, s, c, extra = {}) => ({ n, f: fold(n), s, c, i: '', k: 'T', ...extra })
const E = (card, q) => ({ s: card.s, c: card.c, q })
const vec = (name, input, expected) => ({ name, input, expected, source: 'decklist tests/unit/order.test.ts + generator' })

// ---------------------------------------------------------------- hand cases (Decklist's own, plus edges)
const zorua = mk('N’s Zorua', 'JTG', '097', { k: 'P', b: 1 })
const zoroark = mk('N’s Zoroark ex', 'JTG', '098', { k: 'P', p: 'N’s Zorua' })
const yveltal = mk('Yveltal', 'MEG', '088', { k: 'P', b: 1 })
const muni = mk('Munkidori', 'TWM', '095', { k: 'P', b: 1 })
const judge = mk('Judge', 'POR', '076')
const boss = mk('Boss’s Orders', 'MEG', '114')
const ultra = mk('Ultra Ball', 'MEG', '131')
const cyrano = mk('Cyrano', 'SSP', '170')
const dark = mk('Basic Darkness Energy', 'MEE', '015', { k: 'E', e: 1 })
const lillieA = mk('Lillie’s Determination', 'MEG', '119')
const lillieB = mk('Lillie’s Determination', 'JTG', '152')
const charmander = mk('Charmander', 'OBF', '026', { k: 'P', b: 1 })
const charmeleon = mk('Charmeleon', 'OBF', '027', { k: 'P', p: 'Charmander' })
const charizard = mk('Charizard ex', 'OBF', '125', { k: 'P', p: 'Charmeleon' })
const loopA = mk('Loop A', 'TST', '001', { k: 'P', p: 'Loop B' })
const loopB = mk('Loop B', 'TST', '002', { k: 'P', p: 'Loop A' })
const ultraB = mk('Ultra Ball', 'SVI', '196')
const pokeDown = mk('Poké Pad', 'POR', '081')
const pokePlain = mk('Poke Pad', 'POR', '082')
const lower = mk('ultra ball', 'TST', '003')
const handCards = [zorua, zoroark, yveltal, muni, judge, boss, ultra, ultraB, cyrano, dark, lillieA, lillieB, charmander, charmeleon, charizard, loopA, loopB, pokeDown, pokePlain, lower]
const hl = lookupOf(handCards)
const hand = []
const addHand = (name, deck, cards = handCards) => hand.push(vec(name, { deck, cards }, sortDeck(deck, lookupOf(cards))))
addHand('printings of the same name stay together and rank by the name total', [E(lillieA, 2), E(boss, 3), E(lillieB, 2)])
addHand('a split name with a smaller total sorts below a single larger one', [E(lillieA, 1), E(boss, 3), E(lillieB, 1)])
addHand('a Zoroark added before its Zorua still lists Zorua first', [E(zoroark, 4), E(zorua, 4)])
addHand('a line with more total copies comes before a line with fewer', [E(yveltal, 1), E(muni, 2), E(zorua, 4), E(zoroark, 4)])
addHand('a Pokémon whose pre-evolution is not in the deck stands on its own line', [E(zoroark, 2), E(yveltal, 1)])
addHand('Trainers come out by quantity descending', [E(judge, 1), E(boss, 4), E(ultra, 3), E(cyrano, 2)])
addHand('equal quantities sort by name', [E(ultra, 2), E(boss, 2), E(cyrano, 2)])
addHand('Energy is its own group', [E(dark, 8), E(boss, 1)])
addHand('an entry missing from the index goes to unavailable and is never dropped', [{ s: 'GONE', c: '001', q: 2 }, E(boss, 1)])
addHand('an empty deck sorts to four empty groups', [])
addHand('a three-stage line lists basic, stage 1, stage 2 whatever the add order', [E(charizard, 2), E(charmander, 3), E(charmeleon, 1)])
addHand('two cards that name each other as parent do not loop', [E(loopA, 1), E(loopB, 2)])
addHand('printings of one name tie-break by set then collector number', [E(ultra, 2), E(ultraB, 2)])
addHand('names that differ only by accent or case', [E(pokeDown, 2), E(pokePlain, 2), E(lower, 2), E(ultra, 2)])

// ---------------------------------------------------------------- seeded random decks over the golden index
const rng = (seed) => () => {
  seed |= 0; seed = (seed + 0x6d2b79f5) | 0
  let t = Math.imul(seed ^ (seed >>> 15), 1 | seed)
  t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t
  return ((t ^ (t >>> 14)) >>> 0) / 4294967296
}
const random = rng(20261201)
const pick = (list) => list[Math.floor(random() * list.length)]
const pokemon = golden.filter((c) => c.k === 'P')
const trainers = golden.filter((c) => c.k === 'T')
const energies = golden.filter((c) => c.k === 'E')
const byName = new Map()
for (const c of golden) byName.set(c.n, [...(byName.get(c.n) ?? []), c])
const randomDecks = []
for (let i = 0; i < 60; i++) {
  const picked = new Map()
  const add = (card, q) => picked.set(`${card.s}\u0000${card.c}`, { s: card.s, c: card.c, q })
  for (let n = 0; n < 4 + Math.floor(random() * 6); n++) {
    const card = pick(pokemon)
    add(card, 1 + Math.floor(random() * 4))
    if (card.p && byName.has(card.p) && random() < 0.85) add(pick(byName.get(card.p)), 1 + Math.floor(random() * 4))
  }
  for (let n = 0; n < 8 + Math.floor(random() * 6); n++) add(pick(trainers), 1 + Math.floor(random() * 4))
  for (let n = 0; n < 1 + Math.floor(random() * 3); n++) add(pick(energies), 1 + Math.floor(random() * 12))
  const deck = [...picked.values()]
  for (let j = deck.length - 1; j > 0; j--) { const k = Math.floor(random() * (j + 1)); [deck[j], deck[k]] = [deck[k], deck[j]] }
  if (random() < 0.15) deck.splice(Math.floor(random() * deck.length), 0, { s: 'GONE', c: String(100 + i), q: 1 })
  randomDecks.push(vec(`seeded random deck ${i + 1} over the golden index`, { deck, cards: 'golden' }, sortDeck(deck, lookupOf(golden))))
}

const all = [...hand, ...randomDecks]
writeFileSync(OUT, JSON.stringify(all, null, 1) + '\n')

// ---------------------------------------------------------------- collation probe
const original = String.prototype.localeCompare
const codePoint = function (other) { return this < other ? -1 : this > other ? 1 : 0 }
let differing = 0
const examples = []
String.prototype.localeCompare = codePoint
for (const v of all) {
  const cards = v.input.cards === 'golden' ? golden : v.input.cards
  const again = sortDeck(v.input.deck, lookupOf(cards))
  if (JSON.stringify(again) !== JSON.stringify(v.expected)) {
    differing++
    if (examples.length < 3) examples.push(v.name)
  }
}
String.prototype.localeCompare = original
const names = [...new Set(golden.map((c) => c.n))]
const byLocale = [...names].sort((a, b) => a.localeCompare(b))
const byPoint = [...names].sort((a, b) => (a < b ? -1 : a > b ? 1 : 0))
const nameDiff = byLocale.filter((n, i) => n !== byPoint[i]).length

console.error(JSON.stringify({
  vectors: all.length,
  decksOrderedDifferentlyUnderCodePoint: differing,
  examples,
  distinctNames: names.length,
  namePositionsDifferingUnderCodePoint: nameDiff,
  locale: Intl.DateTimeFormat().resolvedOptions().locale,
  node: process.version,
}, null, 1))
