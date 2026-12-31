# Design — AMIGO TCG

Locked design system. Design runs read this file first; pages defer to it.
Amend it explicitly — never work around it.

It covers the public pages (landing, collection, sets, set, activity, card),
the "collector's binder" system. The owner, auth, legal and error pages still
run an older system, described only in **Legacy** at the end; do not extend it.

Rejected directions, not to be reopened: nightwire/cyberpunk, luxury-vault
gold, auction-ledger layouts without images, per-card-type accent colours as a
blanket rule, a hue per rarity string, a price-driven accent, a busy
rainbow-holo ring, top-loaders and penny sleeves, other font pairings.

"A price-driven accent" means colour that varies with the size or level of a
price (a hotter colour for a pricier card). It does not forbid `--color-drop`,
which marks the direction of a price move only, on every fall and with no
threshold (see Colour meaning).

## System
- Genre · modern-minimal (restrained, data-forward, one accent)
- Macrostructure · collector's binder: a value cover (headline figure, range move, value line, "This week" strip), set divider tabs, and cards on a stock sheet with hang tags
- Theme · custom (vibe: "bone-paper trading floor, one signal green, cards do the talking")
- Axes · paper-band: light (bone, not stark white) / display-style: grotesk-variable-width (Anybody display + Hanken Grotesk body + Martian Mono numerals) / accent-hue: warm-neutral base + one cool-green signal

## Tokens
The current tokens live in `resources/css/revamp.css` (`:root`, plus the dark
blocks). Per-page sheets (`collection.css`, `card.css`, …) add only
page-scoped values.

```css
:root {
  --color-paper:      oklch(94% 0.012 85);   /* page: bone */
  --color-paper-2:    oklch(91% 0.014 85);
  --color-paper-3:    oklch(87% 0.014 85);
  --color-ink:        oklch(18% 0.006 85);
  --color-ink-2:      oklch(24% 0.006 85);
  --color-muted:      oklch(46% 0.010 85);
  --color-stock:      oklch(98.2% 0.007 90); /* raised card-stock: sheets, tags, slips */
  --color-flat:       oklch(52% 0.008 85);   /* neutral price text (flat); dark enough for 11px type to pass AA on stock */
  --color-drop:       oklch(50% 0.16 8);     /* price FALL text and chart line only; never a fill or frame; not --danger. 6.2:1 on stock; hue 8 is about 21 degrees off --danger (hue 29) */
  --color-danger:     oklch(50% 0.17 29);    /* destructive actions and validation errors only, as text or icon; 5.5:1 on paper and stock */
  --color-warning:    oklch(48% 0.10 70);    /* "this needs a look" states only, as text or icon; 5.6:1 on paper and stock */
  --color-rule:       oklch(18% 0.006 85 / .14); /* hairline dividers only */
  --color-rule-2:     oklch(18% 0.006 85 / .32); /* stronger rule: tabs, tag outlines */
  --color-accent:     oklch(70% 0.16 155);   /* the ONE accent: price up (fills, dots) */
  --color-accent-deep: oklch(50% 0.13 155);  /* the same green as TEXT on paper/stock */
  --color-focus:      oklch(50% 0.13 155);   /* = accent-deep */

  --font-display: "Anybody", "Archivo", system-ui, sans-serif;  /* wdth axis, set via font-variation-settings */
  --font-body:    "Hanken Grotesk", system-ui, sans-serif;
  --font-mono:    "Martian Mono", ui-monospace, monospace;      /* wdth 87.5 — numbers ONLY: prices, card #, dates */

  --ease-out: cubic-bezier(.2,.8,.2,1);
  --ease-settle: cubic-bezier(.22,1,.36,1);
  --dur-fast: 120ms;  --dur-base: 240ms;  --dur-slow: 520ms;

  /* Plastic, paper and shadow materials */
  --color-sleeve-fill / -edge / -seam, --color-sheen, --color-highlight(-hi), --color-glint(-hi),
  --color-binder-page, --color-grain, --color-string
  --shadow-contact, --shadow-ambient, --shadow-rest, --shadow-lift, --shadow-sheet   /* ink-tinted, never coloured */

  --radius-pill: 999px;  --radius-tag: 3px;  --radius-tab: 8px 8px 0 0;
  --space-2xs..2xl: 4 / 8 / 12 / 16 / 24 / 40 / 64px;  --gutter: clamp(16px, 4vw, 56px);  --bar-h: 56px;
  --text-2xs..lg: .6875 / .75 / .875 / 1.0625rem / min(1.333rem, .9rem + 1.2svh);
  --text-display / -h2 / -close: fluid, capped by viewport height
  --text-figure: min(clamp(4.5rem, 2rem + 8vw, 7.5rem), 15svh)   /* the page's one headline figure: 72–120 px (less on a very short viewport), display face; "$1,234,567.89" is 4.5em at wdth 62 and fits a 360px phone at 72px */
  --text-masthead: clamp(2rem, 1.4rem + 1.6vw, 2.75rem)          /* a page's name as a label: 32 px on a phone, 44 px from about 1350 px wide */
}

/* Dark theme: surfaces near-black, never pure black. Cards stay the colour. */
:root[data-theme='dark'] {   /* also applied by prefers-color-scheme when nothing is stored */
  --color-paper: oklch(18.5% .004 85);  --color-paper-2: oklch(21.5% .005 85);  --color-paper-3: oklch(25.5% .006 85);
  --color-stock: oklch(27% .006 85);
  --color-ink: oklch(95% .012 85);  --color-ink-2: oklch(88% .012 85);
  --color-muted: oklch(65% .012 85);  --color-flat: oklch(74% .012 85);
  --color-rule: oklch(95% .012 85 / .14);  --color-rule-2: oklch(95% .012 85 / .30);
  --color-accent-deep: oklch(82% .17 155);  --color-focus: oklch(82% .17 155);
  --color-drop: oklch(76% .13 8);    /* 6.6:1 on dark stock; about 20 degrees off dark --danger */
  --color-danger: oklch(72% .15 29);  --color-warning: oklch(80% .13 78);   /* both pass AA on dark stock */
  --color-binder-page: oklch(23.5% .006 85);   /* plus the plastic and shadow tokens, retuned for dark */
}
```

A page's name (the collector's name, the set's name, the Sets and Activity
headings) is a masthead label at `--text-masthead`; the page's headline figure
(collection total, set value, card price, Activity value) is `--text-figure`.
The page-scoped `--col-who`, `--sts-who` and `--act-who` are retired: the name
is no longer the hero.

Page-scoped values (not global tokens): `--col-foil-1..4`, `--col-silver(-hi)`,
`--col-chip-ink` (collection) and `--crd-foil-1..4` (card page) tune the rarity
chips; `--set-pencil` (set page) is the pencilled number on a missing pocket, a
cool grey (oklch 42% L light / 76% dark, chroma .01, hue 260).

## Rules
**Non-negotiable, not just taste. A few carry narrow, explicit exceptions
(named below); never loosen one wholesale.**

### Type
- **Two families plus mono.** Anybody is display only (headings, brand, card names, and the page's one headline figure), driven by its *width* axis (`font-variation-settings: 'wdth' N`) for condensed-vs-normal voices; Hanken Grotesk is body and UI text. `font-stretch` does **not** map this axis in Chrome — always set width via `font-variation-settings`, never `font-stretch`. Archivo is only the display fallback.
- **Martian Mono is reserved for numerals** (prices, card IDs, dates) — never body text, never headings. That is the whole "outlier" budget. The one narrow exception runs the other way: the page's single **headline figure** (collection total, set value, card price, Activity value) is set in the display face at `--text-figure`; every other numeral stays Martian Mono. The one exception is a few words on the card page (`.crd-tsub`, `.crd-vo` "owned", `.crd-ch-read`).

### Colour meaning
- **One accent, for price semantics.** `--color-accent` (green) means "price trending up" — fills and dots; `--color-accent-deep` is the same green as text (the pure accent fails contrast as type). A rise gets `▲`, a fall gets `▼` and a flat price (`±$0.00`) stays in `--color-flat` with no glyph. Direction is the only thing colour says about a price. No comparable price → show nothing.
- **`--color-drop` is the one token for a falling price**, under four limits: (1) it colours movement figures, the movers block and the chart line and area when the range ended lower; never a fill, tile frame or background. (2) It always comes with `▼` and the minus sign, so colour is never the only cue. (3) It is a token distinct from the destructive and validation red (`--danger`, legacy), so delete and error keep their own meaning; it needs AA contrast at 11 px on `--color-stock` in both themes. (4) **Every** fall gets it, with no size threshold: size is the movers block's job. This is not a price-driven accent (see the rejected list): it says which way a price moved, never how big or how expensive it is.
- **Bounded non-price uses of green**, and no others: the focus ring (`--color-focus`), the underline on the current nav item (`--color-accent`), the 2px hairline under the wordmark in emails, and the dot in the brand mark.
- **Red (danger) is a separate, narrow exception:** destructive actions (delete) and validation errors only — never price direction, never decorative, never a second accent. "This number went down" is `--color-drop`, not red. On the binder system it is `--color-danger`, as text or icon (never a fill: a destructive confirm button is outlined); owner pages still use legacy `--danger` until they move.
- **Amber (warning) is a third, equally narrow exception:** "this needs a look" states only (the needs-variant-review flag). It is not "destructive" or "failed" — sharing red with Delete blurred that difference. Never for destructive actions, price direction, or per-category colour (that reintroduces the rejected per-type accents). On the binder system it is `--color-warning`, as text or icon: the deck list's "{n} to fix" uses it, while a legal deck is plain ink (green stays price-only). Owner pages still use legacy `--warning`.

### Brand
**Wordmark** (brand AMIGO TCG, text only, no asset). Display face (Anybody, `wdth` about 78, weight 800, capitals, tracking +0.015em): **AMIGO** at full weight in ink, **TCG** lighter in `--color-muted`, then the green dot. No descriptor line. The text comes from `config('brand.name')` and `<x-brand.wordmark>`. Never put a game's name in the wordmark. The email layout keeps a text wordmark with hex values and its 2px green hairline.

### Rarity
- A tile shows the collector shorthand (`Rarity::abbreviate`: SIR, MHR, RR…); the full name lives on the detail page. tcgdex's literal `"None"` renders nothing, not "N".
- **`Rarity::tier()` gives a 3-tier accent, the one carve-out from "one accent".** It follows fixed *printed* rarity, never fluctuating market price, with a neutral → silver → foil escalation; it is not a hue per rarity string.
  - `standard` (Common/Uncommon/Rare) — no accent.
  - `silver` (Rare Holo, Double Rare, Ultra Rare, Promo, Trainer Gallery Rare Holo) — chip fill `linear-gradient(oklch(96% .006 250) → oklch(88% .008 250))` (dark: 88% → 78%).
  - `chase` (Illustration/Special Illustration/Hyper/Mega Hyper/Ace Spec/Shiny(Ultra) Rare, Secret Rare) — chip fill of pastel foil (`--col-foil-1..4`, oklch 84–90% L, chroma .07, hues 200/300/20/95), plus a thin foil `.ring` around the card. A restrained foil, not a rainbow ring.
  - Both chip fills carry ink text `oklch(22% .006 85)`. An unrecognised rarity string tiers as `standard`, never guessed into `chase`: this is a visual accent, not a value judgment.
- A graded copy replaces the rarity chip with the slab label (`PSA 10`) and gets no tier accent; on the card page its stub reads `PSA 10 graded`.

### Images
- **Card images are the content.** The page is a quiet sheet — paper, a hairline, no ornament competing with the artwork.
- **Image is optional, data is not.** Every card renders name, number or set, and price with no image: a hatched face carrying the card name and "No image" (`.col-pic--empty`; `.crd-noimg` on the card page).
- The official art is the primary image everywhere: tiles, the card page's plate and its link preview. The collector's own photo is the card page's second view, and it leads only when the card has no official art. The admin set grid is the owner's working view and keeps the photo first.
- A failed load retries `low.webp` once as `high.webp`, then shows the "No image" face; a decorative logo disappears; an Activity thumbnail is dropped and its paper frame stays. Never a broken frame. Collection and set tiles (`collection.js`) and the card page (`card.js`) share this through `dom-helpers.js`; Activity uses its own `degradeThumb`.

### Money
Every amount is US cents and renders through `Money` as US dollars; a total is one amount (`<x-value-totals>` takes one figure, or the dash when nothing is priced). There is no currency badge, map or footnote anywhere.
- **Every price is an approximate TCGplayer market price, and a page says so once, never per figure.** Figures stay clean (`$400`): no mark on hang tags, feed rows, pills or slips. A muted note beside the page's first figure reads `Approx. TCGplayer market prices.` (collection, set, Sets and Activity, in their `*-note` line); the card page's "Market value" head reads `Approx. market prices · 17 Nov 2026`, since its tags name their own source. A page with no price shows no note. Pipeline names (tcgdex, tcgcsv) never label a price on a page; the footer credits them as the data source.

### Motion
- Anything that moves uses `transform`/`opacity`. Controls and the theme switch may also transition `background-color`, `color`, `border-color` and `box-shadow`; never layout properties.
- App pages: `--dur-fast`/`--dur-base` for hover, focus and state changes; a staggered card entrance (30–55 ms per item, capped) with `--ease-out` or `--ease-settle`. A one-off page entrance (the collection, Sets and Activity heads, Activity day sheets and chart cover, the card page's plate, name, price tags and chart cover) may use `--ease-settle`, never longer than `--dur-slow`.
- Landing only: the scroll choreography may run entrances of 460–900 ms with `--ease-settle`. It is the one place longer timings are allowed.
- **One hover primitive**: the tile lifts (`translateY(-7px)` on hover-capable pointers; keyboard focus lifts it too) while a deeper shadow fades in, plus one one-shot sleeve-reflection sweep per hover.
- **Entrance/hover cascade split.** The outer wrapper (`.col-slot`) owns the entrance animation (`opacity`/`transform`, `animation-fill-mode: forwards`); the inner `.col-card` owns the hover/focus transform. Never both on one element: a finished `forwards` animation pins `transform` above `:hover` in the cascade and silently kills the hover.
- **Reduced motion** (`prefers-reduced-motion: reduce`, or the `still` class): all durations → 0, entrances and sweeps off, hover collapses to a 2px ink ring.
- **No count-up.** A headline value renders as its real value; no page animates a number.
- **Exits mirror entrances.** An overlay that animates in (drawer, sheet, modal, dialog, menu) also animates out: `transform`/`opacity` only, shorter than its entrance, instant under reduced motion. Focus returns to the opener without waiting for the animation.

## Interaction
- Primary action: the whole card is the link target.
- Controls are pills (`--radius-pill`); a segmented control's active state is a filled ink pill with stock text (`aria-pressed`).
- Tabs are divider tabs (`--radius-tab`, `--color-rule-2` edge): real `tablist`/`tab` controls with manual activation (arrows move focus, Enter or Space selects).
- Shared form and feedback primitives live in `resources/views/components/ui/` (`x-ui.field`, `x-ui.dialog`, `x-ui.notice`, `x-ui.back`, `x-ui.date-picker`) with their styles in `resources/css/ui.css`.
- **Date picker** (`x-ui.date-picker`, `resources/js/ui/date-picker.js`): for a date someone knows, such as a birthdate (form guides favour typing over a calendar for those). A legend, then a month list ("03 · March") and typed day and four-digit year boxes on one row, each labelled; under 360 px the month takes its own row. Choosing a month (by pointer or Enter), two day digits or one from 4 to 9, and four year digits each move the cursor to the next box, then to the field named by `next`; Backspace in an empty box goes back; arriving in a box selects what it holds. With nothing typed, today shows as the hint in `--color-muted` (the month list's empty choice reads "December (today)") and is never a value. The hidden field holds MM/DD/YY only once the three boxes form a real date from the earliest year to today (by default 99 years ago, so the two-digit year of MM/DD/YY always names one century); a month and day with a year of one to three digits leave it empty and the hint (a polite live region) asks for all four digits, in the muted colour; an impossible or out-of-range date leaves it empty and turns the hint into a `--color-warning` message. Every box asks the browser not to autofill.
- **Back control** (`x-ui.back`, `href` and `label`): the page's one way back, above its title. A pill with a `--color-rule-2` border, an arrow (`aria-hidden`) and the label in ink, at least 44 by 44 px; the border turns ink and the arrow nudges left on hover (no nudge under reduced motion). Deck pages: the list goes to the signed-in user's collection ("Your collection") or home ("Home"), the editor to the list ("All decks"), the print page to its deck ("Back to the deck"), a deck-not-found state to the list. Never a grey text link. A notice is `role="alert"` for the danger tone and `role="status"` otherwise; an unknown tone falls back to info. Admin pages reuse them (Phase 10) instead of the legacy `x-*` form components.
- Two dialog mechanisms exist and each stays with its surface. The legacy owner screens use the Alpine `focusTrap` component (`resources/js/app.js`). Public pages with no Alpine use `x-ui.dialog`, a native `<dialog>` opened with `showModal()`: Tab stays inside, Escape closes, a click on the backdrop or the close control closes, and focus returns to the control that opened it.
- Focus: `outline: 2px solid var(--color-focus)`, offset 3px by default (6px on cards, inside on tabs) — the same treatment as hover, so keyboard users get full parity.

## Binder primitives (public pages)
Materials, not boxes: every primitive is a physical thing a collector already
knows, built only from the tokens above. Ownership is the default state;
absence is what gets the treatment (an empty pocket).
- **Stock sheet** — `--color-stock` surface with `--shadow-sheet` and paper grain; the cards sit on it. `--shadow-sheet` draws nothing along the sheet's top edge (no inset highlight, no shadow reaching above it), so a selected divider tab runs straight into its sheet.
- **Collection tile** (`.col-*`, shared by the collection page, the set page and the card page's related strip) — `.col-slot` (entrance) › `.col-card` (hover) › the card frame, with a hang tag under it. Meta: name, `#N` (set abbreviation + number outside a set), rarity chip or slab, `×N` for several copies. A stamped print (Prize Pack and the rest of `CardVariants::STAMPS`) shows the plain print's catalogue art, so its stamp is set on the card: a straight `--color-stock` band across the foot of the art (`.col-seal`, `--color-rule-2` hairlines above and below, ink text in the body face, one line, ellipsis), carrying the stamp's name as collectors write it (`Poké Ball`, `Pokémon Center`), the first two then `+N`. No official stamp logos, no new colour. Every tile takes one pocket of the same size, in any order: the grid is uniform and no card is enlarged, the priciest included; Value order already puts the best cards first.
- **Divider tabs** — on the collection page they are the set filter (`setsQuery()` + `$setFilter`; no chip rail, no dropdown); the selected set links to its page.
- **Card type select** — one `All types` select with `Pokémon` / `Trainer` / `Energy` option groups, on the collection toolbar beside the rarity select (`.col-select`) and on Manage collection beside the variant select (`.nw-pill-select`). Only held kinds are listed, and it is absent when the collection holds one kind.
- **Hang tag** — a `--radius-tag` stock tag under a card carrying its price. The move reads `▲ +$2.40 · 7d` / `▼ −$1.00 · 7d` / `±$0.00 · 7d` in `.col-mono` (`Money::move()` with `Money::glyph()`), against the same print seven days earlier (`CardPriceResolver::weekDeltaFor`); a rise is `--color-accent-deep`, a fall `--color-drop` on the figure only, a flat move `--color-flat` with no glyph; there is no green dot; nothing when there is no comparable price a week old. No price reads "No price".
- **Binder page + pockets** — `--color-binder-page` with clear pockets (`--color-sleeve-*`); a missing card is an empty pocket with its number pencilled in. On the set page missing cards are opt-in (`Show the N missing`, N = imported cards minus owned, off by default, hidden when none is missing); each `<x-revamp.missing-pocket>` links to the card page, shows the card's art greyed behind the plastic, its number in `--set-pencil` at `--text-lg`, and its price on a stock slip; no hang tag, no move.
- **Master set** — a set the collector counts by version (their switch on their own set page, which visitors never get). One pocket per version, each a tile like any other, named under it (`Normal`, `Holo`, `Reverse`, or the pattern's name); a pattern pocket shows that pattern's own picture, and an empty version pocket keeps muted colour, not grey, so the pattern can be told apart. Every figure, the strip included, counts pockets and says `versions`. A copy that fills no pocket keeps its own tile after the card's pockets, named by its print. A `Master set` pill (`.set-master`, `.sts-master`: ink hairline, no new colour) marks the set wherever its figures appear.
- **Want pill** (`.set-want`) — only for the owner, in a missing pocket's corner, a sibling of the pocket's link: `Want` on stock, `Wanted ✓` in filled ink, `aria-pressed`, at least 44 px on a coarse pointer. Ink, never green or amber: wanting is not a price move or a warning.
- **Wishlist** (`/{u}/wishlist`, `wishlist.css`) — the collection's tiles and hang tags on a stock sheet, each with a foot row (the wanted print, a `Remove` text button). The head gives the count and the price of one of each; unpriced wants are counted apart. `Add a card` opens an `x-ui.dialog`: search by name, pick a result, choose a print (`Any print` first). The head also carries the publish control. A tile's target row offers `Set target` / `Edit` (a dialog), and a price at or below the target gets an ink pill, `At your target`: text and fill, never a price colour. A visitor to a published list gets `{name}’s wishlist` with tiles, total and search, and no controls, targets or marks.
- **What the rest of the set costs** — on the set page, a second `.col-summary` line right under the summary gives the missing cards' price together, toggle on or off: `The rest of the set: $1,303.09 for the 107 missing cards, one of each.` (the label in `--color-muted`, figures in `.col-mono`; one missing card reads `for the 1 missing card.`). It is one copy of every card number the collector does not own, each at its pocket's slip price (`Valuation::missingTotal()`), over the whole set, never the searched or filtered grid. When some missing cards have no price it reads `$X for one of each missing card. N of M missing cards priced.`, N counting the cards the figure covers and M every strip slot not owned, imported or not. The page's one `Approx. TCGplayer market prices.` shows when either total has a figure. Hidden when nothing is missing or no missing card is priced. No buy, cart or shop words: a fact about the set, not a quote. Not on the Sets list.
- **Printed strip** — set progress as a one-line strip with hollow slots for missing cards; it replaces a progress bar on public set screens. One slot rule everywhere (`PrintedStrip::slots()`): a card whose number is plain digits within the set total sits at its number; lettered numbers (TG, GG, SV…) and numbers outside the total are grouped after the numbered run; a number the catalogue has not imported is a grey, unnumbered slot; an imported card you do not own is hollow (numbered on the set page). On the set page (`.set-strip`) it carries the never-round-to-zero % mark and scale marks (`StripScale`) at the first slot, every 50th and the last. On the Sets list the slots compress to a 10 px track: owned runs filled, missing runs hollow, unimported slots left as the grey track.
- **Sets list** — default sort **By value** (Newest and Completion remain). The sets that hold most of the value are cards, each under its own divider tab (set code, year): the set logo straight on the sheet (no tray or frame of its own), name, series, owned value as the figure, `N%` of the collection's value, the printed strip and "Completed N / M %". The long tail is a compact set table (name, code · year, mini completion bar, owned value).
- **Value cover** — the head of the collection page: the headline figure (`--text-figure`), the range move labelled as collection value, the date, a value line, and the "This week" strip. It replaces the old one-line summary. The page's name is a masthead label above it.
- **"This week" chip strip** — one biggest drop and one biggest rise as chips, with a link to Activity.
- **Top cards shelf** — the priciest cards as ordinary collection tiles in the same pocket size; no card is enlarged.
- **Movers block** — Biggest drops and Biggest rises as tables with card art, name, set · number · rarity, `▼`/`▲` with the percent and the dollars side by side, and the current price; each row links to the card page. A card with no comparable price a week old is not listed.
- **Fact callout** — one sentence stating a fact, set off by an ink rule (`Pitch Black holds 42% of the value.`).

### Price charts (Activity, card page)
A stock sheet behind divider tabs `1M · 3M · 6M · 1Y`, selection in `?range=` (absent = 1M). The range move and end dot are green only when the range ended higher; a range that ended lower draws its line, area, end dot and move text in `--color-drop` (with `▼` and the minus sign), and a flat range stays `--color-flat`. A muted "History since 15 Sep" sits under the chart when the data starts after the range start. Days read `4 Nov`, with the year only when it is not this year (`4 Nov 2025`; `DayLabel::of()`), on every date. The chart is a keyboard `slider` (←/→/Home/End/Esc; value = the day read, value text = the readout); a pointer reading never reaches the screen reader.

### Activity page
- Activity is "over time": the collection page is now. The headline figure (`--text-figure`) leads with the range move, then the chart on a stock sheet whose head reads "Collection value · 3 months" (`+$12.40 · 3 months`), then the feed. The series has a value on every sampled day, so the chart is one continuous line, nothing dotted. The heading is a masthead label (`--text-masthead`).
- The feed is one stock sheet per calendar day (UTC) under a divider tab (`4 Nov` · `N updates`). In a row a rise is `--color-accent-deep` with `▲`, a fall is `--color-drop` with `▼` and the minus sign, an addition's price is ink, and a price move under $1.00 is not listed. Bulk additions under a threshold collapse into one group row per day (`28 small additions · Delta Reign · each under $0.30`, with "Show all"); notable additions and price moves stay individual.

### Card page (`/{user}/{set}/{number}`)
Classes `.crd-*` in `resources/css/card.css`, behaviour in `resources/js/card.js` (pure parts in `card-helpers.js` and, for the chart, `chart-helpers.js`, covered by `npm run test:js`; the chart slider in `chart-slider.js` and Copy link in `copy-link.js` are shared with the collection and Activity pages).
- **Plate with crop marks** — the card on a `--color-binder-page` sheet with a 10 mm grid, crop ticks and `63 mm` / `88 mm`. *Fitted* scales it into the plate; *Actual size* draws it at 63 x 88 mm times the calibration factor (`localStorage['amigo-tcg-cal']`, 0.6 to 1.6, default 1; "Match a real card" opens the slider, Reset removes the key). The **loupe** shows one image pixel per device pixel (`naturalWidth / devicePixelRatio`) and is offered only when that is at least 1.15x what the plate shows (capped at scan resolution); arrows move it (Shift for big steps), Esc puts it away. The plate opens on the official art; a collector's photo is the second view. A photo is shown whole (`object-fit: contain`) with no marks, no ring and no Actual size, under "Your photo of this copy. The printed size applies to the official art."; the loupe works on it. The column is `wire:ignore`. A fine pointer tilts the card a few degrees; reduced motion turns that off. The card moves between sizes in `--dur-slow`.
- **Variant pills** `.crd-vpill` — little tickets: label, price in `.crd-mono` (`—` when unpriced), muted `×N owned` when held; `aria-pressed`; selection in `?variant=` (`unspecified` for copies with no variant); opens on the collector's priciest copy's variant (owned but unpriced: the print of the collector's first copy; unowned: the priciest). Hidden for one variant or none.
- **Hang tags** `.crd-htag` — one per market read, the headline read edged in ink. The headline shows two moves, `▲ +$8.00 · 1d   ▲ +$32.00 · 7d` (`1d` is the real gap in days to the previous price day; `7d` comes from the week-baseline read model), then its low; others show their low; `entered D` (manual) and `as of D` (a source that stopped updating) stand alone. A rise is `--color-accent-deep` with `▲` and a fall is `--color-drop` with `▼`, on the move, never the amount. One short settle on entry.
- **Market value block** — the headline price in the display face with `1 day`, `7 days` and `1 month` moves (`▼ −$15.55 (−11%)` for the month, `±$0.00` flat), the low, and `about N% of the collection`. The collector's own note is set as a quote above the chart.
- **Price history** — the chart above, drawn server-side from `PriceChart` with x by date: a market day with no price breaks the line and is bridged by a dotted segment, a lone day is a dot; a manual price is one continuous step line from its first entry in the range to today (it holds until changed, so it runs on to today; it is not carried in from before the range). The slider also takes ↑/↓ and rests on the newest day; the draw-in plays on the first load only. Day labels on the chart, "History since", tag notes and move titles all follow the day-label rule.
- **Card cap.** Collection-wide figures (the collection page, Sets, Activity) cover the first 600 cards in catalogue order. Past that, each page says so under its "Approx. TCGplayer market prices." line: `Values cover the first 600 of N cards.`
- **Ticket stubs** — one per owned copy: quantity on the stub; condition name and code, or `PSA 10 graded`; variant, `Added D`, `own photo`, notes. **Catalogue label** — the card's facts (set, number, rarity, artist, HP, Pokédex, Catalog ID) set as a library label with dotted leaders; HP, Pokédex and Catalog ID in mono.
- **More from {set}** — a divider tab over a stock sheet with up to eight owned cards in number order, each the collection tile (own-print price, `· 7d`, stamps, slab, `×N`), hover sweep included.
- **Copy link** — copies the page URL with its `variant=` pair only (never range or display switches).

### Landing (`/`)
One pinned stage (`resources/js/landing-stage.js`) carries the same card objects through six acts, fed by the static snapshot `resources/js/landing-demo.json`: hero (stack), gallery (shared page, then divider tabs), size (the mat), prices (slip and hang tags), set (binder page), close. Reduced motion (or `?motion=off`) draws one still figure per act from the same layouts.
- **Size act (the mat)** — sells the official art at real size, with the photo second. The gallery's sheet grows to fill the stage and becomes a `--color-binder-page` mat with a 10 mm grid. Millimetre rulers run along its top and left edges (numbers every 10 mm), the hero stack's first card drops into their corner at 63 x 88 mm, and two `--color-accent` marks land on 63 and 88 (the landing's one non-price use of the green). A loupe passes once over the card's top corner and rests there. Beside the card sits a same-size, low-contrast hatched slot reading `Your photo`, tilted a few degrees; it never shows a picture the demo account does not hold. A faint `63×88` in the display face (ink at 5%) sits behind everything. The caption reads `Official art · approx. until matched to a real card`, or `Official art · matched to your card` when the visitor has calibrated on a card page: the landing reads `localStorage['amigo-tcg-cal']` (same 0.6–1.6 clamp) and never writes it. Under 760 px the rulers are cut to the card's width and height, the caption moves above the rulers (the copy under the stage may cover the card's foot on a short phone, never the caption) and the figure is hidden. When the card and the slot do not fit side by side, the slot sits behind the card, peeking out on its right. Reduced motion: the still figure, loupe at rest.

### Deck editor (`/decks/{id}`)
No head band. A search column (the back control, the search box and the kind filter in its first row, then the results) and a deck panel (the name and the deck's actions, the count, Print, the status, then the Pokémon, Trainer and Energy sections, and "No longer in the card list" when a card left the index). The deck's name is the page's `h1`, in the panel.
- **Desktop (900 px and up).** The editor fills the screen under the bar (at least 560 px; a shorter window scrolls the page). The search column takes the free width; the panel is `clamp(380px, 34vw, 480px)` on `--color-stock` with a `--color-rule-2` border and a 16 px radius. The results and the deck list each scroll by themselves with `overscroll-behavior: contain` and `scroll-snap-type: y proximity`, so a stopped scroll settles on a whole row of cards or a whole deck row; the deck's section headers stay at the top of its list (sticky, with scroll padding so no row hides under one). A new query or kind starts the results at the top; an edit never redraws them.
- **Phone (under 900 px).** One view at a time. A fixed bottom bar (`--color-paper-2`, safe-area padding) holds the count `{n}/60`, the status icon and the Search / Deck switch (a tablist with arrow keys, as before). The deck's name shows in the Deck view.
- **Search.** Kind chips (All, Pokémon, Trainer, Energy) are toggle buttons (`aria-pressed`) with neutral shapes in the text colour: a circle, a diamond, a hexagon, never a colour per kind. A kind narrows the matches; a kind with no query lists that kind. With neither, the hint and a few suggested searches (three staples, then up to three names from the deck). Every match, names that start with the query first, drawn 24 at a time: the next batch loads when the "Show more ({n} left)" pill scrolls into view, and pressing it does the same and moves the focus to the first new card's add control. The status read out is the total number of matches.
- **Result tiles.** A grid, `repeat(auto-fill, minmax(168px, 1fr))` on desktop and two per row on a phone: the card art at 63:88 (`low.webp`, lazy), a count badge (ink, mono) on its corner when the printing is in the deck, then the name (two lines at most), set code and number in mono with the mark tag, and the controls beside them, never over the art: remove (−, only when in the deck) and add (+, an ink circle). At the deck's limits the + is `aria-disabled` (still focusable; pressing it says why) and a printing at 4 copies by name has its art dimmed. Tiles follow the deck in place after every edit.
- **Deck panel.** The name in the display face with a pencil icon button ("Rename deck") and a "Deck actions" disclosure (`aria-expanded`, Escape or a click elsewhere closes it) holding Import from and Export for Pokémon TCG Live. The count in large mono (`{n}` and a muted `/ 60`), Print as an ink pill linking to the print sheet. The status line: a legal deck reads "Legal for Standard." with a check, both in ink (green stays price-only); otherwise the first rule issue in `--color-warning` with a warning icon and a "+{n}" button that discloses the rest. A 3 px strip under it fills with the count (ink at 60). Hidden while the deck is empty.
- **Card zoom.** A card's art (a result tile or a deck row) is a button (`cursor: zoom-in`, labelled "View {name}, {set} {number}, large") that opens a modal `<dialog>`: the card as tall as the window allows and no wider than the buttons and the panel leave (up to 720 px, `low.webp` first, then `high.webp` when it loads) beside a stock panel with the name, kind, set code and number with the mark tag, and "In this deck" with − / count / + (the same rules as the tiles: `aria-disabled` at a limit, the reason read out in the dialog's own live region, since the page behind is inert). Previous and next round buttons flank the card and step through what opened it: the drawn results, or the deck in Pokémon, Trainer, Energy order; the arrow keys do the same, and at either end the button keeps its place but is hidden. The backdrop is `--color-paper` at 84 % with a blur, in both themes. Escape, Close or the backdrop return the focus to the art that opened it (the redrawn one, when an edit redrew its deck row). On a phone held upright (under 900 px, portrait) the card takes the full width, the buttons (44 px, `--color-stock` at 72 % with a blur) float on its left and right edges, and the panel goes under it, full width; held sideways it keeps the side-by-side layout. Touch screens get no keyboard hint. No scale-in under reduced motion.
- **"Cannot add".** A `role="status"` notice floating at the foot of the search column (above the bottom bar on a phone), gone after about 3 s; the live region reads it as before. The tile shakes once; nothing moves under reduced motion.
- **Sections.** Each section's header is a button: name, card count in a mono pill, a chevron that turns from down (open) to right (folded) with `transform`, `aria-expanded` and `aria-controls`; a folded section shows a fan of up to three of its cards' images. All open on every visit (nothing is remembered); adding a card opens its section and marks its row briefly (`--color-paper-3`, no animation under reduced motion) while bringing it into view inside the list; a section that empties comes back open.

### Print sheet (`/decks/{id}/print`)
The tournament deck list (`resources/css/decks-print.css`). The page around it is ordinary binder chrome: the "Back to the deck" back control, the title "Print {deck name}" with "Print" in `--color-muted`, the player form (`x-ui.field`, the birthdate as `x-ui.date-picker`) and the **Print / Save PDF** ink button with its reason beside it.
- **The sheet is a picture of paper.** Black ink on white in both themes (`--dk-ink` #000, `--dk-paper` #fff, `--dk-ink-soft` #777 for inner rules, scoped to `.dk-pr`): the one place a page uses raw colours, because it shows exactly what prints. Block headers are ink bars with paper text (`print-color-adjust: exact`); a copy box is an 8 pt hollow square, a chosen division a filled one. Sizes are in points so the screen and the paper match.
- **Layout.** Player box (name, Play! Pokémon ID, birthdate, division, full-width comment); Pokémon block (Qty, Name, Set, No., Mark, a box per copy) beside Trainer (Qty, Name, a box per copy) over Energy (Qty, Name); total cards; "Card data {date}". Under 560 px on screen the blocks stack; on paper they are always side by side.
- **Paper.** `@page { margin: 12mm }`; in print the bar, footer, notices, form and buttons are hidden and the page is white. Rows are tighter on paper than on screen: a 60-card deck fits one A4 or Letter page with up to about 34 Pokémon rows (checked by printing to PDF); a longer list breaks between rows onto a second page, never leaving the first page empty.
- **Print is enabled only at exactly 60 cards**; otherwise the reason ("Add 3 more cards to print") sits beside the disabled button. Other rule problems are one warning notice and never block.
- **Player details stay in the browser** (`amigo-tcg-decks:player`); "Clear player details" asks first. Logout leaves them: they belong to the device.

## Theming — dark mode
Three-state precedence, as in every browser-native dark mode: no stored preference → the OS's `prefers-color-scheme` decides; a stored preference (the toggle, top-right) → it wins outright. `app.js` writes the choice to `localStorage` (`amigo-tcg-theme`) and sets `data-theme` on `<html>`; an inline `<head>` script before `@vite` applies the stored value before first paint, so there is no flash of the wrong theme. A `?theme=` query overrides the stored choice on first load (captures).

The themed tokens are the light/dark pairs in the Tokens block above; rules that reference them re-theme with no rule-level changes. Any theme-switch transition merges into each element's own `transition` list — never a blanket `*` selector, which would fight the hover/entrance cascade and force a property diff across every tile on each toggle.

## Email
Every email renders through `resources/views/mail/layouts/branded.blade.php` (plus its `-text` twin). Email clients drop `<style>` blocks and CSS variables, so the layout inlines hex values: paper `#f2efe6` background, stock `#fbf9f3` panel with a `#ded9c9` border, ink `#141412` text, muted `#6d6c62` secondary text, and one 2px `#37d17f` hairline under the wordmark as the only green. The button is an ink pill with paper text (green text on paper fails contrast).
- **Light only.** `color-scheme: light`; the site's dark theme is not mirrored, because clients that force dark mode invert colours themselves and a second palette would fight that.
- **Nothing remote.** The wordmark is text, the font is the system stack, and there are no images, so nothing loads from another server when an email is opened.
- **No markdown mail.** Laravel's markdown mail would run member-written text (feedback) through a markdown parser; plain Blade keeps it escaped.

## Information architecture
- `/` — the landing page.
- `/{u}` — the collection: every owned card, set divider tabs, search, sort.
- `/{u}/wishlist` — the owner's Wishlist; anyone else gets a 404 unless it is published.
- `/{u}/sets` — the Sets list. `/{u}/activity` — the history.
- `/{u}/{set}` — the set page: owned cards, plus opt-in missing pockets. `/{u}/{set}/{number}` — the card page.
- `/decks` — the deck list. `/decks/{id}` — the deck editor. `/decks/{id}/print` — the print sheet. All three are shells for the visitor's own decks, saved in the browser (or on the account when signed in); they need no account. `/decks/index.json` is the static Standard card index the builder reads.
- Two permanent redirects (301): `/{u}/gallery` → `/{u}`, and `/{u}/movimientos` → `/{u}/activity`.
- Nav is the wordmark, then Collection · Sets · Activity, always all three linked on a collector's pages, with the theme toggle at the right; **Decks** follows them and links to the deck list; it is marked current on `/decks` and `/decks/{id}`. **Wishlist** comes last; only its owner sees it unless it is published. The landing has the bare bar. The owner also sees "Manage collection" (`/admin`).
- Owner and platform screens (`/admin…`, `/staff…`, `/profile`), auth and the legal pages (`/privacy`, `/terms`) are the Legacy surface.

## Language
UI copy is English.

## Legacy — owner, auth, legal and error pages (until redesigned)
These pages load `resources/css/app.css` (not `revamp.css`) and use the older
`.nw-*` system. Do not extend it; the redesign moves them to the binder system
and deletes this section.

**Token names.** Both naming schemes are live. Legacy names are defined in
`app.css` (`:root`, plus the `prefers-color-scheme`/`[data-theme]` dark blocks).

| Legacy | Light | Dark | Binder equivalent |
|---|---|---|---|
| `--bone` / `-2` / `-3` | #f2efe6 / #e9e5d8 / #ded9c9 | #141412 / #1b1b18 / #242420 | `--color-paper` / `-2` / `-3` |
| `--paper` (raised tile/panel) | #fbf9f3 | #292925 | `--color-stock` (not `--color-paper`, which is bone) |
| `--ink` / `--ink-2` | #141412 / #23231f | #f2efe6 / outside the dark block | `--color-ink` / `-2` |
| `--muted` | #6d6c62 | #8f8d80 | `--color-muted` |
| `--hair` | rgba(20,20,18,.14) | rgba(242,239,230,.14) | `--color-rule` |
| `--signal` | #37d17f | same | `--color-accent` |
| `--signal-deep` (accent text) | #12a45f | #4ee496 | `--color-accent-deep` |
| `--flat` | #9a988c | #b0ada0 | `--color-flat` (darker, for 11px type) |
| `--danger` / `--warning` | #c23b2e / #df911a | #e2564a / #f0a83c | none yet |

Also legacy: `--rarity-silver` #9aa0a6, `--radius-card` 7px, `--ease`, and a
narrower `--gutter` (`clamp(16px, 4vw, 34px)`).

**Chrome tokens.** `--chrome-bg` #141412 / `--chrome-fg` #f2efe6 are literal and identical in both themes: a fixed dark band that must not ride `--ink`/`--bone`, or dark mode would turn the tile head and ticker the same near-black as the tile body. `--ink-2` and `--rarity-silver` stay outside the dark block because their only consumers sit inside that frozen set. Real consumers: `.nw-topbar` (the owner nav bar and the legal pages' bar), `.nw-footer` (legal pages), the owner tile's `.chead` and `.ticker`, and inline colours in the owner nav, the login and sign-up checkboxes and the platform-settings checkbox. The guest and error pages do not use the bar, but `.nw-brand`/`.nw-mark` are styled for it (the guest page overrides them). Deleting the tokens needs a plan for the legal pages, owner nav and those checkboxes, not only the admin screens. No new code may reference them.

**Type.** Archivo is the body font (`--font-sans`) with Martian Mono numerals; Anybody and Hanken Grotesk are not loaded here.

**Colour and focus.** Green appears as `.nw-link.is-active` (the current nav item), `.nw-input:focus` borders and the focus ring (`outline: 2px solid var(--signal)`, offset 3px). The theme-switch transition is a short `background-color`/`color`/`border-color` transition on themed elements; frozen chrome carries none, since its colours never change.

**Owner tile and its motion.** `.nw-slot` (entrance, 480 ms, 55 ms stagger capped at 12) › `.nw-tile` (hover: `translateY(-9px) scale(1.05)`, `z-index: 30`; resting `0 0 0 1px ink` ring, 7px radius) › `.chead` (#number · rarity shorthand) › `.imgwrap` › `.cbody` (`.cname`, `.cset` with `×qty`) › `.ticker` (price). `.ghost` = a card in the set the collector does not own: dimmed frame, bone header, neutral ticker. `.imgwrap.empty` is the old no-image face (diagonal hatch, icon, "No image"). The old rarity chip: `silver` = chip border and text in `--rarity-silver`; `chase` = gradient text with a thin gradient hairline around the tile.

**`.nw-*` primitives still used, and where**
- Masthead `.nw-masthead` + `.nw-eyebrow` + `.nw-h1` (`--md`/`--sm`, `.nw-display`): masthead on `/admin/sets` and `/admin/sets/{set}`; eyebrow and h1 also on the legal, staff, profile, invite-registration and error pages. The h1 is the subject (the set name, the page's own name), never a generic word.
- Stat band `.nw-stats > .nw-stat > .k/.v` (4-up, 2-up under 720px; `.accent` = the one green value; `.v.text` for a name): `/admin/sets/{set}` only.
- Toolbar `.nw-toolbar` = `.nw-count` + `.nw-pill-input` / `.nw-pill-select` + `.nw-seg` (`aria-pressed` drives the filled state): `/admin` and `/admin/sets/{set}`; the pill input also in the set picker, the pill select also on error pages.
- Set card `.nw-setcard` (logo band, completion row + `.nw-bar`, owned value), via `<x-set-card>`: `/admin/sets` only. `.nw-bar` is also the progress bar on `/admin/sets/{set}`.
- `.nw-link` — navigation-style link: ink text, no underline, a 2px transparent bottom border that turns `--signal` with `.is-active`; fades on hover; recoloured to the chrome foreground inside `.nw-topbar`. Used in the owner nav and the auth and profile forms. `.nw-inline-link` — ink, always underlined (3px offset): use it for a link inside running text or an empty state; used on `/admin`, `/admin/sets` and the delete-account form.
- `.nw-footer` — tcgdex attribution and the non-affiliation notice: the legal pages only (`layouts/public`).
- Form and layout: `.nw-card`, `.nw-input`, `.nw-label`, `.nw-btn-*`, `.nw-row-btn`, `.nw-empty`, `.nw-wrap`, across owner, staff, profile and auth screens.

### Sales and trades
- **Sale step** `.nw-sale` — inside the card editor, not a dialog of its own: Sold/Traded segmented control, stepper, money field, date chips and a submit button that stays in view. Targets are at least 44px; on a phone the editor becomes a bottom sheet while it shows.
- **Stamp** `.nw-sale-stamp` — SOLD or TRADED dropped on the card art once a record is saved; still under reduced motion.
- **History** `/admin/sales` — `.nw-sales-month` headings over `.nw-sales-row` buttons (day, art, print, price, `›`); editing uses `.nw-drawer`.

### Owner set grid (`/admin/sets/{set}`)
Reuses `.nw-tile` (`.ghost` = missing) and `.nw-bar`, and adds:
- **Variant chip** `.nw-chip-add` (in a `.nw-chips` row under each tile) — dashed outline = zero copies; `.owned` = filled ink with the count in `.mono` (`×2`). A save that did not go through shows `.failed` (`--danger`, failure only) and "Not saved — retry"; a slow save reads "Still saving…", then "Still saving — check your connection". The count never moves until the server confirms. A busy chip is `aria-busy` and ignores taps; on a coarse pointer it is at least 44px.
- **Toast stack** `.nw-toasts > .nw-toast` — bone text on an ink surface, 6 s each, one Undo per toast, at most 4 at once (the oldest unheld one is dropped). Hovering or focusing a toast holds it open; leaving restarts the full time. Reduced motion removes the entrance animation. The stack sits at the bottom centre, moves left of the drawer while it is open, and sits at the top on a phone (2 visible, 1 while the sheet is open, none in a short landscape phone with the sheet open).
- **Drawer** `.nw-drawer-backdrop > .nw-drawer` — the card editor docked to the right edge (460px), a bottom sheet (max 85vh) at 720px and under. Motion is transform/opacity only; reduced motion removes it.
- **Import banner** `.nw-import-banner` — bone-2 strip with a hairline border: "Loading cards… 87/165" (count in `.mono`, polled every 5 s), or "N cards missing" with a Retry once no card has arrived for ten minutes. The stalled state (`.stalled`) swaps the border to `--warning` and slows the poll to 60 s, since a slow queue can still recover. "All cards loaded" shows when an import finishes.
- **Set picker** `.nw-drawer-backdrop > .nw-drawer.nw-pick` on `/admin/sets` — the drawer reused as an "Add a set" dialog (`role="dialog"`, `aria-modal`, labelled by its title). Opening focuses the filter; Tab stays inside, Escape or the close button closes it, and focus returns to the control that opened it (header trigger or the empty-state button). The trap is the shared `focusTrap` Alpine component (`resources/js/app.js`), also used by the card editor drawer and the modal component. A status line reads "N of M sets" (`role="status"`) and a live region announces "Adding the set…". Rows `.nw-pick-row` are logo, name, `ID · N cards` (count in `.mono`) and, for a set the owner already has, a muted "In My sets" tag; they stay selectable. While a pick is in flight rows dim (`.is-busy`), are marked `aria-disabled`, and ignore pointer and keyboard activation, but are never `disabled`, so focus is not dropped. A set with no logo shows its id as text. A failed list shows an `.nw-empty` block with a Retry (and "Try again in a minute" during the short failure window); a failed pick shows `--danger` text in the dialog and does not navigate. The drawer close button (`.nw-dialog-close`) grows to 44px on coarse pointers, as do the rows (64px).
