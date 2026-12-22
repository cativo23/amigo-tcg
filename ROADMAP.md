# Roadmap

The one list of everything still to do. It is ordered by return on effort:
the work that gains the most for the least comes first. The work is cut into
**sessions**, each sized to fit one Claude Code context (one session, one
topic, start with `/clear`). Every item keeps its phase letter and part
number (`C1`, `F2`, ...) because the specs in `.superpowers/roadmap/specs/`
and the `CHANGELOG` refer to them. What shipped lives in
[`CHANGELOG.md`](CHANGELOG.md), not here.

Sources folded in: the old phase list, open GitHub issues, `TODO`-style
notes in code and docs (none found in code), and the carried items from
spec `001`. Re-run that sweep when this file is next reordered.

- **Effort:** `S` under half a day with tests · `M` one to two days · `L`
  more · `XL` weeks of calendar.
- **Value:** `high` breaks something, loses data or misprices cards · `med` a
  real improvement · `low` polish.
- 🚀 marks a release point (see "Releases" below). ✋ marks a step that writes
  to production or goes outside the repo: it needs the owner's yes, with the
  exact command, every time.
- Each session names its spec. Specs are local and git-ignored, in
  `.superpowers/roadmap/specs/`, and keep the numbers they were written
  under (`phase-04-…` is Phase E's spec). Re-check a spec against the code
  before acting on it.

## Releases

A release is the only way code reaches production: publishing it deploys it
(`deploy/README.md`, "Cutting a release"). So "when to deploy" and "when to
release" are the same question.

**When.** At each 🚀 in this file and nowhere else. By default that is the
end of a phase. A phase gets a 🚀 mid-way only when something forces it: a
migration that must be live before the next part, or a wait measured in
nightly runs. Parts merge to `master` as they finish and wait there, listed
under `[Unreleased]`.

**Exceptions.**
- A production data-integrity bug ships alone, right away, as a patch.
- A `postgres` or `redis` update that fixes a security issue (found in the
  weekly Dependabot PR or an advisory) ships alone as a patch within 7 days,
  not waiting for the next 🚀. The rules below still hold: it recreates
  stock services, so it is a host-changing release.
- Never two releases that change the host (compose, `.env`, Postgres,
  Redis) on the same day, and never one of those together with a migration.
- No release inside the nightly windows (00:00–01:00, 03:00–03:15,
  04:00–04:30, 20:30–21:00, 21:45 UTC).

**Which number** (`MAJOR.MINOR.PATCH`):
- **Patch** (`1.9.0 → 1.9.1`): only fixes, performance, operations or
  internal code. A visitor or member sees nothing new.
- **Minor** (`1.9.0 → 1.10.0`): anything a visitor or member can see or use
  that is new or changed: a page, a filter, a command, a CSV column, a copy
  change, a changed figure.
- **Major**: v2.0.0 opened registration to the public (2026-12-14). Nothing
  else bumps the major.

Each 🚀 below names the bump it expects; the CHANGELOG at release time
decides. Every release needs the owner's yes. A release with a migration
fails its deploy on purpose until the migration is run by hand
(`deploy/README.md`, "A release with a migration").


---

## How a session runs and closes

**Start.** Read `AGENTS.md` and this file, then do the first session left in
the table. Re-verify its items against the code before acting. There is no
separate handoff file: this roadmap and the `CHANGELOG` are the state.

**Done means on `master`.** A session is finished only when every branch it
opened is merged into `master` with CI green and `gh pr list --state open`
shows nothing left from it. The PR that finishes an item removes it from this
file (and the session row when its last item goes) and adds its
`[Unreleased]` entry.

**Sessions marked 🚀 close with a release.** Before closing, the session asks
Carlos once, with the exact version number and the exact steps (release
branch, `chore(release)` commit, release PR, and the migration run when
there is one). With his yes it cuts the release, follows the deploy, verifies
it read-only on polaris2 and only then closes. The Releases rules above still
decide when it is allowed (nightly windows, host-changing releases, a
migration alone). Sessions with no 🚀 never ask about a release. Any ✋ step
still asks with its own command.

**End.** The last message gives the prompt for the next session, filled in
from the table, in this shape:

> Seguimos con el roadmap, sesión N: <title>. Lee `AGENTS.md` y `ROADMAP.md`,
> verifica sus ítems contra el código y sigue Investigate → Plan → Act con
> TDD. Specs: <the ones named in the session>. Nivel SDD de la sesión: <F, E o
> L de la tabla>, como lo define el roadmap. Cierra cuando todo esté en
> `master`; si la sesión tiene 🚀, pídeme el sí para el release (número y
> pasos exactos) antes de cerrar. Al terminar, dame el prompt de la sesión
> N+1 con esta misma forma.

---

## How to read the sessions

`S`/`M`/`L`/`XL` are the effort sizes above. **Context** says how much a
session loads: *light* (a few files, no spec), *medium* (one spec plus one
module), *heavy* (a spec, a mockup round and several modules: split it if it
grows). A session ends with its branches merged and `master` clean.
A release is cut only where a 🚀 appears, as the Releases section says.

| # | Session | Effort | Value | Context | 🚀 | SDD |
|---|---|---|---|---|---|---|
| 1 | Housekeeping and a faster CI | S | med | light | none  L |
| 2 | Sessions only where they are needed (B4) | S | med | light | Patch  L |
| 3 | TCGplayer links and the CSV source (C1–C2) | S–M | high | medium | Minor  E |
| 4 | Integrity constraints (C4) | S–M | high | medium | Patch  F |
| 5 | Filter by card type (F1) | M | med | medium | Minor  F |
| 6 | Chart and page limits (E2–E3) | M | med | medium | Minor  E |
| 7 | The identity matcher writes links (C3) | M | med | medium | Minor  F |
| 8 | Wishlist, the core (F2) | M | med | heavy | Minor  F |
| 9 | Wishlist targets and sharing (F3) | M | med | heavy | Minor  F |
| 10 | Larastan level 9 (E5) | M | low | medium | none  L |
| 11 | Owner stats (H6) and the master set spec (F4) | S–M | low–med | light | Minor  L |
| 12 | Master set mode, the build (F5) | L | med | heavy | Minor  F |
| 13 | Sales and trades log (H5) | L | low | heavy | Minor  F |
| 14 | Multiple collections (H1, then H2) | M + L | low–med | heavy | Patch, Minor  F |
| 15 | Page-view counters (H7) | L | low | heavy | Minor  F |
| 16–22 | Owner and staff pages on the design system (G) | XL | med | heavy | Minor ×2  E |

**SDD (spec-driven development) level**, sized to risk and open decisions, so
small changes do not pay for paperwork nobody reads:

- **F, full.** New behavior, a migration, production data or open decisions.
  Re-seed the old `phase-NN` spec (written against older code) as a Speckit
  feature in `specs/NNN-name/` after checking it against the code, then
  `speckit-plan`, `speckit-tasks`, `speckit-analyze`, TDD implementation and
  `speckit-converge`. Open decisions are settled one question at a time, never
  with `speckit-clarify`'s batch of five (the one-question rule).
- **E, existing spec.** Re-verify the named spec against the code (every
  file:line it cites), amend it where it drifted, implement test-first, and run
  `speckit-converge` at the end.
- **L, light.** A small, bounded change: the named spec or the issue, plus
  TDD. No Speckit feature.

Session 11 writes F4's spec and nothing else of it; session 12 then builds it
at level F.

---

## Session 1 — Housekeeping and a faster CI

`S · med`, no release. Four small blocks that share no code; do them as four
PRs. Specs: `phase-12-slimmer-ci-cd.md` (E4), `phase-04-…` (E1).

1. ✋ **Dry run after v2.1.7.** Once the new image serves, run
   `catalog:rekey-off-catalog-prices` as a dry run on polaris2: it should
   report nothing left to move (the v2.1.7 deploy notes). Only after that,
   say whether `prices:bump-version` and `prices:refresh-week-baselines`
   have run.
2. **Issue #226: the public collection page is slower warm after the
   cover.** `S` — the page was accepted at +14 % when v1.14.1 trimmed it, but
   the issue is still open. Re-time `/cativo23` on production, then either
   close the issue with the figures or take the trims it lists (one red test
   each). ✋ Closing it is the owner's yes.
3. **E1 · Small hygiene.** `S` — `composer.json` to `php ^8.4` (it says
   `^8.3`); delete the orphaned Breeze views and components (the `dashboard`
   route stays); dead CSS and tokens from `design.md`; the card-page strip with
   fewer than 3 tiles; check the card page at 390 px on a phone (the plate may
   overflow, "320 HP" outside the frame).
4. **E4 · Slimmer CI.** `S` — skip `test` and `image` on same-repo `release/*`
   PRs (a job-level skip, not a trigger filter), retry the image build,
   cancel stale runs only on PRs (today `cancel-in-progress` is on for all),
   a guard test for the workflow contract.

## Session 2 — Sessions only where they are needed (B4)

`S · med` · spec `phase-11-host-redis-postgres-backups.md`. About 1,700 guest
sessions a day; today only `/decks/index.json` starts none. Start a session
only on login, forms and Livewire routes. Starts with a dated copy of the
compose file on the host. 🚀 **Patch**, its own day, not with a migration.

## Session 3 — TCGplayer links and the CSV source (C1–C2)

`S–M · high` · specs `phase-03-tcgplayer-links-and-csv-source.md`,
`phase-06-price-link-integrity.md`; plan
`.superpowers/roadmap/refs/price-link-redesign/FINAL.md`

1. **C1 · `catalog:link-tcgplayer`.** `S–M` — link a print to a TCGplayer
   product from the command line instead of tinker (dry run by default,
   `--apply`), plus a product listing by printed number. Not built yet. It
   covers the deck-exclusive prints with no TCGplayer id, every stamped print
   a collector adds and the five Delta Reign cards with no price (055, 129,
   132, 133, 134).
2. **C2 · The CSV says where each price came from.** `S · low` — a
   `price_source` column at the end of the export. The 10 hand-entered rows
   stay. Not built yet. 🚀 **Minor** (parts 1–2).
3. ✋ **After the release.** Confirm the 10 `gaps_unverified` prints (holo and
   reverse of `sv03-062`, `-072`, `-085` and `swsh12-131`, plus the stamped
   `me02.5-155` and `me03-086`) one link at a time; link the 12 `mep` cards
   with no link (`mep-055`..`mep-063`, `mep-091`, `mep-120`, `mep-Museum`),
   then `catalog:backfill-images` for their images. Also the owner's 35 Delta
   Reign copies saved as `normal`: his list and his yes, then correct them.

## Session 4 — Integrity constraints (C4)

`S–M · high` · same specs as session 3. CHECKs on link `method` and snapshot
`origin` (the `price_source` CHECK from the USD-only release is already
there), `UNIQUE(product_id, sub_type)`, `group_id NOT NULL` (it is nullable
now), and `UNIQUE(set_id, local_id)` on `cards` (only `tcgdex_id` is unique
now; a number imported twice would count twice in the strip and the missing
total). Count duplicates in production first, read-only. ✋ First: a backup.
🚀 **Patch** (migration); a rollback goes to session 3's tag, never older.

## Session 5 — Filter by card type (F1)

`M · med` · spec `phase-05-collection-card-type-filter.md`. Pokémon (Basic,
Stage 1, Stage 2), Trainer (Supporter, Item, Tool, Stadium), Energy (Basic,
Special), on the public page and in `/admin`; kinds not owned are hidden. UI
round: copy first, then a local mockup, demo data only. 🚀 **Minor**.

## Session 6 — Chart and page limits (E2–E3)

`M · med` · spec `phase-04-cleanup-and-chart-leftovers.md`.

1. **E2 · One chart class.** `M` — `PriceChart::plot()` gets `maxStep` and
   `ValueChart` goes (it is still used by `Activity`); shared slider and
   copy-link modules; arrow keys step from the value the slider announced.
2. **E3 · Chart and page limits.** `S–M` — a manual price's line held out to
   today (amend `design.md`); a visible "covers the first 600 of N" note
   (the one 600-card cap and its stable order: `PublicCollection::MAX_CARDS`);
   `srcset` images (none in the views yet).

🚀 **Minor** (the cap note and the chart line are visible).

## Session 7 — The identity matcher writes links (C3)

`M · med` · specs as session 3. The matcher has agreed with every existing
link in log mode since v1.6.12 and `TCGCSV_IDENTITY_LINKS` knows only `log`
and off. Cross-card guard, trust level, `tcgcsv-identity` method with its
evidence (additive migration). 🚀 **Minor**. Then two full nightly runs with
the switch still on `log`, and ✋ switch `TCGCSV_IDENTITY_LINKS=on` (`.env` +
recreate) in a short follow-up session.

## Session 8 — Wishlist, the core (F2)

`M · med` · spec `phase-09-wishlist.md`. A private list of wanted cards (card
plus an optional print), added from the set page's missing pockets and by
search, owner only; its own page with current prices. Open: the name
("Wishlist" or "Want list"), the tile link for a want's set. Copy first, then
a local mockup. 🚀 **Minor** (migration).

## Session 9 — Wishlist targets and sharing (F3)

`M · med` · same spec. A target price per want (with a non-colour "below
target" marker) and an optional public wishlist page. Open: where the public
flag lives (decide with H2 in session 14). 🚀 **Minor** (migration).

## Session 10 — Larastan level 9 (E5)

`M · low` · spec `phase-17-larastan-level-9.md`. Level is 8 with no baseline.
A typed parsing layer for tcgdex's JSON, then the other errors file by file.
Re-count the errors first: the USD-only release removed part of the spec's
201. No release (internal); ships with the next one.

## Session 11 — Owner stats (H6) and the master set spec (F4)

`S–M · low–med`, light.

1. **H6 · Owner stats.** `S–M` — signups, cards added per day, public
   collections, from the existing tables. 🚀 **Minor**.
2. **F4 · Master set mode, the spec.** `S` — no spec yet (research:
   `.superpowers/roadmap/specs/RESEARCH-b.md`). Settle: per set or per
   collection, an "any reverse counts" tier, owner default or visitor
   switch, how Poké Ball and Master Ball reverses count. A Speckit feature.

## Session 12 — Master set mode, the build (F5)

`L · med`. Every print the catalogue lists counts (stamped prints and promos
stay out), and the pockets, strip, % and missing total follow it. Price reads
are the hot path: time it against production-sized history. 🚀 **Minor**.

## Session 13 — Sales and trades log (H5)

`L · low-med` · spec `phase-15-trade-sale-tracking.md`. "Sold or traded" next
to Remove, an append-only log, its page and CSV; privacy copy. Confirm the
spec's provisional defaults first. 🚀 **Minor**.

## Session 14 — Multiple collections (H1, H2)

`L each · low-med` · spec `phase-13-multiple-collections.md`; confirm its
provisional defaults first. Two sessions, two releases.

1. **H1 · The model.** `M` — one service for the user's collections, a
   default flag (migration), create/rename/move/delete with a cap of 10. No
   UI. 🚀 **Patch** (migration).
2. **H2 · The pages.** `L` — a switcher in `/admin`, a destination in Add and
   Import, public collection pages, a `collection` CSV column. Best after
   Phase G. 🚀 **Minor**.

## Session 15 — Page-view counters (H7)

`L · low-med` · spec `phase-16-usage-analytics.md`. First-party, cookieless;
registration is open now. Counters need a store that never evicts (Phase B's
Redis evicts keys with a TTL). 🚀 **Minor**.

## Sessions 16 onward — Phase G, owner and staff pages on the design system

`XL · med` · spec `phase-10-admin-staff-redesign.md`; inventory
`.superpowers/roadmap/refs/admin-revamp/INVENTORY.md`. `/admin`, `/staff`,
auth, legal and error pages still use `app.css` (`layouts.app`, `.guest` and
`.public` are all still in use). Each part: copy round, local mockup, then the
build; parts merge on green as they finish. One session per part or two small
ones; the whole phase is two releases.

1. A guard test, then the legal pages (the last users of `layouts.public`).
2. Login, the guest shell, the `x-ui.*` primitives and tokens (proves the
   token bridge; if it fails, parts 7–10 become one PR).
3. Sign-up and invite.
4. Password recovery.
5. Error pages. 🚀 **Minor** (parts 1–5).
6. The owner shell and the profile page.
7. Staff pages.
8. My collection and the card editor (one drawer).
9. The set grid.
10. My sets, the set picker and Add a card.
11. Import.
12. Cleanup: delete `--chrome-*`, `app.css`, Tailwind and the old layouts.
    🚀 **Minor** (parts 6–12).

---

## Parked

Each waits on a trigger; none is a session until it fires.

- **Backups off the host** (`M · high`, spec
  `phase-11-host-redis-postgres-backups.md`, item A) — postponed by the
  owner until the project earns money. Until then losing polaris2 loses the
  backups too. The design stays: a second backup service ships the dumps
  and photos to Cloudflare R2 (EU bucket, restic, client-side encryption),
  with a restore test and a freshness alert, and the privacy policy changes
  in the same release (🚀 **Minor**). ✋ The owner enables Cloudflare
  billing and creates the bucket and token first.
- **The Activity chart in the nightly window** — build the precomputed
  per-print table (design in `.superpowers/roadmap/refs/perf-audit/`) only
  if one fires: more than 3 page-view builds a week for two weeks, one over
  10 s for a non-owner, ten or more public users, a warm run over 200 s, or
  a second use for per-print daily values.
- **Cache the missing-cards total** next to the deciding rows — if set pages
  on ~300-card sets show its ~20 ms in production timings.
- **A per-group `LATERAL … LIMIT 1` for the deciding-rows query** — if the
  cold `/admin` render after the nightly sync (about 2 s) bothers.
- **The nightly sync refreshes `sets.card_count`** — if more sets keep
  growing after release (a stale count hid 26 cards once).
- **Rename the product-id signals**: the
  Cardmarket product ids in `cards.raw` that tell prints apart — whenever;
  nothing depends on it.
- **Wishlist alerts by email** — its own spec, after session 9.
- **Automatic links for stamped prints** (Prize Pack group 22880 by name
  and number) — postponed by the owner; `catalog:link-tcgplayer` covers it
  by hand.
- **An admin link editor in the UI** — only if `catalog:link-tcgplayer`
  proves too slow.
- **A purchase price per copy** — parked by the owner.
- **The real stamp as an image on a stamped print's tile** — needs a
  hand-cut asset per stamp, covers a few of 120+, uses official logos;
  revisit if collectors ask.
- **Why tcgdex sends no TCGplayer price for about half its cards each
  night** — unanswered upstream.
- **A collector's photo at real size** (`L`) — crop and straighten on
  upload so Actual size applies to it; revisit if collectors ask.
- **A photo of a real copy on the demo account** — waits for a photo given
  with permission (a web photo needs its licence checked); seeding it is a
  production write (`demo:seed-gallery --photo`, stripping EXIF).
- **The npm audit exception for picomatch** (`GHSA-fc5q-39xc-vjpf`, in
  `scripts/npm-audit.mjs`) — holds only while GitHub lists no patched
  version; when one appears the audit fails and the dependency must be
  upgraded and the entry removed.
