# Changelog

All notable changes to this project are documented here. Format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [2.10.0] - 2026-12-31

### Added

- Sold or traded: record a copy, or part of a stack, that left your collection,
  with its price, date, who got it and a note. A new Sales page lists the
  records by month, lets you edit or delete them, and exports them as CSV. Only
  you see them. Removals made before this are not listed. Needs a migration.

### Fixed

- A card editor left open no longer writes an old quantity back over a copy
  sold or removed elsewhere.
- A copy added at the same moment its row is removed is no longer lost.

### Deploy notes

- One migration, run by hand before the new image starts: it creates the empty
  `collection_sales` table.

## [2.9.0] - 2026-12-31

### Added

- Master set mode. On your own page for a set, "Master set" counts each card
  in all its versions: normal, holo, reverse and every pattern reverse packs
  give. Visitors see the set the same way, with the cost of the missing
  versions, and both set lists use the same figures. Pattern reverses show
  their own picture. Needs a migration.

### Changed

- The percentage on your own set pages stays at 99% while anything is missing.

### Fixed

- After a quick add, your set page redraws again when something else asks it
  to (an import finishing, an Undo): a finished add was still counted as in
  flight.
- A Hyper rare that tcgdex also lists as a gold print is offered once, as
  Holofoil. The extra "gold" choice had no TCGplayer price.

### Security

- `ws`, used by the local dev runner only, updated to 8.23.4 (GHSA-25qv-j4h4-x525,
  GHSA-8862-65x6-997w).

## [2.8.0] - 2026-12-30

### Added

- A Stats page for the platform owner (`/staff/stats`): members, verified
  members, public collections, and sign-ups and new collection entries per day
  for the last 30 days.

### Changed

- Static analysis in CI is Larastan level 9, with no baseline and no ignored
  errors.
- tcgdex payloads are read through typed parsers. A wrongly typed optional
  field (a card's rarity, image or a card page fact, a set's series or count)
  now reads as empty instead of failing with an unhandled error, and a price or
  release date that is not a date rejects that card or set with one logged
  failure.

## [2.7.0] - 2026-12-30

### Added

- Wishlist target prices: set what you would pay for a card, and the list marks
  it "At your target" when the price gets there. Only you see your targets.
- A wishlist can be made public. Visitors see each card you are still looking
  for, its print, price and the total, and can open each card's page. It stays
  private until you publish it.

### Fixed

- A card tcgdex has no image for now takes its TCGplayer product's image as soon
  as it is added, without waiting for a TCGplayer link.
- 30th Celebration, 30th Classic Collection and Delta Reign show a set logo.

### Deploy notes

- One migration (`users.wishlist_is_public`, `wishlist_items.target_minor`):
  run it by hand before the new image starts.
- `demo:seed-gallery` now publishes the demo account's wishlist and adds four
  cards to it.
- Run `php artisan catalog:backfill-images` once (`--dry-run` first) to fill in
  cards already stored without an image.

## [2.6.0] - 2026-12-29

### Added

- Wishlist: a private list of the cards you are looking for, at
  `/your-username/wishlist`, with each card's current price and the cost of one
  of each. Add a card from a set page's missing pockets or by searching, for any
  print or one in particular. A card you already have a copy of stops showing.

### Operations

- One migration (`wishlist_items`): run it by hand before the new image starts.

## [2.5.1] - 2026-12-29

### Changed

- The card zoom on a deck, the card editor, the set picker and the set grid's
  toasts now animate when they close, not only when they open.

## [2.5.0] - 2026-12-29

### Added

- The nightly tcgcsv run can link a base print to its TCGplayer product by the
  product's printed number and name, for cards tcgdex gives no product id
  (`TCGCSV_IDENTITY_LINKS=on`; off or `log` until it is switched). Each new
  link is sent to Discord with its price, and a link that stops matching is
  reported and kept.

### Deploy notes

- One migration, run by hand: it adds the empty `evidence` column to
  `card_tcgplayer_links`.
- `TCGCSV_IDENTITY_LINKS` stays at `log`; turning it `on` is a separate step
  (`deploy/README.md`, "Identity matcher").

## [2.4.1] - 2026-12-29

### Security

- Upgraded Livewire to 4.4.14, which fixes a remote code execution flaw
  reachable through its paginated pages (GHSA-cj62-77f8-5j8p).

## [2.4.0] - 2026-12-28

### Added

- On a collection of more than 600 different cards, the collection, Sets and
  Activity pages say how many of them their values cover.

### Changed

- On a card's chart, the line of prices you typed in runs up to today, not only
  up to the day you entered the last one. A card with a single typed price still
  has no chart.
- Card tiles are sharper on high-density screens: they load the large art
  there, which uses more data.
- Nine Mega Evolution promos (`mep-055` to `mep-063`) are linked to their
  TCGplayer products and have images; their prices start with the next nightly
  pull. Thirteen prints linked only through tcgdex's third-party ids are
  confirmed by hand, so the nightly pull can price them.
- The value charts on the collection and Activity pages are drawn by the same
  code as a card's price chart, with a little less room above and below the
  line.

### Fixed

- On a chart, the arrow keys step from the day a screen reader last announced,
  not from wherever the mouse pointer had passed.

## [2.3.0] - 2026-12-28

### Added

- Filter a collection by card type on the collection page and in Manage
  collection: Pokémon by stage, Trainer cards by kind, and Basic or Special
  Energy.

## [2.2.2] - 2026-12-28

### Changed

- The database now holds the price-link rules: a known link method, one print
  per TCGplayer product and subtype, a group on every link, a known price
  origin, and one card per number in a set.
- A link that another card already holds is refused, counted as
  `link_conflicts_cross_card` in the tcgcsv run summary and posted to Discord;
  a link write that collides no longer stops the night's price fill.
- A card whose number another card of the set holds is not imported; a stored
  card keeps its number and its prices are still saved.

### Deploy notes

- Three migrations, run by hand after a fresh backup. To roll back to an older
  image, run `migrate:rollback --step=3` first.

## [2.2.1] - 2026-12-28

### Security

- `egulias/email-validator` updated to 4.0.7, which fixes two high-severity
  advisories: SMTP command injection through an unfolded CRLF
  (GHSA-gqww-hx7q-rvqm) and quadratic CPU use on long Unicode domain labels
  (GHSA-8fc8-4g95-gg3h). `predis/predis` updated to 3.8.2 (GHSA-694h-p8j6-pw4j,
  medium).

## [2.2.0] - 2026-12-28

### Added

- `catalog:link-tcgplayer` links a print (a stamped or deck-exclusive one, for
  example) to a TCGplayer product from the command line, checked against the
  last nightly pull. Without `--product` it lists the matching products; it
  writes only with `--apply`.
- The collection CSV export has a `price_source` column (`tcgplayer`, `manual`
  or empty) saying where each price came from.

## [2.1.8] - 2026-12-22

### Changed

- An anonymous visit to a public page (home, a collection, a set, the
  activity page, the deck pages, the legal pages) no longer stores a session
  or sets a cookie: about 1,700 a day did, and most of Redis was those
  sessions. A visitor who already holds the session cookie, such as a signed-in
  member, keeps the full session there. Login, sign-up, password recovery,
  every form and every Livewire request still start one as before (B4).
- CI: a release pull request no longer runs the full suite and the image
  build before it merges (it changes only `CHANGELOG.md`, and the run on
  `master` after the merge still tests the release and gates it). The image
  build retries once on a transient failure. A run on `master` is no longer
  cancelled by the next merge, so it can always finish and gate a release.
- `composer.json` requires PHP `^8.4`, the version production and CI already
  run and the locked packages need.

### Fixed

- A "More from this set" strip of one or two cards on the card page uses the
  wider tile of the design instead of the three-card size.

### Removed

- The unused Breeze confirm-password page, dashboard view and logo
  component, and the styles no page uses.

## [2.1.7] - 2026-12-17

### Security

- Guzzle updated to 8.8.1, which fixes the advisory that a proxy request
  header could be used as the HTTP proxy on CLI application servers
  (GHSA-jxpx-53gf-mvvw). `composer audit` finds no advisory at any severity.

### Fixed

- A stamped print that TCGplayer sells under another subtype than the print
  (the 30th Celebration's stamped normals as Holofoil, some `mep` stamped holo
  promos as Normal) was priced by tcgdex under a variant the card does not
  have, beside its real series. The price is now filed under the print the
  product belongs to, the subtype is kept in the row, and the nightly link
  conflicts those cards produced (87 every night) are gone. Rows and links
  already stored are moved by a migration; `catalog:rekey-off-catalog-prices`
  shows what it does first.

### Deploy notes

- **Migration** (`rekey_off_catalog_tcgplayer_prices`): moves about 125 price
  rows and a few links, and deletes about 3,900 duplicate rows. The deletes
  cannot be undone: take a backup first and run
  `catalog:rekey-off-catalog-prices` (dry run) to see the counts. The deploy
  job refuses a release with a pending migration, so run it by hand (see
  `deploy/README.md`), then `prices:bump-version` and
  `prices:refresh-week-baselines`. Once the new image is serving, run
  `catalog:rekey-off-catalog-prices` once more as a dry run: a nightly sync of
  the old image between the migration and the deploy can have written a few
  label-keyed rows, and it should report nothing left to move.

## [2.1.6] - 2026-12-16

### Changed

- Dependencies updated within their version ranges: Laravel 13.48, Horizon
  5.52, laravel-permission 8.6, Sentry 4.31, Vite 8.4 and Tailwind 4.3.5
  among them. `composer audit` now finds no advisory at any severity.

### Deploy notes

- No migration and not host-changing.

## [2.1.5] - 2026-12-16

### Security

- Livewire updated to 4.4.13, which fixes the advisory that a changed `Host`
  header could bypass Livewire's persistent middleware (GHSA-vw9g-2c4c-g767)
  and the security fixes in its later patch releases.

### Deploy notes

- No migration and not host-changing. Livewire's script changes: a page left
  open across the deploy needs a refresh before its next action.

## [2.1.4] - 2026-12-16

### Security

- Symfony components updated to 8.2.2 (`http-foundation`, `http-kernel`,
  `mime`, `mailer`, `error-handler`, `routing` and
  `psr-http-message-bridge`), which fixes the advisories published against
  them, among them a critical one in `psr-http-message-bridge`
  (CVE-2026-149647) and high ones in `http-foundation` (CVE-2026-149603,
  CVE-2026-149628, CVE-2026-151726), `http-kernel` (CVE-2026-149617) and
  `mime` (CVE-2026-149604, CVE-2026-149605, CVE-2026-149606).

### Deploy notes

- No migration and not host-changing: no change to `compose.prod.yml`, `.env`
  or the stock services.

## [2.1.3] - 2026-12-16

### Changed

- Redis is capped at 96 MB and, at the cap, evicts the least recently used
  key that has a TTL (`volatile-lru`), in practice a long-idle guest
  session. Sessions (about 1,700 new a day, kept a year) would otherwise
  grow until Redis was killed. The queues and the keys kept forever are
  never evicted.

### Added

- `redis:check-memory`, daily at 23:50 UTC, alerts Discord when Redis runs
  with no cap or another policy, when more keys were evicted since the last
  check than idle sessions explain, or when tcgcsv fallback prices were
  evicted before the midnight sync reads them (`deploy/README.md`, "Redis
  memory").

### Deploy notes

- Recreates `redis` (AOF keeps the queue and the cache). The deploy stops
  `horizon` first. Release between 13:00 and 19:00 UTC, with the queues
  idle. After: `CONFIG GET maxmemory*` shows `100663296` and `volatile-lru`,
  and `redis:check-memory` prints the cap.

## [2.1.2] - 2026-12-15

### Changed

- The nightly price refresh waits for each tcgdex rate-limit slot instead of
  putting the job back on the queue and picking it up again (about 27 times
  per card), so horizon no longer sits at its CPU cap for the whole drain.
  It runs at the same 2 cards a second, on its own `refresh` queue, worked
  after emails, alerts and set imports.
- The deploy stops `horizon` before recreating containers, so a release that
  updates `postgres` or `redis` no longer keeps the site down while the old
  horizon waits out its stop grace period.

### Deploy notes

- No migration. Release outside the nightly windows.
- **Rolling back to an older image** leaves the nightly jobs on the new
  `refresh` queue, which older releases never read: clear it after the
  rollback (`deploy/README.md`, "Rollback").

## [2.1.1] - 2026-12-14

### Changed

- `postgres` and `backup` run Docker's rebuilt `postgres:17.12-alpine` image
  (new digest, same version).
- The deploy recreates the `backup` container instead of restarting it, so
  it always runs with the current compose settings and log options.
- `postgres` and `redis` are health-checked every 30 s instead of every 10 s
  (3 retries), probing every 1–2 s while they start. A dead server is marked
  unhealthy within about 90 s.
- No CPU limit changes. Re-measured over 30 days: horizon's nightly
  throttling comes from rate-limited jobs being released and taken again,
  not from a CPU shortage (ROADMAP Phase B part 6); the scheduler's and the
  backup's are harmless.
- The daily `tcgcsv sync` log line records the run's peak memory
  (`memory_peak_mb`) and the memory at its end (`memory_end_mb`, the figure
  Horizon's worker memory check reads). The "Worker STOPPED Memory limit
  exceeded" line after each daily run is the intended restart, not a failure.

### Fixed

- The verification email's footer reads "an AMIGO TCG account".

## [2.1.0] - 2026-12-14

### Changed

- Every price is TCGplayer's market price in US dollars (from tcgdex and
  tcgcsv) or a price entered by hand. A print with no dollar price of its own
  shows "No price"; about 450 prints that only Cardmarket priced, none of them
  owned, go blank.
- A price counts as current while its own market date is within 3 days of the
  newest day its feed (tcgdex or tcgcsv) delivered, so a TCGplayer price that
  tcgdex keeps re-sending unchanged reads "as of" its last real day and loses
  its 7-day move. An outage of one feed never makes the other's prices stale.
  The card page's header date is now that market date.
- Collection, set and card totals are one dollar amount.
- The CSV export's `market_price` column is now `market_price_usd`, and the
  `currency` column is gone.
- The landing, the terms (version 2027-01, corrected) and the README describe
  dollar-only pricing.

### Removed

- Cardmarket prices in euros: no longer stored, picked or shown, with the
  "Also … priced in EUR" notes, the "Mixed currencies" label, the currency
  badge, and the card page's "Avg" and "trend" figures.

### Deploy notes

- **Migration that the running release cannot survive:**
  `2026_12_14_000001_usd_only_card_prices` deletes every Cardmarket price row
  (about 732,000), drops `card_price_snapshots.currency` and `trend_minor` and
  `card_price_week_baselines.currency`, adds `CHECK (source IN ('tcgplayer',
  'manual'))` and an index on `(source, origin, captured_on)`. Follow
  `deploy/README.md`, "A release whose migration the old code cannot run on":
  maintenance mode, migrate, `VACUUM (FULL, ANALYZE)`,
  `prices:refresh-week-baselines`, `prices:bump-version`, redeploy. The
  deleted rows cannot be restored and there is no rollback to an older tag.

## [2.0.0] - 2026-12-14

### Added

- Anyone, signed in or not, can report a member's photo from a public card
  page: a "Report photo" link under the card opens a short form with the
  reasons from the terms, an optional note and an optional email for the
  reply. Each network address can send 10 reports an hour, and a repeated
  report of the same photo within a day is acknowledged without being stored.
  The photo's owner never sees who reported it.
- Staff with the members permission get a Reports page (`/staff/reports`),
  linked in the top bar with the number of photos waiting. Each reported
  photo shows once with all its reports, the owner's email and the reporters'
  emails. Remove photo deletes it for good (the copy keeps everything else)
  and Dismiss keeps it; a photo replaced after it was reported can only be
  dismissed. Decisions stay listed for 90 days with a Notified mark for the
  emails staff send by hand. Each new report is announced on the Discord
  alerts channel, with no personal data.
- Card photos can be at most 10,000 pixels on each side, on the add screen
  and in the card editor; a larger one is refused with that limit named and
  nothing is saved. Photos from 50 and 64 megapixel phones still fit.

### Changed

- The privacy policy describes photo reports sent with the new link: what a
  report holds, that no IP address is stored with it, and that it is deleted
  90 days after the decision. A removed photo is recorded like a suspension.
- The terms of use version 2027-01 apply from 14 December 2026 instead of
  8 January 2027. No one but the owner uses the service yet, so no member is
  waiting on the 30-day email notice. The terms page shows the new date.

### Fixed

- The per-network-address limits (signup, forgot-password, confirmation
  emails, photo reports) always count the address the proxy forwarded. A
  request's own X-Forwarded-For entries no longer change which address is
  counted; only private and loopback peers are treated as proxies.

### Security

- Laravel updated to 13.46.0, which fixes a high-severity advisory in numeric
  validation, where an extreme exponent could exhaust the server
  (CVE-2026-142610), and medium ones in `whereRelation()`, the
  `X-Forwarded-Prefix` header and same-origin redirects. Guzzle (8.7.0),
  Carbon (3.15.2) and the Symfony components (8.2) were updated with it.

### Deploy notes

- **Migration:** `2026_12_03_000001_create_photo_reports_table` creates
  `photo_reports`. Run it by hand before the deploy (`deploy/README.md`, "A
  release with a migration"); `down()` drops the table and loses only
  reports. Not host-changing; no price write.
- Optional `.env` keys `TCGVAULT_PHOTO_REPORTS_PER_IP_HOUR` (default 10) and
  `TCGVAULT_PHOTO_MAX_SIDE_PX` (default 10000).
  Reports use the cache store (`redis` in production) for their limits, and
  the Discord alert goes through the queue (Horizon) to the existing
  `DISCORD_ALERT_WEBHOOK_URL`.
- Trusted proxies are now the private ranges and loopback (`bootstrap/app.php`),
  which covers Traefik on the Docker networks. If a CDN proxy is ever put in
  front of Traefik, add its published ranges there, or every visitor is
  counted at the CDN's address.
- Once this release is live, run
  `php artisan terms:record-notice-acceptance --dry-run`, then without
  `--dry-run`; this replaces the 8 January date in 1.18.0's notes.
- This is the release that opens registration to the public: once the steps
  above and the pre-flight checks pass, registration is switched open in
  `/staff/settings` (a runtime setting, no deploy).

## [1.18.0] - 2026-12-03

### Changed

- The terms of use version 2027-01 apply to existing members from 8 January
  2027 instead of 1 January, so the email announcing them still arrives at
  least 30 days before, as the terms promise. The terms page shows the new
  date.

### Deploy notes

- No migration, not host-changing. Email members the new terms (version
  2027-01, in effect from 8 January 2027) once this release is live and no
  later than 9 December 2026. On or after 8 January 2027 run
  `php artisan terms:record-notice-acceptance` (it refuses earlier); this
  replaces the 1 January date in 1.17.0's notes.

## [1.17.0] - 2026-12-02

### Added

- Pressing a card's image in the deck editor, in the search results or in the
  deck, shows the card large. Beside it are its name, set and number, and the
  copies in the deck with remove and add; the arrow buttons or arrow keys step
  through the results or the deck, and Escape or Close returns to the card.
- Email addresses are confirmed. An account created through open signup gets
  a "Confirm your email address" email and can open its collection and the
  staff pages only after clicking the link; profile, the resend button,
  logging out and deleting the account keep working before that. Changing the
  email on the profile asks for a new confirmation, sent to the new address.
  Accounts created from an invite are confirmed already. Until the address is
  confirmed, decks stay in that browser, as for a visitor. Confirmation
  emails, resent or caused by an email change, are limited (by default one a
  minute and 6 an hour per member, 10 an hour per network address); over the
  limit, the page says when to try again and an email change is not saved.
- The privacy policy lists the terms acceptance record, reports about
  content, the email address confirmation, the Cloudflare Turnstile signup
  check and the hour-long per-address request counts, with their purpose and
  how long they are kept.
- Open signup resists scripts: each network address gets 5 signup attempts
  an hour (every attempt counts), a hidden field and a minimum fill time
  catch simple bots, and, once its keys are set, a Cloudflare Turnstile check
  must pass. Forgot-password is limited to 5 requests an hour per network
  address. Refusals say when to try again; no limit locks an account.
- Signing up now needs a tick in "I accept the Terms of use and have read the
  Privacy policy", on both the open and the invite form. The account records
  which terms version was accepted, when, and how (at signup, or by notice for
  members who joined earlier).

### Changed

- Forgot-password gives the same answer, just as fast, whether or not an
  account uses the address (the reset email is now sent from the queue), so
  the form no longer tells anyone which addresses have accounts.
- The terms of use say what is not allowed, how anyone can report content
  (with or without an account), how fast reports are confirmed, how removals
  are explained and can be objected to, and what happens to repeat breaches.
  They carry a version and no longer call the service invite-only. Existing
  members will be emailed the new terms 30 days before they apply to them.
- The deck editor has a new layout. The head band is gone: the back control,
  the search box and a new kind filter (All, Pokémon, Trainer, Energy) share
  one row, and search results are large card images, four to a row on a
  laptop and two on a phone, each with its own add and remove and a count of
  the copies already in the deck. The deck sits in a panel on the right with
  the name, rename, a Deck actions menu (import and export), a large card
  count, Print and a one-line status that discloses the rest of the issues.
  Both columns settle on whole rows when scrolled, and the deck's section
  headers stay in view. On a phone a bottom bar shows the count and switches
  between Search and Deck.

### Removed

- **Breaking:** Decklist is retired and `decklist.cativo.dev` is down, so its
  `/deck/[id]` links answer 404. Decks saved there stay in that browser and
  do not carry over: rebuild them in `/decks`, or import them from Pokémon
  TCG Live. The deck rules' parity source is now only the vectors in
  `tests/Fixtures/decks/`.

### Deploy notes

- **Migration:** `2026_12_02_000001_add_terms_acceptance_to_users_table` adds
  three nullable columns to `users` (`terms_version`, `terms_accepted_at`,
  `terms_accepted_via`). Run it by hand before the deploy (`deploy/README.md`,
  "A release with a migration"); `down()` drops them and loses only the
  acceptance records. Not host-changing; no price write.
- One production member has an unconfirmed address (counted read-only before
  this change); after the deploy they are asked to confirm it by email, which
  goes through the queue (Horizon). The resend limits use the cache store
  (`redis` in production) and can be tuned with
  `TCGVAULT_VERIFY_RESEND_PER_MINUTE`, `_PER_HOUR` and `_PER_IP_HOUR`.
- New, empty `.env` keys `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY`: with
  no secret the challenge is off, which is fine while registration is closed;
  set both before it opens (part 5's pre-flight). Limits are tunable with
  `TCGVAULT_SIGNUP_PER_IP_HOUR`, `TCGVAULT_FORGOT_PER_IP_HOUR` and
  `TCGVAULT_SIGNUP_MIN_FILL_SECONDS`.
- Terms version `2027-01`, in effect for existing members from 1 January
  2027 (release day plus 30). Email members the new terms on release day. On
  or after 1 January 2027 run `php artisan terms:record-notice-acceptance`
  (it refuses earlier, prints counts only and is safe to repeat; `--dry-run`
  writes nothing).

## [1.16.0] - 2026-12-02

### Added

- The deck editor imports Pokémon TCG Live text too: paste the game's export,
  check the same line-by-line preview as on the deck list, and "Replace deck"
  swaps every card in the open deck for the imported list. The deck keeps its
  name and link; the preview says how many cards it replaces.

### Changed

- The deck editor on a desktop screen: the search results and the deck each
  fill the screen's height and scroll by themselves, so one never pushes the
  other away. The deck's Pokémon, Trainer and Energy sections fold to their
  header and card count, and open again when a card is added to them. Search
  shows every match instead of the first 24, drawing the next 24 as the list
  reaches its end, with a "Show more" button that says how many are left.
- The print page's birthdate is a month list plus a typed day and year that
  move to the next box on their own, with today shown as a hint. Nothing
  prints or is kept until the three boxes form a real date; it is still kept
  only in this browser, as MM/DD/YY. A birthdate typed in the old free-text
  field that is not a real date shows as not set.
- Every deck page has one clear back control above its title, an arrow and a
  finger-sized target instead of a small grey link: the editor goes to the
  deck list, the print page to its deck, and the deck list to your collection
  when signed in or home otherwise.

### Deploy notes

- No migration. Not host-changing: no change to `compose.prod.yml`, `.env` or
  the stock services. No price write, so no `prices:bump-version`.
- A birthdate stored by 1.15.0's free-text field that is a real MM/DD/YY date
  loads into the new boxes; anything else shows as not set, and is dropped
  from the browser the next time the player edits any of their details.

## [1.15.0] - 2026-12-02

### Added

- The deck builder: `/decks` lists the visitor's decks and `/decks/{id}` edits
  one, searching the Standard card index and checking the deck against the same
  rules as the server. Decks are kept in the browser (`amigo-tcg-decks`), so no
  account is needed; unreadable storage is backed up before it is overwritten,
  and a change in one tab never erases another tab's deck. Cards are listed in
  Decklist's deck order, with the `en-US` collation pinned on both sides.
- A printable deck list at `/decks/{id}/print`, linked from the editor: the
  tournament sheet (player box, Pokémon with set, number, mark and a box per
  copy, Trainer and Energy merged by name, totals) in black on white, one page
  on A4 or Letter. Print is enabled only at exactly 60 cards and says why
  otherwise; other rule problems warn without blocking. Player name, ID,
  birthdate, division and comment are typed on the page and kept only in this
  browser (never sent, kept after logout, removed with "Clear player details").
- Danger and warning colour tokens, and the `x-ui.field`, `x-ui.dialog` and
  `x-ui.notice` primitives.
- Pokémon TCG Live text on the deck pages: paste a deck exported from the game
  and the preview lists every line as matched by set and number, matched by
  name only, or not matched with the reason, before the deck is created; a
  card the game exports on two lines becomes one entry. The editor exports a
  deck in the game's own format (section headers count lines, the footer
  counts cards) and says when a card no longer in the card list was left out.
- Decks follow a signed-in account. At login, decks already in the browser are
  offered once ("Add N decks from this browser to your account?"); Add merges
  them by deck id, and when both sides hold a deck the newer stays and the
  older is kept as "(earlier copy)", so nothing is lost. Keep leaves them on
  the device, listed under "On this device only" with an Add to account
  button. Edits show at once and are sent in the background; unsent changes
  survive a reload and are retried. Logging out clears the account's decks
  from the browser. Limits: 50 decks per account, 60 cards per deck.

### Changed

- The nav shows Decks after Activity on every collector's page and links to
  `/decks`; it used to need a per-collector route that never existed, behind a
  switch that is now gone (decks are on for everyone).
- The deck importer (PHP and browser) reads a collector number that starts with
  letters, such as a Trainer Gallery `TG25`, instead of reporting the line as
  unmatched.

### Deploy notes

- No migration: the deck tables came with 1.14.2. Not host-changing: no change
  to `compose.prod.yml`, `.env` or the stock services. No price write, so no
  `prices:bump-version`.
- The deck pages are on as soon as this is deployed; there is no switch. A
  `FEATURE_DECKS` line in the production `.env`, if any, is now read by nothing
  and can be removed later.

## [1.14.2] - 2026-12-01

### Added

- Groundwork for the deck builder, with nothing to see on the site yet: the
  Standard deck rules (60 cards, 4 copies of a name, ACE SPEC, Radiant, Prism
  Star, the PTCGL text importer and legality) now exist in PHP and answer
  exactly as Decklist's do on every shared test case; the `decks` and
  `deck_cards` tables (private by default, no player details); and the Standard
  card index (3,565 printings) served at `/decks/index.json`.
- `php artisan decks:build-index` rebuilds that index from tcgdex on a dev
  machine (about 17,000 requests, disk-cached, resumable; `--fresh` re-reads
  the set list) and writes nothing if a set's legality is unknown. `php artisan decks:check-index` runs daily
  at 06:30 UTC and alerts Discord when tcgdex has a set the index has not seen;
  it only reports and never rebuilds.

### Changed

- `decks` can no longer be chosen as a username: `/decks` is reserved for the
  deck pages.

### Deploy notes

- **Migration**: `2026_12_01_000001_create_decks_tables` creates two tables and
  touches nothing existing. Run it by hand from the new image before re-running
  the failed deploy, as in `deploy/README.md` ("A release with a migration").
- Before the release, confirm no account is named `decks` (read-only):
  `SELECT count(*) FROM users WHERE lower(username) = 'decks';` must return 0.
- Not host-changing: no change to `compose.prod.yml`, `.env` or the stock
  services. No price write, so no `prices:bump-version`.
- Once the release is up, confirm the scheduler can reach tcgdex (it sits on
  `amigotcg-internal` and `space-server_web`, not on `amigotcg-egress`):
  `docker compose -f compose.prod.yml exec scheduler php artisan decks:check-index`
  must print a result instead of a connection error. If it cannot, the daily
  06:30 check would alert every day.

## [1.14.1] - 2026-11-30

### Changed

- The public collection page does less work per view, with nothing on it
  changing: the cover is dated from the price index the page already built,
  the movers reuse the page's headline prices, each card's 7-day move is built
  once instead of for the movers, the shelf and the grid separately, and the
  grid no longer re-counts and re-selects the cards the cover has already
  loaded when no search or filter is set. The price rows the page loads are
  now built by cloning one model instead of constructing each, which cuts most
  of the time a 4,000-row collection spent turning cached rows into models.

## [1.14.0] - 2026-11-30

### Added

- On the Activity page, small additions collapse into one row per day (for
  example `28 small additions · Pitch Black · each $0.30 or less`), so a bulk
  import no longer buries the cards worth a line. "Show all" opens the copies
  under it. Additions under $1.00 are small; a lone one keeps its row, and so
  do additions with no price of their own and every price move.

### Changed

- The card page's market value tag adds a 1-month move (`▼ −$15.55 · 1M`) next
  to the 1-day and 7-day ones, shown once the card has about four weeks of
  price history. It does not follow the chart's range tabs.
- The card page says what share of the collection's value the card is (`about
  40% of the collection`, in the collection's main currency only, and not when
  the card is the whole collection). It reads the cached collection total, so a
  warm page loads no extra price rows.
- The card page sets the collector's note as a quote above the price chart.
- A set page leads with the value you own in that set as its headline figure,
  with one line when a single card is over half of it (`Mega Darkrai ex is 83%
  of the set value.`), its share of the collection (`60% of the collection`, in
  the collection's main currency only), and a shelf of the set's priciest cards once the set holds
  more than the shelf shows. No extra price reads.
- The Sets page ranks sets by value by default, with Newest and Completion one
  link away (`?sort=`). Each set shows its share of the collection's value in
  the primary currency, a line names where the value sits (`Pitch Black holds
  42% of the value.`), and the sets that hold most of it are cards while the
  rest become a compact table with the value on the right. No extra price reads.
- The Activity page leads with the collection's value as the headline figure and
  its move over the chosen range, labelled `collection value`, above the chart.
  The chart's line and that move start on the first day most of today's priced
  cards had a price, as on the collection page, and a note says where the line
  starts.
- The Activity feed looks at the newest 600 copies instead of the newest 40, so
  a bulk import is counted whole; the feed lists at most 40 rows, and a group
  is one row. Copies added together are listed newest first.

## [1.13.0] - 2026-11-27

### Added

- The collection page opens on a cover: the collection's total as the headline
  figure with its one-month move (`▼ −$30.00 · collection value · 1 month`), the
  value line beside it, and a "This week" strip with the biggest drop and the
  biggest rise. The line starts on the first day most of today's priced cards
  had a price, so a card that only got a price later does not draw a step.
- A "Top cards by value" shelf of the six priciest cards, shown when the
  collection holds more cards than that, and "Biggest drops" / "Biggest rises"
  blocks for the last 7 days. Each row shows the percent and the dollars, with
  the direction glyph and sign. Cards priced in another currency stay out of
  the shelf and the movers, and one muted line says how many.

### Changed

- On a phone the collector's name takes two lines at most and Copy link shows
  only its icon (44 px target).
- The collection page's value and date moved out of the summary line into the
  cover; the summary now reads `9 cards · 1 set`.

- A card's 7-day move on its hang tag now carries a direction glyph with the
  sign: `▲ +$2.40 · 7d`, `▼ −$1.00 · 7d`, and `±$0.00 · 7d` with no glyph when
  nothing changed. The green dot beside a rise is gone and a fall now has its
  own colour, so direction no longer depends on colour alone.
- Falling prices now have their own colour everywhere a price move shows, not
  only on hang tags. On the Activity and card-page charts a range that ended
  lower draws its line, area, end dot and move in that colour, and the range
  move reads `▼ −$1.00 · 1 month`. In the Activity feed a fall reads
  `▼ −$1.50` and a rise `▲ +$2.00`; on the card page the 1-day and 7-day moves
  carry the same glyphs. The green dots beside a rise are gone there too.
- A page's name (the collector, the set, the Sets and Activity headings) is now
  a masthead label, 32 px on a phone and up to 44 px on a wide screen, instead of the
  4.2 to 11 rem display size. The page-scoped `--col-who`, `--sts-who` and
  `--act-who` sizes are gone; a new `--text-figure` size (72 to 120 px) is ready
  for the headline value the collection cover brings next.
- Every public page now reads the same 600 cards: the collection page, the Sets
  list, and the Activity chart and totals. The Activity chart used to stop at
  500, so a collection of 501 to 600 different cards showed a smaller total
  there than on its collection page. Its cached values are rebuilt once.

### Security

- Symfony components updated to 8.1.12, which fixes the advisories reported
  against `symfony/routing` (CVE-2026-133746, CVE-2026-133754),
  `symfony/mailer` (CVE-2026-133751, CVE-2026-133755) and
  `symfony/http-kernel` (CVE-2026-133743).

### Deploy notes

- No migration and not host-changing: no change to `compose.prod.yml`, `.env`
  or the stock services.
- The Activity chart's cached values are rebuilt once, so the first load after
  the deploy is cold. To warm them first, once the release is up:
  `docker compose -f compose.prod.yml exec app php artisan gallery:warm-value-series --sync`
  (optional; the hourly schedule gets there on its own).

## [1.12.0] - 2026-11-26

### Changed

- The product is now AMIGO TCG, at `amigotcg.cativo.dev`. The name and the
  wordmark (AMIGO in full weight, TCG lighter) come from one place,
  `config/brand.php`, and show on every page, email, alert and legal page.
  `tcgvault.cativo.dev` redirects permanently to the same path and query on
  the new host, so shared collection links keep working.
- The theme and the real-size calibration are stored under new keys
  (`amigo-tcg-theme`, `amigo-tcg-cal`). Browser storage belongs to one host, so
  visitors choose their theme again and set the calibration again once. Members
  sign in again once on the new host.
- The CSV export file is named `amigo-tcg-<username>-<date>.csv`, the config file
  is `config/amigotcg.php` and the image is `cativo23/amigo-tcg`.
- `postgres` and `redis` in production are pinned to an exact version and
  digest, so a deploy no longer pulls a rebuilt image and recreates them
  unannounced. A weekly Dependabot PR proposes each update; major versions are
  ignored.

### Deploy notes

- **AMIGO TCG rename (host-changing, no migration).** In this order, each step
  by hand: (1) back up the server `.env` with a date, then add the four pins
  (`SESSION_COOKIE=tcg-vault-session`, `CACHE_PREFIX=tcg-vault-cache-`,
  `REDIS_PREFIX=tcg-vault-database-`, `HORIZON_PREFIX=tcg_vault_horizon:`);
  Laravel derives all four from `APP_NAME`, and without them the change logs
  everyone out and strands queued jobs; (2) set `APP_NAME="AMIGO TCG"`,
  `APP_URL`, `SESSION_DOMAIN` and `TCGCSV_USER_AGENT` as in
  `docker/prod/.env.production.example`; (3) keep `~/deploy/tcg-vault` and the
  compose project name `tcg-vault`: renaming either starts Postgres on an empty
  volume; (4) the release recreates `app`, `horizon`, `scheduler` and the two
  networks, and Traefik issues a certificate for the new host on its first
  request. Verify with `curl -sI` that the old host answers `301` to the same
  path and query.
- The pinned digests are the ones already running, but compose compares the
  image string, which changes: the deploy recreates `postgres`, `redis` and
  `backup` (a dry run on the host shows exactly those three). It is a
  host-changing release: outside the nightly windows, with an idle queue, a
  dated copy of the compose file first, and not on a day another release
  changed the host or ran a migration.

## [1.11.0] - 2026-11-23

### Changed

- A card from a set tcgdex has not filled in yet (it lists a placeholder print
  and no variant counts) now offers the prints TCGplayer prices it under
  (Normal, Holofoil, Reverse Holofoil) instead of only Normal. The set grid,
  the card page, the variant chips, the editor and the add-copy flow show the
  same list, and the real data takes over by itself once tcgdex confirms the
  set. Copies already saved under another variant stay visible and editable.
- The set's variant counts are recorded when it is synced, and the nightly
  card sync asks for them again, at most once a day, while they are unknown or
  all zero.
- The daily price-coverage report on Discord also names each set whose cards
  use a deduced variant list, and says once when a set stops being one.

### Deploy notes

- Adds two nullable columns (`sets.variant_counts`, `cards.inferred_variants`),
  so the deploy stops on the pending migration: run it from the new image as in
  `deploy/README.md`, "A release with a migration". Release and migrate outside
  the nightly windows (00:00-01:00, 03:00-03:15, 04:00-04:30, 20:30-21:00 and
  21:45 UTC), when the sync holds the card rows.
- Until the first nightly sync after the release has stored a set's counts, its
  cards keep the lists they have today; the lists fill in by themselves that
  night. `php artisan catalog:import-set me06` fills them at once, but syncs the
  set's cards outside the queue's rate limiter.

## [1.10.0] - 2026-11-23

### Changed

- Nightly backups are kept for 5 days instead of 14, so there are never
  more than five copies, and a deleted account is gone from them within 5
  days. The privacy policy says so.

### Deploy notes

- Recreates the `backup` service. Its first pass deletes every backup older
  than about 5 days at once, which cannot be undone. Release outside the
  03:00 backup run.

## [1.9.2] - 2026-11-18

### Changed

- Postgres now records how long each kind of query takes, how long it waits
  on disk reads, and logs every sort or hash that spills more than 10 MB to
  disk, so the memory it gives each query can be tuned from real numbers.
  The release restarts Postgres once (10–30 seconds).
- Each web worker is replaced after 500 requests, so one that slowly grows
  cannot hold its memory indefinitely.

### Deploy notes

- Restarts Postgres: release between 13:00 and 19:00 or 22:00 and 23:00
  UTC, with the queue idle, and not on the same day as another release that changes the host.
  Copy the live compose file first (`deploy/README.md`, "Rollback").
- After the release, create the extension once:
  `docker compose -f compose.prod.yml exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "CREATE EXTENSION IF NOT EXISTS pg_stat_statements;"'`
  (`deploy/README.md`, "Slow queries").

## [1.9.1] - 2026-11-18

### Changed

- The collection list and the set grid on `/admin`, and the CSV export,
  read only the price rows that decide a current price instead of a month
  of every price row per card. On a copy of production data the list's
  memory peak drops from 175 MB to 61 MB and its render from about 2.3 s to
  0.5 s; the export goes from 112 MB to 57 MB. Searching or filtering the
  list or the grid reuses the cached rows instead of reading new ones.

### Fixed

- The collection, Sets and Activity pages read a collection's cards in a
  fixed order, so a collection past their card limit counts the same cards
  on every load, and cards of equal value keep one order under the value
  sort. For a collection with no US dollar price, the Activity chart's
  background warm-up and the page could pick different currencies, and the
  page rebuilt a chart the warm-up had already cached; they now agree.
- A deploy no longer kills a running background job. The queue container
  now stops with the signal Horizon listens to and gets 11 minutes to
  finish its current job, so a deploy during the daily tcgcsv pull or an
  Activity chart warm-up waits for it instead of leaving it to fail 15
  minutes later. The deploy step's timeout grows to 30 minutes to match.
  Docker stops a container with the settings it was created with, so this
  protects deploys from the next release on, not the one that ships it.

## [1.9.0] - 2026-11-18

### Added

- The landing has a new act, "See each card at its printed size.", between
  the shared page and the prices: the official art drops onto a cutting mat
  at 63 × 88 mm with millimetre rulers, a loupe passes over its corner, and a
  slot beside it stands for the collector's own photo. A visitor who matched
  a real card on a card page sees the card at their calibrated size, and the
  caption says so. The set act now mentions the missing cards' total.

- A set page says what the rest of the set costs: under the summary line,
  "The rest of the set: $1,303.09 for the 107 missing cards, one of each."
  It is one copy of every card the collector does not own, at the price its
  pocket shows, whether the missing cards are shown or not, and a search
  never changes it. When some missing cards have no price it says how many
  do ("104 of 107 missing cards priced"), counting card numbers the catalogue
  has not imported as missing too. Another currency is a separate note,
  never added in.

### Changed

- The official art is now the main picture of a card on its tile, its page
  and its link preview, because it is the view that can be shown at its
  printed size. A collector's own photo is the second view on the card
  page, one click away, and still leads when a card has no official art.

### Fixed

- A copy whose print has no price of its own (a stamped copy with no
  TCGplayer link, say) now shows "No price" instead of the plain print's
  price, so its tile agrees with the collection total, which already skipped
  it. Its Activity row shows no price either, the card page opens on the
  collector's own print and says it has no market price yet, and Value order
  ranks it as unpriced, in the gallery and the admin set grid alike.
- A selected divider tab runs straight into its sheet: the sheet no longer
  draws a light line along its top edge (visible in dark mode) that cut the
  tab off from it on the collection, card, activity and sets pages.
- The collection's set tab row no longer moves up when a wheel or trackball
  scrolls over it. It fades out at whichever edge it runs past, left or
  right, over the page's own grain instead of a flat painted box.

## [1.8.0] - 2026-11-17

### Changed

- Collection and set grids are uniform: in Value order the two priciest
  cards no longer take a double-size pocket.
- CI's npm audit runs through `scripts/npm-audit.mjs`: still fails on high
  and critical advisories, with named exceptions that hold only while
  upstream has no patched version. The first one covers the picomatch ReDoS
  (GHSA-fc5q-39xc-vjpf), a build-time dependency with no fix released.
- Prices say once per page that they are approximate TCGplayer market
  values (`Approx. TCGplayer market prices.` beside the first figure;
  `Approx. market prices · <date>` on the card page), replacing "Prices via
  tcgcsv · tcgdex" and "via tcgdex". The footer names TCGplayer as the price
  source and credits tcgdex.dev and tcgcsv.com. Figures stay unmarked.
- Sets: each set's logo sits straight on its sheet instead of in a framed
  tray inside it, and the logo area is shorter (168px, 148px on a phone).

### Fixed

- A stamped print (Prize Pack and the like) carries its stamp as a band on
  the card in collection and set grids and the card page strip, instead of an
  11px line under the number; stamp names keep their accents (Pokémon Center,
  Poké Ball).
- On a phone the collection summary no longer strands its date on a line of
  its own, and the rarity filter on the collection and set pages gets its own
  row instead of being cut to "All rar".
- Activity: a card added to the collection shows its price without a
  relative time ("1w ago"); the day it sits under already dates it, and the
  pair read like the price paid.
- Landing: the example figures read as an illustration instead of live
  data. Their label names their day (`TCGplayer · approx. · 4 Nov`, with the
  year once it is not the current one) and the browser frame shows
  `tcgvault.cativo.dev/yourname` instead of the demo's address.

## [1.7.0] - 2026-11-05

### Added

- The public pages are rebuilt on one shared "binder" design: landing,
  collection, sets, activity, card and set pages, each with its own
  stylesheet, light and dark themes, and motion that respects reduced
  motion.
- 7-day price moves (`+$8.00 · 7d`) on collection and set tiles and on the
  card page, read from a new `card_price_week_baselines` table. The card
  headline shows both its 1-day and its 7-day move.
- Card page plate tools: Actual size (63 × 88 mm) with per-screen
  calibration, a loupe capped at the scan's real resolution, and a slight
  tilt under a mouse.
- Price history on the card page behind range tabs; the chart is a keyboard
  slider on the card and activity pages.
- Copy link on the collection and card pages.

### Changed

- Price charts break the line and draw a dotted gap for a market day with no
  price; a manual price is one continuous step line.
- Day labels show the year only when it is not the current one.
- The set page shows missing cards as empty pockets and counts them.
- The `app` container memory limit is 256M (was 192M).

### Removed

- The old card page styles, the sparkline and range-pills components and the
  old card tile component.

### Deploy notes

- Migrates a new table: run `migrate --force` against the new image, then
  `prices:refresh-week-baselines`, before redeploying (the deploy stops on a
  pending migration on purpose).

## [1.6.19] - 2026-11-03

### Changed

- Updated dependencies across the stack, including a major upgrade from
  Livewire 3 to 4 (dropping `livewire/volt`, now that Livewire's own
  single-file components cover what it provided) and Pest 4 to 5
  (PHPUnit 13 underneath). No user-facing behavior change.

## [1.6.18] - 2026-11-02

### Changed

- Raised the production Redis and scheduler CPU caps (0.5 → 1.0, 0.25 → 0.5) after
  measuring throttling on the shared host's slow vCPU: Redis stalled 31-352s/h
  during the nightly 00:00 UTC catalog refresh, and the scheduler was throttled
  25% of the time at its old cap.

## [1.6.17] - 2026-11-01

### Added

- A card tile in the gallery and the collection names the stamp of the copies you
  own (for example "Player Rewards Program" on a Prize Pack print), so a stamped
  print no longer looks like the plain one of the same card.
- The Pokeween 2026 promo stamp (`pokeween-2026`, the Zubat, Golbat and Crobat
  reverse holo reprints of Chaos Rising 049-051) can be picked for a hand-entered print.

## [1.6.16] - 2026-10-28

### Fixed

- The tcgcsv price checks no longer use Cardmarket as a reference. Its figure is in
  EUR and often another print's, so prices that matched their last tcgcsv price
  (dp2-* and sv08 prints) were held back every night, their TCGplayer price frozen
  for days, with a Discord alert each evening. A price is now judged against the
  print's last tcgcsv price (3x while it is within 3 days, 15x up to 90 days) and
  tcgdex's last TCGplayer price (3x). A link only tcgdex's ids vouch for is filled
  once the print has a tcgcsv or tcgdex price to check against; the first price of
  an admin, `tcgdex-price` or identity-verified link has nothing to be bounded by,
  and a vouched (admin or identity-verified) link's real jump from an old tcgcsv
  price is written instead of held. The `verdict_shadow_*` summary
  keys are gone with the comparison.

## [1.6.15] - 2026-10-28

### Changed

- The pricing-freshness alert watches how many cards were synced in the last 26h
  (half of them or more) instead of the newest tcgdex price row, so a sync that
  wrote no price rows is still a sync and one card added mid-day cannot hide a
  stalled run.
- The price-coverage report no longer lists stopped price feeds (Cardmarket and
  tcgdex's TCGplayer); the catalog and tcgcsv syncs stay watched by the
  freshness alert.
- The tcgcsv run summary compares each price's verdict with the one it would get
  without the cardmarket reference (`verdict_shadow_count`, `verdict_shadow_prints`),
  to measure the change before making it. Verdicts are unchanged.

## [1.6.14] - 2026-10-27

### Fixed

- Link discovery no longer gives a card the same TCGplayer product and subtype on
  two prints (tcgdex flipping a stamped card between `normal` and `holo` did):
  the second link is refused, logged and named in the tcgcsv run summary
  (`link_conflicts`, `link_conflicts_prints`).
- A new day no longer opens with yesterday's TCGplayer price dated today. The
  midnight tcgdex sync wrote last evening's tcgcsv price as the new day's row, so
  every card showed the same price (and Activity the same total) as the day before
  until the evening run replaced it. The sync now writes no TCGplayer row for a
  linked print whose price tcgcsv covers; the row appears when that day's build is
  read, and the previous day's row and movement show until then. A print tcgdex
  sent no TCGplayer price for today is a gap the evening run fills, even when
  yesterday's tcgdex row is recent. In fill mode a tcgcsv build from an earlier
  UTC day is no longer written or kept as today's price, and is left unrecorded so
  today's build is still pulled when it appears.

## [1.6.13] - 2026-10-26

### Fixed

- The identity matcher's log (`TCGCSV_IDENTITY_LINKS=log`) proposed the staff-stamped
  product for a card whose base print is another product (mep-017): a word after the
  printed number in a product's name, such as "[Staff]", was read as part of the
  number. A name now loses only its own number, so such a product is refused.

## [1.6.12] - 2026-10-22

### Added

- `catalog:report-price-coverage`, scheduled nightly at 21:45 UTC, tells Discord
  which cards have no TCGplayer link, which sets have no mapped group, which
  prints carry a stale TCGplayer price (owned ones marked) and which price
  feeds stopped updating. Until now a gap showed up only as a price in the
  wrong currency. Each finding is announced once a week while it stays open.
- With `TCGCSV_IDENTITY_LINKS=log` the nightly tcgcsv run judges each base print
  by its TCGplayer product's printed number and exact name and reports, in its
  summary, which prints it would link, which already agree with their link and
  which it refuses and why. It writes nothing; off by default.

## [1.6.11] - 2026-10-22

### Fixed

- Cards of the 30th Classic Collection, MEE and part of MEP had no image: tcgdex
  sends none and its asset server has none. `catalog:backfill-images` now falls
  back to the image of the card's TCGplayer product, when the card's plain-print
  links agree on one product and TCGplayer's CDN serves it. Run it once after
  deploying (add `--dry-run` to list the pictures first); up to 77 of the 87
  cards get one, the ones that have a link. The privacy page now names
  TCGplayer's image host.

No migrations.

## [1.6.10] - 2026-10-22

### Fixed

- 30th Celebration cards are priced from tcgcsv. tcgdex lists them mostly as
  `normal` with a 30th-anniversary stamp, while TCGplayer sells each as a
  Holofoil-only product, so the tcgcsv link was never made (these were counted
  as skipped for lack of a matching subtype) and the app showed cardmarket's
  EUR. A card whose only entry is a stamped print now links to the only subtype
  its product has. Separately, a linked holo print stayed unverified and
  unpriced because tcgdex files its cardmarket price under `default`, which the
  check did not look at; it now does, when the print's cardmarket product is
  the card's own. That second fix also reaches about 76 mep promos and two
  other cards (sv09-178, sv07-174), not only the 30th sets. About 80 cards
  link and about 250 prints in all get a TCGplayer price on the next run (the
  new links plus about 170 prints that were held back). Existing prices and
  history are not changed. See
  "Stamped prints" in `deploy/README.md`.

No migrations.

## [1.6.9] - 2026-10-22

### Fixed

- A deck exclusive's non-holo print is priced from its own TCGplayer product.
  tcgdex lists it as a separate product in TCGplayer's "Deck Exclusives" group,
  which no set maps, and sends no TCGplayer price for it, so the app showed the
  main product's cardmarket price (a few cents in EUR). The tcgcsv run now also
  fetches the groups in `tcgcsv.extra_groups` (1840) and links a card's plain
  `normal` print to such a product when the product's name and number are the
  card's. About 19 cards are linked on the first run; their `normal` price
  appears from then on, and existing prices and history are not changed.
  A copy saved without a variant on such a card now shows the non-holo's price.

No migrations. See "Extra groups" in `deploy/README.md`.

## [1.6.8] - 2026-10-22

### Fixed

- Linked prints no longer fall back to cardmarket's EUR when tcgdex stops updating
  its TCGplayer prices. The tcgdex sync now takes tcgcsv's TCGplayer price in
  the same pass, for a linked print tcgdex sent no price for or whose price
  TCGplayer last updated over 3 days ago (a frozen price tcgdex keeps
  re-sending used to look current, so tcgcsv never replaced it). The evening
  tcgcsv run keeps each price that passes its checks for that sync, and a
  frozen tcgdex price is now counted as a gap, checked against tcgdex's own
  last price (14 days at most) like against tcgcsv's and cardmarket's.
  Existing prices and history are not changed. A print with no tcgcsv link
  still shows tcgdex's price, frozen or not; linking it is a separate step.

No migrations. `TCGCSV_MODE=shadow` turns the fallback off with the rest of
the fill; its comparison stats now count a frozen tcgdex price as a gap, so
they shift while tcgdex is frozen. The day's tcgcsv log gains `fallback_kept`,
`fallback_rejected_count` and `fallback_rejected_prints` (see "tcgcsv sync" in
`deploy/README.md`).

## [1.6.7] - 2026-10-21

### Changed

- The Activity value chart is no longer rebuilt by price writes. Past days
  never change (every price write is stamped with the day it happens), so
  the chart's cache key now carries the day, a fingerprint of the owned
  prints (card, variant and the summed quantity, so editing a note, a photo
  or a condition keeps it) and a price-history epoch, instead of the global
  price-data version that every write moved. During the nightly price sync
  every visit used to rebuild the chart (7-10 s); now only the page's
  headline prices are read live. Today's point of the chart is the page's
  headline total, so a price written today still shows without a rebuild.
- The chart is warmed in the background about a minute after a public
  collection changes (a copy added, removed, or changed in card, variant or
  quantity, or a collection made public or private), and the warm job queues
  a follow-up when an edit arrives while it is running.
- A warning is logged when a visitor waits for the chart to be built (with
  whether it was the owner), and when one user's warm run takes over 200
  seconds; production logs warnings and above, so these show up.
- `php artisan prices:bump-version` now also moves the price-history epoch
  and exits with a failure, saying what is still being served, when the cache
  refuses either bump. Run it after any write to a price row dated before
  today, from psql or from the app (a data migration, tinker, a restored
  dump).

### Deploy

No migrations. The new cache key starts cold, so after the deploy run
`php artisan gallery:warm-value-series` once instead of waiting for the next
hourly run.

## [1.6.6] - 2026-10-21

### Changed

- Telescope is switched off in production, in the app, queue worker and
  scheduler containers (the compose environment wins over `.env`). Its job
  watcher queued an update for every job even though the production filter
  dropped the entry, and each update that found nothing queued itself again
  up to three times: during the nightly price sync that was most of the job
  runs and most of the job records Redis held. Local development is
  unchanged. To enable it again, edit `docker/prod/compose.prod.yml`.
- Horizon keeps its recent and completed job records for 15 minutes (was
  60), which bounds how much Redis holds once the nightly sync ends. Failed
  jobs are still kept for 48 hours.
- The frontend toolchain (vite and its bundled build tools) moves up by
  patch versions to clear a high-severity `npm audit` advisory.

### Deploy

No migrations. The deploy recreates the app, queue worker and scheduler
containers.

## [1.6.5] - 2026-10-20

### Changed

- Postgres gets room to keep the whole database (about 220 MB) in memory:
  `shared_buffers` 48 MB to 128 MB, `effective_cache_size` 256 MB (it was
  the 4 GB default), and the container's memory limit 192 MB to 384 MB. The
  cache hit ratio was about 91%.

### Deploy

No migrations. The deploy recreates the Postgres container, so the database
is unavailable for a few seconds; the app and the queue workers retry.

## [1.6.4] - 2026-10-20

### Changed

- Gallery pages read the price rows that decide each card's price from a
  cache instead of the database. The cache is keyed on a price-data
  version that goes up after every committed write to the price table,
  from any code path, so a page never shows a price older than the latest
  write. A cached page reads no price rows; the server-side SQL per page
  falls from about 90-200 ms to about 15-25 ms.
- The Activity value chart's cache key uses that same version instead of
  a query over the price rows.
- Livewire's script is published into the image and served as a static,
  long-lived cached file instead of through PHP.
- The app and Postgres containers may use up to two CPUs (was one), so
  overlapping requests no longer slow each other down.
- Redis is used through the phpredis extension (`REDIS_CLIENT=phpredis`,
  set in the production compose file).

### Deploy

No migrations. After restoring a database dump or editing prices by hand
in `psql`, run `php artisan prices:bump-version`; otherwise cached prices
can stay stale for up to a day. The deploy recreates the app and Postgres
containers with the new CPU limits.

## [1.6.3] - 2026-10-19

### Changed

- The public collection, sets, set pages and Activity load only the price
  rows that can decide a price shown on them (the newest row per print and
  source, the two newest priced ones per currency, and the newest per price
  origin) instead of the whole 30-day window: about a tenth of the rows and
  of the memory. Prices, totals and changes are unchanged.
- Activity's "Latest" feed reuses the cards the page already loaded instead
  of loading their prices a second time.

### Deploy

No migrations. Nothing to run after the deploy.

## [1.6.2] - 2026-10-19

### Changed

- Gallery pages resolve prices from a plain index of each card's rows,
  built once per page load, instead of reading every price row through the
  model on each step. Prices are unchanged; resolving them takes about a
  fifteenth of the time.
- The Activity value chart is computed ahead of visitors: an hourly queued
  job warms it for every public collection and range, so the first visit
  after a price sync no longer waits for a rebuild. The chart's cache key
  only looks at the price rows that can move it. A failing warm-up alerts
  on Discord, at most once a day per collection.

### Deploy

No migrations. Nothing to run after the deploy. The warm-up runs on the
existing tcgcsv Horizon queue.

## [1.6.1] - 2026-10-13

### Fixed

- Public gallery pages were taking 12-21 seconds to load after v1.6.0. The
  same-day tie-breaking that release added to the price resolver re-read
  each row's fields on every comparison; each row's sort key is now read
  once. The ordering is unchanged.

### Deploy

No migrations. Nothing to run after the deploy.

## [1.6.0] - 2026-10-13

### Added

- Variant pills on the public card page: one per print, with its price and
  how many copies you hold. A tap switches the price, the chart, the market
  reads and the copies to that print. The page opens on your priciest copy's
  print (or the card's priciest print when you don't own it), and the choice
  is kept in `?variant=`, so a shared link and the back button keep it.
- Range buttons on the card page chart and the collection value chart on
  Activity: 1M, 3M, 6M and 1Y, opening on 1M and kept in `?range=`. A chart
  whose history starts after the range start says "History since …".

### Changed

- The card page loads only the recent price window, like every other screen;
  its chart reads just the selected range.
- The collection value chart samples long ranges (every 3rd day on 3M, every
  7th on 6M and 1Y), prices each day exactly as the headline total does, and
  is cached for the day until a price or a copy changes.
- When TCGplayer prices both the normal and the holo print of a card on the
  same day, the card's overall price now uses the normal print. Same-day
  ties between sources no longer depend on the order rows were loaded in.

### Deploy

No migrations. Nothing to run after the deploy.

## [1.5.0] - 2026-10-12

### Added

- My sets (`/admin/sets`): every set you hold a card from, with owned/total
  and a progress bar. Works for private collections.
- A set grid (`/admin/sets/{set}`) showing every card of the set in number
  order, owned and missing interleaved in every sort. Each card has one chip
  per print: a tap adds a Near Mint copy, with an Undo toast. The count only
  changes once the server confirms, and a slow or failed save says so
  instead of guessing.
- The card editor opens from the grid as a side panel (a bottom sheet on a
  phone), including for cards you don't own yet.
- An import progress banner on the set grid, with a retry when an import
  stops making progress.
- "Add a set" on My sets: pick any tcgdex set to open its grid and queue its
  cards, so a set can be started from zero.
- "Edit in my collection" on your public set page.

### Changed

- Starting set imports is capped at 20 sets per user per day (UTC), across
  choosing a set, retrying, adding a card and the CSV import. A card is
  always saved; only the set import is skipped, and the page says so.
- Per-user rate limits on CSV import confirms, single card adds and adding
  copies in the card editor.
- Set imports and retries queue only the cards not stored yet, and a card's
  price sync can't be queued twice. `catalog:refresh-prices` now reports
  skipped cards: `Dispatched X, skipped Y (already queued).`

### Fixed

- Card images no longer disappear after a page section redraws.
- Set totals fall back to the local card count when tcgdex reports 0.
- Set logos render only from tcgdex's own assets host.

### Deploy

No migrations. Nothing to run after the deploy.

## [1.4.0] - 2026-10-12

### Added

- A confetti foil in the "other print" picker, for McDonald's confetti
  holo reprints that tcgdex lists only in their McDonald's sets, such as
  the Latin American McDonald's 2024 Pikachu printed as MEW 025/165.

### Fixed

- The tcgcsv job tests no longer fail once their dated build fixtures
  age past the 36-hour fill window; they run on a pinned clock.

### Deploy

No migrations.

## [1.3.1] - 2026-10-08

### Fixed

- A TCGplayer link confirmed by an admin gets a wider cardmarket bound
  (15x instead of 4x), since cardmarket often lumps a stamped promo
  (staff, Pokémon Center) in with its plain print. The check against the
  print's own recent tcgcsv price is unchanged.

### Deploy

No migrations. To confirm a held link as admin, see "tcgcsv sync" in
`deploy/README.md`.

## [1.3.0] - 2026-10-08

### Added

- tcgcsv fills TCGplayer price gaps. Prints linked to a TCGplayer product
  that tcgdex doesn't price on TCGplayer (special prints like cosmos holos)
  now get tcgcsv's market price every day, instead of only a hand-copied
  one. tcgdex's prices and hand-entered ones are never overwritten, though
  tcgcsv's price takes over from a hand-copied one on display. A price far
  off the print's recent one or its cardmarket price is held back and sent
  to Discord; after 3 days it is written unless cardmarket disagrees, with
  a Discord note. A weakly-linked print with nothing to check against is
  not filled.
  `TCGCSV_MODE=shadow` turns writing off again; any other value than `fill`
  does too.
- The pricing freshness alert watches the tcgcsv sync on its own, by its
  last complete run, and a fresh tcgcsv price no longer hides a stalled
  tcgdex sync.

### Changed

- The manual-price refusal no longer says tcgdex prices a print that only
  tcgcsv does.

### Security

- `shell-quote` (pulled in by the dev-only `concurrently`) is pinned past
  GHSA-pqg4-j6r4-53mv.

### Deploy

No migrations. Fill mode is on by default; `TCGCSV_MODE=shadow` in `.env`
plus `up -d --force-recreate horizon scheduler` rolls it back (see "tcgcsv
sync" in `deploy/README.md`). The first fills land after the 20:30 UTC run.

## [1.2.1] - 2026-10-06

### Fixed

- The queue container's memory limit rises from 320M to 448M. The tcgcsv
  worker added in 1.2.0 runs as two processes, so the container idled near
  its limit and the nightly price sync's extra worker would have pushed it
  over, stopping every queue.

### Deploy

No migrations.

## [1.2.0] - 2026-10-06

### Added

- Every price records where it came from (`tcgdex`, `tcgcsv`, or entered
  by hand) separately from the marketplace it prices, so TCGplayer prices
  can arrive through more than one feed without splitting a print's price
  history.
- tcgcsv.com shadow sync. Once a day (20:30 UTC) TCGplayer prices are
  pulled from tcgcsv — about one request per set, following tcgcsv's usage
  rules — and each print is linked to its TCGplayer product. Nothing is
  priced from it yet: each day's agreement with tcgdex's prices, and the
  prints tcgdex doesn't price at all, are logged and kept for 30 days to
  decide whether tcgcsv becomes the primary TCGplayer source. The sets to
  pull are mapped with `catalog:propose-tcgplayer-groups`.

### Changed

- The card page and the gallery name where their prices came from instead
  of crediting tcgdex for everything, and date the latest sync rather than
  the latest manual entry. A manual price says when it was entered, and a
  manual price copied from a feed says which. Each price tile has a tooltip
  with its marketplace, origin and date.

### Fixed

- A card's only foil or stamped print is offered as its own print when it
  is a separate product. Boss's Orders' Prize Pack cosmos was offered as a
  plain "Holofoil" that doesn't exist; across the catalog 94 cards now
  offer their real special print instead of a phantom base print. No
  collected copy loses its variant.
- Base prices are labelled by the prints a card really has: a foil price is
  no longer filed under a print the card doesn't have.

### Deploy

Three migrations (additive). Run `php artisan migrate --force` against the
new image before `up -d`. The horizon container's memory limit rises to
320M for the new tcgcsv worker. Afterwards, map the TCGplayer groups —
see "tcgcsv shadow sync" in `deploy/README.md`.

## [1.1.2] - 2026-10-06

### Fixed

- A manual price can be set for a print whose market price has frozen.
  The card editor refused one whenever any TCGplayer or Cardmarket price
  existed for the print, so 30th Celebration copies — whose TCGplayer
  price stopped updating on 24 September — could not be priced. It now
  refuses only when a marketplace price for that print is still current,
  judged within the same 30-day window the listings show.

### Deploy

No migrations.

## [1.1.1] - 2026-10-06

### Fixed

- A price source that stopped updating no longer outranks one updated
  today. tcgdex stopped sending TCGplayer prices for 30th Celebration, so
  those cards kept showing a TCGplayer price from 24 September — with a
  price move computed from it — over that day's Cardmarket price. A
  higher-priority price now has to be within three days of the card's
  latest sync to win; one missed sync still doesn't switch the currency.
- A normal or holo copy whose own price froze falls back to the card's
  current Cardmarket price. A copy with no price of its own, a reverse
  holo, or a special print is never priced from another print's row.
- Manual prices count as current at any age and rank after a current
  marketplace price for the same print.
- The card page marks a price older than the latest sync "as of" its date
  instead of showing a move, including the headline price when nothing
  current is left.

### Changed

- A copy priced in USD can switch to EUR on the Activity chart when its
  TCGplayer price freezes and Cardmarket takes over; the USD line then
  drops by that copy's value without anything being sold.

### Deploy

No migrations.

## [1.1.0] - 2026-10-06

### Added

- Special prints are their own variants. Poké Ball, Master Ball, Friend
  Ball and other pattern reverses, Energy reverses, cosmos holos and
  stamped promos are separate products with their own prices, and tcgdex
  lists them per card. Adding or editing a copy now offers the prints that
  card actually has, each priced on its own — a Master Ball reverse is no
  longer valued as a plain reverse at a tenth of its price. Labels read the
  way collectors say them ("Reverse Holofoil · Poké Ball"), and the
  collection's variant filter lists the special prints you own.
- Prints tcgdex doesn't list can be recorded by hand. "Other print"
  composes one from tcgdex's own foil and stamp names — a Prize Pack cosmos
  holo is Holofoil · Cosmos · Player Rewards Program — so it gets the same
  key tcgdex would give it if it adds that print later.
- Manual market prices for those prints. A price entered in the card editor
  is shared catalog data, shown to everyone like tcgdex's prices and
  labelled "Manual" on the card page. Only accounts with the new
  `manage-catalog-prices` permission can set one (super-admins pass
  automatically). It is refused for a print tcgdex already prices, and it
  stands until replaced rather than leaving the 30-day price window.

### Fixed

- Ascended Heroes cards no longer offer a plain reverse holo; that set has
  only Poké Ball and Energy pattern reverses.
- A card whose only print tcgdex files with a foil or stamp (a gold Hyper
  rare, a set-logo promo) is still offered as one print, not split into two.
- The card-level price no longer falls back to a special print's price.
- The card page and Activity name every price source instead of labelling
  anything that isn't TCGplayer as Cardmarket.
- The stalled-sync alert ignores manual prices, so saving one can't hide a
  sync that stopped.

### Deploy

No migrations. After deploying, create the new permission:

```
php artisan db:seed --class=PermissionSeeder --force
```

## [1.0.2] - 2026-10-06

### Fixed

- The nightly pricing sync no longer reports an error each time tcgdex
  briefly refuses a request (a 5xx such as 503 "no available server", a
  429, or a dropped or timed-out connection). Those requests were already
  retried and succeeded — no card went unpriced in the nights checked —
  but every failed attempt reached Bugsink. They are now retried quietly,
  with a warning in the log naming the card and the status. A card that
  still fails when the sync's three-hour window closes is reported once.

### Security

- Updated `source-map-js` to 1.2.2 (GHSA-68fv-2mgg-jv7q), a build-time
  dependency; the built assets are unchanged.

### Deploy

No migrations.

## [1.0.1] - 2026-10-05

### Fixed

- The public gallery is much faster. The collection page took 5–6 s and
  Activity 15–17 s in production; nearly all of it was PHP work over each
  card's full price history, not the database. Listings now load only the
  last 30 days of prices (the card page charts the full history), the
  collection page loads its cards once instead of twice, Activity's value
  chart prices every day in one pass, and Telescope no longer watches every
  loaded model in production. Before this, every screen got slower each day
  as the nightly sync added prices.
- A card is priced from the same 30-day window everywhere, so its page can
  no longer show a different price or currency than its tile. A card with
  no price in that window says so instead of claiming it was never priced.
- Sorting the collection by number while searching returned an error page.

### Changed

- A card with no price in the last 30 days counts as unpriced everywhere:
  on its tile and card page (no price chart either), in collection and set
  totals, on Activity, in the admin collection table, and in the CSV
  export.
- The site now needs Safari 16.4+, Chrome 111+ or Firefox 128+ (Tailwind
  CSS 4).

### Security

- Updated `league/commonmark` to 2.10.3 (GHSA-3q6v-r5mr-hxv8,
  GHSA-97jj-33gv-5xf9) and moved to Tailwind CSS 4, which drops the
  vulnerable `braces` build dependency (GHSA-vfj7-8cjw-p6xm).

### Deploy

No migrations.

## [1.0.0] - 2026-09-29

The wide private beta: registration stays invite-only and invites go out
in waves. No code changes from 0.13.0; this release marks the go/no-go
in `ROADMAP.md` as passed.

### Deploy

No migrations.

## [0.13.0] - 2026-09-29

### Fixed

- The invite-email limits (3 an hour per address, 50 a day per staff
  account) could be beaten by sending requests in parallel: 10 at once let
  7 or 8 emails through. Both limits are now checked and counted under one
  lock, and a slot from an email that failed to queue is only given back
  to the window it came from, never to an expired or newer one. A `+tag`
  or Gmail dots no longer give the same inbox a separate budget.
- Two accounts could share one inbox when their emails differed only in
  capitals. Accounts are stored lowercase and the database refuses a
  second spelling. New invites are stored lowercase too; existing ones
  keep their spelling so links already sent still work, but the check for
  a pending invite ignores case.
- Signing in and resetting a password now work whatever case the email
  (or username) is typed in.

### Changed

- Invite addresses must be plain ASCII: accented addresses and quoted
  local parts are refused when creating an invite.
- Resending invites is limited to 20 a minute per staff account, like
  creating them.
- On the `database` cache store, cache locks use their own
  `pgsql_locks` connection, so a held lock can't abort a transaction.
  Production uses Redis, where this is unused.

### Deploy

Two migrations: run `php artisan migrate --force` against the new image
before the deploy's `up -d`.

- `users`: lowercases emails and drops reset links stored under a
  capitalised address (the member asks for a new one). If two accounts
  already share an address it stops and lists their user ids.
- `invites`: if several pending invites differ only in case, it keeps
  one per address and revokes the rest; rolling back does not restore
  them.

Prod had no such accounts, invites or reset links (checked before release).

## [0.12.0] - 2026-09-29

### Added

- Creating an invite now emails the link to the invited address, with who
  invited them and when the link expires. Each pending invite has a Resend
  button. An invite revoked, used or deleted before its email goes out is
  not sent.
- Invite emails are limited to 3 an hour per address (creating and
  resending together) and 50 a day per staff account.

### Changed

- Every email (invites, password resets, feedback) uses one tcg-vault
  layout. Nothing in it loads from another server.
- The privacy policy says invites are emailed, and that the email provider
  keeps a copy of sent emails for 30 days.

### Deploy

No migrations.

## [0.11.0] - 2026-09-28

### Added

- Nightly backups: a `backup` container dumps the database and archives the
  collection photos into `~/deploy/tcg-vault/backups/` every night after
  03:00 UTC, keeping each copy for just under 14 days. The copies stay on
  the same server, so they cover mistakes and a corrupt volume, not losing
  the server.
- `backups:check-freshness` (daily at 06:00 UTC) alerts Discord if either
  backup is missing or more than 26 h old, or if the disk has under 5 GB
  free.
- Restore steps in `deploy/README.md`, including deleting again any account
  deleted after the backup was taken.

### Changed

- The privacy policy states the 14-day backup period, and that deleted
  accounts leave the backups within it.

### Deploy

No migrations. `deploy.yml` now also copies `backup/backup.sh` and starts
the `backup` service; check the first backup was written and restore it
into a scratch database once (`deploy/README.md`, "Check a backup").

## [0.10.1] - 2026-09-28

### Fixed

- Cards tcgdex's API sends without an image (all MEP Black Star Promos,
  some SVP promos) now show it: the app finds the file on tcgdex's asset
  server at its usual address and saves it only once it's confirmed to
  exist. A stored image is no longer cleared on a night the check fails.

### Deploy

Run `php artisan catalog:backfill-images` once to fill in cards synced
before this release.

## [0.10.0] - 2026-09-26

### Added

- A staff Members page (`/staff/members`, `manage-members` permission) to
  suspend or delete accounts. Suspending is reversible: the member can't
  sign in, an open session ends on its next request, and their public page
  is hidden. Deleting removes the account, collection and photos after the
  member's username is typed. Nobody can act on their own account, a
  super-admin, or (unless super-admin) another staff member. Each action is
  recorded, by account number only, for a year.

### Changed

- Fonts are now served by the app itself instead of Google Fonts.
- Uploaded photos have their location and other embedded details removed
  (rotation and colour profile are kept). A photo that can't be processed
  is refused rather than stored as uploaded, and photo processing is
  limited per user per minute.
- Photos waiting to be saved are kept on private storage, not the public
  disk.
- Invites nobody accepted are deleted within 31 days of expiring or being
  revoked, and expired password reset tokens are cleared daily.

### Fixed

- Typed passwords are masked before a request reaches Telescope or an error
  report reaches Bugsink, including Livewire payloads, breadcrumbs and
  stack-frame arguments.
- Deleting another member's account removes their photos too.

### Deploy

Run `php artisan migrate --force` (`users.suspended_at`,
`moderation_actions`), `php artisan db:seed` (the `manage-members`
permission), and once, `php artisan photos:strip-metadata` to clean photos
stored before this release.

## [0.9.0] - 2026-09-26

### Added

- Static analysis in CI: Larastan at level 8 with no baseline, run on
  every push and pull request.
- A dependency audit in CI (`composer audit` and `npm audit`), failing on
  high and critical advisories.
- The production image is now built on every pull request (without
  pushing), so a broken Dockerfile fails review instead of a deploy.

### Fixed

- The CSV export now fails with an error if its output stream can't be
  opened, instead of downloading an empty file.
- Prices fall back to a plain amount if the currency formatter fails,
  instead of rendering empty.

## [0.8.1] - 2026-09-26

### Fixed

- Email could not be sent in production: the `resend` mail transport's
  SDK (`resend/resend-php`) was never installed, so the feedback form
  errored on submit and password-reset emails failed. A test now builds
  the Resend mailer so a missing SDK fails CI instead of production.


## [0.8.0] - 2026-09-26

### Added

- A live example collection, linked from the landing page: a dedicated
  `demo` account holding twelve modern chase cards at real, daily-refreshed
  prices, seeded by `php artisan demo:seed-gallery`. The link only shows
  once that collection exists, is public and has cards.
- CSV export of the whole collection from My Collection — every item with
  its variant, condition, grade, quantity, notes and current market price.
- An in-app feedback form for beta members ("Feedback" in the top bar),
  emailed to the owner with the member's username and page attached.
- Privacy policy and terms of use, linked from every public page and from
  signup, where creating an account now means accepting them.
- A neutral age screen at signup: birth month and year (never stored),
  under-13s refused, and a guardian checkbox for 13–17.

### Fixed

- Account deletion failed for anyone who registered through an invite
  (and for staff who had created or revoked one). The accepted invite is
  now deleted with the account; invites someone created or revoked stay.
- Deleting an account now also deletes its card photos from disk; they
  previously stayed reachable by URL.
- The account-deletion copy now says exactly what is removed, and links
  to the CSV export.
- The collection's visibility control is now a labelled Private/Public
  switch with a line saying who can see it; the landing FAQ no longer
  points to the wrong page for it.


## [0.7.0] - 2026-09-26

### Fixed

- Accessibility: the card variant editor is now a real dialog —
  `role="dialog"`, `aria-modal`, a label, focus moved in on open, Tab
  trapped inside, and focus returned to the row's Edit button on close.
- Accessibility: gallery, per-set gallery, collection, and card-add
  searches now announce their result count to screen readers. The
  card-add search is debounced so it doesn't announce every keystroke,
  and a failed search no longer reads as "0 results".
- Accessibility: icon-only buttons have accessible names — the variant
  editor's remove/cancel/confirm buttons (now naming which row), and the
  admin navigation's mobile menu toggle.
- Errors: the 404 page no longer sends visitors to a login form. Guests
  get "Go home"; signed-in collectors get "Back to your collection".
- Import: the TCGplayer import preview runs a fixed number of queries
  instead of two per parsed line.

## [0.6.1] - 2026-09-26

### Fixed

- Collection: two near-simultaneous adds of the same card identity
  (e.g. a double-clicked save button) could both miss an existing row
  and both insert, silently splitting one quantity across two rows. A
  Postgres unique index on the identity tuple now closes the race;
  `CollectionService::addItemForCard()` catches the violation and
  merges into the winning row instead of erroring. Also normalizes `''`
  vs `null` for variant/grade fields (Livewire skips
  `ConvertEmptyStringsToNull`) and guards the save button against a
  double-click.

## [0.6.0] - 2026-09-25

### Added

- Ops: self-hosted error tracking via Bugsink (Sentry-protocol-compatible),
  reached internally over `space-server_web` — an exception never needs
  to leave the host network or clear the dashboard's VPN gate to get
  reported.
- Ops: `storage/logs` persists on a named volume across deploys instead
  of disappearing with the container's writable layer, on a `daily`
  channel with 14-day retention and file locking (three processes write
  the same file).
- Ops: `telescope:prune` runs daily with 48h retention — Telescope's
  `database` driver had none of its own.

### Fixed

- Ops: Horizon's `balance: auto` was starving the `default` queue to a
  single worker every night regardless of Redis health, causing a
  recurring `MaxAttemptsExceededException` backlog independent of the
  2026-09-24/25 Redis incident. Fixed with `balance: 'off'`,
  `retryUntil()` 1h → 3h, and the horizon container's memory limit
  192M → 256M.

### Docs

- `deploy/README.md`'s acceptance checklist now explicitly checks
  `APP_DEBUG=false`/`SESSION_SECURE_COOKIE=true` on the server's real
  `.env`, not just the template.

## [0.5.1] - 2026-09-25

### Fixed

- Ops: Redis now persists queued jobs to disk (`appendonly yes`,
  `appendfsync everysec`) instead of holding them only in RAM — a
  container restart no longer silently drops whatever Horizon hasn't
  picked up yet. Memory limit raised 256M → 384M for the rewrite
  headroom this needs.

## [0.5.0] - 2026-09-25

### Added

- Ops: a Discord alert now fires if the daily pricing sync's dispatch
  command errors outright, or if the newest price snapshot is older
  than expected — the exact silent-stall failure mode from the
  2026-09-24/25 incident below, which went unnoticed for 30 hours
  because nothing was watching for it.

## [0.4.1] - 2026-09-25

### Fixed

- `redis` and `scheduler`'s Docker memory limits (64M each) were too
  tight for the current catalog size — `scheduler` was OOM-killed
  mid-dispatch of the daily pricing sync, and `redis` crash-looped
  under its own memory pressure, stalling that sync silently for
  ~30 hours. Raised to 256M and 128M respectively.
- Horizon's failed-job telemetry was kept for a full week by default;
  a single day's worth of it was enough to outgrow the queue container's
  memory and take the daily pricing sync down with it. Trimmed to 48h.

## [0.4.0] - 2026-09-24

### Added

- Admin: "Manage collection" now groups by card instead of by individual
  variant — one row per Pokémon with its owned variants shown as chips,
  instead of a repeated row per variant/condition combo.
- Admin: editing a card opens one modal listing every variant you own as
  an editable row, with autosave per field and instant add/remove.
- Admin: adding a new card lets you add several variants in one
  submission (e.g. 2 normal + 1 holofoil from one booster) instead of
  repeating the search per variant.

### Fixed

- Admin: a stale `condition` validation rule, two missing variant-selection
  fallbacks, and dead per-item delete code left over from an earlier pass
  at this feature.
- Public gallery: a CSS class collision from the admin rewrite was
  regressing the set-rail chip's spacing and border.
- A card's total collection value could render EUR pricing labeled with a
  `$` sign; now shows the correct currency, or "Mixed currencies" when a
  card's variants don't share one.

## [0.3.1] - 2026-09-23

### Fixed

- Activity: an added card is now priced as the variant that copy actually
  is. A reverse-holofoil card was showing its normal print's price — a
  Pitch Black Tropius read $0.05 where the reverse holo is worth $0.22.
- Activity: the value chart counts each copy at its own variant's price
  instead of pricing every copy as the normal print. One normal plus one
  reverse-holofoil copy charted as two normals, so the chart could end on
  a different figure than the collection total printed right above it.
- Activity: a price movement now follows the variant you own, rather than
  reporting the normal print's trend to someone who only has the reverse
  holo.

## [0.3.0] - 2026-09-23

### Added

- Gallery & card detail charts: hovering (or dragging a finger on touch)
  now shows the exact date and value at the nearest point, with a guide
  line and gridlines for scale — instead of only the start/end values.

## [0.2.0] - 2026-09-19

### Added

- Gallery: the Pokémon type now shows as a color dot next to the card name.
- Theme: a subtle film-grain overlay across the whole site.

### Fixed

- Mobile header no longer overflows the viewport — "Manage collection"
  moved into the mobile nav panel instead of fighting for space on the
  fixed top row.
- Mobile gallery grid columns now render at equal width.
- Manage Collection's table is usable on mobile — rows collapse into
  cards instead of clipping Edit/Delete off-screen.

## [0.1.0] - 2026-09-19

### Added

- CI/CD: automated test suite on every push/PR, and a release-branch deploy
  pipeline to polaris2.
