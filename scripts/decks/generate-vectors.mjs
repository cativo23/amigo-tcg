/**
 * One-off generator for the deck-rules parity vectors (tests/Fixtures/decks).
 *
 * It runs Decklist's frozen TypeScript (the rules and the index builder) over inputs defined here and
 * writes inputs and expected outputs as JSON, so the PHP and JS ports are held to the same answers.
 * Decklist's files are only read: the builder runs verbatim inside a throwaway directory.
 *
 * Usage (from the workspace root, with decklist/node_modules installed):
 *   cd decklist && node_modules/.bin/vite-node ../amigo-tcg/scripts/decks/generate-vectors.mjs
 */
import { createHash } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const DECKLIST = resolve(process.cwd())
const OUT = resolve(here, '../../tests/Fixtures/decks')
const GENERATED_ON = new Date().toISOString().slice(0, 10)

if (!existsSync(join(DECKLIST, 'app/utils/validate.ts'))) throw new Error(`Run this from the decklist/ folder (cwd: ${DECKLIST})`)

const { fold } = await import(join(DECKLIST, 'app/utils/fold.ts'))
const deckRules = await import(join(DECKLIST, 'app/utils/deck.ts'))
const { validateDeck } = await import(join(DECKLIST, 'app/utils/validate.ts'))
const { parseTcgLive, MAX_IMPORT_CHARS } = await import(join(DECKLIST, 'app/utils/tcglive.ts'))
const { isLegal, normalizeMark } = await import(join(DECKLIST, 'scripts/lib/legality.ts'))
const { buildIndex, toIndexCard } = await import(join(DECKLIST, 'scripts/lib/transform.ts'))
const setRules = JSON.parse(readFileSync(join(DECKLIST, 'data/sets.json'), 'utf8'))
const golden = JSON.parse(readFileSync(join(DECKLIST, 'public/cards.json'), 'utf8'))

mkdirSync(OUT, { recursive: true })
const write = (file, data) => writeFileSync(join(OUT, file), JSON.stringify(data, null, 1) + '\n')
const vec = (source, name, input, expected) => ({ name, input, expected, source })
const lookupOf = (cards) => (s, c) => cards.find((x) => x.s === s && x.c === c)
const mk = (n, s, c, extra = {}) => ({ n, f: fold(n), s, c, i: '', k: 'T', ...extra })

// ---------------------------------------------------------------- fold
const foldInputs = [
  ['removes accents and lowercases', 'Poké Pad'],
  ['treats curly apostrophes like straight ones', 'N’s Zorua'],
  ['collapses whitespace and trims', '  Buddy-Buddy   Poffin '],
  ['empty input stays empty', ''],
  ['a left single curly quote becomes a straight one', '‘Quoted’'],
  ['a decomposed accent is stripped like a composed one', 'Pokémon'],
  ['capital accents and a ligature-free name', 'Flabébé ÉCLAIR'],
  ['no-break space collapses', 'Mr. Mime'],
  ['ideographic space and BOM collapse', '　Boss﻿Orders　'],
  ['tabs and newlines collapse', "Rare\tCandy\n\nBox"],
  ['a zero-width space is not whitespace and stays', 'Ultra​Ball'],
  ['a zero-width joiner stays', 'Ultra‍Ball'],
  ['dotted capital I loses its dot', 'İstanbul'],
  ['digits and punctuation pass through', 'Pokégear 3.0 (Item)'],
  ['en space to hair space collapse', 'a b c d'],
  ['line and paragraph separators collapse', 'a b c'],
]
write('fold.json', foldInputs.map(([n, input]) => vec('decklist tests/unit/fold.test.ts + generator', n, input, fold(input))))

// ---------------------------------------------------------------- deck rules
const ball1 = mk('Ultra Ball', 'MEG', '131')
const ball2 = mk('Ultra Ball', 'SVI', '196')
const energy = mk('Basic Darkness Energy', 'MEE', '015', { k: 'E', e: 1 })
const deckCards = [ball1, ball2, energy]
const dl = lookupOf(deckCards)
const stripBlocked = (r) => (r.blocked ? r : { deck: r.deck })
const addN = (deck, card, n) => { for (let i = 0; i < n; i++) deck = deckRules.addCard(deck, card, dl).deck; return deck }
const E = (s, c, q) => ({ s, c, q })
const deckV = []
const src = 'decklist tests/unit/deck.test.ts'
const addCase = (name, deck, card) => deckV.push(vec(src, name, { op: 'add', deck, card, cards: deckCards }, stripBlocked(deckRules.addCard(deck, card, dl))))
addCase('adding the same printing twice makes quantity 2', [E('MEG', '131', 1)], ball1)
addCase('adding to an empty deck', [], ball1)
addCase('a fifth copy of a name across two printings is blocked as copies', addN(addN([], ball1, 3), ball2, 1), ball2)
addCase('Basic Energy is exempt from the copy limit', [E('MEE', '015', 40)], energy)
addCase('Basic Energy at 60 is blocked as total', [E('MEE', '015', 60)], energy)
addCase('a new printing is appended after the existing ones', [E('MEG', '131', 1)], ball2)
for (const [name, deck, s, c] of [
  ['removeOne at quantity 1 deletes the entry', [E('MEG', '131', 1)], 'MEG', '131'],
  ['removeOne decrements otherwise', [E('MEG', '131', 3)], 'MEG', '131'],
  ['removeOne of a printing that is not there changes nothing', [E('MEG', '131', 3)], 'SVI', '196'],
]) deckV.push(vec(src, name, { op: 'removeOne', deck, s, c }, deckRules.removeOne(deck, s, c)))
for (const [name, deck, s, c] of [
  ['removeAll deletes the whole entry', [E('MEG', '131', 3)], 'MEG', '131'],
  ['removeAll keeps the other entries in order', [E('MEG', '131', 3), E('SVI', '196', 1)], 'MEG', '131'],
]) deckV.push(vec(src, name, { op: 'removeAll', deck, s, c }, deckRules.removeAll(deck, s, c)))
const sq = (name, deck, s, c, wanted) => deckV.push(vec(src, name, { op: 'setQuantity', deck, s, c, wanted, cards: deckCards }, stripBlocked(deckRules.setQuantity(deck, s, c, wanted, dl))))
sq('sets the quantity of a printing in one go', [E('MEG', '131', 1)], 'MEG', '131', 3)
sq('zero removes the row', [E('MEG', '131', 2)], 'MEG', '131', 0)
sq('more than 4 of a name counts the other printings and is cut to what is left', addN(addN([], ball1, 1), ball2, 1), 'MEG', '131', 9)
sq('Basic Energy is not limited to 4', [E('MEE', '015', 1)], 'MEE', '015', 11)
sq('the deck never goes over 60 cards', [E('MEE', '015', 58), E('MEG', '131', 1)], 'MEG', '131', 4)
sq('NaN leaves the deck unchanged', [E('MEG', '131', 2)], 'MEG', '131', null)
sq('a negative number removes the row', [E('MEG', '131', 2)], 'MEG', '131', -3)
sq('an unknown printing is left alone', [E('GONE', '001', 2)], 'GONE', '001', 4)
sq('a fractional quantity is floored', [E('MEG', '131', 1)], 'MEG', '131', 2.9)
sq('a printing that is not in the deck is left alone', [E('SVI', '196', 1)], 'MEG', '131', 2)
const normV = (name, deck) => deckV.push(vec(src, name, { op: 'normalize', deck }, deckRules.normalizeDeck(deck)))
normV('merges the same printing, caps quantities at 60 and drops q below 1', [E('JTG', '097', 2), E('MEG', '131', 9999), E('JTG', '097', 3), E('SVI', '196', 0)])
normV('an empty deck stays empty', [])
const restV = (name, raw) => deckV.push(vec(src, name, { op: 'restore', raw }, deckRules.restoreDeck(raw)))
restV('invalid JSON restores an empty deck', '{bad json')
restV('null restores an empty deck', null)
restV('entries with a non-integer quantity are dropped', '[{"s":"JTG","c":"97","q":"x"},{"s":"JTG","c":"98","q":0}]')
restV('a valid deck round-trips, including a card the index no longer has', JSON.stringify([E('GONE', '001', 2), E('MEG', '131', 1)]))
restV('a JSON object is not a deck', '{"s":"JTG"}')
restV('entries missing a field are dropped and extra fields are not kept', '[{"s":"JTG","c":"097","q":2,"x":1},{"s":"JTG","q":1},null,3]')
restV('duplicates in storage are merged', '[{"s":"JTG","c":"097","q":2},{"s":"JTG","c":"097","q":3}]')
restV('an empty string restores an empty deck', '')
write('deck.json', deckV)

// ---------------------------------------------------------------- validate
const basic = mk('Zorua', 'JTG', '097', { k: 'P', b: 1 })
const item = mk('Ultra Ball', 'MEG', '131')
const item2 = mk('Ultra Ball', 'SVI', '196')
const ace1 = mk('Unfair Stamp', 'TWM', '165', { a: 1 })
const ace2 = mk('Secret Box', 'TWM', '163', { a: 1 })
const rad1 = mk('Radiant Greninja', 'CRZ', '046', { k: 'P', b: 1, r: 1 })
const rad2 = mk('Radiant Charizard', 'PGO', '011', { k: 'P', b: 1, r: 1 })
const gren = mk('Greninja', 'SSP', '001', { k: 'P', b: 1 })
const prism = mk('Lysandre Prism', 'XY', '001', { x: 1 })
const stadiumL = mk('Legendary Pyroduct', 'XX', '001')
const stadiumR = mk('Legendary Pyroduct', 'XX', '002')
const vcards = [basic, item, item2, ace1, ace2, rad1, rad2, gren, prism, stadiumL, stadiumR]
const pad = (n) => Array.from({ length: Math.ceil(n / 4) }, (_, i) => E('PAD', String(i), Math.min(4, n - i * 4)))
const padCards = Array.from({ length: 16 }, (_, i) => mk(`Pad ${i}`, 'PAD', String(i)))
const allV = [...vcards, ...padCards]
const vsrc = 'decklist tests/unit/validate.test.ts'
const validateV = []
const vcase = (source, name, deck, cards = allV) => validateV.push(vec(source, name, { deck, cards }, validateDeck(deck, lookupOf(cards))))
vcase(vsrc, '59 cards is a size error that says how many to add', [...pad(58), E('JTG', '097', 1)])
vcase(vsrc, '61 cards is a size error', [...pad(60), E('JTG', '097', 1)])
vcase(vsrc, 'five of one name across two printings is a copies error naming the card', [E('MEG', '131', 3), E('SVI', '196', 2)])
vcase(vsrc, 'both halves of a Legendary Stadium count as one name', [E('XX', '001', 3), E('XX', '002', 2)])
vcase(vsrc, 'a deck without a Basic Pokémon is a no-basic error', [E('MEG', '131', 4)])
vcase(vsrc, 'two different ACE SPEC cards are an ace-spec error', [E('TWM', '165', 1), E('TWM', '163', 1)])
vcase(vsrc, 'two different Radiant Pokémon are a radiant error', [E('CRZ', '046', 1), E('PGO', '011', 1)])
vcase(vsrc, '4 Greninja plus 1 Radiant Greninja is neither a copies nor a radiant error', [E('SSP', '001', 4), E('CRZ', '046', 1)])
vcase(vsrc, 'two copies of one Prism Star card is a prism error', [E('XY', '001', 2)])
vcase(vsrc, 'a card the index no longer has is an unavailable error and is not counted elsewhere', [E('GONE', '001', 4), E('JTG', '097', 1)])
vcase('generator', 'several unavailable cards are listed in deck order with a plural', [E('GONE', '001', 1), E('GONE', '002', 1), E('JTG', '097', 1)])
vcase('generator', 'an empty deck reports size and no-basic', [])
vcase('generator', 'exactly one missing card says "1 card" in the singular', [E('GONE', '001', 1)])
vcase('generator', 'two over-copied names are listed in first-seen order', [E('MEG', '131', 5), E('XX', '001', 3), E('XX', '002', 2)])
vcase('generator', 'a Prism Star name split over two printings is listed once', [E('XY', '001', 1), E('XY', '001', 1)])
vcase('generator', 'a legal deck of 60 has no issues', [...pad(55), E('JTG', '097', 1), E('SSP', '001', 4)])
const validDeck = JSON.parse(readFileSync(join(DECKLIST, 'tests/fixtures/valid-deck.json'), 'utf8'))
validateV.push(vec(vsrc, 'the known valid 60-card deck has no issues against the real index', { deck: validDeck, cards: 'golden' }, validateDeck(validDeck, lookupOf(golden))))
write('validate.json', validateV)
writeFileSync(join(OUT, 'cards.json'), JSON.stringify(golden))
write('valid-deck.json', validDeck)

// ---------------------------------------------------------------- legality + marks
const lcard = (over) => ({ id: 'x-001', name: 'Test Card', setId: 'sv09', text: 'Draw 2 cards.', ...over })
const lsrc = 'decklist tests/unit/legality.test.ts'
const legV = []
const lcase = (source, name, card, today = '2026-11-23', legalByMark = [], rules = setRules) => {
  let expected
  try { expected = { legal: isLegal(card, { today, setRules: rules, legalByMark }) } } catch (e) { expected = { error: e.message } }
  legV.push(vec(source, name, { card, today, setRules: rules, legalByMark }, expected))
}
for (const mark of ['H', 'I', 'J', 'K', 'Z']) lcase(lsrc, `mark ${mark} is legal`, lcard({ mark }))
lcase(lsrc, 'mark G is not legal', lcard({ mark: 'G', setId: 'sv03' }))
for (const today of ['2026-11-23', '2026-11-20', '2026-11-19']) lcase(lsrc, `Delta Reign card without a mark on ${today}`, lcard({ setId: 'me06' }), today)
const legalCopy = lcard({ id: 'a', name: 'Copycat', mark: 'I', text: 'Draw cards equal to opponent hand.' })
lcase(lsrc, 'older printing with identical name and text is legal (reprint rule)', lcard({ id: 'b', name: 'Copycat', setId: 'swsh1', mark: 'D', text: 'Draw cards equal to opponent hand.' }), '2026-11-23', [legalCopy])
lcase(lsrc, 'same name with different text is not legal', lcard({ id: 'b', name: 'Rainbow Energy', setId: 'sm1', mark: 'D', text: 'Does 10 damage to the Pokemon.' }), '2026-11-23', [lcard({ id: 'a', name: 'Rainbow Energy', mark: 'I', text: 'Put 1 damage counter on the Pokemon.' })])
lcase(lsrc, 'basic energy without text is legal by name alone', lcard({ id: 'b', name: 'Darkness Energy', setId: 'base1', text: '' }), '2026-11-23', [lcard({ id: 'a', name: 'Darkness Energy', setId: 'me06', text: '' })])
lcase(lsrc, 'unknown legality throws naming the set', lcard({ setId: 'zz99' }))
lcase(lsrc, 'pre-mark-era card with no reprint match is simply not legal', lcard({ setId: 'dp1', setRelease: '2007-01-01' }))
lcase(lsrc, 'a 2023 card without a mark is not legal, not an error', lcard({ setId: 'swsh12.5', setRelease: '2023-01-20' }))
lcase(lsrc, 'a Basic Energy is legal whatever its set or mark', lcard({ setId: 'sv06.5', setRelease: '2024-08-02', name: 'Basic Darkness Energy', text: '', basicEnergy: true }))
lcase('generator', 'a card with a rule dated in the future is not legal', lcard({ setId: 'mep', setRelease: '2025-09-26' }))
lcase('generator', 'the era boundary 2024-04-01 is recent and throws', lcard({ setId: 'zz98', setRelease: '2024-04-01' }))
lcase('generator', 'the day before the era boundary is not an error', lcard({ setId: 'zz98', setRelease: '2024-03-31' }))
lcase('generator', 'a lowercase mark is normalised before the legality check', lcard({ mark: 'j', setId: 'zz97' }))
lcase('generator', 'a mark with a set rule that has not started is not legal', lcard({ mark: 'D', setId: 'mep' }))
const marks = [['j', 'uppercases a single letter'], ['None', 'drops the string None'], [undefined, 'a missing mark is dropped'], ['  h ', 'trims and uppercases'], ['HH', 'two letters are dropped'], ['', 'an empty string is dropped']]
write('legality.json', legV)
write('normalize-mark.json', marks.map(([m, n]) => vec(lsrc, n, { mark: m ?? null }, normalizeMark(m) ?? null)))

// ---------------------------------------------------------------- tcglive
const tsrc = 'decklist tests/unit/tcglive.test.ts'
const zorua = mk("N's Zorua", 'JTG', '097', { k: 'P', m: 'H', b: 1 })
const poke = mk('Poké Pad', 'POR', '081', { m: 'I' })
const boss1 = mk("Boss's Orders", 'MEG', '114', { m: 'I' })
const boss2 = mk("Boss's Orders", 'PAL', '172', { m: 'G' })
const dark = mk('Basic Darkness Energy', 'MEE', '015', { k: 'E', e: 1, m: 'I' })
const tiny = [zorua, poke, boss1, boss2, dark]
const fixtureText = readFileSync(join(DECKLIST, 'tests/fixtures/tcglive/zoroark-tcg-guides.txt'), 'utf8')
const tlV = []
const tl = (source, name, text, cards = tiny, label) => {
  const input = typeof text === 'string' ? { text } : text
  const realText = typeof text === 'string' ? text : text.repeat.unit.repeat(text.repeat.count)
  tlV.push(vec(source, name, { ...input, cards: label ?? cards }, parseTcgLive(realText, label === 'golden' ? golden : cards)))
}
tl(tsrc, 'parses the tcg-guides fixture with every line matched by set', fixtureText, golden, 'golden')
tl(tsrc, 'pads collector numbers to three digits', "4 N's Zorua JTG 97")
tl(tsrc, 'ignores headers, blank lines and the total line', "Pokémon: 1\n\n1 N's Zorua JTG 97\nTrainer: 1\n3 Poké Pad POR 81\nEnergy: 0\nTotal Cards: 4\n")
tl(tsrc, 'accepts Pokemon without accent and CRLF line endings', "Pokemon: 1\r\n1 N's Zorua JTG 97\r\nTotal Cards: 1\r\n")
tl(tsrc, 'resolves Basic Energy with the type in braces (exact set)', '8 Basic {D} Energy MEE 15')
tl(tsrc, 'resolves Basic Energy with the type in braces (wrong set falls back to name)', '8 Basic {D} Energy XXX 99')
tl(tsrc, 'falls back to the folded name when set and number are missing', '2 poke pad')
tl(tsrc, 'falls back to the folded name when set and number are wrong', '2 Poké Pad ZZZ 5')
tl(tsrc, "picks the highest regulation mark by name", "1 Boss's Orders")
tl(tsrc, 'picks the last printing on ties by name', '1 Ultra Ball', [mk('Ultra Ball', 'MEG', '131', { m: 'I' }), mk('Ultra Ball', 'SVI', '196', { m: 'I' })])
tl(tsrc, 'reports an unknown card as unmatched with a reason and never drops it', '1 Poké Pad POR 81\n2 Missingno XYZ 1')
tl(tsrc, 'saves over-limit lines at the legal limit and reports both quantities', "6 Boss's Orders MEG 114")
tl(tsrc, 'caps the deck at 60 across lines', '59 Basic {D} Energy MEE 15\n3 Poké Pad POR 81')
tl(tsrc, 'handles curly apostrophes, tabs, nbsp and trailing spaces', '4\tN’s Zorua\tJTG 97   \n  2 Boss’s Orders  ')
tl(tsrc, 'rejects empty input with error empty', '')
tl(tsrc, 'rejects whitespace-only input with error empty', ' \n\t\n')
tl(tsrc, 'rejects input over MAX_IMPORT_CHARS with error too-large without parsing', { repeat: { unit: '1 Poké Pad POR 81\n', count: Math.ceil(MAX_IMPORT_CHARS / 10) } })
tl(tsrc, 'input of exactly MAX_IMPORT_CHARS is parsed', { repeat: { unit: '1', count: MAX_IMPORT_CHARS } })
tl(tsrc, 'returns error no-cards when nothing looks like a card line', 'hello there\nPokémon: 3\nsome notes')
let junk = ''
for (let i = 0; i < 2000; i++) junk += String.fromCharCode((i * 7919) % 256)
tl(tsrc, 'does not throw on binary junk', junk)
tl(tsrc, 'does not throw on odd code points', '\u0000\uffff 9 \n99999 x')
const promo = mk('Pikachu', 'PR-SV', '123', { m: 'I' })
tl(tsrc, 'parses a hyphenated promo set code into set and number', '1 Pikachu PR-SV 123', [promo])
tl(tsrc, 'a hyphenated set code missing from the index falls back to the name', '1 Pikachu PR-SV 123', [mk('Pikachu', 'SSP', '057', { m: 'I' })])
for (const [label, ch] of [['tab', '\t'], ['no-break space', ' '], ['en quad', ' '], ['zero width space', '​'], ['narrow no-break space', ' '], ['ideographic space', '　'], ['byte order mark', '﻿']]) {
  tl(tsrc, `treats ${label} between fields as a plain space`, `4${ch}N's Zorua${ch}JTG${ch}97`)
}
tl(tsrc, 'does not treat a zero width joiner as a space', "4 N's Zorua‌JTG 97")
tl(tsrc, 'summary counts accepted of requested', "Pokémon: 4\n4 N's Zorua JTG 97\n1 Mystery Card XXX 1")
tl('generator', 'a line longer than 200 characters is truncated in raw', `1 ${'A'.repeat(260)}`)
tl('generator', 'a quantity of 1000 is not a card line (three digits at most)', '1000 Poké Pad POR 81')
tl('generator', 'a lowercase set code is not a set match', '1 Poké Pad por 81')
tl('generator', 'a collector number with a letter suffix keeps its case', '1 Pikachu SVP TG01', [mk('Pikachu', 'SVP', 'TG01', { m: 'I' })])
tl('generator', 'a header with accents folds like the rest', "POKÉMON : 1\n1 N's Zorua JTG 97")
tl('generator', 'a duplicate line adds to the same printing', "2 N's Zorua JTG 97\n2 N's Zorua JTG 97\n1 N's Zorua JTG 97")
tl('generator', 'an energy symbol outside the table is kept as written', '2 Basic {X} Energy MEE 15')
tl('generator', 'a mismatching name resolved by set is accepted via set', '1 Wrong Name POR 81')
tl('generator', 'a number that is all letters is not a number', '1 Poké Pad POR abc')
tl('generator', 'a zero quantity is requested 0 and accepted 0', '0 Poké Pad POR 81')
write('tcglive.json', tlV)

// ---------------------------------------------------------------- transform
const d = (over) => ({ id: 'sv09-097', localId: '097', name: 'N’s Zorua', image: 'https://assets.tcgdex.net/en/sv/sv09/097', category: 'Pokemon', stage: 'Basic', rarity: 'Common', regulationMark: 'I', set: { id: 'sv09' }, attacks: [{ name: 'Tackle', damage: 10 }], ...over })
const ctx = { today: '2026-11-23', setRules }
const trV = []
const tsrc2 = 'decklist tests/unit/transform.test.ts'
const toCase = (name, detail, setCode) => trV.push(vec(tsrc2, name, { fn: 'toIndexCard', detail, setCode }, toIndexCard(detail, setCode)))
toCase('Basic Pokémon gets category P, b flag, folded name and image path', d({}), 'JTG')
toCase('a Pokémon that evolves from another carries its name in p', d({ name: 'N’s Zoroark ex', stage: 'Stage1', evolveFrom: 'N’s Zorua' }), 'JTG')
toCase('ACE SPEC rarity sets a', d({ category: 'Trainer', stage: undefined, rarity: 'ACE SPEC Rare', name: 'Unfair Stamp' }), 'TWM')
toCase('Radiant Pokémon sets r', d({ name: 'Radiant Greninja' }), 'CRZ')
toCase('Prism Star rarity sets x', d({ rarity: 'Rare Holo Prism Star' }), 'TEU')
toCase('Basic Energy sets e', d({ category: 'Energy', energyType: 'Normal', stage: undefined, name: 'Darkness Energy', regulationMark: undefined }), 'MEE')
toCase('a card without an image gets an empty image path', d({ image: undefined }), 'JTG')
toCase('a stray mark value is dropped', d({ regulationMark: 'None' }), 'JTG')
toCase('a lowercase mark is uppercased', d({ regulationMark: 'j' }), 'JTG')
const src2 = (detail, setCode = 'JTG', setRelease = '2025-03-28') => ({ detail, setCode, setRelease })
const bi = (name, cards, c = ctx) => {
  let expected
  try { expected = { index: buildIndex(cards, c) } } catch (e) { expected = { error: e.message } }
  trV.push(vec(tsrc2, name, { fn: 'buildIndex', cards, today: c.today, setRules: c.setRules }, expected))
}
bi('buildIndex keeps a Basic Energy that has no mark and no matching reprint', [src2(d({ id: 'sv06.5-098', localId: '098', name: 'Basic Darkness Energy', category: 'Energy', energyType: 'Normal', stage: undefined, regulationMark: undefined, set: { id: 'sv06.5' } }), 'SFA', '2024-08-02')])
bi('includes a Delta Reign card with no mark and excludes a G-mark card', [src2(d({ id: 'me06-001', localId: '001', name: 'Heracross', regulationMark: undefined, set: { id: 'me06' } }), 'DLR', '2026-11-06'), src2(d({ id: 'sv03-001', name: 'Old G Card', regulationMark: 'G', set: { id: 'sv03' } }), 'OBF', '2023-08-11')])
const rc = (id, setId, effect, mark) => src2(d({ id, name: 'Rare Candy', category: 'Trainer', stage: undefined, effect, regulationMark: mark, set: { id: setId } }), id.toUpperCase(), '2017-02-03')
bi('includes an older printing with identical name and text, excludes one with different text', [rc('me01-125', 'me01', 'Evolve a Pokemon.', 'I'), rc('sm1-1', 'sm1', 'Evolve a Pokemon.', undefined), rc('xy1-1', 'xy1', 'Something else.', undefined)])
bi('a recent set with no mark and no rule fails loudly naming the set', [src2(d({ id: 'zz99-001', name: 'Mystery', regulationMark: undefined, set: { id: 'zz99' } }), 'ZZZ', '2026-12-01')])
bi('every unknown set is listed once with its card count', [src2(d({ id: 'zz99-001', name: 'A', regulationMark: undefined, set: { id: 'zz99' } }), 'ZZA', '2026-12-01'), src2(d({ id: 'zz99-002', name: 'B', regulationMark: undefined, set: { id: 'zz99' } }), 'ZZA', '2026-12-01'), src2(d({ id: 'zz98-001', name: 'C', regulationMark: undefined, set: { id: 'zz98' } }), 'ZZB', '2026-12-01')])
write('transform.json', trV)

// ---------------------------------------------------------------- differential run (seeded)
// Random decks and importer texts, answered once by the frozen TypeScript. The seed and counts are
// recorded in the file so the run can be repeated; the PHP rules must agree on every case.
const SEED = 20261201
const N_FOLD = 300
const N_DECKS = 150
const N_TEXTS = 60
let seedState = SEED
const rand = () => { // mulberry32
  seedState = (seedState + 0x6d2b79f5) | 0
  let t = Math.imul(seedState ^ (seedState >>> 15), 1 | seedState)
  t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t
  return ((t ^ (t >>> 14)) >>> 0) / 4294967296
}
const int = (lo, hi) => lo + Math.floor(rand() * (hi - lo + 1))
const pick = (arr) => arr[int(0, arr.length - 1)]
const chance = (p) => rand() < p

const alphabet = ['a', 'B', 'z', 'É', 'é', 'ñ', 'ü', 'ß', 'ø', 'İ', 'ǅ', 'Σ', 'ς', 'ж', 'ç', 'œ', '0', '7', ' ', ' ', '  ', '\t', '\n', ' ', '　', '﻿', '​', '‌', ' ', "'", '’', '‘', '-', '.', '(', ')', '/', '"', '&', 'é', 'ñ', '́', '日', '本', '😀', '𝔸']
const randomString = () => Array.from({ length: int(0, 14) }, () => pick(alphabet)).join('')
const diffFold = Array.from({ length: N_FOLD }, () => { const input = randomString(); return { input, expected: fold(input) } })

const special = golden.filter((c) => c.a || c.r || c.x || c.e)
const plain = golden.filter((c) => !(c.a || c.r || c.x || c.e))
const randomDeck = () => {
  const deck = []
  const n = int(0, 30)
  for (let i = 0; i < n; i++) {
    const c = chance(0.25) ? pick(special) : chance(0.1) ? { s: 'ZZZ', c: String(int(1, 99)) } : pick(plain)
    deck.push({ s: c.s, c: c.c, q: chance(0.05) ? int(0, 70) : chance(0.3) ? int(1, 6) : int(1, 4) })
  }
  return deck
}
const diffDecks = Array.from({ length: N_DECKS }, () => {
  const deck = randomDeck()
  const lookup = lookupOf(golden)
  // Validation, then a short random edit session whose end state must agree too.
  let edited = deckRules.normalizeDeck(deck)
  const ops = []
  for (let i = 0; i < int(0, 6); i++) {
    const kind = pick(['add', 'removeOne', 'removeAll', 'setQuantity'])
    const card = pick(chance(0.3) ? special : plain)
    if (kind === 'add') { edited = deckRules.addCard(edited, card, lookup).deck; ops.push({ op: 'add', s: card.s, c: card.c }) }
    else if (kind === 'removeOne') { const t = edited.length ? pick(edited) : card; edited = deckRules.removeOne(edited, t.s, t.c); ops.push({ op: 'removeOne', s: t.s, c: t.c }) }
    else if (kind === 'removeAll') { const t = edited.length ? pick(edited) : card; edited = deckRules.removeAll(edited, t.s, t.c); ops.push({ op: 'removeAll', s: t.s, c: t.c }) }
    else { const t = edited.length ? pick(edited) : card; const wanted = pick([0, 1, 3, 4, 5, 9, 61, -2, 2.7]); edited = deckRules.setQuantity(edited, t.s, t.c, wanted, lookup).deck; ops.push({ op: 'setQuantity', s: t.s, c: t.c, wanted }) }
  }
  return { deck, issues: validateDeck(deck, lookup), ops, edited }
})

const energyBrace = { Grass: 'G', Fire: 'R', Water: 'W', Lightning: 'L', Psychic: 'P', Fighting: 'F', Darkness: 'D', Metal: 'M' }
const SEPS = [' ', ' ', ' ', '\t', ' ', '  ', '　', ' ']
const lineFor = (c, q) => {
  const sep = () => pick(SEPS)
  let name = c.n
  if (chance(0.15)) name = name.normalize('NFD').replace(/[̀-ͯ]/g, '')
  if (chance(0.15)) name = name.replace(/'/g, '’')
  const basic = /^Basic (\w+) Energy$/.exec(name)
  if (basic && energyBrace[basic[1]] && chance(0.7)) name = `Basic {${energyBrace[basic[1]]}} Energy`
  const num = chance(0.3) ? c.c.replace(/^0+(?=\d)/, '') : c.c
  const mode = rand()
  if (mode < 0.65) return `${q}${sep()}${name}${sep()}${c.s}${sep()}${num}`
  if (mode < 0.8) return `${q}${sep()}${name}`
  if (mode < 0.9) return `${q}${sep()}${name}${sep()}ZZZ${sep()}${int(1, 300)}`
  if (mode < 0.95) return `${q}${sep()}${name.toUpperCase()}${sep()}${c.s.toLowerCase()}${sep()}${num}`
  return `${q}${sep()}${name} ${c.s}`
}
const noise = ['Pokémon: 12', 'Trainer: 30', 'Energy: 8', 'Total Cards: 60', '', '   ', 'PokÉmon : 3', 'Deck notes here', '12', 'x 4 Ultra Ball', '99999 Ultra Ball', '4Ultra Ball MEG 131']
const diffTexts = Array.from({ length: N_TEXTS }, () => {
  const lines = []
  for (let i = 0; i < int(1, 24); i++) {
    if (chance(0.15)) lines.push(pick(noise))
    else if (chance(0.05)) lines.push(`${int(1, 4)} Totally Unknown Card ${int(1, 99)}`)
    else lines.push(lineFor(chance(0.2) ? pick(special) : pick(plain), chance(0.2) ? int(5, 70) : int(1, 4)))
  }
  const text = lines.join(chance(0.3) ? '\r\n' : '\n') + (chance(0.5) ? '\n' : '')
  const preview = parseTcgLive(text, golden)
  // Cards are stored as their printing key to keep the file small: the key is what the importer decides.
  return {
    text,
    expected: { ...preview, lines: preview.lines.map((l) => ({ ...l, card: l.card ? `${l.card.s}-${l.card.c}` : undefined })) },
  }
})
write('differential.json', { seed: SEED, generatedOn: GENERATED_ON, counts: { fold: N_FOLD, decks: N_DECKS, texts: N_TEXTS }, fold: diffFold, decks: diffDecks, texts: diffTexts })

// ---------------------------------------------------------------- builder slice and its frozen output
const cacheKey = (p) => createHash('sha1').update(p).digest('hex')
const cacheRead = (p) => { const f = join(DECKLIST, '.cache/tcgdex', `${cacheKey(p)}.json`); return existsSync(f) ? JSON.parse(readFileSync(f, 'utf8')) : null }
const allBriefs = cacheRead('/sets')
const fullSets = Object.fromEntries(allBriefs.map((b) => [b.id, cacheRead(`/sets/${b.id}`)]))
const tcgp = allBriefs.map((b) => fullSets[b.id]).find((s) => s?.serie?.id === 'tcgp')
const detailsOf = (s) => s.cards.map((c) => ({ c, d: cacheRead(`/cards/${c.id}`) })).filter((x) => x.d)
const pickFirst = (id, n) => ({ id, keep: detailsOf(fullSets[id]).slice(0, n).map((x) => x.c.id) })
const energyIds = detailsOf(fullSets['sv06.5']).filter((x) => x.d.category === 'Energy' && x.d.energyType === 'Normal').map((x) => x.c.id)
const sliceSpec = [
  pickFirst('me06', 30),
  { id: 'sv06.5', keep: [...new Set([...detailsOf(fullSets['sv06.5']).slice(0, 20).map((x) => x.c.id), ...energyIds])] },
  pickFirst('2024sv', 8),
  pickFirst('30th-c', 12),
]
const recentNames = new Set(sliceSpec.flatMap((s) => detailsOf(fullSets[s.id]).filter((x) => s.keep.includes(x.c.id) && x.d.regulationMark && x.d.regulationMark >= 'H').map((x) => x.d.name)))
const oldDetails = detailsOf(fullSets['swsh1'])
sliceSpec.push({ id: 'swsh1', keep: [...oldDetails.filter((x) => recentNames.has(x.d.name)).map((x) => x.c.id).slice(0, 12), ...oldDetails.filter((x) => !recentNames.has(x.d.name)).map((x) => x.c.id).slice(0, 4)] })

const slice = { sets: [], setFiles: {}, cardFiles: {} }
for (const { id, keep } of sliceSpec) {
  const full = fullSets[id]
  slice.sets.push({ id, name: full.name })
  slice.setFiles[id] = { ...full, cards: full.cards.filter((c) => keep.includes(c.id)) }
  for (const cid of keep) slice.cardFiles[cid] = cacheRead(`/cards/${cid}`)
}
const tcgpId = tcgp.id
slice.sets.push({ id: tcgpId, name: tcgp.name })
slice.setFiles[tcgpId] = { ...tcgp, cards: tcgp.cards.slice(0, 3) }

const sliceDir = join(OUT, 'tcgdex-slice')
rmSync(sliceDir, { recursive: true, force: true })
mkdirSync(join(sliceDir, 'sets'), { recursive: true })
mkdirSync(join(sliceDir, 'cards'), { recursive: true })
const wj = (f, v) => writeFileSync(f, JSON.stringify(v) + '\n')
wj(join(sliceDir, 'sets.json'), slice.sets)
for (const [id, v] of Object.entries(slice.setFiles)) wj(join(sliceDir, 'sets', `${id}.json`), v)
for (const [id, v] of Object.entries(slice.cardFiles)) wj(join(sliceDir, 'cards', `${id}.json`), v)

// Run Decklist's own build-index.ts, verbatim, over the slice in a throwaway directory with the network cut.
function runFrozenBuilder(label, mutate) {
  const tmp = mkdtempSync(join(tmpdir(), 'decks-builder-'))
  try {
    mkdirSync(join(tmp, 'app/utils'), { recursive: true })
    mkdirSync(join(tmp, 'data'), { recursive: true })
    mkdirSync(join(tmp, '.cache/tcgdex'), { recursive: true })
    cpSync(join(DECKLIST, 'scripts'), join(tmp, 'scripts'), { recursive: true })
    cpSync(join(DECKLIST, 'app/utils/fold.ts'), join(tmp, 'app/utils/fold.ts'))
    cpSync(join(DECKLIST, 'app/types.ts'), join(tmp, 'app/types.ts'))
    const rules = JSON.parse(readFileSync(join(DECKLIST, 'data/sets.json'), 'utf8'))
    const put = (path, v) => writeFileSync(join(tmp, '.cache/tcgdex', `${cacheKey(path)}.json`), JSON.stringify(v))
    const sl = structuredClone(slice)
    mutate?.({ rules, slice: sl })
    writeFileSync(join(tmp, 'data/sets.json'), JSON.stringify(rules))
    put('/sets', sl.sets)
    for (const [id, v] of Object.entries(sl.setFiles)) put(`/sets/${id}`, v)
    for (const [id, v] of Object.entries(sl.cardFiles)) put(`/cards/${id}`, v)
    writeFileSync(join(tmp, 'nofetch.mjs'), "globalThis.fetch = () => { throw new Error('network disabled') }\n")
    try {
      execFileSync('node', ['--import', './nofetch.mjs', 'scripts/build-index.ts'], { cwd: tmp, stdio: 'pipe' })
    } catch (e) {
      const text = `${e.stderr}`
      const line = text.split('\n').find((l) => /^Error: /.test(l))
      return { error: line ? line.replace(/^Error: /, '') : text }
    }
    return { cards: readFileSync(join(tmp, 'public/cards.json'), 'utf8'), meta: JSON.parse(readFileSync(join(tmp, 'app/data/index-meta.json'), 'utf8')) }
  } finally {
    rmSync(tmp, { recursive: true, force: true })
  }
}
const builderDir = join(OUT, 'builder')
rmSync(builderDir, { recursive: true, force: true })
mkdirSync(builderDir, { recursive: true })
const ok = runFrozenBuilder('ok')
if (ok.error) throw new Error(`frozen builder failed on the slice: ${ok.error}`)
writeFileSync(join(builderDir, 'cards.json'), ok.cards)
write('builder/index-meta.json', { ...ok.meta, date: GENERATED_ON })
const unknown = runFrozenBuilder('unknown-set', ({ rules }) => { delete rules.me06 })
const noAbbrev = runFrozenBuilder('no-abbreviation', ({ slice: s }) => { s.setFiles['sv06.5'].abbreviation = {}; delete s.setFiles['sv06.5'].tcgOnline })
write('builder/failures.json', { unknownSet: { removedRule: 'me06', error: unknown.error }, noAbbreviation: { set: 'sv06.5', error: noAbbrev.error } })

console.log(JSON.stringify({
  generatedOn: GENERATED_ON,
  vectors: { fold: foldInputs.length, deck: deckV.length, validate: validateV.length, legality: legV.length, normalizeMark: marks.length, tcglive: tlV.length, transform: trV.length },
  slice: { sets: slice.sets.length, cards: Object.keys(slice.cardFiles).length },
  builder: { count: ok.meta.count, hash: ok.meta.hash, unknownSetError: unknown.error, noAbbreviationError: noAbbrev.error },
}, null, 1))
