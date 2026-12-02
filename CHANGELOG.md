# Changelog

All notable changes to **phlix-console-client** are documented here. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

**Entry convention (forward-only).** Published entries below are verbatim history and are never
rewritten. From this point, every new entry opens with a plain-language, user-facing sentence
saying what changed for someone running the client; the step id, finding ids and review detail
(`CON-Sxx [CON-yy]`, Why / What / Also) follow underneath as the engineering record. Heading
text carries the user-visible effect first; ids stay in the bullets or the heading's bracket.

## [Unreleased]

### Changed
- Development dependencies upgraded: PHPUnit 11 to 12 (test suite migrated from docblock annotations to attributes), plus the rest of the Composer tree (guzzle, symfony, sebastian and phpunit components) refreshed; the `sugarcraft/*` dev-master pins are left at their locked refs. GitHub Actions (checkout, setup-php, upload/download-artifact, action-gh-release) bumped to their latest pinned majors. PHPUnit 13 is not adopted because it needs PHP 8.4 and the declared floor is 8.3.
- The locked `sugarcraft/*` dev-master fleet is refreshed to current upstream (sugar-panels, sugar-image, sugar-video, sugar-core and the rest of the chain), so the weekly Dependencies proposal is green again. Screens and modal menus drop the leading cursor-home that sugar-panels now puts on every frame (one `PanelRender` door), the video player opens in the poster grid's exact colour depth (`ansi256`/`truecolor`) now that sugar-image reports those as one `ascii` protocol plus a mode detail, and `docs/terminal-graphics.md` states the new `Mosaic::auto()` precedence.
- Favorites, Watch history, Playlists, Shared with me, Federation shares, Invite links, Recommendations and the admin Watch history, Webhooks, Duplicates and Auth providers screens now show the same animated loading skeleton as the library screens instead of a bare "Loading…" line. Set `NO_MOTION` or `PHLIX_NO_ANIMATION` to keep the skeleton still. (CON-S11 [CON-11, CON-24])
- Press `?` for a keyboard-shortcut reference for the current screen; it is also available as "Keyboard shortcuts" in the command palette. (CON-S16 [CON-17])

### Fixed
- Ctrl/Alt+letter chords no longer trigger screen actions: a modifier chord is no longer treated as the plain letter key. (CON-S2 [CON-3])
- The Space bar now pauses/resumes audio on the Album and Audiobook screens (it was bound to a key the terminal never sends). (CON-S10 [CON-10])
- Poster artwork no longer leaks memory or shows the wrong image: re-searching, refreshing or
  pressing `R` now releases the superseded pictures, and a poster that arrives late for a query
  you already replaced is dropped instead of landing on a new card. (S-screens-16
  [phlix-console-screens-025, 026, 027, 044])

### Removed
- `phlix watch --hub-token` and `--relay-token` no longer work: they now exit 2 with a hint to use
  env `PHLIX_HUB_TOKEN` / `PHLIX_RELAY_TOKEN` or `--hub-token-stdin` / `--relay-token-stdin`.
  Env and stdin carriers are unchanged. (CON-S36 [CON-69])

### Fixed — a captive-portal or proxy page no longer looks like an empty success (CON-S8 [CON-6]) — 2026-11-13

When a network sits between you and the server and answers with a non-JSON page (a captive portal, a proxy error), the client now shows its "could not reach the server" message instead of silently showing empty lists.

- **Why:** `ApiClient::decode()` coerced any unparseable 2xx body to `[]`, so typed endpoints resolved an empty success.
- **What:** a non-empty 2xx body that fails `json_decode` now rejects with a `NetworkError` carrying the curated network sentence.

### Fixed — a damaged sign-in file is reported instead of silently signing you out (CON-S23 [CON-36, CON-41]) — 2026-11-13

If `token.json` exists but cannot be read (empty, not JSON, wrong shape), the client now says so at startup and `phlix doctor` prints a `Token WARN:` line, rather than quietly acting signed out.

- **Why:** the token store swallowed an unhonourable file, and `doctor` exited 0 in total silence.
- **What:** `TokenStore::loadError()` (the `Config::$loadError` idiom) feeds a boot toast and the doctor `Token WARN:` line; the broken file is never rewritten on load. Expiry docblocks (`getForServer()`, `TokenBundle::isExpired()/isValid()`) now state that expired bundles are returned on purpose so the 401 refresh-and-retry can heal them (CON-41).
- **Also (CON-S21 review minor):** the `Theme` `ROLE_COLORS` docblock drops a stale Midnight sentence and `ThemePaletteSoleSourceTest` forbids the lifted Nocturne/Midnight badge colour on Daylight.

### Fixed — redirects can no longer carry your sign-in to another host (CON-S3 [CON-4]) — 2026-11-13

A server redirect to a different origin no longer receives your bearer token, and downloads re-check the trusted server on every redirect hop.

- **What:** `BrowserTransport` follows redirects by hand and keeps `Authorization` only for the exact original origin; `DownloadService` re-runs `ServerAuthority::trusted()` per hop. (CON-S4 also touched `BrowserTransport.php` and its redirect test for a formatting-only fold-in, disclosed in that commit.)

### Fixed — watch-group dialogs, errors and status are fully localized and fit small terminals (CON-S18 [CON-19, CON-28], CON-S38, CON-S1)

The watch-group HUD status ("Not in watch group", "Synced", ...), the load/create/join failure messages and the default group name now use each language's own glossary term instead of English "room", and the SyncPlay dialog no longer wraps or clips mid-word on a ~38-column terminal (long rows end in an ellipsis; error text wraps).

- **What:** new `syncplay.status_*`, `syncplay.ctx_*` and `syncplay.default_group_name` keys in all seven catalogs; `SyncPlayModal` fits every row to the panel width (tests at MIN_WIDTH for every locale, plus the error state in the glossary test).
- **Also:** a synchronous throw while starting a trickplay fetch now settles the request as rejected and clears its in-flight entry instead of leaving it stuck (CON-S38); the SyncPlay pending-event queue drops its oldest entry in O(1) with a test of oldest-dropped order (CON-S1).

### Fixed — switching servers no longer bounces you to the login screen, and long errors no longer overflow (CON-S7, CON-S12, CON-S16, CON-S26)

- Switching servers while a request to the old one was still being refreshed could surface as "session expired" on the new server and send you to login; a failure that settles after a server switch is now a plain, non-auth error (CON-S7).
- Sign-in, register, server, settings, Live TV and log-viewer error lines now share the bounded, danger-coloured error line instead of printing the raw server text (CON-S12).
- The `?` keyboard-shortcuts screen's title and hint are localized in all seven languages (CON-S16).
- The hub relay now ignores late events from a connection it has already replaced (CON-S26).

### Changed — saved-server URLs are now normalised consistently and hostless addresses are refused (CON-S4 [CON-5, CON-26, CON-27, CON-67]) — 2026-11-12

Server and hub addresses you type are now cleaned up the same way everywhere, and an address with no host is rejected instead of being saved.

- **What:** Config URL normalisation is idempotent and refuses hostless URLs (also for `--hub` and the setup wizard gate), with regression tests; no change to valid addresses.

### Changed — `phlix version` and `doctor` now print the build's commit (CON-S34 [CON-58, CON-59]) — 2026-11-12

`phlix version` prints `phlix 1.0.0 (commit <sha>)` and `doctor` gains a `phlix commit:` line, so a
PHAR can be traced to the exact commit it was built from (`dev` when run from source).

- **What:** box.json's `git-commit-placeholder` bakes the compiled commit over `PHLIX_COMMIT` in
  bin/phlix; constant within a run, so the build-twice sha256 gate is unaffected. The third version
  string (`metadata.version` in box.json) is deleted, leaving `PHLIX_VERSION` as the only one, which
  the existing tag-vs-version release gate already covers.

### Changed — the changelog now declares its heading convention (CON-S32 [CON-53]) — 2026-11-12

Changelog entries from here on lead with what changed for the user; the intro records the rule.
Earlier entries keep their historical engineering-style headings untouched.

- **Also:** the four open reviewer minors from CON-S18, S21 and S24 (stale anaphora examples,
  Daylight `#5fafff` forbidden hex, Midnight badge comment, `tempnam` base-file leak) were already
  landed at the dispatch tip; verified in place, no further edit needed.

### Fixed — CON-S21 [CON-23] Nocturne's recommendation badge clears AA on dark terminals (disclosed golden move) — 2026-11-12

- **Why:** Nocturne is the default theme, so it is what most dark terminals render, yet its
  "Because You Watched" badge kept the historical `#0066cc`: 3.77:1 on `#000000` and 2.99:1 on
  `#1e1e1e`, under the WCAG AA 4.5:1 body-text floor. Midnight already lifted that same badge for
  exactly this reason; the default theme had not.
- **What:** the Nocturne `ROLE_BADGE` hex is now `#5fafff` (Midnight's lift: 9.06:1 on `#000000`,
  7.19:1 on `#1e1e1e`). This is a **disclosed golden move** against the M48 zero-golden law: the
  Nocturne badge emission rotates `38;2;0;102;204` → `38;2;95;175;255` in
  `ThemePaletteSoleSourceTest` (badge byte-golden + RecommendationCard card golden), with the bold-
  before-colour shape unchanged and every other Nocturne byte identical. New `Theme::widgetHex()`
  exposes the raw role token, and `ThemeMutedContrastTest` re-measures the badge of both dark
  themes against the dark backdrops (≥ 4.5:1 on `#000000`, `#1e1e1e`, `#1e1e2e`, `#11111b`), plus a
  negative control proving the pre-lift hex fails. The manual's theme paragraph follows.
- **Also (CON-S18 review minor):** the `LocaleCatalogsTest` anaphoric-shortening example list drops
  ja `not_in_group` / de `join_failed` (both fixed to the full term in CON-S18) and cites de
  `same_host` 'Gruppenhost' alongside fr `not_host`.

### Fixed — CON-S18 [CON-19, CON-28] one canonical group noun per language: the SyncPlay modal and the syncplay.* catalog agree — 2026-11-12

- **Why:** the SyncPlay modal called the thing a "room" (`Public Rooms:`, `+ Create new room`,
  `Create Room`, `Joining room…`, hardcoded English in every locale) while every `syncplay.*` catalog
  line the same flow surfaces calls it a "watch group" (and each locale its own glossary term). Two
  catalog lines had also drifted to the bare noun where English names the watch group in full: de
  `join_failed` / `leave_failed` ("Gruppe") and ja `not_in_group` ("グループ").
- **What:** the four noun-bearing modal lines route through new `syncplay.modal_public_groups` /
  `modal_create_new` / `modal_create_title` / `modal_joining` keys in all seven catalogs, each using
  that catalog's established term (en "watch group", de "synchronisierte Gruppe", fr "groupe
  synchronisé", es "grupo de visionado", it "gruppo di visione", pt-br "grupo de exibição", ja
  "ウォッチグループ"); the de/ja drift lines now carry the full term. `LocaleCatalogsTest` enforces
  the glossary across every `syncplay.*` key whose English says "watch group" (and that no en
  `syncplay.*` line says "room"); `SyncPlayModalGlossaryTest` renders the list / create / joining
  states in every locale and pins the term present and "room" absent. The owner IA ruling (room vs
  watch group) is still open — this pins the current en.php term; flip catalogs and pins together
  when it lands.
- **Also (CON-S15 review minor):** `phlix help` now says `run` needs "a TTY and a full-screen TERM",
  matching both refusals; the `BinPhlixTest` help-text pin follows.

### Fixed — CON-S15 [CON-16] `phlix run` refuses a basic TERM on a real terminal instead of painting escape garbage — 2026-11-12

- **Why:** the TTY guards only asked "is stdin/stdout a terminal?". Under `TERM=dumb` (Emacs
  `M-x shell`, line-mode terminals), `unknown`, or an unset/empty `TERM`, both guards passed and the
  full-window renderer streamed cursor-positioning / alternate-screen sequences into a terminal that
  cannot interpret them. `Theme::colorSuppressed()` dropped the colour, and the manual claimed that
  made a line-mode terminal "see the same text and structure" — it did not; only the SGR went away.
- **What:** `Theme::basicTerminal()` is now the one basic-TERM predicate (`colorSuppressed()`
  delegates to it), and `bin/phlix run` refuses on it after both TTY guards: exit 2,
  `Error: phlix run needs a full-screen terminal (TERM=dumb)` (or `TERM is not set` / `TERM is empty`),
  the fix (`TERM=xterm-256color phlix run`), and the existing `headless check? use: phlix run
  --selftest` idiom. `--selftest` stays ahead of the refusal; `NO_COLOR` never refuses. New
  `BinPhlixTest` boot matrix runs on a real pty (dumb / unknown / empty / unset refuse with nothing
  painted; capable TERM + `NO_COLOR` passes; `--selftest` under `TERM=dumb` still runs) plus a
  structural ordering pin. Manual "Accessibility and basic terminals" row and the colour-only
  paragraph corrected, a "needs a full-screen terminal" troubleshooting entry added, README feature
  note rotated.
- **Also (CON-S13 review minor):** `RuntimeRequirementsDocsTest`'s README message now says "composer
  enforcement (lock + root require)" — the census reads root `composer.json` too.

### Fixed — CON-S13 [CON-14] pcntl truth: one requirement story across composer, docs and guards — 2026-11-12

- **Why:** `composer.json` hard-requires `ext-pcntl` (a source install without it fails at the
  platform check), yet README "## Requirements", both PHAR lists and the manual's Ctrl-Z row all
  called pcntl **optional**. The docs guard could not see the contradiction: its extension census
  read only `composer.lock` package requires, never the root require block, so the root `ext-pcntl`
  was invisible (red-first: extending the census to root `composer.json` against the old pin failed
  with `+ 'pcntl'`).
- **What:** owner-visible choice — keep the hard require and say so: every requirements site (README
  source + PHAR lists, `docs/clients/console.md` PHAR list, both `build.yml` release-note bodies) now
  names `ext-pcntl` and carries the exact qualifier "`ext-pcntl` is composer-enforced (soft only in
  PHAR)"; `posix` stays genuinely optional. No guard was widened. `RuntimeRequirementsDocsTest`'s
  census (`COMPOSER_ENFORCED_EXTENSIONS`, now six) reads lock + root requires; new pins require the
  qualifier at all five sites, forbid any sentence calling pcntl optional, keep posix lines saying
  optional, and pin every pcntl call in `src/` + `bin/` behind a `function_exists()` guard (the code
  truth behind "soft only in PHAR"). `ComposerHygieneTest` messages and the `App::armExitSignals()`
  guard comment rotate with the prose.
- **Also (CON-S9 review minor):** `DownloadService`'s two early-reject legs (declared size over the
  cap; tmp `fopen` failure) now close the response body instead of leaving it streaming.

### Changed — stable-PHAR [off-kit v2] the phar build is now reproducible: box's random stub alias is pinned via a `box.json` `alias`, both build paths gained an x2-compile sha256 assert, and `scripts/build-phar.sh` no longer passes a flag Box 4 does not have — 2026-11-11

- **Why:** the estate reel item 'stable-PHAR' named server `bin/phar*`/`phar-dev.yml` tooling, but a full
  server census found no phar build tooling there at all — the estate's only phar product is this repo's
  `build/phlix.phar` (the release channel), so the work landed here (cross-repo re-anchor, disclosed).
  Measured on base `f7a7e1f2` with a stable source fingerprint: two consecutive compiles differed —
  sha256 `a900277e…986060` vs `c59b09d6…5641dc`, 112 bytes in five runs, identical sizes. Four runs were
  Box 4.7.1's random `box-auto-generated-alias-<hex>.phar` stub alias embedded in `Phar::mapPhar(...)`
  and the `phar://` self-references; the final 64-byte run was just the phar signature over that drift.
  Entry mtimes and ordering were already normalized by Box (all epoch) — mtime was not the class.
  Separately, `scripts/build-phar.sh` invoked `box compile --no-progress`, a flag that does not exist in
  Box ^4.7, so the local build path was broken as written.
- **What:** `"alias": "phlix.phar"` in `box.json` — a deterministic, alias-rule-valid name; the
  `PharTest` version/help/locale-catalog legs and the release tag-vs-version check are untouched.
  The bogus flag is gone and the script now recompiles after its `--version` verification, aborting
  (`phar build is not reproducible`, exit 1) on any sha256 mismatch. The CI phar job gained an
  'Assert reproducible phar build' step (`build.yml:55-71`): second compile, BEFORE/AFTER sha256
  compare, `exit 1` on difference — the workflow carries zero `continue-on-error`. New
  `tests/BuildReproducibilityGuardTest.php` pins all three (alias present and shaped, CI-step teeth,
  script teeth). `docs/steps/ci-baseline-C9.md` coordinates rotated (+18 below the inserted step) to
  keep the doc-currency contract's live-line pins green. Post-fix measured: two compiles sha256
  `fafab6a56c285d9a8a0cee92c55350ffb782b57b8d1a46a17d5319bbac3df958` both, `cmp` byte-identical;
  `--version` exits 0 and an unknown command exits 2 exactly as before.

### Changed — CP-023 [w35/L2] device-class token-custody truth lines: the file-backed bearer store and the client docs now say the custody shape is by design, not a deferred step — 2026-11-10

- **Why:** the estate cookie-auth design (`COOKIE-DESIGN.md`) settled the permanent split —
  same-origin browser clients ride session cookies, device-class clients (the console among
  them) ride bearer custody forever. Its §4.6 assigned this repo final landing debt: the docs
  described the custody faithfully (`token.json`, the `Authorization` header, the two-entry
  bearer subprotocol) but never stated the shape is by design, leaving it readable as a
  stopgap. It is not: a headless terminal client has no cookie jar.
- **What:** a custody-class paragraph in the `TokenStore` class docblock and a custody
  paragraph under the config-file table in `docs/clients/console.md`, both naming the law
  (COOKIE-DESIGN §2.1/§4.6, owner ruling D6c, 2026-11-05). Zero behavior change; the token
  filename and every existing custody law are untouched.

### Added — LW-090-b [w21/L2] console error-code registry gate: the SyncPlay wire-code map is now byte-anchored to the shipped contracts registry — the cascade trio's unpinned half — 2026-11-09

- **The missing pin.** The route-manifest half of the contracts trio has been gated since S405
  (`ServerRouteManifestGateTest`, md5 pin `90b79e35…`), but the console never vendored the error-code
  registry: `SyncPlayErrors::CODE_KEYS` carried 20 wire codes (8 dotted `syncplay.*` + 12 SCREAMING
  carriers) with no live pin to `@phlix/contracts` `dist/error-codes.json` — a registry move or a
  dropped mapping would silently rot `localize()`. Verified at this wave: the shipped route-manifest
  fixture is byte-identical to the v0.5.7 artifact (zero re-vendor owed; the v0.5.7 release itself
  holds the trio byte-identical).
- **The gate.** New `tests/fixtures/contracts-error-codes.json` — byte-for-byte copy of the registry at
  tag v0.5.7 (md5 `5d1783a71a3c4e128b2021327cad3717`, 205 codes) — and `tests/Unit/Api/
  ContractsErrorCodesGateTest.php`, five laws: fixture md5/integrity, set-equality of the registry
  `syncplay.*` family with the console's dotted codes, containment of the SCREAMING carriers inside the
  registry, behavioral `localize()` resolution of every mapped code (no prose fallback, no empty, no raw
  `phlix.*` key render), and a planted-probe non-vacuity control. Each law was convicted red-first in a
  clean clone at parent `b24addcf`: fixture byte-drift → integrity alone; dropped dotted row → equality
  alone; bogus catalog key → behavior alone; registry-side added code → integrity + equality; invented
  carrier → containment alone. README Test section now names both vendored fixtures.
- **Measured figures.** Full suite parent 3720 tests / 25023 assertions / 16 skipped (exit 0) → tip
  3725 / 25035 / 16: exactly **+5 tests / +12 assertions**, all from the new gate. PHPStan both configs
  `[OK]`; PHPCS bare PSR-12 and the repo tests config rc=0 on the new file. No locale files touched.

### Fixed — w13/L8 round-6 review cure (four minors, one law, four states deeper): stale-cursor favorites render, cycling off re-raises the shelves, and both hint rows publish per-key truth — 2026-11-09

- **[review w13L8 round-5, minors 1-4]** Four residuals of the same hint-honesty family, cured together and
  convicted red-first at parent 4a60f8ca — five executed failures in `BrowseScreenZeroCardFavoritesTest`
  (T1 "3 is identical to 0"; T2 "null is not an instance of Closure"; T3/T4 publishing dead ↑↓ rows; T5's
  audit leg `[↑↓ rails, u up-next, [ ] page]`). (1) The populated-favorites raise never clamped: 'a' to the
  Favorites rail over a six-shelf account kept the stale screen cursor, so `array_slice(['favorites'],
  $scroll)` rendered NO box plus five dead keys — the round-5 register's "self-clamps on read" was
  empirically false, now proven by a permanent test. Cure: new single-source `clampedToRails()` (cursor and
  scroll into `orderedRailIds()`) applied on both favorites branches, and `onLibraries`' reload clamp now
  routes through the same helper (unified, same result). (2) Law B lied on the cycle-OFF leg: 'a'
  Favorites→All cleared the rails, so an account WITH libraries landed "No libraries yet." — a sentence
  about shelves the user has. Cure: cycle-off re-queries exactly the two legs the Favorites step hid
  (`fetchContinueWatching` + `fetchLibraries`, batched) when `accountHasLibraries()` holds — measured
  request law 3 (favorites, continue, libraries; the per-library media batch is dropped, the file idiom) —
  while zero-lib keeps the null-cmd honest landing (CU-049 law, BrowseScreenTest pins untouched). (3) In
  the round-5 cure state Tab published two dead sidebar keys: ↑↓ over a single-entry sidebar (down()
  returns $this) and ⏎ whose stale entry `railById()` can no longer resolve (the R-refresh window shares
  that arm). (4) The populated single-rail favorites hint published four keys a single rail cannot serve
  (↑↓ rails — moveRail clamps at count 1; u — no up-next in the set; [ ] — not most-watched; and ←→/half
  of the item pair per-count). Cure for both: `sidebarHint()` and `railsHint()` now compose from
  per-segment predicates — ↑↓ library iff ≥2 entries, ⏎ open iff every entry opens (new
  `sidebarEntriesOpenable()`), ↑↓ rails iff ≥2 rails, ←→ items iff ≥2 focused cards, ⏎/s iff a focused card
  exists, u iff up-next sits elsewhere in the ordered set, [ ] only on most-watched; Tab/a/R/q always. The
  all-live paths return the ORIGINAL literals byte-identically (`SIDEBAR_HINT` const and the full rails row
  stay the body's first return — both doc gates parse them from source). `anyRailHasCards()` retired with
  its sole consumer: the round-5 whole-row trim IS the composition's zero-card case (the trimmed row is
  byte-identical, R5 tests green unmoved). WidthManagedBodyTest :197 rotated '↑↓  rails' → 'Tab  menu'
  (measured-red 1/12 pre-rotation, disclosed): the wide one-shelf/two-card fixture's ↑↓ was dead while
  advertised — trimmed truthfully now. The R-refresh arm's fetch set stays untouched by design: its
  zero-lib libraries-leg self-heal is pinned at 4 requests by `testRefreshKeyReachesTheFetchFromTheEmptyState`,
  and its transient copy window is the reviewer's own pre-existing C1b class — disclosed, not expanded.
  Five new tests (11 in file, 77 assertions). Suite 3715/24976 (parent, executed) → 3720/25023 (post,
  executed): +5 tests / +47 assertions exact, deprecations (15) and skips (16) unmoved; BrowseScreenTest
  69/69 and the doc-gate pair 10/10 green unmoved. phpstan prod+tests [OK]; phpcs src-config 0E/15W (the
  parent warning set, parity held), tests config and bare PSR-12 on both changed tests 0E/0W; zero lang
  files touched (i18n pair N/A). Register: .reviews/2026-11-09/FIX-console-w13L8-round6.md.

### Refactored — CU-042 [review console__srphp #4]: the 11 derived-App copy sites route through one copyWith seam — 2026-11-09

- `src/App.php` carried thirteen hand-spelled `new self(...)` constructions of its
  nineteen-positional constructor: two boot creations (kept — they are not copies, they
  already mix named args) and eleven copy sites. Review #4's hazard — two same-typed
  neighbors (`toastTicking`/`metricsVisible` bools, `shimmerPhase` int) swapping with the
  type checker happy — was real, and this lane's own mutation probe proved the suite does
  not catch every such swap (M2 below).
- The eleven copy bodies now call one `private copyWith(array $overrides = [])`: forward
  all nineteen constructor values from `$this` (`copyDefaults()`, with a phpstan shape so
  the named-argument spread stays fully typed under level 9), apply named overrides.
  `bootCmd` sits null in the forwarded set because every copy site but `resized()`
  discarded the one-shot boot command — the discard law is now stated once, and the
  pre-init WindowSizeMsg exception re-supplies `$this->bootCmd` as an explicit override.
  Unknown override keys throw `InvalidArgumentException` naming the key. The runtime-only
  `exitSignalProgram` was never in any copy site's argument list and stays out of the
  seam: copies start with it unset, byte-for-byte as before.
- Behavior identity is proven by a property-forwarding fixture (14 snapshots x the full
  property table, SAME/NEW identity tags relative to each site's source), run against the
  pre- and post-refactor code in separate processes: zero diff. New pin
  `AppTest::testCopyWithRejectsAnUnknownOverrideKey` (AppTest 210/809 -> 211/811).
  Mutations: M1 strip the unknown-key guard -> exactly that test reddens; M2 forward
  `metricsVisible` into `toastTicking` -> the fixture diffs while the full AppTest suite
  PASSES (the review's swap hazard, measured live); M3 drop `resized()`'s bootCmd
  override -> fixture diffs AND
  `testBootCmdSurvivesTheStartupResizeAndStillRestores` reddens; M4 drop `replace()`'s
  `nowPlaying => null` -> three session-expiry cohort tests redden. All reverted;
  phpstan both configs and phpcs (both configs + bare PSR-12) clean on the changed files.

### Refactored — CU-046 [review console__srphp #8]: Lang::t() registration cost measured, documented, and pinned — 2026-11-09

- The review read the per-call `T::register()` inside `Lang::t()` as a render-hot-path
  re-registration. Measured against the vendored translator it is not: `register()` is a
  `str_contains` throw-guard and one `??=` write into a static array — O(1), zero I/O.
  The per-call form is also the documented recovery contract, because `T::reset()` (which
  this repo's suite `setUp` calls) clears the namespace table together with the cache and
  locale; a register-once-at-boot memo would strand every lookup after a reset on an empty
  table and render raw keys estate-wide. The "hoist it to boot" premise is therefore
  REFUTED on record and the arm stays.
- What was fixed: `Lang::t()` carried two stacked docblocks, the upper one orphaned off
  the function by the lower — collapsed to the full one, and the one-line "idempotent so
  safe" comment replaced with the measured truth above. `TranslatorTest` gains
  `testRegistrationSurvivesAResetOfTheTranslatorState`: translate, `T::reset()`, translate
  again — still translated. A planted bool-memo at the register arm reddens the suite
  (measured: 8 failures across the post-reset cohort), so the contract is mutation-toothed.
  No behavior changed; `TranslatorTest` moves 10 → 11 tests (37 assertions). `src/App.php`
  was NOT touched — the card's boot-registration idea was rejected with evidence, not
  silently implemented.

### Fixed — CU-021 [review console__enduser #3, console__uxdesign #9, console__tui-arch #5]: Stats is gated to admins and renders like every other screen — 2026-11-09

- The palette offered **Stats** to every signed-in user although its data comes from
  `/api/v1/admin/stats/*` through `AdminClient` — a member's tap was guaranteed failure
  theater. `palette.stats` moved into the `is_admin` block beside **Admin** (same gate,
  same no-gate-on-the-handler posture: a directly dispatched `OpenStatsMsg` still opens,
  and a mid-session demotion now lands honestly: a 403 renders "Server statistics need an
  admin account." in the frame). The handler docblock that claimed the screen "reuses the
  App's LibrariesStore" was fiction (it always used the admin API) — rewritten truthfully.
- `StatsScreen` retired its chrome-less raw-string render: it now goes through the shared
  `Chrome::frame` (`Breadcrumbed` + `Themed` + `ResizesTo`, window geometry honored via
  `WindowSizeMsg` instead of the hardcoded 80×24), the bound keys are advertised by the
  status hint (`Esc  back      r  refresh`), and storage sizes print through the new
  shared `Ui\Bytes::human` formatter (the admin screens' private-copy algorithm lifted to
  one public source; folding their three copies onto it is a named follow-up). The old
  body also read map keys (`active_sessions`, `used_bytes`) that the list payloads never
  carry — both lines silently printed 0; playback/storage now sum the real rows.
- Failure law rotated from toast-then-forever-Loading to error-in-frame (the
  FederationShares shape): a new `StatsFailedMsg` arms the body with the curated reason +
  "Press r to retry.", and a successful re-fetch clears it. `StatsScreenTest`
  `testNetworkErrorProducesToastError` → `testNetworkErrorRendersTheErrorInFrame`
  (red-first executed against the new screen: the `StatsFailedMsg` convicted the old
  `ShowToastMsg` assertion verbatim). Five new tests: chrome + hint line, humanized
  storage (`12345678901 → 11.5 GiB`, raw digits absent), 403 admin copy,
  `WindowSizeMsg` refit + too-small honesty, error clears on successful retry.
  The file runs 15/49 (was 10/23) green.
- `AppTest`: the exact static-palette label list (17, `Stats` in the head) rotated to the
  16-label member list — the gate's behavior change convicted it red first, verbatim —
  and the `Stats`-present test was replaced by the Admin-pair shape:
  `testThePaletteOffersStatsOnlyToAnAdminUser` (order pin: `Stats` sits directly before
  `Admin`) + `testThePaletteHidesStatsFromANonAdminUser`. The direct-`OpenStatsMsg` push
  test is unchanged and stays green (handler intentionally ungated, mirroring `openAdmin`).
- `ScreenConcernSingleSourceTest`: `withCrumbs` family re-pinned 48→**49** from the
  measured red ("pinned 48, seen 49", same commit) — the new screen's copy is
  byte-identical to the family by design; the crumbs concern-trait extraction remains the
  named follow-up the FederationShares landing recorded.
- Docs moved with the behavior: the manual's Command-palette row now reads "Stats and
  Admin when signed in as an admin", its Stats row describes the gate + chrome + retry
  body (the `CollectionsClaimsDocsTest` verbatim pin rotated against the red "row moved"
  conviction), and the README's four palette mentions qualify Stats as the admin surface
  it is. `phpstan` prod (changed files) + `phpstan-tests` [OK]; `phpcs` src: 3 new/clean
  files zero findings, `App.php` warnings 18 = 18 unchanged; tests config 0E on all four
  changed test files.

### Fixed — CU-013 [review console__copywriter #6-#9, console__writer #12]: locale hint format drift — 2026-11-09

- `recommendations.hint` rendered the same logical string in two conventions: the en reference
  (space-format, lowercase `q`/`x`) versus all six non-en catalogs in a colon form with capitalized
  glyphs (`Q: Zurück  ↑↓: …`). The glyph case is cosmetic (the bindings accept `q||Q` / `x||X`), but the
  format split contradicted the en.php doctrine comment ("spaces separate tokens, the key glyph stays
  untranslated, only the word moves"). All six catalogs now carry the house space format with each file's
  own sibling `detail.*` word forms, lowercase bound glyphs, two intra-token spaces, six inter-token spaces.
- `detail.actions_hint` joined its two tokens with 2/3/4/8 spaces per locale while every sibling multi-key
  hint uses the house 6 (en itself deviated at 8); normalized in all seven catalogs.
- The ja catalog mixed ASCII `: ` fragments with the full-width `：` the `監督：` precedent established;
  `detail.rating_save_failed` and the four `filter.*_label` prefixes now end in full-width colons (trailing
  space dropped with the ASCII colon, matching the precedent's concatenation shape). The ASCII colon in
  `browse.no_libraries_admin` deliberately stays: there the character IS a key glyph, not punctuation, and
  the hint-honesty rails pin it.
- Format law made permanent in `LocaleCatalogsTest` (three new tests, 117-key parity / placeholder /
  leading-whitespace gates unchanged): recommendations hints parse to four six-space-joined glyph tokens
  with no colons, actions hint to exactly two tokens at the house gap, ja fragments end full-width.
  Red-first executed at the parent catalogs (colon/gap/ASCII convictions verbatim in the lane register);
  after the edits the i18n file cluster runs 131 tests / 5844 assertions green (+3T/+73A over the 128/5771
  parent cluster), `scripts/check-i18n-catalogs.php` + `scripts/check-i18n-hardcoded.php` both rc=0,
  `TranslatorTest`'s verbatim en `recommendations.hint` pin untouched (en only moved `detail.actions_hint`),
  `BrowseScreenZeroCardFavoritesTest` six-token law green.

### Fixed — w13/L8 round-5 review cure (MAJOR-R4-1): the libraries account's empty favorites stops saying "No libraries yet." — 2026-11-09

- **[review w13L8 round-4, MAJOR-R4-1]** Round-4's `onFavorites([] → [$this, null]` mirror satisfied its
  own law (the empty arm's published R/q are live) but broke the OTHER half of CU-049 honesty: an account
  that HAS libraries and zero favorites fell into the same arm, which renders "No libraries yet." — a
  sentence about the user's own shelves that is simply false — and hid the sidebar the parent's card-less
  box carried visibly (reviewer-executed tip-vs-parent contrast: parent ed4423b6 showed the "♥ Favorites"
  box + "Movies" entry; a NEW R4 regression, not pre-existing). Cure: two honest landings, one per
  emptiness cause. `onFavorites` now checks `accountHasLibraries()` (the `libraryTypes` signal, written
  only from the server's accepted libraries): zero libraries keeps round 4's null landing into the
  truthfully-named empty arm; libraries-present raises the favorites rail (cursor/scroll clamped) so the
  box names its own state. The reintroduced state's Law A duty is met by a `railsHint()` zero-cards trim
  mirroring the ratified sidebarHint() empty-sidebar pair: over a fully card-less rail set the hint
  publishes only Tab / a / R / q (each verified to change the delivered state over zero cards) and drops
  the six keys that need a card or a second rail. Shape (i) chosen over a dedicated empty-favorites arm
  (shape (ii)) because the latter costs a new 7-locale catalog key + parity gates while still hiding the
  sidebar. Tests (same file): shared `advertisedDeadTokens()` audit; zero-libraries law KEPT green as
  permanent law; two new tests red-first at parent 7f47494c (copy-lie contrast 6T/23A/1F — the failure IS
  the "does not contain No libraries yet." conviction; hint-lie test green at parent by construction);
  mutations: strip the trim → exactly 1 failure convicting all six tokens verbatim, revert the branch to
  round 4's unconditional null → exactly 1 failure on the copy law. Suite 3702/24858 (parent, executed)
  → 3704/24871 (post, executed): +2 tests / +13 assertions exact. phpstan prod+tests [OK]; phpcs src
  0E/15W unchanged, tests config + bare PSR-12 on the changed file 0E/0W; i18n gate pair rc=0 (zero lang
  files touched). Register: .reviews/2026-11-09/FIX-console-w13L8-round5.md.

### Fixed — w13/L8 round-4 review cure (CU-049 dead-key class, deepest leg): the zero-card favorites state no longer advertises six keys it can never serve — 2026-11-09

- **[review console chain ed4423b MAJOR-1 / CU-049 round-4]** Round-3's cure stopped one card deeper
  than its own law: `onFavorites()` kept raising `new Rail('♥ Favorites', [])` over an EMPTY favorites
  answer while all three sibling handlers null out on empty (onContinueWatching / onMostWatched /
  onNextUp — in-file doctrine "Empty: render nothing (not an empty box)"). The card-less rail made
  `railIds()===["favorites"]` bypass CU-049's honest empty arm: focus defaulted to RAILS, `railsFit()`
  held, and `railsHint()` published ↑↓ rails / ←→ items / ⏎ open / s shuffle / u up-next / [ ] page
  over cards that do not exist. Reviewer-executed probe (cols 120 rows 40, "same shape holds @168"):
  Enter / Right / s / u / [ / ] each returned a null cmd with a byte-identical view — 6/6 inert, the
  exact class 575b338's own commit words forbid ("a hint that lies about a key is worse than no
  hint"). Provenance: the empty-rail arm is byte-identical at aa770830 — a cure-COVERAGE gap, not a
  chain regression (every R3 fixture carried ≥1 favorite; zero-item favorites was untested). Cure:
  `onFavorites` mirrors the sibling doctrine (`$items === [] → [$this, null]`), so the state falls
  into the honest empty arm, whose published keys (R/q) are live by the round-2/round-3 pre-routing
  folds — a shape the estate already ratified when cycling OFF a populated Favorites rail lands the
  same arm. New tests/Screen/BrowseScreenZeroCardFavoritesTest.php (4 tests, 17 assertions, offline
  FakeTransport harness over the REAL 'a'-cycle key path): shape-agnostic hint-lie law — every token
  the published view advertises among the probe's six must be served (null-cmd ∧ byte-identical view
  convicts; all six convicted verbatim at parent ed4423b), the sibling-doctrine mirror
  (`BrowseFavoritesLoadedMsg([])` → no rail, mirroring testEmptyMostWatchedAddsNoRail), the honest-
  empty-arm landing pin, and a populated-rail preservation pin (green at parent — the cure must not
  cost the real Favorites path). Suite 3698/24841 (parent, executed) → 3702/24858 (post, executed):
  +4 tests / +17 assertions, exactly the new file, deprecations (15) and skips (16) unmoved. phpstan
  prod L9 + tests L2 [OK]; phpcs src-config 0 errors (15 long-line warnings = the parent set,
  bijective through the +9-line shift), tests-config + bare PSR12 on the new file 0/0.

### Fixed — w14/L2 completion (CU-009 docs-pin adjudication): the two doc gates the palette i18n left behind now read the shipped label-key law — 2026-11-09

- **[CU-009 follow-up]** The palette i18n rotated all 23 labels to `Lang::t('palette.<name>')`
  keys whose en-catalog values are byte-identical to the words the docs already promise — no
  user-visible label moved — but two docs guards still parsed the PRE-change code shape and landed
  red standalone (executed at 3826760, pristine probe): `ReadmeFeatureIntroDocsTest` collected raw
  label literals and post-rotation scooped the 23 translation keys plus the go_to params array's
  `'name'` as labels (24 false absences against an intro that already names every shipped label),
  and `CollectionsClaimsDocsTest` matched the raw `metricsVisible ? 'Hide metrics' : 'Show
  metrics'` literal for the Stats row. Adjudication: the stale side is the PINS, not the docs. The
  README-intro walk now follows the same label-key law its sibling census adopted in the palette
  commit — reading each `Lang::t` call site's key and resolving it through `resources/lang/en.php`
  (go_to placeholder stripped exactly as the Screens-table check strips it) — while a raw literal
  at the label boundary stays collected verbatim, so a planted untranslated label convicts in BOTH
  docs surfaces (mutation M1). The Stats-row pin matches the shipped ternary over the keys (M3) AND
  pins the en-catalog values behind them (M4), so a relabel reddens with the row text instead of
  silently stranding it — and relabelling any palette key reddens the intro guard (M2), a check the
  raw-literal era could not express. Docs/README prose untouched; enforcement shapes preserved.

### Fixed — w13/L8 round-3 review cure (CU-049 dead-key class, one state deeper): the sidebar hint's "H history"/"P playlists" are live from every state that publishes them, and the empty sidebar no longer advertises library movement it cannot serve — 2026-11-09

- **[review w13 L8 DD major / CU-049 round-3]** Round-2's 'a' hoist let the watch-filter cycle lift
  the favorites rail on a zero-library account; with that rail up the FULL sidebar hint row renders —
  above `handleSidebarKey`'s empty-sidebar guard, which silenced "H history" and "P playlists" into
  dead keys (with "↑↓ library"/"⏎ open" advertising movement nothing can serve): the no-dead-keys law
  re-violated through the cure's own new path. The two user-scoped arms — history and playlists ride
  the user, not the shelves — are hoisted PRE-ROUTING in `handleKey`, the exact shape of the 'R'
  cure; the library-specific arms stay behind the guard, and a single-sourced `sidebarHint()` now
  trims the '↑↓ library ⏎ open' pair whenever the sidebar holds nothing (the M-CONSOLE-71 'Tab rails'
  precedent, folded into the helper so both hint sites render the same honest row). New tests: 2
  convictions executed red at the parent (hint-visible/press-inert, advertised-dead-keys) plus the
  full hint↔key matrix over BOTH rails states (favorites-over-no-libraries × populated) and BOTH
  focus zones — 3 preservation pins green at parent, the law the cure must not cost a real key.
  Mutation-killed: un-hoisting convicts both liveness pins, dropping the trim convicts the honesty
  pin, an unconditional trim convicts the populated matrix. File 69 tests; suite +5 tests/+31
  assertions measured.

### Changed — w14/L2 i18n cure (CU-009): the command palette speaks every shipped locale — 23 raw English labels now route through `Lang::t()` with catalog keys across all 7 locales — 2026-11-09

- **[review console__copywriter / CU-009]** `App::staticActions()` built every palette entry
  with hardcoded English (`'Home'`, `'Favorites'`, `'Sign Out'`, …), so a German or Japanese
  session still summoned an English command palette. All 23 arms — including both metrics
  ternaries, the play/pause/stop trio and the `Go to {name}` library jumps — now resolve
  `palette.*` keys present in every catalog (en de es fr it ja pt-br, inserted at one shared
  position; `scripts/check-i18n-catalogs.php` passes at 117 keys with placeholders in sync).
  `ScreenInventoryDocsTest` was rotated from a raw-label census to a label-KEY census: every
  palette arm must be a `Lang::t('palette.*')` call whose key sits in the pinned 23-key set
  AND whose English value is documented in the manual's Command palette row (a planted raw
  label reddens the census — measured). Two i18n-gate adjudications rode the cure: the fr
  English-identity whitelist gained the loanword pair `palette.collections`/`palette.photos`,
  and the host/guest semantic net now skips keys whose English says "Invite" (French renders
  invite/invité with one stem; the net targets role mistranslations, not the invite-links
  feature). `src/App.php` deliberately stays off `scripts/check-i18n-hardcoded.php`'s pinned
  file list — it still carries 24 pre-existing non-palette prose strings outside this item's
  scope (measured via scanner probe); the palette arms' translation law is enforced by the
  key census instead, which convicts structurally.

### Fixed — w14/L2 security cure (CU-055): the poster fetch's SSRF allow-list is now owed only to the configured server's authority — every other host runs the vendor deny-list unmodified, per hop — 2026-11-09

- **[review console__secaudit m3 / CU-055]** `PosterLoader::allowedHosts()` allow-listed each
  URL's OWN host unconditionally — sugar-image's private/loopback/metadata deny-list was dead
  code for every console poster fetch (a wire-named artwork host resolving to 169.254.169.254 or
  an RFC1918 machine was requested without judgement). The bypass is now granted only when
  `ServerAuthority::trusted()` accepts the URL against the live configured server base — the
  same media-authority law the stream/cast sinks honour — read per fetch so a server switch
  re-anchors it; everything else (public CDNs, hostile or stale names) faces the vendor guard
  on the initial URL AND every redirect hop. Fail-closed default: no bound server, no grant.
  Positive control pins self-hosted loopback/LAN artwork still renders. New
  tests/Media/PosterLoaderSsrfTest.php (6 tests; 3 convicted the old shape when its method body
  was re-planted under the new seam); 24 existing test constructions rotated to the seam, all
  attributed from measured reds (parent baseline green).

### Fixed — w13/L8 round-2 review cure (CU-049 dead-key major + CU-037 minors): the empty state's advertised "R  refresh" stopped lying — the refresh arm is focus-independent, the watch-filter cycle stays alive at zero libraries, and the keep-hint scanner reads both quote shapes with its canary now guarding the discovery itself — 2026-11-09

- **[review w13 L8 DD major / CU-049]** The zero-library arm advertised
  "R  refresh" while `handleRailsKey` no-oped every keystroke behind its
  empty-rails guard — a dead key published in exactly the state the guard
  made reachable, with Tab-to-sidebar stranding it a second way. The refresh
  arm now runs in `handleKey` before focus routing (the q/Esc escape it
  shares its hint row with is the precedent): focus-independent,
  cache-invalidating, re-fetching — the empty state recovers live when a
  library appears server-side. Three handler-level tests driving the REAL
  key path (red at the parent commit, per the no-render-level-test law)
  pin both refresh focus paths and the empty→populated transition.
- **[review w13 L8 DD info]** The 'a' watch-filter arm — behind the same
  guard — was hoisted above it in the same fold: zero libraries no longer
  freeze the cycle mid-streak, and the Favorites step (which rides the
  user, not the shelves) stays a live recovery path out of the empty state.
- **[review w13 L8 DD minors / CU-037]** The scan legs read single-quoted
  literals only: a planted double-quoted `->withPlaceholder("blank = host")`
  passed every leg green (reproduced on the parent). Both scanners now
  match either quote shape (opener captured, closer back-referenced), and
  the self-conviction canary runs THE SAME two methods the file walks run —
  previously it duplicated the patterns, pinning the body but not the
  discovery (estate tripwire law, w12 L1 family). Proofs measured:
  narrowing the shared regex back to single-quotes reddens the canary at
  exactly the double-quoted arms it plants, and planted single- AND
  double-quoted violations in a real screen each convict.
- **[record correction]** Two figures in this program's written trail were
  wrong and are corrected here as a new entry, history verbatim: the
  round-1 register's CU-043 red-proof claimed "4 failures" — re-executed,
  the six-`with*` pin is ONE test method that aborts at its first failed
  assertion: `Tests: 1, Assertions: 2, Failures: 1` (class-level run
  measures the same 1F); and the entry above (kept verbatim) said "three
  BrowseScreenTest pins convicted" at the parent — measured: two convict,
  and the third (error-precedence) is green-both-sides BY DESIGN, a
  preserved-behavior guard rather than a conviction.

### Fixed — w13/L8 review fix-forward (CU-037/043/049/053/054): the config copy family stopped silently dropping the boot load-error; the doctor's retired live terminal probe stays retired behind an opt-in; zero-library accounts get an honest empty state instead of an eternal spinner; the blank-field keep hints settled on one sentence law; and the media glyphs stop pushing full-width lines one cell past the margin — 2026-11-09

- **[review console__srphp #5 / CU-043]** The six `Config::with*()` copy
  methods rebuilt `new self(...)` without forwarding the readonly
  `$loadError`, so every write-through copy silently erased the boot
  complaint the `load()` contract promised to keep LOUD. All six now
  forward it; `testWithCopiesPreserveLoadError` pins the round-trip (red
  before the cure, green after).
- **[review console__uxdesign #5 / CU-049]** An account with zero visible
  libraries — a fresh install before an admin adds one, or every
  library request succeeding empty — stared at "Loading your libraries…"
  forever: nothing marked the request *answered*. `BrowseScreen` now
  tracks a `librariesLoaded` flag; when the answer arrives empty the
  screen shows an honest state — "No libraries yet." plus an
  admin-aware line (administrators get the palette path
  `Admin → Libraries`, members get "Ask an administrator to add one.")
  and an `R refresh` hint. Five new `browse.*` catalog keys ship in all
  seven locales; three `BrowseScreenTest` pins convicted the eternal
  spinner and the missing path at the parent commit.
- **[review console__tuispec #1 / CU-053]** `phlix doctor` re-ran the
  live DA1/XTWINOPS terminal probe on every invocation — the very
  mechanism retired from the startup path after it misdetected under
  tmux and buried users under ~90k malformed lines (M17). The doctor
  now reads a pure environment-derived snapshot by default
  (`Capabilities::detectFromEnv()`, mirroring the vendored classifier's
  env table); the live query survives only behind an explicit
  `phlix doctor --probe`, and the report labels which stage ran
  ("Protocol source : environment (no terminal was queried)" vs
  "live DA1/XTWINOPS query"). `CapabilitiesTest` was rewritten around a
  controlled env table (12-case provider) and `BinPhlixTest` pins the
  doctor arms and help line.
- **[review console__writer #13 / CU-037]** Blank-field keep hints had
  drifted across three idioms ("leave blank to keep", "blank = host",
  "New password (blank = unchanged)"). The form fields now share one
  sentence law — "leave blank to keep the current …" (the password
  fields moved from a suffixed title into a placeholder so the title
  reads clean); the `ServersScreen` label field, which *derives* rather
  than keeps, reads "leave blank to use the server URL". The compact
  `blank = x` form is reserved for width-capped table placeholders and
  says so in a comment — none remain. `BlankKeepHintIdiomTest` scans
  the screen sources for the law and carries a tripwire fixture that
  proves the scanner actually convicts the old spellings.
- **[review console__tuispec #2 / CU-054]** The media glyphs ⏸/▶ score
  one cell in the vendored `Width` scorer but emoji-aware terminals
  (kitty/wezterm/foot) charge two, so a line truncated to *exactly*
  `cols` occupied `cols+1` and DECAWM-wrapped one row — sliding pixel
  payloads under the player's absolute chrome. New `Ui\DisplayCells`
  charges the conservative extra cell; `NowPlayingBar` now reserves it
  before doing its layout math (the bar occupies at most `width`
  emoji-aware cells, and exactly that when nothing truncates), and
  `PlayerScreen`'s status and up-next lines truncate through it.
  `DisplayCellsTest` (9), a leading-glyph reservation pin and a
  long-label up-next pin (81 cells vs 80 convicted at the parent)
  cover it; five `NowPlayingBarTest` full-width goldens moved to the
  emoji-aware metric — disclosed re-baselines, the teeth unchanged.
- **No change [review console__uxdesign #8 / CU-052]:** the claim that
  the now-playing bar replaces the hint row (and its documented Esc/q
  safety keys) was measured false on both the reviewer's tree and this
  one — `Chrome::frame()` renders the hint two lines above the bottom
  border, and the bar splices into the border line; the escape keys
  provably survive the composite (pin, probe and file:line evidence in
  the w13/L8 register).

### Fixed — w12/L1 review fix-forward (CU-004/012/019/029/031/032): per-server token isolation made real with server-side revoke at sign-out; the auth-failure sentences joined the locale catalog; the admin screens got their key reference; success toasts, hint-bar spacing and load-failure sentences each settled on one house law — 2026-11-09

- **[review console__secaudit #1 / CU-004]** Token isolation per server was
  dead code: `TokenStore::getForServer()` never had a writer, so switching
  servers shipped the *previous* server's access+refresh bearer to the new
  host, and a rejection then wiped the single stored slot. The bundle now
  lives keyed by the active server UUID end to end: `AuthStore` binds the
  server it rides (re-pointed the instant the base URL moves), persists
  through `onTokenChanged` to that key, honours the legacy single slot
  exactly once as a migration stamped by the validation that proved it, and
  a rejection removes **only** that server's entry. A switch to a server
  with no stored bundle issues zero authenticated requests. Guard tests:
  five in `AuthStoreTest` (including the never-ship-a-foreign-bearer pin and
  the remove-only-that-server pin that killed a missing closure-capture
  defect mid-cure), and the store API gained `clearLegacy()`/typed-bundle
  accessors.
- **[review console__secaudit #2 / CU-004]** Sign-out and server-removal
  were local-only — the server never learned to drop the session. `logout`
  now sends a best-effort revoke before dropping the local bundle:
  `ApiClient::logoutAt()` posts the server's root `/auth/logout` first and
  falls back to the hub's `/api/v1/auth/logout` on 404, answering from the
  removed bundle's bearer (never the live token, never the refresh path);
  failure surfaces as a `Could not sign out on the server…` warning toast
  and the device clears its local state either way. Six pins in the new
  `LogoutRevokeTest`.
- **[review console__copywriter / CU-012]** The register/sign-in failure
  sentences were raw English in `App` match arms and `ApiClient`. Seven
  `auth.*` catalog keys (`register_taken`, `register_pending`,
  `register_disabled`, `register_weak_password`, `register_failed`,
  `signin_failed`, `logout_revoke_failed`) now carry them in all seven
  locales, typographic apostrophes included.
- **[review console__docmaint #5, console__a11y #5 / CU-019]** The manual's
  key reference omitted every admin screen. A new *Administration keys*
  table documents all twenty-three from their handlers' advertised hints —
  including the typed-word confirms (Restart wants `restart`, Plugin
  Updates `update`, Duplicates the survivor's exact name). The stale Live
  TV row is cured: the Guide really answers `g`/`R`/`S` and the other
  sections `s`/`e`/`E`/`x`/`u` per the section hints, with `y`/`n`
  confirms.
- **[review console__writer #3 / CU-029]** Success toasts adopted the
  period-less house law (`User created`, `Settings updated`, `Done`, …);
  error/info sentences keep their terminator. `ToastSentencePunctuationTest`
  re-typed kind-first: success literals must not end in punctuation, other
  toast kinds must.
- **[review console__tuispec / CU-031]** Hint bars settled on one rhythm —
  two spaces between a key and its label, six between pairs — across the
  ten compact deviants (Dlna, Remote Access, Plugins, Parental Controls,
  Live TV, Webhooks, Libraries, Settings, Transcoding, the rating picker);
  narrow terminals still elide words through `Chrome::fitHint()`, which
  never truncates a key.
- **[review console__writer / CU-032]** The load-failure family standardized
  on `Could not load the <thing>.` (nineteen deviant sites across fifteen
  screens — four of them the home rails — and three catalog keys); the uniform
  pagination (`more X`) and detail (`this X`) neighbours are exempt by
  design. A new `LoadFailureSentenceTest` greps the law so drift reddens.

### Fixed — w11/L8 review fix-forward (CU-003/007/008/010/011/014): the just-saved server is the live server (config-install + roster-clobber cure); `/` and `:` reach a focused text input field-first across all ten input-hosting screens; the plugin-update channel key gained a real stable/dev picker (and its dead Escape/Enter arms were cured); the sort field and result counts speak the active locale through catalog keys; the published phar now bundles the locale catalogs — 2026-11-07

- **[review console__srphp #2 / CU-003]** `App::onServerSubmitted()`
  persisted the new config but returned a model carrying the *old* one: the
  next render read a stale `activeServer()`, so the insecure-server banner
  could not fire in the very session that added an http:// server, and the
  follow-up `saveSettings()` derived from the stale instance — saving
  rewrote config.json with the server roster emptied. Every return arm
  (success, failed-save, thrown-save) now installs the saved instance via
  `withConfig($newConfig)`, and the restore command receives it too. Three
  unit pins hold the law: live model equals saved server, the http submit
  keeps the new server live so the banner can fire first-session, and a
  failed save still carries the chosen server on the live model.
- **[review console__a11y #1 / CU-007]** the global `/` (search) and `:`
  (palette) gate asked only whether the top screen *ever* captures
  printables (`CapturesSlash`), never whether a text field is focused — so
  typing into any focused Input on ten screens (settings filter, admin value
  editor — JSON was untypeable because the first `:` popped the palette)
  was hijacked. New `HostsTextInput` marker interface carries a field-aware
  `isEditingText()`; the gate consults the union (`CapturesSlash` or
  focused-input host), lifting the idiom `SettingsScreen` already had
  privately. All ten Input-hosting screens declare the marker; the
  `SettingsScreen` docblock that claimed the capture law "via
  CapturesSlash" — false while its filter field lost every slash — now tells
  the truth. A census test pairs screens that construct an `Input` against
  the marker set, and the App-level `/`+`:` pair pins cover both
  focused/unfocused legs; a standalone behavioral probe re-verified the
  hijack at parent before the cure.
- **[review console__a11y #2 / CU-008]** `AdminPluginUpdateScreen`
  advertised `c  set channel` but re-PUT the channel already loaded —
  channel theater with no picker. `c` now arms an in-place stable/dev
  picker (`s`/`d` pick, `Esc` cancels); the dispatch carries the *chosen*
  value, matching the server's catalog-channel contract (exactly
  `stable`/`dev`). Fold: the same handler's confirm modal compared
  `$msg->string()` against `'Escape'`/`'Enter'` while the KeyType enum's
  values are lowercase — both arms were dead, so after typing the confirm
  word, Enter applied nothing, Escape cancelled nothing, and `q` was capped
  out of the 6-codepoint buffer (deadlocked screen). The arms now use the
  house `KeyType::` idiom, confirm-before-back-nav ordering follows the
  PlaylistsScreen precedent, and the modifier-guard bail line keeps its
  byte shape for the typed-confirm guard pin.
- **[review console__copywriter #2 + #3 / CU-010]** the filter bar rendered
  the raw wire enum (`Sort: date_added`) and localized the order value only
  while null — after one toggle it showed the untranslated `desc` forever
  (`filter.order_desc` sat dead in all seven catalogs). Sort fields and
  order values now resolve through `filter.sort_*` / `filter.order_*`
  catalog keys in every locale.
- **[review console__copywriter #4 / CU-011]** search and library counts
  hand-appended `s` (`1 items`) outside the house plural doctrine — now
  `search.results_*` / `library.items_*` catalog sentences with
  `{count}` placeholders inflect per locale, and the empty states
  (`No results for …`, `No items`) travel with them.
- **[review console__devops #1 + console__ipd #1 / CU-014]** `box.json`
  bundled only `vendor/` and `src/`: inside the published phar
  `Lang::DIR` resolved to a `resources/lang` path that was never packaged,
  the loader returned an empty catalog, and *every* `Lang::t()` string in
  the shipped artifact rendered as its raw dotted key — for English and
  every locale alike (dynamic proof at parent: `resources-entries=0`,
  `Lang::t('recommendations.title')` → `phlix.recommendations.title`). The
  resources tree is now a first-class finder; `tests/PharTest.php` enforces
  the packaging law from the tracked config in every CI test job, and
  against the built phar end-to-end (seven locales packaged, the shipped
  artifact resolves the German catalog through its own bundled autoload);
  `docs/i18n.md` gains the fourth gate.

> **How to read this file (three conventions, added 2026-11-03 with reviews
> M7/M8; the third amended the same day with review m26).** (1) Since the October review→fix campaign, the `###` blocks under
> this heading are campaign worklog entries: they carry ticket ids and
> engineer-facing detail, not just user-visible lines, and corrections ride
> forward as new entries — nothing recorded here is rewritten or deleted
> after the fact. The user-facing truth lives in `docs/clients/console.md`.
> (2) The `## [1.0.0] - 2026-08-08` section below records the commit that
> stamped the `PHLIX_VERSION` constant and this heading — it is a version
> bump, **not a shipped release**: no `v1.0.0` (or any `v*.*.*`) tag was ever
> cut, and the only published artifact remains the rolling prerelease built
> from `master` under the `latest` tag (README, “PHAR (end user)”).
> (3) The `###` stamps record when an entry was **written**, not when the
> underlying change merged: campaign rider entries are grouped by fix family
> and batch, so stamps inside `## [Unreleased]` are deliberately not in
> strictly descending date order (a 2026-10-31-stamped rider written in a
> later batch sits below 2026-10-30 ones — newest batch on top still wins).

### Fixed — w06/L1 review fix-forward (CU-061/062/063/064/065/066): plain-language README intro with feature bullets and an early server caveat; upgrade guide discloses the never-tagged prerelease reality; policy docs linked from Further reading; honest `--selftest` ladder description in the manual; the sign-in gate on `/` and the palette disclosed at every claim site; `chafa` added to the README render-mode notes — 2026-11-06

- **[review console__newcomer #1 / CU-061]** the README opened with one
  ~15-line paragraph naming every subsystem and graphics protocol at a
  first-time reader. The body now leads with a short definition, carries the
  "you need one running before this client can do anything" server caveat in
  that first paragraph, and lists the feature families as four bullets
  (Browse / Watch together / Play in the terminal / Stay in control). The
  command-palette enumeration and all intro doc pins are unchanged.
- **[review console__newcomer #2 / CU-062]** docs/upgrade/v1.md offered
  "migration steps from pre-1.0 versions" although no 0.x was ever shipped —
  the repository has never cut a version tag; origin's only tag is the rolling
  `latest` prerelease PHAR. A note under that line states what "pre-1.0"
  actually refers to and links the README PHAR section.
- **[review console__newcomer #3 / CU-063]** README's Further reading now
  links docs/vendor-patches.md and docs/dev/dependencies.md; both policy docs
  were reachable from no navigation surface.
- **[review console__tui-arch #6 / CU-064]** the manual's command inventory
  claimed `--selftest` runs a ladder of "boot, config, container, renderer";
  runSelftest() walks config-loaded, object-graph-wired, http-reachable and
  decode-ok — no renderer rung exists. The cell now names the real rungs and
  says so outright.
- **[review console__tui-arch #7 / CU-065]** `/` and the command palette are
  gated on a signed-in session (src/App.php `paletteAndSearchAvailable()`);
  the two README "from anywhere" claims, the README keys paragraph and both
  manual search/palette rows now disclose the gate — before sign-in the keys
  type as characters into the sign-in and server-pick forms.
- **[review console__tui-arch #9 / CU-066]** the README render-mode table
  omitted `chafa`, which `run`/`poster` accept and `frame` rejects — a note
  below the table mirrors the manual and the dev guide.
- New guards: tests/Docs/NewcomerClaimsDocsTest.php and
  tests/Docs/ManualClaimsDocsTest.php (7 tests) pin all six truths; captured
  red-first against the pre-fix documents.

### Fixed — w05/L1 review fix-forward (CU-045/056/057/058/059/060): honest decode() boundary shape; VERIFYHOST on every curl probe; .gitattributes phar rationale cured; SyncPlayModal intl claim cured; basic-TERM color suppression; manual Ctrl-Z proviso — 2026-11-06

- **[review console__srphp #7 / CU-045] — `ApiClient::decode()`'s return
  annotation stopped lying about bare lists.** It declared
  `array<string,mixed>` while its own docblock admitted top-level JSON arrays
  pass through unchanged — a bare list keeps integer keys, so every list
  endpoint was annotated wrong at the boundary and callers guarded around the
  fiction. The seam is now honest end to end: `decode()`, `exchange()`,
  `authed()`, `send()` and the two settings methods declare
  `array<array-key,mixed>`, and `ApiError::$body` (fed from decode's output)
  follows. Guarded key access (`?? null` + `Coerce::map`) was already the call
  law; the annotation now states the contract those guards honour. Zero
  behavior change.
- **[review console__secaudit #4 / CU-056] — all three curl probes now pin
  host-name verification explicitly.** The `mint` law comment vows the
  explicit pins "survive any future global-default or wrapper change", yet
  `run --selftest` and `doctor` set `CURLOPT_SSL_VERIFYPEER` only and rode
  libcurl's compiled `VERIFYHOST` default of 2 — behaviorally safe on stock
  builds, law-integrity-empty. Both gained `CURLOPT_SSL_VERIFYHOST, 2`, and
  the new `BinPhlixTest::testEveryCurlProbePinsPeerAndHostNameVerification`
  pair-laws the whole script (every handle that sets VERIFYPEER sets
  VERIFYHOST on the same handle; probe count ≥ 3) where the old m43 test only
  guarded the bearer-carrying mint.
- **[review console__devops #2 / CU-057] — `.gitattributes` stopped
  contradicting `.gitignore` about the phar.** Its rationale still described
  `build/phlix.phar` as a COMMITTED distribution artifact; review
  M-CONSOLE-25 had since retired exactly that (`.gitignore` ignores
  `/build/`, `git ls-files '*.phar'` is empty — truth at landing and re-proved
  this wave). The rationale now records the history honestly (committed when
  the shield was cut, build output since) and keeps `*.phar binary` as cheap
  future-proofing.
- **[review console__devops #3 / CU-058] — the SyncPlayModal backspace
  docblock claimed composer.json lacks ext-intl; it requires it.**
  `ext-intl: *` has been in the require set; the "would require ext-intl,
  which composer.json does not require and the CI matrix does not install"
  justification was false on the dependency contract. The codepoint-vs-
  grapheme choice stands — restated truthfully: `mb_substr` with explicit
  'UTF-8' is the house deletion idiom (FilterBar:176, SearchScreen:187
  backspace the same way), keeping one rule across text surfaces rather than
  one per screen. Prose only.
- **[review console__a11y #6 / CU-059] — color suppression now covers every
  basic-TERM signal, not just the literal `dumb`.** TERM unset or empty
  (minimal containers, tmux/screen misconfigs — ncurses treats unset as the
  most basic terminal) and ncurses' own `unknown` fallback emitted full
  truecolor SGR at exactly the users the convention warns about.
  `Theme::colorSuppressed()` honours all four now (three red-first tests),
  and the manual's suppression table lists them.
- **[review console__a11y #7 / CU-060] — the manual's Ctrl-Z row carries the
  proviso the README already did.** "All screens: `Ctrl-Z` suspends" was
  unconditional; the vendor arms it only where `pcntl`/`posix` exist, so a
  lean PHP build silently lost the documented affordance. The row names the
  extensions and points at the requirements block.
- **[review w04/L2 DD carry-ins] — two stale test docblocks cured:** the
  PlayerScreenTest twin-arm citation re-anchored to the post-CU-036 positions
  (:1313/:1371), and ServerScreenTest's "the 'Please' family retires" narrowed
  to the honest scope (the 'Please enter' validation family — advisory
  'Please …' sentences remain by design).

### Fixed — forward correction: the ext-json rationale shipped with CU-044 below is factually inverted — 2026-11-06

- **[review w04/L2 adversarial DD minor] —** The composer-honesty entry below
  justified declaring `ext-json` with "became disable-able in 8.4" — the
  opposite of what PHP did. JSON has been a CORE, always-enabled extension
  since PHP 8.0 (no longer disable-able even via `--disable-json`); the 8.4
  "core extensions become optional" wave covered ctype/date/libxml/openssl/
  pcre/sqlite3/std/tokenizer, never json, and "Composer stopped auto-adding
  it" has no support. On the declared `php ^8.3` floor the requirement is
  therefore guaranteed-satisfied — it stays as deliberate platform-contract
  documentation of the codec's pervasiveness (harmless belt-and-tape), and
  `ComposerHygieneTest` keeps pinning it with this corrected rationale in its
  docblock. Behavior zero; the false fact rode a NEW entry per this file's
  append-only law — the text below stands as written history.

### Fixed — w04/L2 review fix-forward (CU-035/036/039/040/041/044): imperative validation voice; user sentences single-sourced; rescan/download prose truth; US spelling; composer platform honesty — 2026-11-06

- **[review console__copywriter / CU-035 + CU-039] — the empty-URL refusal
  became an imperative and lost its copies.** `ServerScreen` now owns one
  `public const EMPTY_URL_ERROR = 'Enter a server URL.'` consumed by its own
  two refusal arms and by the `ServersScreen` add-flow and `App`'s first-run
  prompt — previously the same sentence lived as four hand-typed literals
  ("Please enter a server URL.") and drifted nowhere yet invited it. Voice
  law: validations command, they do not beg. `UserSentenceSingleSourceTest`
  scans all of `src/` and pins each protected sentence to exactly one
  occurrence (0 for every retired phrasing), so a re-typed literal reddens.
- **[review console__copywriter / CU-036] — one failure, one sentence.**
  `PlayerScreen` phrased the same dead-transcode failure twice: "Could not
  prepare this title for playback." (menu path) and "This title could not be
  prepared for playback." (status path). Both arms now read the single
  `PREPARE_FAILED` const; the notice-bar sibling "This title has no playable
  source." became `NO_PLAYABLE_SOURCE`, mirroring its catalog key.
- **[review console__copywriter / CU-040] — `CastScreen`'s rescan pair
  unified** onto one private `RESCAN_PROMPT` const ("Press r to rescan.")
  shared by the error and empty branches (the error branch had stacked a
  second `(r to rescan)` parenthetical variant under itself), and
  `DownloadService`'s dev-voice rejection "Unexpected response type -
  streaming not supported" became the user sentence "The server response
  cannot be streamed."
- **[review console__copywriter / CU-041] — `Theme`'s user-facing exception
  now says "Unknown widget color role"** (US spelling, the repo's convention);
  the file's own docblocks followed. The British cohort elsewhere lives only
  in non-rendered docblock prose (RecommendationCard, Scrubber, Chrome…) —
  disclosed residual, outside this card.
- **[review console__devops #4/#6 + console__srphp #6 / CU-044] — composer
  declares the platform it runs on.** `ext-json` (pervasive API codec; became
  disable-able in 8.4) and `ext-pcntl` (the SIGINT/TERM teardown) moved from
  ambient to required; the PHP constraint gained its ceiling (`^8.3`) against
  the dev-master chain; `ext-posix` stays honestly undeclared — zero call
  sites in `src`/`bin`/`scripts` (the vendor tty-probe's posix branch is dead
  code on 8.3+), and `ext-curl` by design fails loud through the doctor.
  The phpcs CI job's `extensions:` input gained `pcntl` — it runs
  `composer install`, which now enforces the platform. The polyfill `provide`
  block **stayed, inverted from the review's ask**: measurement showed every
  removal shape fails — dropping it (or requiring the real polyfill package)
  lets `humbug/box`'s dev-only `replace: symfony/polyfill-php8x *` answer
  `league/commonmark`'s production requirement, promoting box's 55-package
  tooling tree into the `--no-dev` closure (lock diff measured), and the
  `conflict` variant leaves the graph unsatisfiable (composer Problem 1,
  measured). On the new `^8.3` ceiling every polyfilled symbol is core truth,
  so the claim is sound — `ComposerHygieneTest` now pins the exact provide
  trio and box's dev-side placement in the lock instead of its absence.
  Lock rotated surgically: content-hash + platform echo only, zero package
  moves (+5/−3 diff); the shifted line-count reddened the
  `CiBaselineClaimsDocsTest` tripwire and `docs/steps/ci-baseline-C9.md`
  re-anchored `composer.json:20-35,43` to `22-37,45` in the same change
  (measure-at-red, per the efde521 precedent).

### Fixed — w03/L1 review fix-forward (CU-025/026/028/030/033/034): list-screen hint truthfulness; typed-confirm quoting unified; dev-guide/README claims cured; header casing + Admin prefix — 2026-11-06

- **Major [review console__writer #2, console__a11y #3 / CU-028] — the hint
  bar advertised CRUD the handlers refuse.** `CollectionsScreen`/
  `PlaylistsScreen` footers read `a  add      r  remove` while both `a`/`r`
  arms only raise the `ADD_ITEM_NOT_IMPLEMENTED` web-portal notice. The hints
  now carry the truthful `a/r  web only` pair; `d  delete` (implemented) stays
  advertised. No feature was invented. `CollectionsClaimsDocsTest` gained
  `testTheListScreenHintsDoNotAdvertiseRefusedCrud` — it reddens if the
  advertising form ever returns while the arms still refuse.
- **[review console__writer #4/#5 / CU-030] — one quoting style for typed-
  confirm prompts.** Three styles coexisted: single-quoted magic words in the
  `*PendingAction` family, double-quoted in the two admin screens, bare in
  `DuplicatePendingAction`. All now single-quote the word (`Type 'restart' …`),
  and Enter-prose tracks the real gate (the admin screens submit on Enter and
  say so; pending actions fire on buffer match and do not). The restart
  screen's wrong-word toast now reuses the `RESTART_CONFIRM` const instead of
  duplicating the sentence. `AdminTypedConfirmInputTest`'s M-CONSOLE-14
  two-family law was rotated in the same commit (measured red first) to a
  single-law scan with an anti-vacuous floor over the shipped prompts.
- **[review console__ipd #3/#5, console__tui-arch #8 / CU-025] —
  `docs/dev/client-console.md` truths.** The testing section claimed the
  poster test self-skips without ffmpeg; it synthesizes its own gd image and
  runs unconditionally — only the video-decode tests skip. The architecture
  box omitted two shipped CLI commands (`version`, `help`) — the entrypoint
  row now lists all seven and stays column-aligned per
  `WatchCommandDocsTest`. The `src/` tree omitted `Download/` and `Spike/`
  entirely and mislabeled `Media/` as "Poster/spike renderers"; the renderers
  live in `Spike/`, so the tree gained the two real sections and `Media/` is
  labeled for what it holds.
- **[review console__ipd #4 / CU-026] — README fork-test count.** "one
  fork-based test self-skips without them" — there are two
  (`SyncPlayBearerCarrierHandshakeTest`, `SyncPlayTlsDialRoundTripTest`). The
  `RuntimeRequirementsDocsTest` narrative docblock and failure message carry
  the corrected count; its optional-label law is untouched.
- **[review console__writer #8 / CU-033] — table-header casing law.**
  `AdminUsersScreen`'s "Last login" joined the Title Case its siblings use
  ("Last Watched", Username/Email/Role/Status); the `TableTest` fixture
  literals synced (same width, zero-red).
- **[review console__writer #9 / CU-034] — frame titles carry the section
  prefix.** All four `ParentalControlsScreen` titles now open "Admin · Parental
  Controls · …", matching `Admin · DLNA` et al.; `crumbLabel()` stays the bare
  leaf name because the crumb trail already prints the Admin parent.

### Fixed — w02/L1 review fix-forward (CU-006/018/020/022/023/024): Federation Shares screen cured; manual key/i18n/cache truths — 2026-11-07

- **Critical [review console__uxdesign C2, console__docmaint m4 / CU-006] —
  Federation Shares was a blank, key-dead modal.** `body()` returned `''`
  (an empty Chrome frame), `update()` returned `[$this, null]` for EVERY
  message — Escape and `q` included — so the palette-reachable screen had no
  exit but knowing Ctrl-K → Home existed, and the hardcoded 80x24 geometry
  ignored `WindowSizeMsg`. It now rides the canonical hub-list shape of its
  two siblings: an `AsyncCmd` fetch of the outgoing-share list on the outer
  loop (M-CONSOLE-36 law), loading/error/empty/list frames, cursor by
  arrows/`j`/`k`, Escape routed by KEY TYPE, and `r` revoking the selected
  share (hub `DELETE …/outgoing/{id}`, success 204) with a toast plus a
  server re-read. The wire read was the second cure: the typed client parsed
  a stale `$body['outgoing']` / `$body['incoming']` the hub never emits —
  truth is `outgoing_shares` / `incoming_offers` (hub
  `FederationController::getOutgoingShares`/`getIncomingOffers`), so even a
  rendering list parsed forever-empty; `removeShare()`'s docblock told the
  same story of a `message` key a 204 cannot carry. `App::openFederationShares()`
  now hands the screen the `HubClient` and live geometry. Red-first: 10
  screen tests + 2 envelope-key pins + 1 204-pin measured RED on parent
  (`FederationSharesScreenTest` new; `HubClientTest` +3). The
  `ScreenConcernSingleSourceTest` cohorts the canonical rewrite joins were
  re-pinned from the measured red in this change (nine families; the hub-frame
  ctor/pending concern extraction stays named follow-up debt).
- **Minor [review console__docmaint m4] — the stale Shared With Me row** (it
  still described the pre-CU-005 placeholder: "lists nothing on screen") now
  documents the implemented offer list and its `a`/`r`/cursor/back keys.
- **Major [review console__tui-arch m4 / CU-018] — the manual's Languages
  section overstated catalog coverage** ("libraries, search, detail,
  playlists, favorites, history and the player"). `resources/lang/en.php`
  carries `detail` (27), `player` (7), `filter` (7), `recommendations` (7),
  `syncplay` (18), `errors` (2) and the single `auth.session_expired` — the
  browse/search/playlist/favorite/history screens localize ONLY the shared
  expiry/error arm; their chrome is hard-coded English. The section now states
  the per-surface split truthfully and keeps docs/i18n.md as the authority.
- **Minor [review console__docmaint m6/m7 / CU-020] — undocumented keys.**
  The Collections / Playlists row gains its shipped vim mirrors (`j`/`k`,
  matching the Recommendations row), and the home `H`/`P` and `u`/`n` rows
  note the case-tolerance the handlers accept.
- **Minor [review console__enduser m4 / CU-022] — A–Z letters went silently
  dead outside the name sort** (`jumpToLetter()` bailed on `!isNameAscending`
  / unloaded index with zero feedback). The press now answers with an info
  toast naming the condition, and the manual's `A–Z` row states the name-sort
  qualification. Red-first: `LibraryScreenTest::testLetterKeyUnderNonNameSortDisclosesWhy`.
- **Minor [review console__enduser m5 / CU-023] — `c` dual meaning.** On a
  library grid `c` clears the filter only when one is active; otherwise it
  jumps to the letter C like any letter key. The keybinding row now says so.
- **Info [review console__enduser m6 / CU-024] — the poster-cache `rm`
  snippet** reached the cache through `dirname(Config path)` + an assumed
  `posters` child; `phlix doctor` prints the expanded location literally on
  its own `Poster cache directory:` line, and the snippet (and its prose) now
  parse that one line — no dirname, no assumed child name.

### Fixed — w01/L2 review fix-forward (REVIEW-w01L2console C1/m1/m2): invite-create wire truth — 2026-11-07

- **Critical [review w01L2console C1] — the invite `c` key created NOTHING on
  a live hub.** `HubClient::createInvite()` posted a fabricated
  `{label, expires_in_seconds?}` body, but the hub's create endpoint
  (phlix-hub `InviteLinkController::createInviteLink`) REQUIRES a non-empty
  `server_id` — 400 `missing_server_id` on every call — never reads `label`,
  and names its expiry key `expires_in`. The suite stayed green because the
  screen test pinned only METHOD and URL against a body-blind canned 201: the
  request direction was fictional while the response direction had been cured.
  The screen now resolves the target from `GET /api/v1/me/servers` first
  (HubClient gains `servers()`, riding ApiClient's single canonical send site
  — GateScanner HUB_TUPLES unchanged): exactly one registered hub server is
  unambiguously THE target; zero, several, or a `serverId`-less row stop with
  a fail-loud message and no POST — never a guessed id (the web portal's
  dropdown remains the multi-server path). `ApiClient::myServers()`'s
  `{hub_id,name,url}` docblock and `ApiClientTest` fixture were fabricated
  against the hub's camelCase `ServerInfoDto::toPayload` truth (second source
  phlix-ui `src/api/invite-links.ts`) and are re-vendored; `ServersScreen`'s
  "myServers() has no production caller" prose advances to shipped truth. The
  create test now pins BOTH requests and the exact POST body
  `{server_id: "srv-1"}` red-first; new `tests/Api/Hub/HubClientTest.php`
  pins the client-seam body key names (`server_id`; `expires_in` with an
  explicit expiry) and the servers delegation; three fail-loud arms of the
  screen are pinned to never-POST.
- **Minor [review w01L2console m1/m2] — the same fiction species removed from
  the touched file's remaining prose and from the fixtures.**
  `acceptShare()`/`rejectShare()` docblocks no longer narrate a `message`
  resolution or a "400 already accepted/rejected" the hub never sends (the
  success body is `{id, status: 'accepted'|'rejected', accepted_by}`; the
  rejection codes are 409 `offer_already_responded` / 404 `offer_not_found`);
  `revokeInvite()` says the hub answers 204 with no body (value discarded —
  the screen re-reads the server-owned list). The SharedWithMe accept/reject
  fixtures now carry those real bodies instead of `['message' => 'ok']`, and
  the invite DELETE fixture is a true 204 (`raw(204, '')`) instead of
  `['message' => 'revoked']` — behaviorally neutral (results discarded),
  wire-honest. docs/clients/console.md's Invite Links row — still describing
  the pre-rebuild placeholder ("no list rendered… revokes the first entry") —
  now matches the shipped screen and states the single-server create law.

### Fixed — w01/L2 headSha CI audit re-green (REVIEW-w01L2console — Major): symfony/filesystem 7.4.23 — 2026-11-07

- **Major [review w01L2console — headSha CI] — Security Audit job re-greened.**
  `symfony/filesystem` 7.4.21 (require-dev chain) was flagged by
  GHSA-6prc-h956-hxjq (patched 7.4.23) after the wave push — the advisory
  landed in the gap between the green parent run and this headSha; the wave
  commit itself touched no composer file. Forward-fix:
  `composer update symfony/filesystem --with-dependencies`, lock-only
  (v7.4.21 → v7.4.23, 6+/6−, composer.json untouched — the declared
  `^6.4 || ^7.4` ranges already admit it). The whole-lock gate script and the
  S440 guard suite (`SecurityAuditCheckTest`) pass UNMODIFIED — zero floor
  rotation was needed (measured, not assumed).

### Fixed — w01/L2 (CU-001, CU-002, CU-005): quit-path teardown + the hub screens' real frames — 2026-11-06

- **CU-001 [review console__qa C1/m3] — screens never quit past the App's
  teardown chokepoint again.** The root Esc/q arm (BrowseScreen), the
  LoginScreen and ServerScreen form-abort arms returned a bare `Cmd::quit()`,
  which closes the Program without `App::requestQuit()`'s `teardownForExit()` —
  App-owned ffplay/mpv audio survived the exit (ghost audio). All three now
  emit `Cmd::send(new RequestQuitMsg())`, routed by the App's msg map through
  the same chokepoint Ctrl-C, signals and palette Quit share. The law is
  pinned by a new comment-stripped token scan over `src/Screen/`
  (`ScreensNeverQuitBypassTeardownTest`) — the embedded sugar-forms screens
  discuss the vendor's `Cmd::quit()` in prose; only live code offends. The
  three screens' own quit-key tests flip from `QuitMsg` to `RequestQuitMsg`.
- **CU-002 [review console__qa C2] — `teardownForExit()` walks the whole
  stack.** It stopped only the top frame, but palette pushes land ON TOP of a
  live `PlayerScreen` (the player is App-owned, never torn on pop), so buried
  players leaked their ffmpeg on every quit path. The method now calls the
  existing `tearDownFrames($this->stack)` (the same walk `replace()` uses) plus
  the App audio; concrete teardowns self-guard, so whole-stack walks are
  double-fire safe. `AppTest` gains a buried-player walk test + a Ctrl-C
  quit-path probe (red-first at parent: only the top spy tore).
- **CU-005 [review console__uxdesign C1, console__srphp M1/m3] — Shared With
  Me / Invite Links render real frames; the dead twin interfaces are
  retired.** Both screens' `view()` returned `''` — the frame vanished
  entirely (vendor diff-renderer erases vanished rows), payloads and failure
  sentences were swallowed, `handleKey` matched a dead `'Escape'` rune
  (`KeyMsg(KeyType::Escape)` carries `''`), the cursor never moved, and
  `createLink` fabricated an empty link instead of using the response. Both
  are rebuilt in the canonical WatchHistoryScreen shape: real
  `Chrome::frame` loading/error/empty/list body, immutable clone-on-msg
  state, cursor via the `SelectsNext/SelectsPrevious` traits, resize via
  `ResizesTo` (the App now passes `cols`/`rows` at push), Escape routed by key
  TYPE, and every action result rides a success toast + a server re-fetch
  (`Cmd::batch`). Wire truth re-derived against the hub: the shared-with-me
  rail lists `GET /api/v1/me/federation/library-shares/incoming`
  (`incoming_offers`) — the same endpoint family the accept/reject POSTs ride
  (the old `GET /api/v1/me/shares` returned share rows that could never be
  accepted through `.../incoming/{id}`); `inviteLinks()` reads the real
  `invite_links` envelope key; `createInvite()` resolves the created row FLAT
  (the hub's 201 body — the `{inviteLink: …}` docblock was fiction) and
  `InviteLinkCreatedMsg` now carries that map. The vestigial
  `Phlix\Console\SugarCraft\Screen\{Themed,Breadcrumbed}` twins are deleted —
  their only adopters implement the canonical interfaces (whose gates
  `App::baseView()` reads); `AutoloadMapTest` flips its C10-era resolution
  pin to a retirement pin. **Measured rotations (red-first, this commit):**
  `ScreenConcernSingleSourceTest::DUPLICATE_BASELINE` regenerated from the
  census — 7 dead twin-shaped families peel off (incl. `back`, `fetchFailed`,
  `subscriptions`, `theme`, `view`, one `withCrumbs` shape, one `__construct`
  shape), 6 accessor families join +2 each (`error` 37→39, `isLoading`
  9→11, `items` 5→7, `selectedIndex` 9→11, `withCrumbs` 46→48,
  `withSelectedIndex` 5→7), and two NEW hub-frame cohorts pin at ×2
  (`__construct:6c37938acb1a`, `pending:d1ad2ab00e24`) — consolidation debt
  named for the FederationSharesScreen sibling. `ServerRouteManifestGateTest`
  `SWEEP_TOKEN_COUNTS` HubClient 3→2 (fabricated `SHARES` const retired) and
  `GateScanner::HUB_TUPLES` re-anchored to the moved rail. Disclosure for the
  FederationSharesScreen lane: its `outgoing`/`incoming` envelope-key reads
  are ALSO stale vs the hub (`outgoing_shares`/`incoming_offers`) — untouched
  here, out of this lane's files.

### Changed — w01/L2 (CU-015, CU-016, CU-017): cast-seek, music-keys and render-mode truths in help/manual — 2026-11-06

- **CU-015 [review console__docmaint M2, console__tui-arch M1, enduser, ipd] —
  README stops denying shipped cast seek.** Both cast passages claimed seek
  was "omitted by design"; `CastScreen` has shipped `←`/`→` ∓10 s and
  `Shift`+arrows ∓60 s since the seek cure, gated per backend capability
  (`canSeek()`: Chromecast/DLNA yes; AirPlay/Roku no, keys inert, hint omits
  them). Rewritten capability-gated, mirroring the already-truthful
  `docs/clients/console.md` transport row.
- **CU-016 [review console__docmaint M1, enduser, a11y] — the Music /
  Audiobooks keys row tells the truth.** It denied `Space`/`n`/`p` as keys and
  invented palette next/previous actions; `AlbumScreen` binds `Space`
  (toggle), `n`/`p` (skip ±1) with the hint advertising them, and
  `AudiobookDetailScreen` binds `Space` + `r` (resume saved spot). The palette
  offers pause/resume + stop from anywhere — and no next/previous. Row
  rewritten per-screen.
- **CU-017 [review console__tui-arch M3, docmaint m3, tuispec i4] — `auto`
  fiction corrected everywhere.** For `run`/`poster`, `auto` is the universal
  half-block cell default with NO terminal probe (probe retired, CONSOLIDATED
  M17 — `MosaicFactory` maps null/auto straight to half-block); only `frame`
  detects, via sugar-video. `bin/phlix` help, the `docs/clients/console.md`
  mode paragraph, and the `Capabilities` docblock all said otherwise. The
  manual also scoped the four sugar-image aliases' refusal on `frame` to
  `--mode` flag form (exit 2) — a bare trailing name outside frame's nine
  canonical modes is silently left to the defaults, not rejected. `phlix
  doctor` is now honestly labelled a capability survey: its report gained a
  footer stating the app stays on half-block unless `--mode` is passed, and
  the stale "drives the default render-mode choice at startup" claim left the
  class docblock. Docs/prose only — zero behavior change.

### Changed — cs#48 (owner-authorized): route-manifest CONTENT re-vendor (412→415 tuples) — 2026-11-04

- **cs#48 currency re-vendor — CONTENT regen, console is NOT pure this wave.**
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical
  (cmp-proven) from the `@phlix/contracts` **tag v0.5.6** payload — annotated tag
  object 9f04fc50, peel/commit **c89c8420cd4d50e51f232885754cb74c92a9e05c**
  (regen #36 @ phlix-server **58530ec207b0d40c3386ed10215d5bda3eaf54af**),
  downloaded via codeload; the fixture is md5 90b79e355055307d5ba2cc0ef98e2300
  (28124 B, 415 `[method, path]` tuples). `ServerRouteManifestGateTest.php`
  advances its header cite, `EXPECTED_MD5`, `EXPECTED_SERVER_SHA`, the
  contracts-drift failure message and the three tuple counts
  (`total`/route-count/unique all RISEN 412→415) in the same commit — the
  failure-message cite `contracts@430981e` → `contracts@c89c8420` also folds the
  cosmetic stale-era label the wave-5 check carried. The regen is purely
  additive: `GET /api/v1/me/history`, `GET /api/v1/servers/{id}` and
  `GET /api/v1/users/me/history`, none issued by the console — measured at the
  un-rotated fixture, exactly ONE test reddened (the byte-identical integrity
  test); the hub-negative partition, the literal-on-param pin and every
  behavioral control stayed green, so no console-side assert needed a
  disposition. The client-side inventories are HELD: `SWEEP_TOKEN_COUNTS`
  (`src/Api/ApiClient.php` = 68), `PER_CLASS_ANCHORS` (67) and
  `TOTAL_COMPARED` (223) — no console request site moved this wave. The CS46
  ritual token constant is untouched (cs#47b precedent). `build/phlix.phar` is
  NOT rebuilt (cs#42–#45 precedent — the gate tolerates the stale phar).
  Gates: targeted `phpunit --filter ServerRouteManifestGateTest` 12/12 with 285
  assertions (baseline-exact), `ReadmeTestFixturesDocsTest` 3/3 (path-derived,
  count-blind), phpstan (tests config) clean on the changed file, phpcs
  repo-tests standard rc=0 and PSR-12 zero-error (the seven
  `Generic.Files.LineLength` warnings are a pre-existing non-blocking set).

### Fixed — derived queue DERIV-CON-1 — the one-door claim in the AdminUser docblock speaks its enumeration — 2026-11-04

- **DERIV-CON-1.** The console mirror of the server's one-door over-claim
  (REVIEW-SRV-M12 Finding-1; server twin DERIV-SRV-4): the docblock said
  "every wire-boundary read of a users row" crossed `UserRow::forWire()`
  while citing only SRV-M12 @ 0a2cb2a5 — at that sha the claim was false,
  the auth-read envelopes (login/register/refresh//me/quick-connect) still
  carried `password_reset_token` + `provider_data` until the server's
  SRV-m43 twin @ d0c948b0 moved `AuthManager::getUser()` behind the same
  door. The prose now names both anchors, scopes "every" to what the
  server pins by consumer enumeration (an enumeration fact, not a
  structural one), and keeps the client-side law honest: the DTO declares
  no property for a redacted column and never populated one. Docs-only;
  gates targeted (AdminUser/AdminClient/AdminUsersScreen filter, phpstan +
  phpcs on the changed file).

### Deferred advance — review minor m44 (in-range half) — the lock catches up inside its declared ranges; the tag-pin half still waits on upstream — 2026-11-03

- **m44.** The 2026-11-03 deferral entry below stands (verbatim-history law);
  this advances the half of it that is executable in-repo.
  **In-range lock maintenance, lock-only diff:** the thirteen packages whose
  declared constraints had room were updated — runtime `react/http` 1.11.1 →
  1.12.0 (carrying `psr/http-message` 1.1 → 2.0, permitted by all three of its
  lock parents — this dependency closure implements no PSR-7 interface, grep-
  proven and gate-locked), `league/commonmark` 2.10.4 → 2.10.7, `nette/schema`
  1.3.6 → 1.4.0, `nette/utils` 4.1.5 → 4.1.6, `workerman/coroutine` 1.1.6 →
  1.1.7; toolchain `phpstan/phpstan` 2.3.1 → 2.3.5, `phpstan/phpdoc-parser`
  2.4.0 → 2.4.1, `seld/jsonlint` 1.12.1 → 1.12.2, and the `amphp` patch set
  (`byte-stream`, `dns`, `process`, `sync`). `composer.json` constraints are
  untouched; the whole `sugarcraft/*` dev-master fleet stays at its locked
  refs — advancing moving-master is the `deps.yml` pull-request path's job by
  this repository's own written policy, never a direct master commit.
  **Upstream-tag half re-surveyed, still blocked:** all 26 sugarcraft
  repositories re-checked 2026-11-03 — still zero semantic-version tags (the
  same 23 off-mainline cosmetic `-final` tags, three repositories tag-less),
  so the pin-to-`^x.y` leg remains owner-side (an upstream tag cascade the
  estate cannot author). The survey doc carries the re-verification note.
  **Advisory half was already bound and stays green:** the whole-lock audit
  gate reports zero advisories across the 129-package corpus at both the old
  and the new lock.
  **Gates at the new lock:** full suite 3555/21912 byte-exact vs the m49-era
  baseline (Deprecations:15 + Skipped:15 = the disclosed pre-existing class),
  fresh-cache phpstan prod + tests both `[OK]`, phpcs 0 errors both configs,
  i18n catalog parity 69 keys green, `composer validate --strict` clean.
  The four consecutive red weekly `Dependencies` runs (10-12 through 11-02)
  are the pre-cure phpstan gate executing on pre-cure tips — the
  `alternatePosters` return.type error they printed is the one the 2026-11-03
  fresh-cache cure removed from `master`; the workflow was re-dispatched on
  top of this commit to attest the mechanism end-to-end on cured code.

### Fixed — review minor m49 — a mistyped password no longer costs the username — 2026-11-03

- **m49.** A failed sign-in rebuilt the login form from scratch, so the
  typed username vanished with the rejected attempt — retype everything,
  every time. `LoginFailedMsg` now carries the username (client-internal;
  nothing of it reaches the wire), the login rejection hands it over, and
  `goLogin()` pre-fills it into the rebuilt form — only the password is
  thrown away with the failed attempt. `AppTest` pins the full loop
  (submit → 401 → rebuilt form shows the name, password empty) plus the
  fresh-surface leg (a failure without a name still rebuilds empty).
  Disclosed ratchet rotation: the consolidation broke the byte-identity
  of the pinned `create:a512a4f206d7` duplicate family — the key dropped
  from the measured census and `DUPLICATE_BASELINE` was re-blessed from
  that measured state (vanished-side conviction, per the ratchet's own
  regeneration law), not loosened.

### Fixed — review minor m48 — the servers list selects in ink, not just a byte — 2026-11-03

- **m48.** The highest-stakes switch in the app — the servers cursor —
  rendered as a bare `>` column with no styling, violating the two-tier
  focus law every other surface pays (Sidebar reverse+bold focused rows,
  FilterBar, LetterRail, QualityMenu). The cursor row now carries the
  focused arm (`Style::reverse()->bold()`), the `>` column survives for
  stripped contexts, and long user-supplied labels/URLs ellipsise inside
  the Chrome content-panel budget (`cols − 4`, URL capped at half the
  free room first) instead of hard-clipping at the border; the
  `[active]`/`[hub]`/`⚠` markers are never ellipsised away, and a
  whole-line backstop makes the per-row width invariant provable even at
  the m46 floor geometry. New `tests/Screen/ServersScreenRenderTest.php`
  pins the cue (exactly one `1;7m` run, on the cursor row), the 40- and
  20-column ellipsis legs, and the comfortable-geometry full-render.

### Fixed — review minor m47 — the detail error frame is a dead end no longer — 2026-11-03

- **m47.** A failed detail load rendered an error line over the plain
  `Esc  back` loading hint — no retry affordance — while the `r`/`R` arm
  still marched straight into `openRatingPicker()`, rating a null item
  (its own leaf-toggle siblings guard `item === null`; this arm never
  copied that law). The error frame now carries its own hint,
  `detail.error_hint` (`r  retry      Esc  back`, mirrored through all
  seven catalogs at the loading-hint's position, parity checker green),
  and the `r`/`R` arm dispatches the very fetch `init()` runs over a
  failed load — error cleared, loading skeleton returns, transient
  failures recoverable in place. While merely loading the key is inert;
  only a loaded item opens the picker. The manual's `r` row speaks both
  roles (m16's every-row-re-verified law). Four pins; all three
  behavioral legs parent-red-convicted (the catalog leg is the key's
  own presence law).

### Deferred — review minor m44 — dev-master sugarcraft dependency posture — 2026-11-03

- **m44.** The ~20 `sugarcraft/*` requirements float at `dev-master` under
  `minimum-stability: dev`, so every PHAR rebuild can pick up moved refs.
  This is the dependency-decision class the campaign defers by law (same
  family as the pinned wire/contract items): pinning to tagged `^x.y` needs
  upstream tags that may not exist yet, and the mitigation the review names
  second (lock-diff review CI with disclosed moved refs) is a CI-surface
  redesign owned above this repo's fix scope. The composer lock already
  freezes exact dev-master commits and the whole-lock audit gate (S440
  family) bounds the advisory exposure. Reel item for the owner together
  with the estate's other dev-master fleets.

### Fixed — review minor m46 — the frame grows an honest floor: too-small terminals get a resize notice — 2026-11-03

- **m46.** There was no minimum terminal size: `Chrome::bodyHeight()`
  reached `max(0, rows - 8)` and the screens' own `max(1, …)` viewport
  flooring crushed the body into a one-row strip with zero explanation
  (the ResizesTo trait docblock had been advertising "the future resize
  bounds fix" since M-CONSOLE-37). `Chrome::frame()` — the single render
  choke every screen and the App compositing passes flow through — now
  short-circuits below `MIN_COLS 20 × MIN_ROWS 9` (the floor sits exactly
  where `bodyHeight` hits 0, pinned) to a plain-language notice: what size
  you have, what is needed, resize to continue. No panels, no styling,
  lines pre-clipped to the cell budget — the notice itself cannot overflow
  a degenerate geometry (1-row and 6-col legs pinned). Stateless recovery:
  the next WindowSizeMsg at legal size renders the real frame (pinned).
  One disclosed fixture rotation: ServerTextControlInjectionTest's 60×8
  sink geometry — it sat exactly ON the crushed era (body height 0) — moved
  to the smallest honest 60×9; the pin's law is header inertness, not the
  degenerate size. ResizesTo's docblock now points at the shipped floor.

### Fixed — review minor m41 — the create-room name echo stays inside the frame — 2026-11-03

- **m41.** `SyncPlayModal::renderCreateForm()` echoed the room-name field at
  full length: on a 30-column panel a pasted name was clipped entirely by
  the border — no name head, no caret (probe: the rendered row was
  `│ Name: │`), the blind-typing trap the review named. The display head
  now gets the panel-fit budget (`winWidth - 12`: border, label, caret,
  margin), ellipsised through `Truncate::withEllipsis` — the house
  input-echo law SearchScreen's query line already pays. The budget counts
  CELLS not codepoints: double-width text truncates at the same visible
  edge. Display-only cure — the field state stays uncapped (pinned: the
  full value still reaches `roomName()`); the server owns the real limit.
  Five pins; the two truncation legs are parent-red-convicted.

### Fixed — review minor m40 — typed control bytes are stripped at dispatch, like pasted ones — 2026-11-03

- **m40.** The vendor `InputReader::decodeChar()` maps control codes 1..26
  to named keys but lets the bytes it cannot decode — 0x00, 0x1C-0x1F, 0x7F
  and any raw 0x00-0x1A slip-through — arrive as plain `Char` keystrokes
  with `ctrl:false`, so every modifier-free typing gate (M-CONSOLE-65) saw
  them as text. Pasting the same bytes was already clean: the bracketed-
  paste replay strips `\p{C}` before injecting. `App::dispatch()` now owns
  the symmetric guard: a `Char` keystroke whose rune contains a `\p{C}`
  category code point is stripped down to its printable remnant (a fully
  filtered keystroke is dropped); modifiers ride through untouched. Probe
  evidence: control bytes rendered into the palette filter row on the
  parent; the new pin types them and asserts the filter stays empty, then
  asserts a tainted `"\x00q"` still reaches `q` intact. (Invalid-UTF-8
  runes pass the `/u` match guard unchanged — the same posture the paste
  filter keeps; vendor-emitted bytes are single-byte controls or valid
  sequences.)

### Fixed — review minor m38 — Ctrl-\ (SIGQUIT) reaches the teardown path — 2026-11-03

- **m38.** The vendor arms INT/TERM/HUP/WINCH/TSTP/CONT but never QUIT, so
  Ctrl-\ exited on the default disposition — `run()`'s finally never ran and
  the terminal stayed in raw mode with a hidden cursor on the alt-screen.
  The class was already cured client-side for TERM/HUP (review M1's
  `App::armExitSignals()`); SIGQUIT now rides the identical handler — tear
  the model down, then `Program::kill()` through the public twin of the
  vendor stop path, so the finally restores the terminal. `defined()`
  guarded exactly like its SIGHUP sibling. The M1 structural pin extends to
  assert the QUIT handler is ours after arming.
- **Forward correction (m35/m36 entry, same lane, same day).** That entry
  attributed the 3522→3526 baseline shift to dataset-provider variance.
  Truth discovered while landing m38: commit 1b1b882 (m39+m42+m43+m50, the
  sibling CLI-boundary batch) had already joined the branch — 3526/21734 =
  3522+4/21719+15 is its 4 pins. My +5/+9 same-session attribution stands
  (measured against the identical tree); the "variance" sentence is retired
  by this note, history kept verbatim above per convention (1).

Gates: AppTest 199/779; fresh phpstan prod 0 errors (with the sibling's
bin/phlix WIP present but unstaged); canonical phpcs src rc 0.

### Fixed — review minors m59–m63 — docs truth batch 3 — 2026-11-03

- **m59.** Two files claimed `auto` was "halfblock default" / that halfblock
  was "(default)… the fallback everywhere" — the manual's own prose below
  the table had the truth the table contradicted: `auto` is the default and
  picks the detected best renderer; halfblock is only the LAST-resort
  fallback. HELP_TEXT and the mode table row now agree with the ladder.
- **m60.** The README carried a codecov badge while the repo's CI reports to
  Codacy only (the codecov era left with the CHANGELOG-documented migration)
  — dead badge dropped.
- **m61.** The dev guide's contribution contract said "Docblocks on all
  public methods" — measured coverage is nowhere near that; the line now
  states the actual expectation (docblock the non-obvious contract).
- **m62.** The manual's Usage never inventoried the CLI: a new Command
  inventory table lists all seven commands (run's `--selftest` included)
  and the exit-code law, 0/1/2, that `help`/`version` exist to recover from.
- **m63.** Bracketed paste — armed, whole-blob, replayed as keystrokes with
  control characters and line breaks dropped — worked and was tested but
  was never documented; the Keybindings section now says so.

### Fixed — review minors m52–m57 — copy unification sweep — 2026-11-03

- **m53/m58 (partial).** The key-hint separator law (key↔word 2 spaces,
  pairs 6) drifted to 1/2/3-space variants across 12 screens and the
  `detail.similar_navigate_hint` row in all 7 locale catalogs. Every
  deviant now matches the house form the majority already spoke; the two
  test pins that had fossilised the drift (AdminUsers 'P profiles',
  AdminRemoteAccess subview hint row) rotated to the law. The 7-locale
  CAPITALISATION question (en lowercase `q  back` vs six locales'
  title-case keys) is a translation-value call — deferred with the owner
  reel, not silently folded (German nouns must stay capitalised whatever
  en decides).
- **m52.** Three user-facing ASCII `...` ellipses joined the house `…`:
  stats loading line, download toast tail, room-list overflow row.
- **m54.** The six pagination failure constants said `Couldn't` while the
  entire rest of the failure family (dashboard, logs, playlists,
  collections, audiobook…) speaks formal `Could not` — contracted forms
  are now gone from load-failure copy; MusicScreen's two pins rotated.
- **m55.** Delete-confirmations and the plugin-update warning carried the
  emoji-presentation `⚠️` (and `AdminPluginUpdateScreen` doubled it with a
  literal `Warning:`) while every security banner uses plain `⚠` —
  unified on plain, duplicate prefix dropped.
- **m56.** The cast target line quoted the item name with curly `“ ”`,
  the only curly quotes in the app; now straight.
- **m57.** The admin menu entry says `Server Settings` but the screen it
  opens framed itself `Admin · Settings` — the frame (and its edit-mode
  tail) now speak the menu's name.

### Fixed — review minors m45 + m51 — cache custody & loud config — 2026-11-03

- **m45.** The poster disk-cache directory was created by the vendored
  sugar-image `DiskCache` at 0775 — group-writable rendered pixels inside a
  home whose own config dir the app keeps 0700. `Config::preparePosterCacheDir()`
  now constructs (and heals a legacy 0775-era dir to) 0700 at both construction
  sites before any `DiskCache` is handed the path; vendor stays untouched (its
  `is_dir` early-return honours the pre-created mode). Behavioral pins: mode
  at creation + legacy-heal leg (the heal assert runs wherever PHP `chmod`
  actually lands — a venue stat-cache trap surfaced on the way: PHP's chmod
  does not invalidate `is_dir`'s cached stat, so the test clears it).
- **m51.** Type-garbage in known config fields (`servers:"oops"`,
  `theme:[]`, `slideshow_interval:"abc"`) reset to defaults in total silence,
  violating the file's own "cannot be honoured is LOUD" contract. Every
  ignored key is now named through the single `$loadError` surface that boot
  already toasts and doctor already prints; JSON nulls stay silent (explicit
  defaults). The executed repro is pinned, plus the pre-existing junk-interval
  test rotated from silence to the naming law.

### Fixed — review minors m39 + m42 + m43 + m50 — CLI boundary, carriers, TLS pins — 2026-11-03

- **m50.** The global `--mode` argv scan exited 2 *before* the command switch, so
  `phlix help --mode=bogus` (and the version trio) died instead of printing —
  hiding the recovery path the scan's own error advertises ("see: phlix help").
  help/version/-h/--help/-V/--version are mode-oblivious and now bypass the gate;
  every render command still gets the authoritative scan. Behavioral pins ×3.
- **m42.** `watch` — the one token-carrying path that never consulted
  `Config::isInsecureUrl` — accepted `http://` hubs silently: a long-lived
  refresh-capable bearer riding unencrypted hops (MITM → account takeover),
  while every interactive surface raises the insecure-banner through the same
  predicate. Headless shape of the same law: one STDERR warning, no opt-in
  breakage (LAN hubs stay usable). Positive + negative behavioral legs pinned.
- **m43.** `mintRelayToken` relied on curl's compile-time TLS-verify defaults;
  doctor/selftest explicitly pin theirs. The bearer-carrying handle now sets
  `CURLOPT_SSL_VERIFYPEER=true` + `CURLOPT_SSL_VERIFYHOST=2` explicitly.
  Structural pin (the venue curl law forbids executing curl in-suite).
- **m39.** `run` gated the input TTY but not the output one — a redirected
  stdout swallowed the raw escape stream with no honest refusal. Symmetric
  boundary law: `stream_isatty(STDOUT)` refuses after the stdin guard (message
  order stays stdin-first; `run --selftest` above both stays headless). The
  review's alt-screen half is measured-absent on this tree (`useAltScreen`
  defaults false; construction pins it). Structural pin — a TTY-stdin +
  redirected-stdout vector needs a controlling terminal the suite must not assume.

### Fixed — review minors m35 + m36 — session denial codes + sibling window — 2026-11-03

- **m35.** `PlayerScreen::createSessionCmd()` classified access-schedule and
  stream-limit denials by matching English prose inside
  `ApiError::getMessage()` — a server reword silently downgrades the denial to
  `null` (no message at all). Classification is now contract-code-first: the
  `code` field the server carries in the error body (`access.scheduled`,
  `stream.limit_exceeded` — phlix-contracts registry, server
  `Response::error` dual placement at `AccessScheduleMiddleware`/
  `StreamLimitMiddleware`) is matched exactly; the old prose probe survives
  only as the legacy fallback for pre-dual-placement servers. Three new
  PlayerScreen pins: two reworded-prose convictions (parent-red measured:
  exactly these 2 fail on the unfixed code) + one legacy-text-only pin.
- **m36.** `fetchSiblings()` accumulated every episode up to the current one
  (≤10 pages × 100 full `MediaItem` DTOs for a big season) and kept them on
  the screen — the open-player memory spike the review named. Only
  `siblings[currentIndex±1]` is ever consumed (`nextItem`/`prevItem`/Up Next),
  so the walk now carries one prev candidate per page, probes exactly one page
  ahead when the current item ends a page, and resolves a `[prev, current,
  next]` window. Wire requests are unchanged or fewer (the server-side
  sibling-position projection that would shrink them further is a contracts
  item, not this client's to invent). Two new pins cover the page-boundary
  probe and the empty-probe season tail.

Gates: PlayerScreenTest 84/290 (+5 tests/+6 assertions vs its own baseline);
fresh phpstan prod+tests [OK]; canonical phpcs src rc 0; full suite
3531/21743 vs same-session stashed baseline 3526/21734 — exactly +5/+9, the
5 new tests. Disclosure: the committed-tree run at 9d74bd7 lists 3526
executed while the batch-14 serial run of identical content printed 3522 —
a 4-case dataset-provider variance in the environment (same Skipped: 15 both
ways); measured-from-same-tree-diff is the authoritative attribution here.

### Fixed — review minors m34 + m37 — selftest path and screen hygiene (src) — 2026-11-03

- **m34.** The two methods missing native return types — `AdminLibrariesScreen::handleFormKey()`
  and `::submitForm()` — gained `: array`, the type their existing
  `@return array{self, ?\Closure}` shapes already promised. Annotation only;
  behavior-unchanged. (Sole non-ctor exceptions across the tree — every other
  declaration is typed.)
- **m37.** Two dead null-branches in `runSelftest()` removed, behavior
  unchanged: `if ($config !== null)` (leg of the config-loaded check) —
  `Config::load()` is declared `: self`; and `if ($app === null)` whose
  message literally named an impossible outcome — `App::boot()` is
  `: self`, a null return would TypeError into the surrounding catch, which
  is where a genuine wiring failure surfaces and remains tested. Both sites
  carry a one-line comment so the branches are not re-added.

Gates: `php -l bin/phlix` rc 0; targeted Selftest|AdminLibraries 66/276 OK;
full suite 3522/21719 held exactly; fresh-cache phpstan prod+tests [OK]
(`.phpstan.cache` removed before both runs); canonical phpcs src gate rc 0,
0 errors on the touched file.

### Fixed — review minors m28–m33 — documentation truth pass (README + manual) — 2026-11-03

- **m28.** The README PHAR requirements box omitted `ffplay`/`mpv` while the
  checkout Requirements list and the manual both named them — audio playback
  silently unlisted for the end-user install path. Bullet added.
- **m29.** Every command example is checkout-flavored `bin/phlix …`; nothing
  said the PATH-installed PHAR takes the identical commands as `phlix …`.
  One-line note each at README (before *Run it*) and console.md (after the
  clone quickstart).
- **m30.** `ext-ffi` was listed but implied peripheral (the adjacent prose
  discussed pcntl/raw-mode). Stated the hard truth in both files: sugar-pty
  drives the terminal through FFI, so a lean PHP build fails the composer
  platform check — and inside a PHAR (which skips the check) the client dies
  at boot.
- **m31.** The jargon "census" (×3) replaced with plain "list"/"count" in the
  README, and the feature-intro pointer "its full shipped census is under
  **Run it** below" corrected to the manual's Screens section — Run it is a
  narrative walkthrough, not the screen inventory. The
  `ReadmeFeatureIntroDocsTest` dead-pointer guard passes unchanged.
- **m32.** `watch` docs never said where the hub-side server id comes from.
  README now states it is the id the hub assigns the server at pairing,
  discoverable via `GET /api/v1/me/servers` (hub `ServerListController`),
  and names the mint endpoint `watch` calls internally,
  `POST /api/v1/me/servers/{id}/relay-token` (`bin/phlix` docblock truth);
  the manual's env-table row carries the same.
- **m33.** The README exit-code sentence was unparseable ("0 = dispatched
  (with --once, also on a clean run)" alongside a bare "1 = watch failed").
  Rewritten to the manual's m15-era contract verbatim: 0 = a command was
  dispatched, 1 = the run ended without one (connection failed, or a
  `--once` wait timed out), 2 = usage error.

Gates: Docs 132/689 held (zero pin rotation needed), full suite unchanged
(0 src/), i18n rc 0, `php -l bin/phlix` rc 0.

### Fixed — production phpstan gate, honestly green (fresh-cache) + C1 disclosure — 2026-11-03

- **The cure.** `AdminClient::updateSeriesRule()` (code unchanged since
  26a1f8c, June) trips phpstan 2.3.1 `identical.alwaysFalse` at the
  `$payload === [] ? null : $payload` send: the optional-title guard makes
  the analyser CERTAIN the body is a non-empty-array — demonstrably false
  at runtime (the all-null update genuinely sends `null`, pinned by
  AdminClientTest:2530). A `/** @var array<string, int|non-empty-string> */`
  re-declaration at the decision point states the real contract; wire and
  behavior are byte-identical. `count() === 0` was tried first and inherits
  the same false certainty.
- **The disclosure (forward-correction of review-C1's entry, which stays
  verbatim).** C1 recorded "phpstan prod NOW 0 errors" from an incremental
  cache over a main-tree that had been round-tripping probe worktrees; with
  a cleared cache, `AdminClient.php:1876` errored at EVERY tip including
  `1e88a21` — and origin CI's phpstan jobs (8.3/8.4/8.5) were in fact
  failing on every run back through at least twelve pushes. C1's
  alternatePosters hoist was real and is still needed; the gate was not
  green yet. This entry closes that last error: `phpstan analyse` on a
  FRESH cache is now `[OK] No errors`, and the CI phpstan jobs can go green
  on the next push (owner pushes; verification owed at that push, not
  claimed here).

### Fixed — review m14–m27 (minors batch 3: manual completeness, key consolidation, doc truth) — 2026-11-03

- **The manual grew up (m14, m15, m16, m17).** `docs/clients/console.md`
  now documents the persistent Now-Playing bar (what it shows, that it is
  display-only, transport rides the palette), the `--once`/`--timeout`
  one-shot mode and the `watch` exit-code contract (0 dispatched / 1 ended
  without a command / 2 usage), a consolidated **Screen-specific keys**
  table (Ctrl-Z suspend, photos viewer, cast list + transport,
  music/audiobooks, collections, servers, settings, live-TV admin,
  recommendations — every row re-verified against the handlers on disk
  this batch), and an ASCII screen-anatomy wireframe at the head of the
  Screens section (borderless header · bordered body at `rows − 8` ·
  status row the bar replaces).
- **Claims trued (m18–m20, m22–m25, m27).** `phlix help` now points at the
  manual; the reduced-motion story is stated honestly (8 fps shimmer,
  load-gated heartbeat, no static opt-out yet); Daylight/Midnight gain
  their legibility rationale (Theme.php's own words); the two "PHPStan
  level 9 (strictest)" sites become "level 9 of 10" (PHPStan's max is 10);
  the install-lockstep promise now says what is actually true (same
  scripts, changed together — not word-identical); the `ws_port` cell lost
  its 60-word SHA archaeology; the Collections cell's nested parenthetical
  was rewritten flat (its Docs pin rotated in the same change);
  `docs/upgrade/v1.md` speaks "pre-1.0", not "pre-C7", the README Further
  reading links the manual and the development guide, and the internal CI
  baseline file's orphan-ness was found already cured (it is linked and
  self-labelled).
- **Reading convention (m26).** The CHANGELOG's how-to-read note gained a
  third clause: stamps record when an entry was written, so stamps inside
  `[Unreleased]` are grouped by batch, not date-sorted. No entry moved.
- **Deferred (m21).** Mixed British/American orthography across doc files
  is real (user docs are consistently `-our`, dev docs consistently `-or`)
  but unifying the estate one way is an owner style call touching
  test-pinned phrases — registered, untouched.

Gates: full suite 3522/21719 held, Docs subset green, phpstan prod+tests
[OK], phpcs both configs clean, i18n gates green.

### Fixed — review m6-m13 (minors batch 2: documentation truth pass) — 2026-11-03

- **m6.** The global `R` row's parenthetical "(r works there too)" was
  ambiguous about where `r` actually works: the home rails answer `R` only,
  the library grid answers both — the row says so now, scoped per screen.
- **m7.** `docs/upgrade/v1.md` pointed new users at `/auth/signup`, a route
  that has never existed (404) — the shipped registration endpoint is
  `POST /api/v1/auth/register`, spelled from `ApiClient`.
- **m8.** The README status paragraph opened "Working today: log-in" across a
  line wrap — invisible to prose greps, visible to the house vocabulary law
  (sign in / sign out everywhere, M-CONSOLE-89). It signs in now.
- **m9.** `docs/i18n.md` named the hardcoded-guard's list `$FILES`; the
  script spells it `$files`. (The review's second coordinate had drifted —
  one occurrence on disk.)
- **m10.** Container guidance existed nowhere. A "Running inside a container"
  troubleshooting section states the truth: `watch` is headless and
  container-native, `run` needs `-it` plus an explicit UTF-8 locale,
  graphics protocols rarely survive the emulation chain (halfblock is the
  right choice there), config/poster-cache persist via a mounted
  `XDG_CONFIG_HOME`. No Dockerfile is claimed — the repo has none.
- **m11.** `docs/terminal-graphics.md` mislabelled two protocol headers:
  the iTerm2 section called `ESC ]1337;…` a "DCS sequence with the `i`
  parameter" while its own example is an OSC string (and the vendored
  renderer says OSC 1337); the Kitty example opened `ESC [ G` (a CSI-G —
  the wrong introducer) where the protocol, and the vendored renderer,
  use an APC string `ESC _ G`. Both sections now match the code they
  describe.
- **m12.** Three troubleshooting spots hardcoded `~/.config/phlix/` while
  the Configuration section had just established the XDG precedence — an
  `rm -rf` recipe that deletes nothing (or the wrong tree) for
  `XDG_CONFIG_HOME` users. Token and poster-cache steps now route through
  the paths `phlix doctor` prints.
- **m13.** The README quickstart never said how a first-day user gets an
  account: it now names the `s` → Register path on the sign-in form,
  the pending-approval behavior, and the admin fallback — mirroring the
  manual's registration section.

### Fixed — review m1-m5 (minors batch 1: census, gate, aliases, version line) — 2026-11-03

- **`Screen/ (79 files)` → 84, with a tripwire (m1).** The dev guide's
  tree comment drifted five landed files behind (exact when written,
  nothing covered it since). Re-derived and pinned:
  ScreenGuideDocsTest now counts `src/Screen/*.php` at runtime and fails
  the comment if they diverge — measure-at-red convicted the probe value
  79 verbatim before restore.
- **doctor was silent about the client's own version (m2).** A "which
  build is this?" question had no diagnostic answer; `phlix doctor` now
  leads the dump with `phlix version: 1.0.0 (rolling master stamp, not a
  release)` — the M8 truth, parsed-not-restated pin added
  (`testDoctorReportsTheClientVersionStamp`). The build-metadata half of
  the finding (per-build SHA in the version string) would reshape the
  release pipeline and `version`'s one-line script-parsable contract —
  deferred with the M8 family as an owner call.
- **`phlix frame --mode=half` exited 1 with an exception dump (m3).** The
  single shared `$KNOWN_MODES` list let sugar-image-only words (`half`,
  `ansi`, `quarter`, `chafa`) through the flag gate, and sugar-video's
  `Mode::from()` turned them into a ValueError caught by the outer
  handler — the generic-exception code for a textbook usage error, the
  exact violation the gate exists to prevent. The gate is now per-command
  (`$POSTER_MODES`/`$FRAME_MODES`): frame refuses the four with exit 2
  naming the command, poster/run keep them. `frame`'s usage arm now
  spells the full nine canonical names it resolves (it under-promised
  five); the structural pins (BinPhlixTest scan law,
  TerminalGraphicsDocsTest column-0 pin, guide-sentence pin) rotated in
  the same change and +3 behavioural tests prove both directions.
- **The `--mode` accepted surface was folklore (m4).** Bare trailing
  words, the three flag forms, `auto` and the sugar-image aliases were
  named on at most one surface. HELP_TEXT's render-modes block and the
  manual's Render-modes section now carry the forms + the run/poster-only
  alias set + frame's refusal, matching the gate.
- **`KeyMsg as KeyMessage` dialect split (m5).** The two stragglers
  (SharedWithMe, InviteLinks) import the class plainly like the other
  53+ screens; zero behavior change, zero test refs to the alias.

### Fixed — review M19+M20 (two sentences that couldn't be true) — 2026-11-03

- **“deleteing” (M19).** The collection deletion confirmation built its
  sentence by suffixing `-ing` onto the action word — and the only action is
  `delete`, so the ⚠️ prompt read “Type 'delete' to confirm deleteing '…'”.
  `CollectionPendingAction::prompt()` now authors the sentence per action
  like its `PlaylistPendingAction` sibling — and joins the sibling in
  echoing the typed prefix, the family's visible contract (without it, the
  prompt asked for keystrokes that never appeared on screen). Two tests
  pin the shape, unnamed-collection fallback included.
- **“Active (not connected)” (M20).** The relay panel titled a configured
  but down tunnel with a label that refuted itself. Sibling DTOs spell
  liveness as Running/Stopped or Enabled/Disabled — never both at once.
  The state is now “Enabled (offline)”: config says enabled, liveness says
  offline, no contradiction. The DTO test's old-label pin rotated with the
  sanctioned behavior change; `Connected`/`Disconnected` arms untouched.
- **Measured.** Suite 3517 / 21,693 / 0F (+2/+4 exact); phpstan prod and
  tests [OK]; phpcs both configs rc 0; i18n gates rc 0.

### Fixed — review M18 (the library error screen was a trap) — 2026-11-03

- **The trap.** Any failed first load paints an error frame that `view()`
  short-circuits on — and neither the manual refresh (`R`) nor a later
  successful fetch ever cleared it. The retry really refetched (cache
  invalidated, generation bumped, data landed, grid populated), yet the user
  stayed buried under the stale sentence forever, with no feedback that
  anything had happened. Backing out and re-entering was the only escape.
- **The cure.** `refresh()` now clears the error — the retry shows the
  loading skeleton again, and a second failure replaces the prose — and
  `onRange()` clears it whenever data of the current generation arrives, so
  the other refetch paths (search, filters) escape the frame too without
  touching the transient-failure law (a scroll-time error still toasts and
  leaves a populated grid intact, unchanged pins green). `SearchScreen`'s
  byte-identical `onRange` (the M-CONSOLE-37 twin) moved in lockstep — same
  line, family kept single-sourced, fingerprint re-pinned from the measured
  census — not a loosened ratchet.
- **Measured.** Two regression tests (retry escapes the frame; a successful
  load after an error replaces it) — both convict verbatim on the parent
  worktree. Full suite 3515 tests / 21,689 assertions / 0 failures
  (+2/+7 exact); phpstan prod and tests [OK]; phpcs both configs rc 0.

### Fixed — review M17 (`phlix poster` default flooded the terminal) — 2026-11-03

- **The flood.** The poster spike's unforced mode ran `Mosaic::auto()` — the
  vendored terminal probe — and on tmux/generic hosts the probe returned a
  decorated renderer whose bytes were not a cell grid: `poster t.png 10 6`
  emitted 1,360 lines (619 KB) with 40 glyphs on the first line of a 10-cell
  box, then uncolored `▀`-runs with no escape sequences at all. With no size
  args: 93,640 lines / 157 MB in 0.6 s. Every explicit mode rendered the
  exact Fit grid on the same input. The manual already advertised halfblock
  as “(default) … The fallback everywhere” — the TUI grid honored that, only
  the CLI spike's default didn't.
- **The cure.** `MosaicFactory::forMode(null|'auto')` now selects
  `Mosaic::halfBlock()` — the same safe-default policy `forPosterGrid` uses —
  so the unforced render path cannot misprobe. Graphics protocols stay one
  explicit `--mode=sixel` away. Terminal *reporting* keeps the probe where
  it's honest work: `doctor` still delegates to `Mosaic::auto()` through
  Capabilities (its Docs pin untouched).
- **Pinned.** `MosaicFactoryTest`'s shape-only “detect instead of throwing”
  test rotated to the protocol pin the review asked for (`auto`/null ≡
  halfblock); parent worktree convicts verbatim — seen `tmux(halfblock)`,
  expected `halfblock`. README and PosterSpike prose brought to the new
  truth; the Docs suite re-greened on the changed surfaces.

### Fixed — review M16 (modifier chords typed themselves into destructive confirmations) — 2026-11-03

- **The hole.** M-CONSOLE-65 established the law — the terminal reports the
  printable rune under `ctrl`/`alt` too, so modifier-free typing only feeds
  text buffers — and four surfaces complied. The follow-up review caught
  eleven more that didn't: the typed-word confirmations guarding destructive
  actions (playlist delete, collection delete, duplicate merge, library
  delete-all, server restart, plugin update), the library create-form field,
  and the plain-letter command arms on Admin Settings, its two byte-identical
  twins (Admin Plugin Detail, Admin Transcoding — the M-CONSOLE-37 ratchet
  caught the peel and all three moved together) and Settings (Alt+l logged
  out, Alt+s bounced to the servers screen). Ctrl+D mid-typing quietly
  completed “delete”; an alt chord was one accidental combination from an
  irreversible admin action.
- **The cure.** Every typed-append arm now demands `!ctrl && !alt`; the
  confirmation fall-through in the update screen bails on any non-modifier-
  free Char (Space included — the confirm word has none, parity with the
  sibling confirmations); the command arms read through a shared
  modifier-free precondition.
- **Pinned.** `ModifierTypingGuardTest` (source-level, the house shape)
  grew from four surfaces to eleven; two behavioral proofs show a
  ctrl/alt-typed confirmation word never reaches the buffer. The M-CONSOLE-37
  family fingerprint rotated to the measured post-fix hash — same count,
  three identical members — not a loosened ratchet.
- **Measured.** Full suite 3513 tests / 21,682 assertions / 0 failures
  (+2 tests / +9 assertions exact, all of them the new pins); phpstan prod
  and tests [OK]; phpcs both configs rc 0; i18n gates rc 0.

### Fixed — review M15 (raw throwable text reached the render surface) — 2026-11-03

- **The leak.** `ExceptionSentences` is the codebase's declared chokepoint
  (wire prose passes through, transport/program text is curated down to one
  human sentence, everything flattened to a single ≤160-cell line) — but
  only four files consumed it. Forty-four arms across 23 screens, plus the
  pairing-wizard callbacks and the register fallback, displayed raw
  `$e->getMessage()`: `SQLSTATE[...]` strings, curl socket prose and vendor
  type errors rode red toasts, and multi-line server text — newline is
  preserved by `Coerce::untrustedForDisplay`, toast height is a line count
  — could shift one-line frames out from under the renderer.
- **The cure.** Every displayed arm now routes through
  `ExceptionSentences::sentence()` or `::composed()`; the register default
  clause gets the wire clamp it always lacked; the two error-line renders
  without a length budget (library/detail, player) gained the same
  `Truncate::withEllipsis` budget the rest of the codebase uses. Classification
  probe arms (`str_contains` reads) stay as they must. One curated exception,
  `DownloadException` (app-authored, single-line failure prose), keeps its own
  message by design — the chokepoint's own doctrine prefers a screen-curated
  sentence over the generic one.
- **Bonus defect cured.** The download-failure composition said
  “Download failed: ” in BOTH the arm and the consumer — users saw the clause
  twice on every failed download. The arm now supplies a bare sentence; one
  prefix, once.
- **The law is pinned.** New `ExceptionProseDisplayGuardTest`: a structural
  scan of `src/Screen/` fails on any displayed `->getMessage()` that is not
  sanitized or a probe, with the one exemption carried alongside its
  proof-of-shape, plus a census floor keeping the chokepoint live.
  Mutation-probed: re-raw one CastScreen arm = the guard reddens naming the
  line; restored = green.
- **Measured.** Full suite 3511 tests / 21,673 assertions / 0 failures
  (+2 tests / +89 assertions exact); phpstan prod and tests [OK]; phpcs both
  repo configs rc 0; i18n hardcoded + catalogs gates rc 0. No old test pinned
  a leak — every screen test asserts through faked curated exceptions.

### Fixed — review M14 (rating-picker number keys lied) — 2026-11-03

- **The defect.** The manual, the picker's own hint and the handler comment
  all say the number keys **directly select** (`1` clears, `2`–`6` give
  1–5 stars) — but the code looped `right()` from wherever the cursor
  happened to sit, and `open()` pre-seeds the cursor to the existing
  rating. With a stored 6/10 (cursor on three stars), pressing `2`
  produced four stars. The keys were relative offsets wearing direct
  selection's clothes; no test had ever pressed a number key.
- **The cure.** `UserRatingPicker::toCursor()` (absolute, clamped) replaces
  the loop in `DetailScreen`'s number arm, so prose and code finally
  describe one machine. New pin `testNumberKeysSelectAbsolutelyFromAPre`
  `SeededCursor` walks `2`/`1`/`6` from a pre-seeded cursor; measure-at-red
  on a parent worktree: the old code fails it on the `2/10` readout.
- **Measured.** Full suite 3509 tests / 21584 assertions / 0 failures
  (15 dep-skips + 15 deprecations pre-existing); phpstan prod+tests [OK];
  phpcs repo configs rc 0; i18n gates green (no catalog touched).

### Changed — review M12 (product image at the front door) + M13 deferral — 2026-11-03

- **M12.** The animated render-modes tour (`docs/images/modes.gif`) lived at
  ~line 277 — the first product image a visitor met was below the fold. It
  now sits directly under the opening feature paragraphs, and the Render
  modes section points back at it ("the animated tour above").
- **M13 deferred (with reason).** The requested 2-sentence intro / single
  census / relocated Status block is exactly the surface the deliberate
  anti-undersell guards pin: `ReadmeFeatureIntroDocsTest` token-parses the
  live palette registry out of `App.php` and requires the README **feature
  intro** to enumerate every label (the M-CONSOLE-29 cure), and
  `PlayerKeyDocsTest` narrative-pins the Status blockquote's feature areas.
  A restructure that drops or relocates those censuses needs a coordinated
  rotation of several guard suites and an editorial decision about what the
  front page should say — owner territory, logged for the close report.

### Changed — review M7–M11 (reading the changelog, version truth, i18n coverage, the phantom pointer, hub vocabulary) — 2026-11-03

- **M7 (partial) / M8 — how to read this file.** A note under
  `[Unreleased]` now states the two conventions the October campaign created:
  the `###` blocks here are campaign worklogs (ticket ids included), and the
  `## [1.0.0] - 2026-08-08` section below is a **version stamp, not a
  release** — commit `8a45df1` bumped `PHLIX_VERSION` and this heading, but
  no `v*.*.*` tag was ever cut (verified: `git ls-remote --tags origin`
  shows only the rolling `latest`). A full restructure — user-visible lines
  only, worklogs relocated — is **deferred to the owner**: this file is
  written under a verbatim-history law (corrections ride forward, nothing
  gets rewritten or deleted), and unwinding ~3,700 lines of campaign record
  under one heading is an owner call, not a fix-lane edit.
- **M9 — the manual's Languages section now admits partial coverage.** The
  seven catalogs serve the browse/detail/playback surfaces; the sign-in,
  registration, settings, server-management, album/photo and hub-sharing
  screens and the typed-confirm prompts are still hard-coded English — the
  same list `docs/i18n.md` keeps under “Remaining Screens” (measured:
  `Lang::` is absent from every named screen).
- **M10 — the `a`/`r` notices stopped pointing at a screen that does not
  exist.** `ADD_ITEM_NOT_IMPLEMENTED` on both list screens said “Add/remove
  items from the collection/playlist detail screen” — the console has no
  membership surface on Detail at all. Both now read “Item add/remove
  happens on the server web portal — not in the console.”, matching the
  manual row (which lost its “the notice is a mislabel” parenthetical) and
  the rotated `CollectionsClaimsDocsTest` pin. The `Lang::t()` half of the
  review is **deferred**: the notice is English-only today, and routing it
  through the catalogs means authoring values in six non-English locales —
  owner-gated wording.
- **M11 — new “Where does this fit?” section** in the manual defines server,
  hub and relay once, labels the direction of Shared With Me (incoming) vs
  Federation Shares (outgoing) vs Invite Links, links the `watch` section,
  and states that SyncPlay parties are hub-unrelated.

### Fixed — review M4–M6 (accessibility-doc truth: Nocturne colours, resize, charset) + batch-1 changelog debt (C1, M1, M2) — 2026-11-03

- **M4 — “Nocturne carries no colours at all” was false.** The manual
  conflated the two chrome tokens (accent/muted — those are `null`, and the
  ThemeTest pin named “carries no colour tokens” covers exactly that) with
  the content-widget palette: Nocturne emits the historical hexes for rating
  stars (`#ffcc00`), recommendation badges, card titles, the danger mark
  (`#ff6666`) and the six-hue avatar ramp. The Accessibility paragraph now
  distinguishes colourless chrome from coloured widgets and states what
  suppression actually does (colour drops, bold survives).
- **M5 — live resizing was documented nowhere.** A bullet in Accessibility
  records the shipped behavior: the terminal's size signal re-flows the
  whole screen stack (including navigated-away screens, the palette and open
  overlays), and a poster grid that grows fetches the newly revealed cells
  immediately (`App::resized` threads those commands).
- **M6 — “universal fallback” is universal in colour, not in glyphs.** The
  block-drawing ramp (▀ ▘▝▖▗ ░) and the UI punctuation (`⏎`, `›`, ` … `,
  rating/danger marks) need a UTF-8 locale. The four claim sites — the
  console manual's cell-mode table (plus a new charset paragraph), the
  README requirements bullet and mode table, and the terminal-graphics
  protocol table — now say so; `--mode=ascii` switches only the poster ramp.
- **Changelog debt.** Batch 1 landed without entries: **C1** (production
  phpstan gate green again — nested inline arrow factories hoisted to named
  methods, runtime behavior byte-identical); **M1** (signal exits —
  `pkill phlix`, `kill -TERM`, a closed terminal — now tear the player down:
  ffplay/mpv/ffmpeg children and music/audiobook sessions used to be left
  holding the audio device; the Ctrl-C and palette-quit arms shared the same
  teardown and the three vendor-handled signals did not); **M2** (`watch`'s
  hub relay-token mint failing without ext-curl is now a named hint with the
  `--relay-token` escape hatch instead of a silent generic failure, and the
  “ext-curl is only for diagnostics” claims in README/manual/release notes
  were corrected — the mint uses curl on every reconnect).

### Fixed — review M3 (Downloads invisible in the manual) + M2 follow-up (ci-baseline coordinate rotation) — 2026-11-03

- **The defect.** README headlines item **downloads** (:18) and spells `d
  download` in its key list (:173), the code ships (`src/Download/`, the
  `detail.hint` footer carries the key in all seven locales) — but the user
  manual never mentioned the feature: no Key-features bullet, no `d` row in
  the Media-detail key table, no section anywhere; only the
  `PHLIX_DOWNLOAD_DIR` environment row existed. Colour-free documentation
  hunt dead-ends for a shipped capability.
- **The cure (`docs/clients/console.md`).** Key-features bullet (detail-screen
  `d` + the book copyable-URL complement); `d` row in the Media-detail table;
  and a `### Downloads` section between Watching & ratings and Screens,
  written from disk truth: signed-URL fetch then save to `PHLIX_DOWNLOAD_DIR`
  (default `~/Downloads`), toast progress/completion, partial cleanup on
  failure, `0700`-created directory / `0600` files (existing directories
  untouched), 64 GiB ceiling (`DownloadService::MAX_DOWNLOAD_BYTES`), and
  books deliberately URL-copy-only (`BookDetailScreen::DOWNLOAD_HINT`).
- **M2 follow-up (`docs/steps/ci-baseline-C9.md`).** The M2 build.yml release
  body gained one line, shifting everything below it: `release-latest`
  heading now cites `build.yml:76-138`, `release-tag` `140-223`, the
  Tag-vs-version step `179-202`, Publish step `204-221`, and the second
  `Verify SHA256SUMS` anchor citation `173-177` — all rotated in one pass,
  `CiBaselineClaimsDocsTest` green again (it had gone red exactly as designed).
- **Measured.** Docs filter 131/688 OK; full suite 3508 tests / 21579
  assertions / 0 failures (15 dep-skips + 15 deprecations pre-existing);
  phpstan prod+tests [OK]; phpcs repo configs zero errors, warnings unchanged
  (1+3 pre-existing class); i18n gates green (no catalog touched).

### Fixed — M-CONSOLE-31 review-carried MINOR: assertion-count forward-correction `17017`→`17005` for the 2026-10-29 manual-linking entry — 2026-10-31

- **The defect.** The 2026-10-29 entry "console manual linked from the
  README" (review console__newcomer, M-CONSOLE-31) records its Measured
  bullet as full suite `16999→17017` assertions. The post-cure figure is a
  phantom: the independent review (`M-CONSOLE-31__r1`, verdict SHIP)
  measured **3202 tests / 17005 assertions** at anchor `e85d41a4` in two
  clean serial runs — +6 over the confirmed `16999` parent baseline, exactly
  the new pin's own assertion count — and the direct child `9cd33c2`
  independently corroborates, recording its pre-baseline as
  `17005→17239`. The fix log carried the same internal inconsistency: its
  pin row discloses 4 tests / 6 assertions while its totals row claimed +18.
  The entry's test counts (`3198→3202`), skipped 9 and deprecations 13→14
  lines are true and stand unchanged.
- **The correction.** The authoritative post-cure figures for `e85d41a4`
  are **3202 tests / 17005 assertions** (skipped 9, deprecations 14). Per
  the verbatim-history law the historical entry is not rewritten; this
  forward entry is the record's amendment. Re-verified at today's tip:
  `ManualLinkingDocsTest` measures 4 tests / 6 assertions green, and a
  repo-wide grep shows the stale `17017` survives only inside the
  historical entry this commit disavows. An append-only currency
  annotation was likewise recorded on the estate fix log
  `.reviews/fixlog/M-CONSOLE-31__fix.md`.
- **Gates.** Docs-only commit: `CHANGELOG.md` alone, no `src/`, no
  `tests/`, no docs or catalogs. No test reads the root CHANGELOG (grep of
  `tests/` — the file is exempt from the prose-scan families), so the suite
  is inert by diff; targeted `ManualLinkingDocsTest` re-run green (4/6).
  Historical CHANGELOG verbatim, forward entry prepended
  [review M-CONSOLE-31__r1 carried MINOR].

### Fixed — rider W22 R-CONSOLE-22: law 5 of `TerminalGraphicsDocsTest` gains the docblock word on its mention-form tolerance — the word-boundary regex is deliberately satisfied by unbackticked doc mentions (the Architecture diagram's box text counts), because the law guards name presence, not typography — 2026-10-30

- **The ask.** M-CONSOLE-49__r1 non-blocking note, queued as rider
  R-CONSOLE-22: "Law 5 `\b` regex is satisfied by unbackticked mentions
  (diagram box text counts) — deliberate tolerance, worth a docblock word
  only." Condition checked first per the CON-19/21 model: no R-CONSOLE-22
  landing on origin/master (`git log --grep` empty), `git log -S` for the
  ask's exact strings ("unbackticked", "worth a docblock word") empty, and
  no tolerance note anywhere in tests/Docs or docs at tip — not landed.
- **The cure.** Exactly the ask's scope — a note on the law's own method:
  `testEncoderClassesTheDocNamesStillExist` gains a docblock recording the
  tolerance and its reason — the law's duty is that every class the poster
  pipeline is built on stays NAMED in the doc (the vendor-rename and
  doc-sweep alarm this file exists for), not how a mention is typeset, and
  ASCII-art columns cannot carry backticks without tearing the diagram's
  alignment. The note states the measured tip truth: no mention form is
  load-bearing alone today — all twelve `CITED_CLASSES` names carry a
  backticked prose mention, and the Architecture diagram's boxes
  independently satisfy seven of them (measured: `grep -w` over the fenced
  block: MosaicFactory, Mosaic, ImageSource and the four contiguous
  renderer names; HalfBlock/QuarterBlock split across box lines, so those
  ride prose only). Docs untouched; zero behavior change.
- **Gates.** Comment-only change, every count held from tip and re-
  measured with the CHANGELOG entry in place: FULL serial 3501 tests /
  21558 assertions / dep-15 / skip-15, exit 0, IDENTICAL before and after
  (targeted file 8 tests / 60 assertions green both sides); phpstan prod
  shows only the inherited AdminClient:2697 return.type pin (do-not-fix,
  src/ untouched), phpstan-tests [OK]; phpcs repo tests config AND bare
  PSR12 on the changed file both rc 0; i18n hardcoded + catalogs gates
  rc 0, no catalog touched. No new test methods — the eight-law census is
  unchanged (law 5's bullet untouched; the note rides the method).
  Historical CHANGELOG verbatim, forward entry prepended
  [review riders W22].

### Fixed — rider W21 R-CONSOLE-21: the Architecture diagram's mode edge no longer compresses the chronology — argv parsing runs at bin/phlix top level and buildContainer only CONSUMES the parsed mode — the label mirrors the two-step phrasing the CHANGELOG already states, and law 6 pins both sides — 2026-10-30

- **The ask.** M-CONSOLE-49__r2 minor N2, queued as rider R-CONSOLE-21:
  "edge label 'parsed at container build' compresses chronology — argv parse
  runs at bin/phlix top level (:612-622) and the parsed $mode is CONSUMED in
  buildContainer (:109). The CHANGELOG states it exactly right ('parsed from
  CLI argv and consumed at container-build time'); diagram prose could mirror
  the two-step phrasing." Condition checked first: no R-CONSOLE-21 landing on
  origin/master, and `git log -S` shows the compressed label was introduced
  together with the diagram re-root commit `74175be` and still lived at
  `docs/terminal-graphics.md:85-86` at tip. Coordinates re-verified against
  current code before curing (the review's line numbers are the 74175be era):
  the parse is column-0 file-scope code today at `:653` (`$KNOWN_MODES = [`),
  `:657` (the `--mode` flag `foreach ($argv ...)`), `:669`/`:675`; the
  consumption is `MosaicFactory::forPosterGrid($mode)` at `:110`, inside
  `buildContainer()` (fn `:94`), reached only from the selftest arm (`:144`)
  and the top-level `run` dispatch (`:787`) — after the parse block has run.
  The "no screen yet" nuance the r2 review validated stays true.
- **The cure.** The edge label now reads, in three lines:
  `parsed from CLI argv →` / `consumed in buildContainer` /
  `(mode string; no screen yet)` — the two verbs in their true order with
  their true locations, naming the real function `buildContainer` rather
  than a hyphenated abstraction, and keeping the payload name and the
  no-screen note. Docs-side only: no other README/docs surface carries the
  compressed phrasing (the only other "parsed at" hits —
  `src/Api/SyncPlay/HubRelayConsumer.php:38` and historical CHANGELOG rows —
  are a different boundary and verbatim history).
- **Tests.** `TerminalGraphicsDocsTest` law 6 (the diagram-edge tripwire,
  extended by riders R-CONSOLE-20/21 as the docs-truth family for this file —
  pattern of `testFallbackProseIsDelegationTrue`'s fiction bans) gains three
  pins with measure-at-red attribution: the doc must not contain the literal
  `parsed at` (the compressed label reddens it alone, failure named at the
  ban, 1 test/6 assertions), the two-step label must sit on adjacent lines
  matching `parsed from CLI argv` then `consumed in buildContainer` (a
  reworded-away revert still reddens: 7 assertions, named), and code-side
  `bin/phlix` must start the mode parse as a column-0 statement
  (`\n$KNOWN_MODES = [`) — a parse hoisted into function scope breaks the
  whitespace literal (isolated probe: only the code mutation, named failure).
  Cured law passes 1 test / 11 assertions (+3 exact); FULL serial
  3501/21555 → 3501/21558 (test count held — no new method; the +3 are the
  three new asserts inside law 6), dep-15/skip-15 held, exit 0; the header's
  eight-law census is unchanged (law 6's bullet gained the chronology
  sentence). phpstan prod shows only the inherited AdminClient:2697
  return.type pin; phpstan-tests [OK]; phpcs repo tests config and bare PSR12
  on the changed file both rc 0; i18n hardcoded + catalogs gates rc 0 — no
  catalog touched. Historical CHANGELOG verbatim (the :662 row the rider
  praised as correct is left exactly as written), forward entry prepended.

### Fixed — rider W20 R-CONSOLE-20: the Architecture diagram's factory box no longer truncates into a phantom symbol — `Mosaic::forPosterGrid($mode)` was never a real symbol; under the `MosaicFactory` header the line reads `forPosterGrid($mode)`, and law 6 now bans the invented prefix — 2026-10-30

- **The ask.** M-CONSOLE-49__r2 minor N1, queued as rider R-CONSOLE-20:
  "diagram box line 2 reads `Mosaic::forPosterGrid($mode)` — no such symbol;
  the method is `MosaicFactory::forPosterGrid` (box header disambiguates;
  box-width truncation) … a future polish should drop the `Mosaic::` prefix
  or spell the real class." Condition checked first: no R-CONSOLE-20 landing
  on origin/master, and `git log -S` shows the phantom was introduced by the
  diagram re-root commit `74175be` itself and still lived at
  `docs/terminal-graphics.md:89`. Symbol re-verified against current code:
  `forPosterGrid(?string $mode): Mosaic` is a static of
  `Phlix\Console\Media\MosaicFactory` (src/Media/MosaicFactory.php:71, unmoved
  since the review era); the vendor `SugarCraft\Image\Mosaic` it returns has
  no such method — the other `Mosaic::` mentions in the doc (`render`,
  `isInline`, `auto`) are all real vendor symbols and stay.
- **The cure.** The box is 30 columns wide and `MosaicFactory::forPosterGrid($mode)`
  needs 35, so spelling the class outright would break every box in the
  diagram; the rider's primary direction — drop the `Mosaic::` prefix and let
  the header carry the class — keeps the geometry: line 2 now reads
  `forPosterGrid($mode)`, and box header + method line compose to the true
  symbol. Docs-only on the prose side; the diagram's edges and the bin/phlix
  call site were already code-true (that is what r2 adjudicated).
- **Tests.** `TerminalGraphicsDocsTest` law 6 (the diagram-edge tripwire that
  introduced the phantom) gains its symbol-truth ban: the doc must not contain
  the literal `Mosaic::forPosterGrid` — a re-truncated box line reddens there,
  and the exact literal keeps a future fully-spelled `MosaicFactory::…` green
  (no substring collision). Measure-at-red: the new assert failed alone on the
  unfixed doc (1 test, 5 assertions, failure named); after the cure the law
  passes 1 test / 8 assertions (+1 exact). Suite 3501/21554 → 3501/21555 full
  serial, dep-15/skip-15 held, exit 0; no new test method, so the header's
  eight-law census is unchanged (law 6's bullet gained the symbol-truth
  sentence). phpstan prod shows only the inherited AdminClient:2697
  return.type pin; phpcs repo src/tests configs 0E on the changed file and
  bare PSR12 zero-new; i18n 6×68 parity + hardcoded gate pass — no catalog
  touched. Historical CHANGELOG verbatim, forward entry prepended.

### Fixed — rider W18 R-CONSOLE-18: the detail screen now SHOWS its rating picker — view() composites the open overlay over the frame it captured, and a live picker rescales with the terminal — 2026-10-30

- **The ask.** M-CONSOLE-48__r1 INFO row, banked into the minors
  accumulator and queued as rider R-CONSOLE-18:
  "UserRatingPicker::render() has zero production callers — picker never
  composited (pre-existing display defect)." Condition checked first: no
  R-CONSOLE-18 landing on origin/master, and at tip `efde521` the state machine
  was fully alive — 'r' opens `UserRatingPicker`, `handleKey` routes EVERY
  subsequent keystroke through `handleRatingPickerKey` (←/→, 1-6, Enter, Esc)
  and Enter commits via `applyRatingSelection` — while `view()` never called
  `$this->ratingPicker->render(...)`. Pressing 'r' entered an invisible capture
  mode: keystrokes vanished into a cursor nobody could see, and the user was
  left guessing what Esc had cancelled.
- **The cure.** Two arms, both mirroring the PlayerScreen overlay law (base
  frame; each open overlay renders over it): (1) `view()` now computes the
  screen's own frame through a new private `baseFrame()` (the four existing
  arms verbatim) and composites an open picker over it via
  `UserRatingPicker::render($frame, $this->theme())` — dim Veil + centred box,
  the idiom the player's whole overlay-menu set already follows. (2) `onResize` rescales an
  open picker with `resizedTo($cols, $rows)` before anything else, because a
  composited box frozen at a 30-col width on a 24-col terminal is a torn
  render — the stale-dims bug was harmless only while nothing rendered.
  The picker class itself is untouched; no new strings; no catalog rotation.
- **Tests.** +8 cases in `DetailScreenTest` (suite 3493/21518 → 3501/21554,
  dep-15/skip-15 held, exit 0): the closed frame carries no overlay (control);
  'r' composites box, hint and star field over a still-visible leaf; an
  existing user rating opens pre-selected; an arrow move is VISIBLE in the
  rating readout; the visible picker swallows 'p' (no playback starts behind
  the overlay); Enter commits and withdraws; Esc closes without dispatching
  anything (no fall-through to Esc-navigation); WindowSizeMsg rescales the
  live box (30 → 20 at 24 cols). Measure-at-red at parent `efde521`: 7 of 8
  red — only the closed-frame control is green, which is exactly the
  no-regression pin.
- **Adjacent findings (disclosed, NOT fixed — minors accumulator).**
  (1) The picker's 1-6 direct-select calls `right()` N−1 times from the LIVE
  cursor — a relative move that contradicts its own docblock ("directly select
  a position") and the hint it now prints; it becomes reachable precisely
  because this cure makes the picker visible. (2) The 46-cell hint overflows
  `MAX_WIDTH = 30` and wraps across two box lines with inter-word spacing
  collapsed — copy-vs-box-width mismatch, cosmetic. (3) All picker strings are
  unconverted English; i18n adoption of this widget is a separate
  feature-level item.

### Fixed — rider W17 R-CONSOLE-17: composer.json now declares ext-intl + ext-mbstring — src has been living on them and the production lock already enforced them hard — 2026-10-30

- **The ask.** M-CONSOLE-47__r1 minors-accumulator row, queued as rider
  R-CONSOLE-17: "composer.json should declare ext-mbstring + ext-intl
  (pre-existing; live mb_*/Width usage in src)." The "pre-existing" clause
  dates the defect (it predates the M47 truncation cure that surfaced it) —
  the ask text is directive, so the rider cures. Condition checked first:
  no R-CONSOLE-17 landing exists on origin/master and the gap was live at
  tip `4ab1a85`.
- **Live-usage evidence.** ext-mbstring: 18 direct `mb_*` call sites across
  12 src files (mb_strlen ×8, mb_substr ×6, mb_strtoupper ×2, mb_str_split
  ×1, mb_convert_encoding ×1 at `App.php:1219`). ext-intl: no direct Intl
  call in src, but the `Width::` display-cell authority is used at 70+ sites
  in 20+ src files (Chrome, AdminLogs, Detail, PhotoViewer, MetricsOverlay,
  Truncate, …) and its vendor guarantee executes `grapheme_extract` — ICU,
  i.e. ext-intl — with the non-ICU branch documented as "a documented seam,
  not a supported path"; `sugarcraft/sugar-core` hard-requires `ext-intl`.
  Nothing unused declared: ext-gd already was, and ext-ffi/ext-json stay
  owned by their vendor packages' own requires, not console-direct use.
- **The cure.** `"ext-intl": "*"` + `"ext-mbstring": "*"` added to `require`
  after ext-gd (sort-packages order), `composer update --lock` rotated the
  lock surgically — content-hash and the root `_meta.platform` echo only,
  zero package changes. The +2-line composer.json shift reddened the
  `CiBaselineClaimsDocsTest` coordinate tripwire over
  `docs/steps/ci-baseline-C9.md`; the doc's `composer.json:18-33,41`
  citation re-anchored to `20-35,43` in the same change (measure-at-red,
  not ignored).
- **CI install posture — no gate weakened.** No workflow anywhere runs
  `--ignore-platform-reqs`, and every install leg already enforces BOTH
  extensions through the production lock today: `league/commonmark` and
  `sugarcraft/sugar-image` hard-require `ext-mbstring` and `sugar-core`
  hard-requires `ext-intl` with no virtual provider in the prod tree (the
  polyfills that provide them are dev-only). Current CI green is therefore
  empirical proof the ubuntu-26.04 runners ship both, so the root
  declaration cannot break any leg — including the build.yml
  `composer install --no-dev` phar leg. The release-note bodies in
  build.yml already advertise ext-mbstring + ext-intl to PHAR users;
  composer.json now matches its own published promise.
- **Gates.** FULL serial suite in one venue: tip `4ab1a85` 3493/21516 →
  cure 3493 tests / 21518 assertions, dep-15/skip-15 held, exit 0; the +2
  is attributed by a per-test junit diff to
  `VendorPatchesDocsTest::testComposerJsonPatchToolingAbsenceIsDerivedAndMirroredInProse`,
  which scans every `require` key with a `/patch/i` negative assertion —
  two honest new entries, two more green scans. `composer validate
  --strict` rc 2 (out-of-date lock) before rotation, rc 0 after. phpcs both
  repo standards exit 0; bare PSR12 on changed files N/A (this change
  touches no PHP file). i18n: catalogs 6×68 parity + hardcoded gate pass,
  no catalog touched. Historical entries verbatim; this forward entry
  prepended. No PHAR built locally.

### Fixed — rider W16 R-CONSOLE-16: the M43 backspace battery gains its headline CJK case — one provider row for 会議室, the 3-byte BMP width the 2- and 4-byte pins previously only bounded by sandwich — 2026-10-30

- **The ask.** M-CONSOLE-43__r2 (non-blocking note): "No dedicated CJK test
  case despite the item's headline example — subsumed by codepoint semantics
  and bounded by 2B/4B pins; if a rider lane ever touches this file, add one
  line to the provider." Condition proven on disk: `src/Ui/SyncPlayModal.php`
  was touched by later cures after the M43 landing (`65a31fa` M42 display
  width, `0c78bfd`/`b2ee856`/`84c03d6` minors clusters) while
  `combiningSequenceProvider` still carried only the 2-byte accent, the
  combining acute and the ZWJ rows — no 3-byte case existed anywhere in
  `tests/` (CJK grep rc=1). No labeled R-CONSOLE-16 landing existed.
- **The cure.** One dataset row, exactly as the review prescribed: `'cjk
  characters' => ["\u{4F1A}\u{8B70}\u{5BA4}", "\u{4F1A}\u{8B70}",
  "\u{4F1A}"]` — the item's headline `会議室` typed, then cut per codepoint
  (one keystroke sheds 室, the next 議). Written as `\u{}` escapes per the
  file's own fixture-source law, never literals. Zero product behavior
  touched: the pin documents the shipped codepoint rule at the width that
  motivated the fix.
- **Gates.** File alone 7/32 → 8/38 (+1 test / +6 assertions — `createMode`
  contributes two assertions per dataset); FULL serial 3492/21510 →
  **3493 tests / 21516 assertions**, dep-15/skip-15 baseline held, exit 0.
  phpcs repo `phpcs-tests.xml` and bare PSR12 on the changed file both rc 0.
  i18n catalogs 6×68 parity and the hardcoded-string gate pass — no catalog
  touched (the ask is the display-width/encoding family, not the lang
  vocabulary), no rotation. Historical entries verbatim; this forward entry
  prepended.

### Fixed — rider W15 R-CONSOLE-15: refreshing the Servers screen replaces its frame in place instead of pushing a second one — the stack no longer grows per add and per 'h' — 2026-10-30

- **The observation.** The review (riders W15, R-CONSOLE-15, first named in
  the M-CONSOLE-40 fixlog) found `openServers()` treated every
  `OpenServersMsg` as navigation: it always called `App::push`, which has no
  same-route replace. But the message carries a dual identity — navigation
  (palette action, SettingsScreen `s`) AND refresh (`h` on the screen itself;
  the add-server form submit, whose `Cmd::batch(AddServerMsg, OpenServersMsg)`
  re-renders the list from the just-saved config). Each refresh pushed a
  second `ServersScreen` frame: the stack grew one frame per add and per `h`,
  the `h` arm's transient loading frame was permanently buried under the
  fresh one instead of being replaced, and every extra frame cost one more
  Esc to climb out. The rider had gated this on CON-45's file custody for
  `App.php`; CON-45 landed at 2156f59 (verified ancestor of tip e58e400),
  satisfying the serialization.
- **The cure.** `openServers()` now swaps the top frame's screen in place
  (`withTopScreen`, the same primitive the key-dispatch fallback uses) when
  the top frame is already `Route::Servers`, and pushes otherwise — so the
  navigation arms are untouched. `ServersScreen` is not `Teardownable`, so
  the swap releases nothing beyond the discarded model itself; the PlayNext
  arm's pop-then-push idiom exists only for the player's subprocess teardown.
  A general same-route replace inside `push()` was rejected: Detail-over-
  Detail drill-in is a legitimate stack growth. Four App-level pins:
  navigation still pushes (control), refresh keeps depth 2, the post-`h`
  loading frame is replaced rather than buried (fresh screen carries the
  config list, `loading=false`), and five repeated refreshes never raise
  the ceiling — one Esc is still one Esc.

### Fixed — rider W14 R-CONSOLE-14: the Servers screen's 'h' key stopped claiming a hub import that was never wired — docblocks, key-hint strip, rendered copy and the manual all tell the refresh truth — 2026-10-30

- **The observation.** The review (riders W14, R-CONSOLE-14) found the
  claim "imports via myServers()" still fiction at tip: `ApiClient::myServers()`
  has zero production callers (definition + its own ApiClientTest pin only),
  while the 'h' arm returns a `loading=true` frame plus `OpenServersMsg` and
  App's `openServers()` rebuilds the screen purely from the saved config.
  The class docblock, the in-code comment, the rendered "Loading from hub…"
  line, the empty-state "Press h to import from the hub" invitation, the
  key-hint strip ("h  import from hub"), App's `onServerAdd` docblock and
  the `docs/clients/console.md` Servers row all described a hub fetch that
  no code path performs.
- **The cure.** Truth pass, behavior untouched — 'h' keeps its existing
  refresh-from-config semantics (R-CONSOLE-15's stack-growth custody is a
  separate rider; wiring the real import is a design-level owner call, not
  this one). The 'h' docblock arm and handler comment now say refresh; the
  transient frame renders "Refreshing…"; the empty state offers only `a`;
  the hint strip reads "h  refresh"; `myServers()` documents its no-caller
  status as the reserved seam; App/AddServerMsg docblocks mark hubId as a
  reserved field for the unwired import; the manual's Servers row matches
  the shipped keys. No test pinned any of the changed strings; ServersScreen
  is not an i18n-converted file, so the seven-locale parity checks are
  untouched.

### Fixed — rider W12 R-CONSOLE-12: the T3 config-vocabulary scratch path gets a per-process token and a finally-unlink — 2026-10-31

- **The observation.** M-CONSOLE-38__r1 (non-blocking #1): the runtime-derive
  test wrote its scratch to a FIXED name
  (`sys_get_temp_dir()/phlix-m38-config-vocabulary.json`). Safe under the
  house serial-phpunit law and CI's separate runners, but a future lane
  parallelizing suites on one host would race two processes through one
  path — and the fixed-name file also leaked in `/tmp` forever (nothing
  unlinked it).
- **The cure.** `tests/Docs/ConfigVocabularyDocsTest.php` now names the
  scratch with `getmypid()` (the per-process token the review asked for) and
  removes it in a `finally` — tokenised names that leaked on every run would
  be worse hygiene than the fixed name they replace, so the unlink covers
  assertion-throw paths too. Test-internal only: zero product behavior, zero
  pin semantics, zero wire surface moved.
- **Gates.** Full serial suite 3488 tests / 21489 assertions — counts and
  the box's 15 deprecations / 15 skips baseline unchanged from the W11-era
  measurement (no new or moved assertions; the cure is a rename-plus-cleanup
  inside one existing test); the file's own 6/13 green; a second run after a
  first leaves no `/tmp` residual (mutation: with the old fixed name the
  stale `/tmp/phlix-m38-config-vocabulary.json` was still sitting there);
  phpstan prod shows only the inherited `AdminClient::alternatePosters`
  error (do-not-fix pin), phpstan-tests [OK]; phpcs repo `phpcs.xml` src and
  `phpcs-tests.xml` tests exit 0, and bare PSR12 on the changed file is
  clean (ScopeIndent law); i18n hardcoded + catalogs gates exit 0 with the
  6-catalogs × 68-keys parity held untouched.

### Fixed — riders W11 R-CONSOLE-11: the argv-secret deprecation warning moves to parse-capture, making the M-CONSOLE-35 "never silent" prose true on the parse-error path — 2026-10-31

- **The overclaim.** The 2026-10-29 M-CONSOLE-35 entry below promises the
  `warning:` line fires "on EVERY use (before validation, so it is never
  silent)". M-CONSOLE-35__r1 minor #1 measured the exception: the warn
  calls lived in `runWatch` AFTER `parseWatchArgs` returned, so
  `watch --hub-token SEC --timeout abc` threw at the bad flag and exited 2
  with usage lines and zero warnings — while the secret had already been
  in `ps(1)` since exec time. Historical entry kept verbatim per history
  law; this entry cures the behavior so the sentence is true going forward.
- **The cure.** `parseWatchArgs` now emits `warnArgvSecretCarrier` at the
  instant a non-empty literal is accepted for `--hub-token` /
  `--relay-token` (both the space-separated and inline `=` forms), before
  any later flag can throw; the post-parse calls in `runWatch` are gone.
  The empty-literal law is untouched (`--hub-token ''` sets no provenance
  bit and warns nothing — no secret was exposed). A literal behind an
  EARLIER malformed flag still dies silent — the parser never reached it,
  which the helper docblock now states precisely instead of claiming
  "EVERY use".
- **Tests.** +2 pins in `tests/BinPhlixTest.php`
  (`...SurvivesLaterParseError`, red at parent on the missing warning):
  `--hub-token SEC --timeout abc` and `--relay-token=SEC --timeout abc`
  each exit 2 WITH the line-anchored warning and no secret echo.
- **Gates.** Full serial suite 3486→3488 tests, 21480→21489 assertions
  (+2/+9 exact; parent re-measured on this box at the same 15 deprecations
  / 15 skips baseline — both counts held, exit 0), `tests/BinPhlixTest.php`
  37→39 all green; phpstan prod shows only the inherited
  `AdminClient::alternatePosters` error (untouched, do-not-fix pin),
  phpstan-tests [OK]; phpcs repo `phpcs.xml` src + `phpcs-tests.xml`
  changed file: 0 findings on `BinPhlixTest.php`; bare PSR12 `bin/phlix`
  at exact parent parity (8 pre-existing script-style findings, zero new —
  the file is outside both repo corpora by established convention); i18n
  hardcoded + catalogs gates exit 0 (6 catalogs, 68 keys — no user-visible
  strings added). No PHAR built or committed (stable-PHAR law).

### Fixed — riders W9b R-CONSOLE-09: trickplay sprite/timeline URLs fold to null when the wire (or a stale cache blob) names a host outside the server's own authority — 2026-10-31

- **The class.** M-CONSOLE-33__r1 forwarded the trickplay host-trust gap as
  an SSRF-adjacent transport-trust item: the DTO took `sprite_url` /
  `timeline_url` verbatim from the wire, so a compromised or MITM'd server
  response — or a tampered `trickplay:<id>` disk blob — could park a
  metadata-endpoint or internal-network URL (e.g. `169.254.169.254`) inside
  the client. The console itself never fetches those bytes (scrub preview is
  local `Player::frameAt()` decode), but every future consumer of the DTO,
  plus the mirrored `TrickplayCache` copy, inherited the trust.
- **The cure.** `Trickplay::fromArray` now takes the configured base URL and
  applies the M-CONSOLE-55 `ServerAuthority` law at the same redact-then-parse
  choke: relative (hostless) URLs ride through untouched — they resolve
  against the trusted base downstream; absolute URLs must be the server's own
  host or a subdomain of it, else they fold to `null` (the same value an
  absent key produces, so every consumer's null-check already speaks it).
  Unparseable base or candidate fails closed. Both producers thread the
  authority: `ApiClient::trickplay()` captures `$this->baseUrl` for the wire
  resolver, and the `TrickplayCache` disk-hit parse re-checks the blob against
  `baseUrl()` so a pre-cure or crafted blob cannot smuggle a foreign host
  back in. Server-generated trickplay paths are intentionally held to the
  same standard as `media()`'s poster/backdrop URLs (no artwork carve-out —
  trickplay is never a signed-CDN-absolute path in this estate).
- **Tests.** NEW `tests/Api/Dto/TrickplayHostTrustTest.php` (8 tests / 19
  assertions): foreign-host fold, link-local SSRF fold, protocol-relative
  fold, relative pass-through, exact-host (case-insensitive) and cdn-subdomain
  survival, empty-base fail-close, wire-path fold and survive via
  `ApiClient`+`FakeTransport`, and the tampered-disk-blob path (0 transport
  requests, foreign folded). `ServerTextControlInjectionTest`'s trickplay
  rows rotated to in-authority hosts (base `https://srv.example`) so its
  control-byte law stays non-vacuous under the new clamp — disclosed
  conversion, host trust is pinned in the new file, not diluted there.
- **Teeth.** `hostPinned` clamp stripped in place → 5 named reds (every fold
  pin; the survive/relative pins stay green by design); restore → 13/13
  green. Full serial suite 3486 tests / 21480 assertions / 0F 0E / 15
  skipped / 15 legacy deprecations (+8 tests / +19 assertions exact vs the
  R-CONSOLE-08-blessed parent 3478/21461). phpstan: sole error remains the
  inherited `AdminClient.php:2697` `return.type` pin (untouched per
  standing); changed files clean under repo phpcs standard AND bare PSR12
  (the 8 `ApiClient` line-length warnings are HEAD-pre-existing, re-counted
  at the parent blob); i18n catalog check 7 locales × 68 keys in sync.

### Fixed — riders W8 R-CONSOLE-08: the download filename law pins the traversal NODE itself — 2026-10-30

- **The class.** M-CONSOLE-33__r1 forwarded `extractFilename` `basename('..')`
  dot-dot download-path traversal to the minors queue; M-CONSOLE-54 had
  already cured it lawfully (the shape law's dot-prefix forfeiture convicts
  '.' and '..' before they can join `$downloadDir . '/'`), but the committed
  pins only named dotFILE shapes (`.hidden.mp4`, `...mp4`) — no row produced
  basename === '..', and nothing pinned the sink-side property the traversal
  ask is actually about. This rider closes the pin gap, not a live hole
  (stale-cured, disclosed).
- **The pins.** Two shape-law data rows (path tail `/media/..` → `phlix_m1.mp4`,
  tail `/media/.` → fallback) plus a NEW property law,
  `testTheExtractedNameIsAlwaysASingleInertComponent`, over nine traversal
  candidates (dot-dot tails and chains, current-dir chains, percent-encoded
  traversal, null-byte tails, hostile ids, both-sides-hostile): the extracted
  name is always non-empty, never '.' or '..', equals its own basename,
  carries no backslash (the separator reading another port would honour), no
  control bytes, is fully printable, and length-bounded. Suite
  `DownloadServiceHardeningTest` 12 → 23 tests (23/97 assertions exact).
- **Teeth.** Guard `!str_starts_with($basename, '.')` stripped in a scratch
  copy → 9 named reds, including every dot-dot/dot row of BOTH the shape law
  and the property law; restore → 23/23 OK. Full serial suite 3478 tests /
  21461 assertions / 0F 0E / 15 skipped / 15 legacy deprecations (parent
  3467/21387, +11/+74 exactly the 2 rows + 9 legs); phpcs both legs exit 0
  (the file's two pre-existing >120 prose lines untouched — warnings,
  non-blocking by config); phpstan src carries only the inherited
  `AdminClient.php:2697` error (stashed-parent probe: 1 → 1), phpstan-tests
  [OK]; i18n guards green — catalogs untouched.

### Fixed — minors batch W-min24 tail (M-CONSOLE-31; 44 · 94 stale-verified): the graphics doc's Fallback Strategy stops attributing phantom terminal queries to the repo's own class — 2026-10-30

- **The defect.** (console__docmaint m5, residual half.) The W-min24-rework
  entry below recorded M-CONSOLE-31 as fully cured by the writer-M49 wave —
  true only of the Testing-section half. The review's second cure ask survived
  unfixed at tip: docs/terminal-graphics.md still claimed the repo's
  `Capabilities` class "detects terminal support at startup using DECRQSS
  queries and OSC 10/110/111 responses" over a `halfblock → quarterblock →
  ansi256 → ascii` fallback ladder. Code truth: `Capabilities` is pure
  delegation to sugar-image's `Mosaic::auto()` (its own docblock says so), the
  vendor's `Detect::probe()` queries are env-first plus DA1 (`ESC [ c`) and
  XTWINOPS replies — DECRQSS and OSC 10/110/111 are sent by nobody
  estate-wide — and the cell-mode ladder never existed: `auto()` precedence
  is kitty → iterm2 → sixel → chafa → halfblock, while quarterblock/ascii/
  ansi256/truecolor are explicit `--mode` picks that `MosaicFactory` never
  auto-degrades.
- **The cure.** The Fallback Strategy section rewritten delegation-true:
  detection named at the seam the code calls (`Mosaic::auto()`), the vendor
  probe family (DA1 gap-fill, XTWINOPS geometry) credited to `Detect::probe()`
  where it lives, the real precedence stated, and the cell modes reclassified
  as launch-time picks instead of fictional fallback stages.
- **The pins.** `tests/Docs/TerminalGraphicsDocsTest.php` law 8
  (testFallbackProseIsDelegationTrue): code side pins `Capabilities` to the
  delegation and zero DECRQSS; doc side bans the retired attribution and the
  invented ladder and requires `Mosaic::auto()` as the named seam; the
  precedence chain the doc states is byte-pinned to the vendor `Mosaic`
  docblock's own Precedence line (fail-loud throw if the vendor line moves
  shape). Mutation-proven: pre-cure doc reddens the new regex, planting
  DECRQSS back into the prose reddens the ban — 1 failure each, restored OK.
  Stale-verified in passing: M-CONSOLE-44 (cured in-lineage at `ad7b937`, its
  `ReadmeTestFixturesDocsTest` re-run green 3/3 here) and M-CONSOLE-94 (the
  `braille`/`terminal_render_mode` vocabulary purged at `1d42d37`, zero
  occurrences repo-wide at tip). Suite 3450/21315 → **3451/21322** (exactly
  +1 test/+7 assertions from law 8; Skipped 15, Deprecations 15, 0F/0E held).
  With W-min24 the M-CONSOLE
  vein is exhausted — 94 items, none remain queued for this repo.

### Fixed — minors batch W-min23 (M-CONSOLE-70 · 71 · 73 · 75 · 76): narrow bodies stop wrapping — server-named titles, search echoes and error sentences truncate to the frame, the browse screen stands its rails down below 42 columns instead of overflowing them, the six windowed table lists finally show position in their totals, and three static loading screens join the shimmer family — 2026-10-30

- **The defects.** (console__uxdesign ×5.) Four were LIVE at tip; one verified stale-cured. Strings nobody width-managed reached the frame raw: `Chrome::headerLabel()` echoed a bare title verbatim (library names are server-supplied), `SearchScreen` echoed the whole search text in its input line and inside the `No results for "…"` sentence, and the search/library/browse error lines printed arbitrary-length wire sentences — every overrun forced a terminal wrap, silently stealing a row from the grid viewports the frame had budgeted [M-CONSOLE-70]. `BrowseScreen` always laid sidebar and rails side-by-side, so below 42 columns the horizontal join overflowed the panel into gutter mush instead of collapsing to the one pane that stays useful [M-CONSOLE-71]. The `Table`-driven lists (admin users, cast devices, music albums and artists, watch history, audiobook chapters) showed which rows were visible but never WHERE you were — no `x/N` affordance while the sibling poster grids had always carried one [M-CONSOLE-75]. And three loading screens (collections, admin users, music) rendered static single-line text while four others shimmerred `Skeleton::bars` — two generations of waiting-room polish side by side [M-CONSOLE-76]. The byte-based room-name backspace (M-CONSOLE-73) was already cured before this branch.
- **The cures.** The existing `Ui\Truncate::withEllipsis` single-source now guards every unbounded site, each budgeted so the line fits its frame after chrome: header titles clamp to `cols-14`, the search echo to `cols-13` (the `▏` cursor rides outside the budget), the no-results sentence to `cols-4`, and error sentences on all three screens to `cols-6` [M-CONSOLE-70]. `BrowseScreen` gained `RAILS_MIN_COLS` — computed from the real geometry (sidebar + gap + one card + padding = 42) — and `railsFit()`: below it the rails are simply not laid, the sidebar takes the body alone, `Tab` no longer routes to a pane that isn't there, and the hint line drops its `Tab  rails` promise [M-CONSOLE-71]. `Table::positionIndicator(count, selected)` is the shared tail — ` · 3/200`, nothing at single rows or empty, selected clamped into range — wired into all six windowed list screens following the `i/N` idiom `LibraryScreen` already set in its own header [M-CONSOLE-75]. The three static loaders converted to `Loadable, Shimmering` + the `ShimmeringScreen` trait, rendering `Skeleton::bars` behind their `isLoading()` gates so the App tick animates only genuinely-loading screens — music's gate reads `!$this->loaded` because its error path keeps served rows on screen, admin users' reads `!$this->isLoaded()` to stay out of the pinned raw-field family [M-CONSOLE-76].
- **The pins.** NEW suites: `WidthManagedBodyTest` (12 — search echo truncated with cursor intact at cols-40, the no-results sentence and long wire errors fit, a 60-char library title clamps to `…` both on-screen and through a direct `Chrome::frame` render, browse welcome and error fit, EVERY body line of each full-frame render measures `Width::displayWidth ≤ cols-4`, the 41-col rails-less browse shows the sidebar list with no rail glyphs and a rails-free hint where `Tab` returns `[$this, null]`, and the 120-col wide layout still advertises the rails), `WindowedListAffordancesTest` (15 — a 7-row `positionIndicator` matrix incl. out-of-range clamps and the no-tail rules, per-screen renders proving the tail appears on all six wired surfaces and moves with the selection, and a source sweep pinning every `Table::render` site in the named files composes the indicator). M-CONSOLE-73's stale verification cites its cure directly: `d95ac42` (`cat-file -e` + `merge-base --is-ancestor` against HEAD, both clean) shipped the codepoint-not-byte backspace with `SyncPlayModalBackspaceTest` welded to it. The dedup ratchet rotated exactly one family: `view:0f8763f5dde2` count 3→2 — watch-history peeled off the byte-identical `view()` trio by gaining its tail, books/photos remain (census walker re-count, raws in the review report). Suite 3423/20924 → **3450/21315** (exactly +27 tests/+391 assertions, all from the two new suites; Skipped 15, Deprecations 15, 0F/0E held). phpstan src carries ONLY the inherited `AdminClient.php:2697` error (file untouched, not grown), phpstan-tests [OK]; phpcs src/tests legs exit 0 and bare PSR12 on both new test files is clean; `composer validate --strict` and both i18n guards green — catalogs untouched (68 keys: every new string lives in unmigrated screen literals).

### Fixed — minors batch W-min22 (M-CONSOLE-52 · 54 · 59 · 65): the client stops being silent about plain-http servers, the downloader gains byte ceilings private modes and a filename law, the 63-arm dispatch ladder folds into one handler map, and the four typed-text surfaces stop eating ctrl/alt combos — 2026-10-30

- **The defects.** (console__secaudit ×2 · console__srphp · console__tuispec.) All four were LIVE at tip. An `http://` server was accepted with a one-keystroke permanence and zero ongoing signal: the setup wizard and the server manager advanced without naming what plaintext transport means for the credentials typed next, `LoginScreen`/`RegisterScreen` rendered their password fields mute about it, and once saved nothing in any frame ever said so [M-CONSOLE-52]. `DownloadService` created its download root under whatever the process umask allowed, never pinned the file mode of temp or final artefacts, streamed bodies against NO ceiling — a hostile or buggy `Content-Length`, or simply an endless body, filled the disk mid-write — and took the target filename from the URL basename verbatim, so traversal fragments, control bytes and hidden-dot names were all shippable by the server [M-CONSOLE-54]. `App::dispatch()` carried a ~200-line ladder of 63 near-identical `if ($msg instanceof ...)` delegate arms beside its genuinely conditional gates — every new message was a ladder edit and the whole routing table was unreadable as one [M-CONSOLE-59]. And the palette filter, the search field, the `FilterBar` filter and the player's SyncPlay room-name input each consumed `Char`/`Space` KeyMsgs WITHOUT checking the modifier flags, so ctrl+letter injected the rune the terminal reports under the modifier into the text surface instead of (or on top of) running the shortcut [M-CONSOLE-65].
- **The cures.** One predicate — `Config::isInsecureUrl()` (trim + lowercase `http://` prefix) — now feeds every surface: the wizard (`ServerScreen`) and the add-server form (`ServersScreen`) print a live two-line warning WHILE the typed URL normalises to http, the saved-server list carries a ` ⚠` row marker, both credential forms render the plaintext-credentials notice (`insecureServer` flag, resize/submit-rebuild safe), `onServerSubmitted` saves the choice but returns the restore Cmd riding a `ShowToastMsg::warning` (a TLS server keeps the plain single-Cmd shape byte-identically), and `App::view()` splices `⚠ insecure http — password + tokens unprotected` into the frame's top border for as long as the ACTIVE server is http — graphics-mode frames opt out through the existing `LineAligned` opaque-first-line law because their line zero is a pixel payload, and the manual gained a `#### Insecure (http://) servers` section. `DownloadService`: `MAX_DOWNLOAD_BYTES` (64 GiB, ctor-injectable) enforced TWICE — a declared `Content-Length` above the ceiling is refused before any file is opened, and a streamed body that passes it mid-flight aborts once (handle closed, partial unlinked, promise rejects); the root is created 0700 (mode corrected only on directories this call created — a pre-existing user-chosen path is never chmodded), temp files are chmod'd 0600 after `fopen` (the repo's PHP has no `fchmod`), and a URL basename survives only the shape law — no leading dot, an extension, and the conservative character class `[\w. ()\[\]-]` at ≤120 — else the name falls back to `phlix_{mediaId}.mp4` with the media id itself gated to `[\w-]{1,64}` (a hostile id cannot even escape into the constant). The dispatch ladder's 63 delegate arms folded into `App::msgHandlers()`: one memoized `array<class-string<Msg>, \Closure>` built in one place, keys exact-class (every folded Msg is `final` with zero subclasses estate-wide — verified by a `class_exists`+`extends` sweep before the fold), the `assert()` bodies pure analyser-narrowing free at runtime; what stays in the ladder is only real control flow: WindowSize/Paste/BootResolved bespoke arms, the palette/search KeyMsg gates, the top-screen fallback. The four text arms gained `&& !$msg->ctrl && !$msg->alt` (and the Space arms likewise).
- **The pins.** NEW suites: `InsecureConnectionNoticeTest` (7 — typed-http warnings on both server screens with https/empty negatives, the saved-list marker pair, both credential-form notices on and off, the flag surviving resize), `AppDispatchMapTest` (4 — map keys are real `Msg` classes with 2-param closures, the conditional arms stay OUT of the exact-class map, no mapped class has a resurrected `instanceof` arm inside `dispatch()` (reflection line-slice), the memo hands back the identical build), `DownloadServiceHardeningTest` (12 — dir 0700, file 0600 + resolves + zero `.tmp` leftovers, declared-size refusal names the numbers and opens nothing, streamed cap aborts past an 8-byte ceiling and cleans up even when the body never `end()`s, a 7-row filename dataProvider over traversal/percent/control/non-ascii/dot-only/hostile-id shapes), `ModifierTypingGuardTest` (2 — token-walk source pins that all four Char arms and the palette/search Space arms carry both modifier guards). `ConfigTest` +10-row predicate matrix (case, trim, lookalike schemes, mid-string `http://`); `AppTest` +3 (the banner splices the top border for an http active server and stays off for TLS, the http save batches warning-with-restore, ctrl+letter no longer types into the palette filter), `SearchScreenTest` +1 and `FilterBarTest` +1 (same law on their fields). `ScreenConcernSingleSourceTest::DUPLICATE_BASELINE` rotated exactly the two family hashes that legitimately changed shape when the shared `insecureServer` param landed on both members of the pinned Login+Register pair (`__construct`, `create` — counts stayed 2, regenerated by the test's own census walker, byte-proven the ONLY delta, the pair confirmed as the hash carriers); the ratchet neither grew nor lost a family. Mutation-toothed in-lane, each restored: SearchScreen and App palette char-guards stripped → exactly 1 red each; `isInsecureUrl` inverted to `https://` → 6 provider rows red; banner splice neutered → the App banner test red; filename pattern widened to `.+` → 3 dataProvider rows red; declared- and streamed-size guards neutered → 1 and 2 reds. Suite 3383/20534 → **3423/20924** (exactly +40/+390, all attributed above; Skipped 15 held, 0F/0E; Deprecations held at 15 by converting the new suite's one legacy `@dataProvider` annotation to the house attribute style). phpcs src/tests legs exit 0 and bare PSR12 on every changed test file reports zero errors; phpstan src carries ONLY the inherited `AdminClient.php:2697` error (not grown; the file itself untouched per this lane's constraint — its split leg of M-59 is a follow-up, as is any further `PlayerScreen` decomposition beyond the modal-key seams it already carries: `handleKey`/`handleQualityKey`/`handleAudioTrackKey`/`handleSleepTimerKey`), phpstan-tests [OK]; `composer validate --strict` and both i18n guards green — catalogs untouched (68 keys: every warning string lives in unmigrated screen literals and the manual).

### Fixed — minors batch W-min21 (M-CONSOLE-04 · 05 · 10 · 13 · 14 · 50 · 51 · 55): the grid paging keys are finally taught in the key tables, the Settings shortcuts stand down while a text field is being edited, the status spinners adopt the catalog's ellipsis, numeric-bound copy settles on one template per semantics, the typed-confirm screens stop contradicting themselves, the setup wizard refuses structurally impossible server URLs, a broken config file warns loudly instead of silently, and server-supplied media URLs are host-pinned before reaching the player, the cast bridge, or the downloader — 2026-10-30

- **The defects.** (console__a11y · console__copywriter · console__qa · console__secaudit.) All eight were LIVE at tip. The PgUp/PgDn/Home/End grid bindings wired in seven screens appeared in NO key table anywhere (a11y: undiscoverable = nonexistent). `SettingsScreen` intercepted `l`/`s` BEFORE its form saw them, so those letters could never be typed into the slideshow interval field — a screen-level violation of the repo's own capture-text law that `App` honors for `/` and `:` via `CapturesSlash`. Five user-facing status literals spelled their spinner tail in ASCII `...` while the catalogs and the surrounding UI use `…`. The numeric validation copy had drifted into five wordings for three distinct bound semantics — and mixed the `≥` glyph (LANG=C-hostile) into otherwise ASCII strings, while the range copy mixed en-dash (`3–50`, `1–`) with one ASCII outlier (`Tag must be 1-100`). The typed-confirm pair contradicted itself per screen: `AdminServerRestartScreen` advertised `Type "restart" and press Enter to confirm` in its prompt but `Type "restart" to confirm.` in its toast; `AdminPluginUpdateScreen` said the short form in both places. The setup wizard persisted ANY submitted string: `http://` + 5000 `a`s + emoji persisted as the active server and advanced to Login (qa m-2). A malformed `config.json` (`{{{not json`) loaded as silent defaults — doctor and run proceeded as if no config existed, exit 0, zero diagnostics (qa m-3; data-safe but undiagnosable). And every server-supplied absolute media URL — track/audiobook stream, transcode master, ABR rendition, cast `media_url`, signed download — passed through `resolveUrl()` verbatim, so a hostile server could point ffplay/ffprobe, a living-room cast device, or the file downloader at ANY host (secaudit m4).
- **The cures.** Manual + README key tables gained the PgUp/PgDn and Home/End grid rows. The two `SettingsScreen` shortcuts now stand down while `focusedField()` is a text `Input` (uppercase included — while editing, printable runes ARE content, exactly how `/` yields to capture screens; at rest on the Select the advertised pair stays live, pinned). The five named status literals (`Loading from hub`, `Connecting` ×2, `Reconnecting`, `Joining room`) now carry `…`. Numeric bounds settled on one ASCII template per semantics — `greater than 0.` / `of 0 or more.` / `of 0 or more, or leave blank.` / unbounded `whole number.` / the two composite sentences — retiring every `≥`, and the `Tag must be 1-100` outlier joined the repo's en-dash range convention. Both admin screens now speak the single `Type "x" and press Enter to confirm` template (the `*PendingAction` single-quote family is internally consistent and deliberately untouched). `ServerScreen` runs submitted URLs through a shape gate (`parse_url` http(s) scheme + `filter_var` — empirically refusing absurd lengths, emoji hosts, and embedded spaces) with an inline error and no `SubmitServerMsg`; plausible single-label LAN hosts still pass. `Config::load()` distinguishes absence (silence — fresh install) from a file that exists but cannot be honoured: unreadable/empty/malformed now record a sentence on the new `Config->loadError`, `doctor` prints it as `Config WARN:`, and the TUI surfaces it once as a boot toast through the existing `BootResolvedMsg` seam — the broken file is never clobbered (only an explicit re-save rewrites it, as before). NEW `Api\ServerAuthority` states the media-authority law: a playback/download target must be hosted at — or beneath (`cdn.` offloads) — the configured server's host, hosts compared case-insensitively with ports ignored, suffix look-alikes (`evil-phlix.example.com`) refused; the `ResolvesUrls` trait and `App` gained `resolveMediaUrl()` gates wired at all nine media sinks (player stream, 2× transcode start + ladder + quality rendition, cast stream, track, audiobook, and the download service via an injected `serverBase` that refuses before touching disk), reusing each site's existing empty-URL failure UX — the local-path dev/selftest clip case keeps flowing (no host to pin), and artwork stays cross-host by documented design (`PosterFetchPolicy` carve-out: display-only rasters, never handed to proc_open).
- **The pins.** NEW suites: `GridPagerKeysDocsTest` (2 — derived 7-screen pager census + both docs tables), `NumericCopyGuardTest` (4 — token walk: whole-number literals are exactly the canonical family, the family is all still live, zero `≥` in screen strings, no ASCII-hyphen ranges), 2 methods added to `AdminTypedConfirmInputTest` (double-quoted confirm family = one template, template live in both screens), `ServerAuthorityTest` (7 — trust matrix incl. subdomain, sibling-trick, ports, case, fail-closed), `MediaAuthorityWiringTest` (5 — no media field bypasses the gate, trait single-source, per-file call censuses 5/1/2, artwork carve-out stays ungated-but-documented, download wiring), `DownloadServiceAuthorityGateTest` (3 — foreign host refused without creating the directory, refusal is a `DownloadException` for the existing arm, null base stays permissive). Behavioural: `SettingsScreenTest` +3 (shortcuts type while editing, letters land in the value, uppercase yields too — while resting pins stay), `ServerScreenTest` +3 (5k-URL and emoji/space refusals + realistic-URL regression set), `ConfigTest` +5 (malformed/empty/scalar loadError + no-clobber read-back + missing-file silence), `AppTest` +1 (boot toast carries `loadError` through the batch), `PlayerScreenTest` +3 / `CastScreenTest` +1 (foreign stream refused to the factory / no cast POST leaves — 4 discovery legs only). Existing pins moved in lockstep, disclosed: `AdminLiveTvScreenTest` inline-error literal → the new ASCII template. Mutation-toothed in-lane, each restored byte-identically: intercept gate removed → exactly 3 Settings reds; trait gate neutered → exactly 2 behavioural reds (player + cast); `isPlausibleServerUrl` arm stubbed → 2 ServerScreen reds; one `≥` planted back → 4 reds across guard + screen tests. Suite 3345/20421 → **3383/20534** (exactly +38/+113, all from the new/extended cases; Skipped 15, Deprecations 15, 0F/0E held). phpcs src/tests legs exit 0 and bare PSR12 on every changed test exits 0 with no new warnings; phpstan src carries ONLY the inherited `AdminClient.php:2697` error (owner-reel'd, not grown), phpstan-tests [OK]; `composer validate --strict` and both i18n guards green — catalogs untouched (68 keys: every copy move here lives in unmigrated src literals or docs, none in `Lang` keys).

### Fixed — minors batch W-min20 (M-CONSOLE-23 · 24 · 27 · 28 · 39 · 41 · 63 · 87): the PHAR build script stops mutating the tracked composer files mid-build — the last live half of a docs-cure that already retold the vendor-patches story, reconciled the extension requirements, and moved the method/CI-marker cites to shipped truth — 2026-10-30

- **The defects.** (console__writer · console__devops · console__docmaint · console__enduser.) Six of the eight findings were verified **stale-cured at tip** with `cat-file -e` + `merge-base --is-ancestor` proofs in this repo: the vendor-patches.md-vs-CI mismatch (M-23) died at 2da3bf0 (the doc now tells the self-consistent detects-and-fails story, guard `VendorPatchesDocsTest`); the README pcntl/posix mis-attribute (M-27) and the three-way requirements disagreement (M-39) died at 7b08db5 + f2d91e8 (extensions reconcile both directions: composer-enforced quartet, curl as guarded diagnostics-only, pcntl/posix honestly optional — verified against README:55-70 and both console.md requirement blocks); the docs/upgrade/v1.md phantom `fileExists()` + browse/search CLI verbs (M-41) died at feadd07 (TokenStore's real surface + the shipped verb list doctor/frame/poster/run/watch/version/help); the "no suppressions" static-analysis claim (M-63) died at 72096b8 (README and the dev manual now say *no baseline/ignoreErrors, 3 inline `property.onlyWritten` ignores* with a per-site table re-derived by `StaticAnalysisClaimsDocsTest` — the tree carries exactly those 3, all SyncPlayService); the stale CI marker lists (M-87) died at 8854648 + 2da3bf0 (the quoted patterns match ci.yml's real grep verbatim). M-24/M-28 were **half-live**: their README/console.md build-instruction halves were cured at 6ef66fc, but `scripts/build-phar.sh` — the script those instructions command — still ran `composer require --dev humbug/box` inside its box-missing branch, mutating tracked `composer.json` + `composer.lock` as a side effect of building for anyone whose PATH lacked box (never cured: `git log -S` shows only the original aa58555 authoring).
- **The cure.** The box ladder now resolves by capability without touching tracked files: PATH → declared dev dependency via non-mutating `composer install` → download of the latest `box.phar` to `/tmp` (outside the repo); the retired second re-check block collapsed because every arm now sets or exits. The script header's Requires comment and the failure-path echo ("composer require --dev humbug/box") both tell the new story.
- **The pins.** NEW `tests/BuildPharScriptGuardTest.php` (4): a comment-stripping text walk over `scripts/build-phar.sh` — executable code carries zero `composer require` tokens, the install/vendor-bin//tmp-download arms all stay present, `composer.json` still declares `humbug/box` in `require-dev` (the premise the install arm relies on), and the walk is anti-vacuity (`curl -fsSL` must survive the strip). Mutation-toothed in-lane: `composer require --dev` planted back into the ladder → exactly 1 failure naming M-24/28; restored green. Suite 3341/20413 → 3345/20421 (exactly +4 tests/+8 assertions from the guard; Skipped 15 and Deprecations 15 held, 0F/0E). `bash -n` clean; phpcs src/tests legs exit 0 and PSR12 directly on the new test exit 0; phpstan src carries ONLY the inherited `AdminClient.php:2697` error (owner-reel'd, not grown), phpstan-tests [OK]; `composer validate --strict` and both i18n guards green with catalogs untouched (68 keys).

### Fixed — minors batch W-min19 (M-CONSOLE-21 · 25 · 40 · 56 · 58 · 81): the env table finally covers all eight variables the code reads and those reads unify on `getenv`, the 9 MB tracked PHAR goes back to being build output, the curl-using diagnostics stop fataling on a curl-less PHP, the vendored test namespace leaves the production autoload map, and the memory-troubleshooting section says what each knob actually does — 2026-10-30

- **The defects.** (console__devops · console__ipd · console__qa · console__srphp.) The manual's Environment-variables table named 6 of the 8 `PHLIX_*` variables the code actually reads — `PHLIX_POSTER_CONCURRENCY` (`src/Media/PosterLoader.php`) and `PHLIX_DOWNLOAD_DIR` (`src/Download/DownloadService.php`) were undocumented, and those two read through `$_ENV ?? $_SERVER` while every other PHLIX read in the repo (bin/phlix, Config) uses `getenv()` — two env truths per variable with `variables_order` deciding which is real. `build/phlix.phar` (~8.98 MB at tip; the review measured 28 MB — the drift *is* the disease: a committed build output nobody consumes, re-compiled fresh by `box compile` in every release/smoke leg while `composer install --no-dev` never even keeps a dev path) duplicated and silently diverged from the CI-built artifact. `doctor`'s server-reachability probe and the `run --selftest` http-reachable/decode ladder called `curl_init()`/`curl_setopt()`/`curl_exec()` **unguarded** while ext-curl is deliberately not a composer require — on a curl-less PHP both commands died with an undefined-function fatal instead of reporting the missing probe (the file's own `mintRelayToken` already guarded correctly). And `composer.json`'s production `autoload` block shipped `"SugarCraft\\Video\\Tests\\": "vendor/sugarcraft/sugar-video/tests/"` — a vendored package's TEST namespace inside the runtime autoloader (build.yml `--no-dev` job + `box compile`); the map is genuinely needed by two repo test classes, so it belongs in `autoload-dev`. The Troubleshooting section titled "PHP segfaults or memory errors" led with "Increase PHP memory limit" and then showed only the `PHLIX_POSTER_CACHE_ENTRIES` cache-size knob. Stale-verified pair + lineage: the `watch` command's doc absence (M-CONSOLE-42) was cured at 230d1a23 (+93c2ad4's stdin-token law; README:246-260 + manual section + `WatchCommandDocsTest` all ancestor-proven), and the phantom `PHLIX_DEBUG` toggle (M-CONSOLE-86) at 2902519 (the rewritten guide names only the eight shipped vars; `ScreenGuideDocsTest` census pins it). The same finding's README half for M-CONSOLE-40 (curl "used but declared nowhere", pcntl/posix over-claimed) was already cured at 7b08db5 (ancestor-proven: README now lists ext-curl as diagnostics-only and pcntl/posix as optional).
- **The cures.** `PosterLoader::concurrencyLimit()` and `DownloadService::resolveDownloadDir()`/`expandPath()` (including its `~` and `${VAR}` expansion reads) now go through `getenv()` — one process-environment truth, putenv-visible in tests and real-env in production, with `=== false`/`?:` guards kept; the manual table gained the two missing rows with their shipped defaults (`6`, `~/Downloads`) plus a precedence-and-timeouts preamble (env overrides config; probes use fixed 10 s doctor / 20 s selftest timeouts — the review's "30 s" phrase matches nothing shipped and was not propagated). `git rm build/phlix.phar` + `/build/` in `.gitignore` with the reason; `tests/PharTest.php` needed no edit — it was written to degrade to `markTestSkipped('PHAR not built yet…')` exactly this way. The doctor and selftest curl blocks wrapped in `function_exists('curl_init')` arms that emit honest FAIL lines (`ext-curl not loaded (install php-curl)` / `PHP extension curl is not loaded — install php-curl to probe reachability`), mirroring the `mintRelayToken` guard; composer requires untouched — adding ext-curl there would contradict the `RuntimeRequirementsDocsTest` constitution that deliberately keeps curl a docs-only diagnostics extension (the finding's own guard-the-call-sites alternative is the shipped route). The `SugarCraft\Video\Tests\` PSR-4 entry moved verbatim from `autoload` to `autoload-dev`; `composer validate --strict` passes, `composer.lock` unchanged (its content-hash covers resolution-affecting fields, not autoload), CI dev installs keep the map, `--no-dev` production autoloading no longer carries it. The Troubleshooting section now teaches both levers distinctly: cap the poster cache (`PHLIX_POSTER_CACHE_ENTRIES=8192`, half the default 16384) AND raise the ceiling (`php -d memory_limit=512M`, php.ini variant kept), heading untouched for anchor stability.
- **The pins.** NEW `tests/DiagnosticsCurlGuardTest.php` (2): a `token_get_all` walk over `bin/phlix` — every parsed `curl_*` call site must sit in a guard's protected arm (if/else shape or same-block early-bail shape, both implemented), and the file's guard census pins at 3 (mint + doctor + selftest) so a fourth curl site must arrive guarded or rotate the census deliberately. Structural only — never executes curl (venue: host PHP 8.3.6 + curl 8.5.0 segfaults at shutdown after any `curl_exec`, per BinPhlixTest's note). Mutation-toothed in-lane: doctor guard condition neutered → both tests red naming the drifted census; `mintRelayToken`'s `return null` replaced → the law's red message lists all ten mint sites unguarded (raw in lane log); both restored green. `PharTest` 6 existence legs flip pass→skip by design: suite 3341/20413/15 skipped (W-min18 measured 3339/20422/9) = exactly +2 tests (this batch's guard suite), +6 skips, −9 assertions from the six legs' 12 + the new 3, disclosed. phpcs src/tests legs exit 0, PSR12 on the new test file exit 0; phpstan src carries ONLY the inherited `AdminClient.php:2697` error (owner-reel'd, not grown; raw in lane log), phpstan-tests [OK]; i18n guards green with catalogs untouched (68 keys).

### Fixed — minors batch W-min18 (M-CONSOLE-62 · 64 · 89 · 84): the player's key-hint line speaks all seven shipped languages through the catalog, the detail screen's `s` shuffle key is finally taught in the user docs, and the account vocabulary settles on sign in / sign out across app, palette, README and manual — 2026-10-30

- **The defects.** (console__copywriter · console__docmaint · console__tuispec · console__uxdesign.) `PlayerScreen::statusLine()` composed its hint line from hardcoded English fragments (`'  c cc✓'`, `'  v quality'`, `'  n next'`, `'  q back'`, the `Space ⏯ ←→ ±10s [ ] speed m mode` stem) while every neighbouring screen routes its hints through `Lang::` — a non-English user got localized detail rails and an English-only player footer. The detail-screen footer advertises `s  shuffle` in all seven catalogs and `DetailScreen` really handles it (`src/Screen/DetailScreen.php:435`, container arm :571), yet the user-doc key tables scoped `s` to "home rails / library grids" in both README and manual — the detail-screen vocabulary the app itself displays was untaught (the adjacent `C`/`d`/`u`/rate-loop tables were already cured at 089c395/2156f59; this was the residual row). The app mixed account verbs: the palette action said **Log out** while the login screen, the `auth.*` catalogs and the docs' "signed in" prose all said sign-in — adjacent actions, two vocabularies. M-CONSOLE-84 (dev guide pointing tests at a nonexistent `tests/phpunit/`) verified **stale-cured at 2902519** (merge-base ancestor + `cat-file -e` proven in this repo: the Adding-a-Screen guide rewrite mirrors the real `tests/` layout and `ScreenGuideDocsTest` welds it; zero `tests/phpunit` hits remain in docs/README).
- **The cures.** Seven new catalog keys in a `---- Player ----` group at the same ordinal in all seven `resources/lang/*.php` (`player.hint_main`, `_captions_off/_captions_on`, `_quality`, `_next`, `_sleep`, `_back`): the key glyph and spacing skeleton stay byte-ident, the words move per each locale's own `detail.hint` vocabulary (de `UT/Qualität/weiter/zurück/Tempo/Modus`, es `ST/calidad/siguiente/atrás/velocidad/modo`, fr `ST/qualité/suivant/retour/vitesse/mode`, it `Sott/qualità/successivo/indietro/velocità/modo`, ja `字幕/画質/次へ/戻る/再生速度/モード`, pt-br `LE/qualidade/próximo/voltar/velocidade/modo`). `statusLine()` now composes exclusively through `Lang::t()` (disclosed residual, out of this item's ask: `upNextLine()`/`resumeHint()` still render English sentences). `s` now reaches the docs: the manual's Media-detail table gained a shuffle row and both scope parentheticals (README keys line, manual Navigation row) widen to name the media detail screen — hand-synced (no new generator; the derived-census guards cover grid/player handler keys, not detail prose). Account vocabulary unified: the palette label becomes **Sign out**, rotating in lockstep through `App::staticActions()`, the three verbatim-label pins, the README's three palette enumerations, and the manual's Command-palette row; `logs out`→`signs out` in the Settings screen row, `login prompt`→`sign-in prompt` ×2 in the manual, the run-it comment reads `then sign in`; a Coding-Standards bullet in the dev guide records the law so the mix cannot return.
- **The pins.** No new tests — existing law-pins absorbed every move: `LocaleCatalogsTest` key-set/order/placeholder/identity rules now iterate 68 keys (was 61) × 6 locales, its `EN_IDENTITY_WHITELIST` gained the translation-free glyph token `player.hint_sleep` for all six locales (with rationale docblock) and a sibling `JA_GLYPH_ONLY_KEYS` exemption keeps the "every ja value has CJK" law true for that token only (measured red at the raw insertion, green after the exemption — the law keeps teeth for every other value). `AppTest` (label-order census + no-match comment), `ScreenInventoryDocsTest` (`PALETTE_LABELS` re-sorted) flipped with the rename; `ReadmeFeatureIntroDocsTest`/`PlayerKeyDocsTest`/`GridKeysDocsTest`/`WatchStateLoopDocsTest`/`ManualLinkingDocsTest`/`DetailScreenClaimsDocsTest` passed untouched. Suite: 3339/20129 → 3339/**20422** (test count exact; +293 assertions is the catalog-parity machinery covering the 7 new keys per locale, derived not restated), Skipped 9 and Deprecations 15 held. `composer i18n:check` both guards green; phpcs src+tests legs exit 0 and PSR12 directly on the changed test files exit 0; phpstan src carries ONLY the inherited `AdminClient.php:2697` error (owner-reel'd, not grown; raw in lane log), phpstan-tests [OK].

### Fixed — minors batch W-min17 (M-CONSOLE-17 · 18 · 26 · 32 · 47 · 67 · 90 · 91): the dismiss-copy family regains its article, four catalogs stop inventing off-family rating grammar, the Enter key is one glyph `⏎` everywhere, two typed-confirm caps count codepoints instead of bytes, the watch-group error prose names the server one way, the Lang docblock cites live keys, and the newcomer pages finally say the client speaks seven languages — 2026-10-30

- **The defects.** (console__copywriter · console__devops · console__docmaint · console__newcomer · console__tuispec · console__writer.) `recommendations.dismiss_failed` was the family's only determiner-less singular object (`Could not dismiss recommendation.`). The `rating_save_failed` mirror drift survived the en-source cure (stale @b2ee856 — en already reads `Could not save the rating: `): es `Error al guardar…`, fr `Échec de…`, it nominal `Salvataggio… non riuscito`, pt-br `Falha ao…` each stand alone in their own file (per-file grep count = 1 for every outlier construction) against the `No se pudo…` / `Impossible de…` / `Impossibile…` / `Não foi possível…` families their load_failed siblings teach; de (V2 `konnte nicht … werden`) and ja (`〜できませんでした`) verified already compliant. `Lang.php`'s usage docblock keyed off two phantom catalog keys (`login.title`, `errors.not_found` — LoginScreen is not even converted; `grep -n` returns nothing for either) while only `filter.search_placeholder` was real. `syncplay.unknown_message` read backwards (who failed to recognize?) and `handler_error` named a "sync server" no screen ever labels — three adjacent keys, three terms (`server`, `sync server`, `the server version`). The recommendations hint spelled the Enter key `Enter`/`Intro`/`Entrée`/`Invio` while every other shipped hint uses the house glyph `⏎` — two notations for one key inside six of seven catalogs. The typed-confirm fields on `AdminServerRestartScreen` (cap 10) and `AdminPluginUpdateScreen` (cap 6) counted BYTES, so CJK users could type four — then two — characters where Latin users got ten and six, while the sibling `*PendingAction` helpers already counted codepoints. Seven shipped locales were a value-prop nobody stated: README carried only a back-section further-reading link, `docs/clients/console.md` had zero language/locale prose. Stale-verified: the ci-baseline-C9 runbook already documents the three-leg phar smoke with the explicit "no `help` invocation" note and its PHP Version Matrix lists the i18n/vendor-patches/composer-audit single-version jobs — cured @8854648 (ancestor + `cat-file -e` proven; the `CiBaselineClaimsDocsTest` coordinate pin keeps that doc welded to the workflow files, so the review-era text is unreachable).
- **The cures.** en `dismiss_failed` → `Could not dismiss the recommendation.` (mirrors verified natural — untouched). `rating_save_failed` normalized in-file to each locale's failure family: es `No se pudo guardar la valoración: `, fr `Impossible d’enregistrer la note : ` (curly apostrophes per the section's style), it `Impossibile salvare la valutazione: `, pt-br `Não foi possível salvar a avaliação: `. The server term settles on plain "the server" everywhere per the review's own pick-one option: `unknown_message` → `The server did not recognize that request.` (unambiguous), `handler_error` drops the sync qualifier, six mirrors re-translated (ja keeps its CJK weight: `サーバーがそのリクエストを認識できませんでした。`); the pt-br `LocaleCatalogsTest` whitelist docblock re-pointed from `handler_error` to `unknown_error`, which still legitimately carries `sincronização` (count 2 → 1, the compound-outlier net unchanged). `recommendations.hint` now uses `⏎` for the open key in all seven catalogs (each mirror's existing spacing and Title-Case skeleton preserved byte-for-byte around the glyph swap — the wider hint-style redesign is m4 territory, not this item). `Lang.php` docblock swaps to live keys with live values: `recommendations.title` → "For You", interpolation `detail.more_cast` `['count' => 5]` → "  +5 more". Both typed caps → `mb_strlen($this->typed, 'UTF-8')` — after the sweep, `grep 'strlen($this->typed)' src/` is zero. New `## Languages` section in the manual (seven catalogs, the `LC_ALL → LC_MESSAGES → LANG` launch chain, `pt_BR.UTF-8` normalization, per-key English fallback, link to `../i18n.md`) + a row in the README front-door table pointing at `[Languages](docs/clients/console.md#languages)`.
- **The pins.** NEW `tests/Screen/AdminTypedConfirmInputTest.php` (3), run RED-first honestly: both CJK cases failed under the byte guards (raw in `/tmp/opencode/fix-wmin1617/wmin17-m67-red.log`: 3 tests / 2 failures) and went green with the `mb_strlen` cures — 6 CJK runes survive the restart cap (byte math stopped at 4), 4 survive the update cap (byte math stopped at 2), and a Latin regression-guard case (`restart` stays intact) passes before and after by design. `TranslatorTest` flipped red-then-green with the en article (measured 1 failure before the catalog cure). `LocaleCatalogsTest` docblock-only. Suite: 3336/20126 → 3339/20129 (exactly +3/+3, zero collateral). i18n guards green (61-key × 6 parity, placeholders in sync, hardcoded scan clean); `tests/I18n tests/Docs` 282 tests green untouched beyond the two honest flips; phpcs src+tests legs exit 0, PSR12 on the three changed test files exit 0; phpstan src carries ONLY the inherited `AdminClient.php:2697` error (owner-reel'd, not grown; raw in lane log), phpstan-tests [OK].

### Fixed — minors batch W-min16 (M-CONSOLE-01 · 12 · 33 · 34 · 77 · 78 · 79 · 83): the detail footer teaches the `u` subtitle key in all seven catalogs and the manual, the i18n doc sheds its stale conversion ledger, its tiered ServerScreen double-listing and its article slip, and the dev-guide trees name the four real members they omitted — 2026-10-30

- **The defects.** (console__a11y · console__copywriter · console__docmaint · console__writer.) `DetailScreen` ships a `u`/`U` leaf arm — search external subtitles (`src/Screen/DetailScreen.php:523-524`) — that nothing taught: `detail.hint` (`resources/lang/en.php:41` and all six mirrors) listed every other leaf key but `u`, and the manual's Media-detail table (`docs/clients/console.md`) omitted it too; a discoverability hole for a deaf/HoH-facing feature. `docs/i18n.md` had drifted four ways: the "Converted Screens" list still showed the original trio while ~50 `src/` files route strings through `Lang::` (`grep -l` census at tip), the "Remaining Screens" tiers enumerated screens that are long converted and listed `src/Screen/ServerScreen.php` twice under contradictory priorities (:161 High, :186 Lower), the CI section said `composer i18n:check  # both guards below` above a THREE-gate list, and :12 wrote "returning a `array<string, string>`". The dev-guide `src/` tree omitted four real members: `Api/NetworkError.php` and all of `I18n/` except `Lang.php` (`ExceptionSentences.php`, `Locale.php`, `SyncPlayErrors.php`). Stale-verified pair: the long-hint overflow (M-CONSOLE-12) is cured at 2156f59 — `Chrome::fitHint()` middle-elides whole words so the leaf never clips a safety key silently; and `composer phpcs` (M-CONSOLE-83) is gone — the guide was rewritten at 2902519 and now documents `composer cs` / `cs:fix` truthfully (both ancestors of tip, `cat-file -e` verified). The v1-upgrade-doc half of M-CONSOLE-77 ("This is a internal change only") was already swept at feadd07 (ancestor-verified; zero `a internal` hits remain in the file).
- **The cures.** `detail.hint` gained `u` with a localized noun between `d` and `Esc` in all seven catalogs (en `u  subtitles`, de `Untertitel`, es `subtítulos`, fr `sous-titres`, it `sottotitoli`, ja `字幕`, pt-br `legendas`) — the hint that self-documents the screen now teaches every leaf key the handler accepts; the manual's Media-detail table gained the matching `u` row. `docs/i18n.md`: article fixed; the `i18n:check` comment now reads "runs guards 1 and 2 below (guard 3 runs under composer test)"; the conversion ledger is rewritten as "Converted Files" splitting the guard-scanned trio (the three files pinned in `scripts/check-i18n-hardcoded.php`) from the catalog users with their scopes (App toasts, `SyncPlayErrors` mapping, `ExceptionSentences`, `ApiClient` prose, browse/secondary/admin screen groups), `ServerScreen` deduped to its High-Priority entry, and "Remaining Screens" now enumerates only the verified unconverted screens plus an honest note that the `*PendingAction.php` typed-confirm helpers still render English literals. Dev-guide trees gained the four omitted members with one-line comments each.
- **The pins.** No new tests (docs + catalog content only) — but two content-driven census shifts disclosed: `ScreenGuideDocsTest` (walks the dev-guide tree rows) moved 266→270 assertions exactly +4 with the four tree members, and the full suite followed: 3336/20122 → 3336/20126, zero test-count change, all green. `composer i18n:check` PASS (hardcoded scan + 61-key × 6-locale parity); `WatchStateLoopDocsTest` footer teaching + census pins untouched and green; `composer cs` legs exit 0 run directly (the composer script runner segfaulted identically at 1699645 in a scratch worktree — venue flake, not a content red; disclosed); phpstan carries its sole INHERITED `AdminClient.php:2697` error (owner-reel'd, not grown, raw in lane log).

### Fixed — minors batch W-min15 (M-CONSOLE-57 · 66 · 68 · 72 · 74 · 88 · 19): the last two strict-types files sign the pledge, the player stops shadowing its own picker keys, recommendation rows clip with the shared ellipsis instead of wrapping terminals, metrics routes keep both ends grapheme-safely, and the failure-copy family sheds articles, possessives and verbs that drifted — 2026-10-30

- **The defects.** (console__srphp · console__tuispec · console__uxdesign · console__writer · console__devops.) `src/Store/ArtistAlbumsStore.php` and `src/Screen/ArtistAlbumsScreen.php` were the repo's only two files without `declare(strict_types=1)` (`grep -L` proved it at tip). `PlayerScreen`'s transport arms compared `'s' || 'S'` and `'c' || 'C'` even though the subtitle and chapter pickers above consume the shift-runes first — two permanently-dead disjuncts advertising a keymap the docs contradict. `RecommendationCard::render()` padded the server title with byte-based `str_pad` to a fixed 50 and never truncated at all: on narrow terminals one long title wrapped the line and shredded the card block. Clipping ran three conventions across the UI — `Ui\Truncate::withEllipsis` (born in the M47 cure), `Sidebar::cell()`'s silent `Width::truncate` clip, and `AdminMetricsScreen`'s `'...' . substr($path, -27)` which cut by bytes (codepoint corruption) and hid the route head. Failure copy drifted per-screen inside the ratified `Could not load <feature>.` law: `Could not load your libraries.` / `your favorites.` (possessive), `Could not load the users.` (article), `Could not load. Please try again.` (no object at all), and `Cannot play this audiobook.` (wrong verb — the family is `Could not`). M-CONSOLE-19 (`tokens.json` doc fossil) verified **stale-cured at 5e33c84** (`merge-base --is-ancestor` in this repo; both docs now say `token.json`, zero fossils remain).
- **The cures.** Both files gained the declare line (house placement, docblock → declare → namespace). The two dead disjuncts dropped, with a one-line comment on each lowercase arm pointing at the picker that consumes its shift-rune — the PlayerKeyDocsTest census (derived from the token stream) preserves order untouched. `RecommendationCard::render()` takes `int $titleWidth = 50` and clips through the shared choke, `Width::padRight(Truncate::withEllipsis($title, $titleWidth), $titleWidth)`; `RecommendationsScreen` passes `min(50, max(1, $cols - 4))` so the card fits a 40-column laptop (the queue's illustrative 48-cell budget stayed at the shipped 50; the existing `Truncate` choke was used rather than proposing a new `Text::fit` alias — one law, one door). `Sidebar::cell()` routes through the same ellipsis choke; metrics paths truncate cell-aware through `Width::truncateMiddle($path, 30)`, keeping head and tail with the ellipsis in the middle and never splitting a codepoint. Copy unified at the five named sites; the same screen's `Could not load your libraries.` moved with its flagged sibling (disclosed as an adjacent same-law violation surfaced by the queue evidence), and CollectionsScreen/FavoritesScreen/App-track aspects of the item verified already-standard at tip (stale). OUT-OF-BATCH OBSERVATION (reported, not moved): eleven further admin screens carry `Could not load the <feature>.` — the queue evidence named only AdminUsersScreen; the family sweep belongs to one dedicated copy lane. No CI `grep -L` gate was added for the declare line (the ask listed it as optional; workflow edits stay out of minors lanes).
- **The pins.** `AdminUsersScreenTest` flipped **red-first** honestly: old string + new pin measured FAIL, then green (raw captured in the lane log). NEW `tests/Unit/Ui/RecommendationCardWidthTest.php` (3): ASCII title at 20 cells ends with `…` at exactly 22 rendered cells and loses the word; CJK title survives as valid UTF-8 with no U+FFFD at 12; the default 50-budget pin has true teeth (old code emitted 61). `RecommendationsScreenTest` gained the narrow-viewport law (cols=30 → every card line ≤ 30; old code emitted 54). `SidebarTest` gained the clip-says-ellipsis pin (fits untouched). NEW `tests/Unit/Screen/AdminMetricsRoutesPanelTest.php` (2, reflection-driven): the ASCII route keeps BOTH ends and the `...` fossil is killed; the CJK route is never byte-split (one over-assertion corrected in-lane after a measured full-suite red — the tail budget honestly clips the leading character of the kept phrase; disclosed). One missed-test discovered by the suite, not by grep: `AppTest:2604` pinned the substring `'Cannot play'` (earlier grep used the full sentence) — flipped red-then-green, disclosed. `BrowseScreenTest`'s libraries strings were display-passthrough fixtures (not red-first). Suite: 3329→3336 tests / 20096→20122 assertions (exactly +7/+26); inherited `AdminClient.php:2697` phpstan error untouched (owner-reel'd, master-red since b2ee856's own CI). Locale catalogs untouched — all five strings are inline consts, 61 × 6 parity held by guard.

### Fixed — minors batch W-min14 (M-CONSOLE-03 · 37 · 45 · 46 · 48 · 53 · 69 · 92): the README speaks human instead of campaign — no phase jargon, the install answer moves up, the Live TV bullet reports what shipped — and token/config temp files are born 0600, initials and cast labels go grapheme-safe, the manual documents the recommendations and filter-bar keymaps, the graphics doc spells colour — 2026-10-30

- **The defects.** (console__a11y · console__enduser · console__newcomer ×3 · console__secaudit · console__tuispec · console__uxdesign · console__writer.) The README opened the reader's journey with "**Status: Phases 0–10 complete**" — internal campaign vocabulary never defined for readers — then parked a 114-line status wall (render-mode tables included) *before* Requirements/Install, told the reader Live TV "create / edit are deferred to the web admin" while `AdminLiveTvScreen` ships full in-terminal editing (tuner scan/toggle/rename/delete, channel toggle/rename, `R` record program and `S` record series from the guide, rule edit forms), and the manual skipped the Recommendations keymap the code actually answers (`j`/`k` navigation, `X`/`Q` aliases) and the filter-bar editing keys its own hint advertises (`Tab`/shift-`Tab` cycle fields, `←`/`→` change the focused value, `c` clears, `Esc` closes with filters applied). `TokenStore::persist()` and `Config::save()` created their temp secret with `file_put_contents` — born under the caller's umask, commonly 0644 world-readable, *then* chmod'd — while the class docblock promised it was "never momentarily world-readable". `DetailScreen::initials()` built cast labels with byte `substr`/`strtoupper`: Cyrillic and CJK names surfaced mojibake. And `docs/terminal-graphics.md` mixed five American `color` prose spellings into the otherwise British family the rest of the docs ratified. (The badge half of M-CONSOLE-48 verified stale: the README badge already resolves `v/release?include_prereleases`, and the rolling `latest` prerelease now exists on origin.)
- **The cures.** README: the phase jargon is gone ("every screen and subsystem below is shipped", the five `Phase N` connectors became plain prose — `grep -i phase README.md` is now empty); the `## Render modes` table and status wall moved *after* Run it so pitch → Documentation → Requirements → Install → Run it answers "can I run this?" in one scroll; the two cross-pointers flipped to stay honest ("under **Run it** above", "see *Status* below"); the intro gained the full command-palette label census (Search through Quit plus the per-library `Go to <library>` jump) the shipped registry actually offers; the Live TV bullet now lists what the terminal does. Both persist paths pre-create the temp file with `fopen(..., 'x')` under a `umask(0o077)` guard — born 0600 — and restore the caller's umask before writing anything. `initials()` moved to `mb_substr`/`mb_strtoupper` (the house multibyte idiom used by `Truncate`, `FilterBar`, `SyncPlayModal`), preserving its shipped last-then-first initial order; `docs/terminal-graphics.md` prose became colour/Colours/coloured (code identifiers like `TrueColor` untouched; the `docs/dev/client-console.md` site verified stale — no prose `color` remains there). Catalog hint strings were deliberately NOT restyled (M-CONSOLE-11 owns hint style, landed in W-min13) — the keymaps are documented, the hint literals stay.
- **The pins.** NEW `tests/Screen/DetailScreenInitialsTest.php` (8 tests via `ReflectionMethod`): ASCII rows pin the preserved order (`Luke Robinson` → `RL`) while the Cyrillic (`Анна Иванова` → `ИА`) and CJK (`佐藤 花子` → `花佐`) rows carry true teeth — the old byte code produced mojibake there (one-shot probe-proven, then reverted). `tests/Config/ConfigTest` and `TokenStoreTest` each gain `testSaveUnderAnOpenUmaskStillLandsOwnerOnlyAndRestoresTheCaller` — save under `umask(0o000)` lands mode `0600` and leaves the caller's umask untouched; these are contract pins, not mutation teeth (the old chmod-after path reached the same end state — the cured window is creation-instant and not externally observable; disclosed). The README restructure is held green by `ReadmeFeatureIntroDocsTest` (its palette-census law reddened on the moved wall — measured red, then green with the intro enumeration), `PlayerKeyDocsTest`, `ReadmeTestFixturesDocsTest`, and `TerminalGraphicsDocsTest`. Suite: 3319→3329 tests / 20084→20096 assertions (exactly +10/+12: two umask pins + eight initials datasets).

### Fixed — minors batch W-min13 (M-CONSOLE-06 · 08 · 11 · 15 · 16 · 30): half-block depth told three ways, five failure-copy templates unified to the `Could not X` family, key hints house-styled in en, French apostrophes typographed, the sign-in/sign-up flow named one way, grid keys reach the summaries — 2026-10-30

- **The defects.** (console__a11y · console__copywriter ×4 · console__docmaint.) `docs/terminal-graphics.md` priced the half-block renderer at "16/256" colors while README and the manual said 24-bit — and the code settles it: `HalfBlockRenderer` tints every cell through `Ansi::fgRgb()`/`Ansi::bgRgb()`. End-user failure copy spoke five grammars at once (`Could not X.` / `X failed to Y` / `Failed to X: ` + raw / bare `'Failed: ' . getMessage()` / `Action failed.` / `An error occurred.`). The en key hints mixed Title-Case-with-colons, Title-Case-bare, and lowercase families — and the colon hints on four screens advertised `A:`/`R:` shift-state for handlers that read lowercase-only runes. `fr.php` showed straight and curly apostrophes in one language. The account flow cycled four names (`Sign in` / `Login failed` inside it / `Register` + `create account` / `back to login`) within two keystrokes. The README keys summary and the manual's Navigation table omitted the grid keys the in-app hints advertise (`R` refresh, `s` shuffle, `c` clear, `q` quit, `H`/`P`/`a`).
- **The cures.** Graphics table row now reads 16.7M (24-bit), matching both other surfaces and the vendor renderer (new law 7 in `TerminalGraphicsDocsTest` derives `Ansi::fgRgb(` from the renderer source and reddens the fossil `16/256` on any surface). Failure copy unified onto the `Could not X` family the codebase already ratified: `StatsScreen`'s raw `getMessage()` echo routed through `ExceptionSentences::sentence()` with a curated fallback; the three `ExceptionSentences::composed()` prefixes and the two remaining PlayerScreen toast sentences (`Subtitles failed to load.`, `Failed to mark as watched.`), `ParentalControlsScreen`'s `Action failed.` fallback, and `SyncPlayModal`'s `An error occurred.` placeholder all moved; `detail.rating_save_failed` en value became `Could not save the rating: `. Admin-detail terse forms stay (the review's explicit exemption), `DownloadService`'s path-bearing exception message is log surface, not UI copy. Key hints: `recommendations.hint` and `detail.actions_hint` restated lowercase/space-separated/`⏎`, and the four colon-family screen HINTs (`WatchHistory`, `Favorites`, `Playlists`, `Collections`) swept into the same house style — now also honest about case (`a  add      r  remove`, lowercase handlers). `fr.php`'s five remaining straight apostrophes became typographic `’` (13/13 values curly). Account naming canonicalized: login-error fallback `Could not sign in. Please try again.`, frame titles `Sign in`/`Sign up`, Register hint `Enter  sign up      Esc  back to sign in`; `Last login` stays — the ratified noun-as-data-label exception. README keys line completed (`R s c u/n [ ] q H P a`); manual Navigation table gains six rows; the palette half of the ask was already cured at parent (README carries the full derived census, `ReadmeFeatureIntroDocsTest` proves it green untouched). M-CONSOLE-22 and M-CONSOLE-85 verified stale-cured at 2902519 (`merge-base --is-ancestor` in this repo): no `PHLIX_DEBUG` claim survives anywhere, and the dev guide's Config key-field list names exactly the four live readonly props.
- **The pins.** NEW `tests/Docs/GridKeysDocsTest.php` (2 laws): the single-key census is regex-derived from `BrowseScreen::SIDEBAR_HINT`, the `railsHint()` literal, and `LibraryScreen::HINT`, and every derived key must be back-ticked in both README and the manual's Keybindings section — mutation-proven red on the parent docs, green on the cure. `TerminalGraphicsDocsTest` law 7 as above. Lockstep moves (copy pins, not new laws): `TranslatorTest` (recommendations.hint), `AppTest` (login fallback), `LoginScreenTest` (frame title), `ToastSentencePunctuationTest` (SyncPlayModal named fallback + subtitle docblock-echo law). Suite: 3316→3319 tests / 20075→20084 assertions (exactly +3 from the two new pin files); locale parity guard holds at 61 keys × 6 catalogs.

### Fixed — minors batch W-min12 (M-CONSOLE-20 · 43 · 82): config-directory precedence told backwards vs `Config::dir()`, and "carrier law" estate jargon leaves the user manual — 2026-10-30

- **The defects.** (console__devops · console__enduser · console__ipd · console__writer.) The manual's Config-directory bullets inverted the lookup order — they promised `~/.config/phlix/` on Linux/macOS and made `XDG_CONFIG_HOME` an "Other"-platforms courtesy, while `Config::dir()` honours `XDG_CONFIG_HOME` on every platform first; and the SyncPlay `ws_port` row spoke in internal shorthand ("phlix-server 424c14d0 carrier law") that no user-facing doc should require a campaign glossary to decode.
- **The cures.** The bullets now mirror the code exactly — `$XDG_CONFIG_HOME/phlix/` whenever set (all platforms), else `~/.config/phlix/`, with the Windows `HOME`→`%USERPROFILE%`→temp resolution called out; the parenthetical is rewritten in plain prose per the queue fix-essence. Batch's other five items verified stale-cured at tips already in `master`'s ancestry: M-CONSOLE-02 @8e8b068, M-CONSOLE-36 @d8c1d2d, M-CONSOLE-38 @a2ae65d, M-CONSOLE-49 @6ef66fc (no `git@github` clone URL remains in docs or README), M-CONSOLE-80 @5b1a7ec — each proof `git merge-base --is-ancestor` in this repo.
- **The pins.** `tests/Docs/ConfigVocabularyDocsTest.php` gains law 6: `Config::dir()` is RUN under a scratch `XDG_CONFIG_HOME` and the manual's Config-directory section must claim that unconditional precedence (plus the Windows fallback), while the fossil inverted bullet reddens the test — mutation-proven: re-injecting the old text fails exactly the new law, restoring greens all six.

### Fixed — minors batch W-min24 rework (M-CONSOLE-44): the README Test section stops generalizing past the one fixture it ships — 2026-10-30

- **The defect.** (console__ipd m.) README.md claimed "the poster test
  synthesizes its own image with `gd`, so the suite needs no fixtures" while
  `tests/Unit/Api/ServerRouteManifestGateTest.php` loads
  `tests/fixtures/server-route-manifest.json` — a vendored byte-for-byte copy
  of the contracts route manifest. True of image/video synthesis; false as a
  generalization about the suite.
- **The cure.** The sentence is qualified per the queue fix-essence: no
  BINARY fixtures need downloading, and the one vendored text fixture — the
  route-manifest JSON — is named where the gate uses it. M-CONSOLE-31, the
  batch's other item, needed no code: its docs/terminal-graphics.md cure
  landed earlier under the writer-M49 wave (81426c0 + 74175be).
- **The pins.** NEW `tests/Docs/ReadmeTestFixturesDocsTest.php` (3 laws,
  bidirectional, fixture inventory re-derived from the tree): every file in
  `tests/fixtures/` is named in the README Test section; every fixture path
  the section names exists on disk; while the directory is non-empty the
  "needs no fixtures" claim reddens (mutation-proven: reverting the cure
  reddens laws 1 and 3, restoring greens all three).

### Fixed — minors batch W-min11 (M-CONSOLE-09 · 60 · 61): CLI usage surface made self-honest, malformed `--mode` priced at its contract exit code, one toast-sentence grammar — 2026-10-30

- **The defects.** (console__tuiarch m2×2, console__copywriter m2.)
  `--help`/`-h` fell to `default:` — "Unknown command: --help" on stderr,
  exit 2 — while `--version`/`-V` and `run --selftest` worked unadvertised:
  HELP_TEXT listed none of the accepted alias forms. A malformed `--mode`
  value (`--mode=banana`) was never validated at the scan; it reached
  `MosaicFactory::forMode()`'s throw and the outer catch, exiting 1 — the
  generic-exception code — for the textbook usage error the file's own
  header contract prices at 2. The bare-mode scan absorbed any known mode
  word anywhere in any argv (`$i >= 2`), so `phlix doctor sixel` and a mode
  word mid-`frame` silently mutated command behaviour. And the toast family
  carried two grammars: period-less standalone sentences ('Could not play
  this track', 'Cannot play this audiobook', 'Could not locate this episode
  in its series', 'Subtitles failed to load', 'Failed to mark as watched',
  'An error occurred', 'User updated'/'User created', 'Schedule updated',
  'Library job queued', 'Type "restart" to confirm') beside period-ed
  siblings ('Setting updated.', 'Server removed.', 'PIN must be 4 or 6
  digits.').
- **The cures.** `--help`/`-h` map to the `help` case; HELP_TEXT and the
  README command-inventory sentence advertise every accepted form
  (`-V`/`--version`, `-h`/`--help`, `run --selftest`). The mode scan
  validates flag-form values against `$KNOWN_MODES` at the boundary —
  exit 2 with the usage line, before any TTY gate or command dispatch —
  and restricts bare absorption to a trailing argv element of
  run/poster/frame. Every named toast literal takes its period (the
  ExceptionSentences composed family already normalized its own via
  `terminate()`), and the PlayerScreen docblock echo moves with its
  literal.
- **The pins.** BinPhlixTest +6: both help flags exit 0 printing usage;
  HELP_TEXT advertises all five alias tokens; README inventory carries the
  same alias set (help-is-SSOT both-sides); `--mode=banana` exits 2 naming
  the mode (on `run` before the TTY refusal — the review-era exit-2
  message differs — and on modeless `doctor`, review-era exit 0); the
  scan-law structural pin refuses the `$i >= 2` anywhere-absorption shape.
  New ToastSentencePunctuationTest (4): token_get_all sweep pinning every
  direct `ShowToastMsg::kind('<literal>')` first-arg as terminated (or an
  explicit `:` prefix), the App playback consts pinned by reflection, and
  named guards for the fallback shapes the parser cannot see through.
  Mutation teeth: parent-shape bin → all 5 behavioural/alias pins red
  (measured); one reverted period pair → 2 punctuation pins red (measured);
  restored both ways green.
- **Measured.** Full serial run 3302 → 3312 tests, 20028 → 20068
  assertions, Skipped 9 → 9 (the pre-existing 14 collection deprecations
  held on both sides); phpstan prod corpus unchanged (the single inherited
  AdminClient.php:2697 `return.type` error, file untouched — non-attribution
  by zero diff), tests corpus 0; phpcs `phpcs.xml` src + `phpcs-tests.xml`
  tests exit 0 (raw PSR12 clean on the new/edited test code;
  AdminLibrariesScreenTest's raw-PSR12 line-length report is pre-existing
  prose untouched apart from its one re-pinned assertion). One local test
  pin (`AdminLibrariesScreenTest`) moved with its cured literal — from
  measured red.
- **The stale.** Queue siblings M-CONSOLE-07 (watch docs — README 'Hub
  relay watch' + manual 'Hub relay consumer' sections +
  WatchCommandDocsTest), M-CONSOLE-29 (manual Admin row to the full shipped
  surface + ScreenInventoryDocsTest drift pin), M-CONSOLE-35 (render-mode
  config claim purged — a2ae65d lineage, console.md:121 states the truth),
  M-CONSOLE-93 (both Config.php cites read `/api/v1/users/me/settings`),
  M-CONSOLE-94 (no invented mode list, `braille` gone — 1d42d37) verified
  cured at HEAD, no edits.

### Changed — paste-replay prose to reviewer-exact truth: CapturesSlash enumeration completed, per-PasteMsg chunk law stated, mutation-teeth header measured; the M44 landed-parent absolutes folded and the OSC-52 channel note faded (review console__tuispec, M-CONSOLE-44 r4) — 2026-10-29

- **The defect.** r2's SHIP verdict queued four prose minors on the M44
  paste twin; r3 re-confirmed all four live at tip after adjudicating the
  previously-claimed fix pass a zero-footprint phantom. The `pasteAsKeys`
  docblock enumerated six CapturesSlash surfaces where the tree has eight
  (RecommendationsScreen was already missing from the r1 list; ServersScreen
  gained the interface post-8793a43 via CON-40 `19b2d3e`); the
  `MAX_PASTE_REPLAY_KEYS` docblock said "per paste" where the framework
  delivers per chunk; the `AppPasteTest` header repeated r1's "drop the
  dispatch branch → tests 1/3/4" while r2's re-measurement showed all
  seven consumption pins red (and the entry-pin insertion had drifted the
  surviving ordinals — a named method, not an ordinal, carries each law);
  and 8793a43's immutable entry carries stale-inherited suite absolutes
  plus the OSC-52 channel mischaracterization.
- **The cure.** Docblock enumerates all eight implementers (ServerScreen/
  ServersScreen/Login/Register/Search/Library/Player/Recommendations); the
  cap docblock states the chunk law — InputReader splits pastes larger
  than its `MAX_PASTE_BYTES` 1MiB buffer (InputReader.php:57, surfaced by
  `surfaceOversizePaste` at :467) into several `PasteMsg`s, so the 4096
  replay cap binds per chunk: proportional total, each dispatch bounded.
  The test header restates the measured teeth: drop the dispatch branch →
  all 7 consumption pins red / the entry-pin green; the newline→Enter, cap
  and space-as-Char probes now name their methods
  (`testPasteNeverProducesEnterOrTab`, `testPasteReplayIsCapped`,
  `testPasteSpaceBecomesSpaceKeyType`).
- **The fold.** 8793a43's entry states "Full serial run 3210→3217 tests,
  17248→17340 assertions" — figures inherited from the fix lane's scratch
  baseline, not its landed parent. Measured at the real parent `2156f59`
  (r1 round): 3219 tests / 17,793 assertions → 3226 / 17,885 at 8793a43.
  The +7/+92 delta the entry itself claims stays exact; these are the
  landed absolutes (the shipped entry remains verbatim — history is
  verbatim, corrections fold forward).
- **The fade.** The same entry's "(or any OSC52 paste) was a silent no-op
  estate-wide" mischaracterizes the channel, faded here for the record:
  OSC-52 operates through the `ClipboardMsg` request/reply channel
  (InputReader.php:808-817); `PasteMsg` originates solely from the
  bracketed-paste mode-2004 CSI envelope (`ESC[200~`…`ESC[201~`); with
  2004 off — the default at every terminal before c272cad enabled it —
  pastes typed straight through as raw keys, which is what kept the
  replay seam inert.
- **Suite.** Comment-only change; full serial run held at the tip
  baseline measured this pass: 3302 tests / 20,028 assertions,
  deprecations 14, skips 9, exit 0; `--filter AppPasteTest` 8/8 green.
  phpstan src = the one inherited `AdminClient.php:2697` finding
  unchanged, phpstan-tests clean; phpcs `phpcs.xml` / `phpcs-tests.xml`
  and bare PSR12 add zero new findings (the same 18 long-line warnings in
  `App.php`, none on touched lines). i18n catalogs inert (61 keys,
  parity check green).

### Changed — vendor-patches doc reconciled with the workflow, .gitignore and the filesystem; the fictional patch pipeline purged with a runtime-derived pin (review console__writer, M-CONSOLE-51) — 2026-10-29

- **The defect.** `docs/vendor-patches.md` contradicted itself and the
  repository. Its header called the file "this directory" that "captures
  hand-patched vendor files" whose patches "are applied as part of the CI
  pipeline" — while a few lines below the policy reads "**Do not hand-patch
  vendor files.**" The CI job neither applies nor is named as written: the
  doc says `vendor-patches-check`, the workflow says `vendor-patches`, and
  its step is a tamper grep over a plain `composer install` tree. The
  "`patches/` directory exists as a placeholder" was false — no such
  directory has ever existed in the repository's history (`git log --all --
  patches/` is empty) — and the `extra.patches` instruction was inert
  decoration: no patch plugin in `require`/`require-dev`, `extra` empty.
  The quoted grep block had drifted from the live one on three axes
  (still listing bare `ORIGINAL`, which `09b4228` deliberately dropped
  because packages ship `COMPOSER_ORIGINAL_INIS`; missing the ANSI-red
  `PATCH` marker; wrong command shape). Meanwhile `vendor/` is untracked
  (`.gitignore`: `/vendor/`), so the whole "capture" premise had nowhere
  to live.
- **The cure.** The doc now states the executed truth: a policy document,
  not a directory; `vendor/` Composer-managed and untracked; the
  `vendor-patches` job **applies nothing — it only detects and fails**;
  the live detection step quoted verbatim from `.github/workflows/ci.yml`;
  the marker set and the `ORIGINAL` exclusion told honestly; the
  unavoidable-patch section reduced to the sanctioned ladder (fork +
  `repositories` / upstream PR) with any future real pipeline required to
  land tooling, prose and pin in one change. Sibling docs swept: the only
  other teller of this story, `docs/steps/ci-baseline-C9.md`, was already
  cured by the M-CONSOLE-53 pass; README carries no mention.
- **The pin.** `tests/Docs/VendorPatchesDocsTest.php` (8 tests, 91
  assertions, tests/Docs tradition): job name, detection line, marker
  alternation, `patches/` absence, untracked-vendor posture and
  patch-tooling absence all DERIVED from ci.yml, .gitignore, composer.json
  and disk; the prose fossils may never return to any README/docs markdown
  (CHANGELOG history exempt). Red-on-parent measured (8 failures against
  the pre-cure doc); mutation probes planted: a marker swap in the
  workflow reddens exactly the verbatim-quote law, restored green.

### Changed — terminal-graphics doc to the real pipeline and the real test harness; retired decoder doubles purged from prose with a runtime-derived pin (review console__writer, M-CONSOLE-49) — 2026-10-29

- **The defect.** `docs/terminal-graphics.md` still narrated a removed
  architecture in present tense: the Testing section advertised test
  doubles `SixelDecoder`/`Iterm2Decoder`/`KittyDecoder` living in
  `tests/Graphics/`, and How-It-Works plus the architecture diagram cast
  those same ghosts as the poster ENCODERS over an `RgbFrame`. None of
  those classes exist anywhere in src/ or tests/ (grep: docs only); the
  suite's own successor (`PosterGraphicsStreamTest`) says in its header
  that it replaces those hand-made doubles, which "merely implemented
  the sugar-video Decoder interface over canned frames" — the doubles
  were the retired strategy, not the current one.
- **The cure.** The three stale sections were rewritten to executed truth:
  the encode path is `MosaicFactory` → sugar-image `Mosaic::render()` →
  `SixelRenderer`/`Iterm2Renderer`/`KittyRenderer` (+ the cell renderers,
  with ANSI256/TrueColor as tinted ASCII ramps), graphics blobs painted
  through `ImageLayer` markers; the harness is
  `tests/Graphics/PosterGraphicsStreamTest.php` (real protocol bytes
  round-tripped through sugar-testing's `SixelStream`/`KittyStream`/
  `Iterm2Stream` — measured OK, 10 tests/1,627 assertions) and
  `tests/Ui/PosterRenderTest.php` (MediaItem → PosterCard → PosterLoader →
  Mosaic — measured OK, 21 tests/51 assertions). `RgbFrame` remains true
  only for the video decode path and no longer appears in the doc.
- **The pin.** `tests/Docs/TerminalGraphicsDocsTest.php` (5 tests, 35
  assertions): README/docs and src/bin/tests carry none of the retired
  double names; the covered modes derive at runtime from the stream
  suite's own data provider and each must be named by its `<Mode>Stream`
  decoder; every backticked `tests/...php` cite must exist; every
  encoder class the doc names must autoload. Red-on-parent measured
  (1 error + 3 failures against the pre-cure doc); mutations planted:
  re-adding a dead name reddens law 1 alone, swapping `SixelStream` out
  of the doc reddens law 3 alone, both restored green.
- **The r2 cure** (review verdict REWORK, issues=1): the r1 diagram had
  re-rooted itself on the same defect class — a "PlayerScreen (orchestrates
  rendering) —render mode→ MosaicFactory" edge the code contradicts (the mode
  is parsed from CLI argv and consumed at container-build time in `bin/phlix`,
  before any screen exists; `PlayerScreen` never references `MosaicFactory` and
  is in fact downstream: `App` opens it with
  `PlayerScreen::productionFactory($this->posters->protocol(),
  $this->posters->cellSize())`). The diagram now traces the real spine
  (CLI → factory → Mosaic → renderers) with a code-anchored note showing
  `PlayerScreen` where it actually sits. A sixth runtime-derived law pins the
  edges in both directions (measured: the suite is now 6 tests / 42
  assertions; planted r1-fiction doc and planted player-side factory
  reference each redden law 6 alone).

### Fixed — hardcoded truecolor hexes routed through the Theme palette; a census law keeps the bypass class dead (review console__uxdesign, M-CONSOLE-48) — 2026-10-29

- **The defect.** Four widgets emitted raw 24-bit colour straight into the
  frame: `RecommendationCard` (`#ffcc00` stars, `#0066cc` badge, `#ffffff`
  title), `RatingBadge` and `UserRatingPicker` (`#ffcc00`, `#ff6666`), and
  DetailScreen's cast avatars (a fixed six-hue saturated ramp applied as
  `->bg($hex)`). None took the active `Theme`, none went near
  `resolveProfile()` — so the theme picker silently failed to cover these
  surfaces, the `#ffffff` card title was invisible on precisely the light
  terminals `daylight` exists for, and 16-colour terminals got undowngraded
  SGR. `Style::new()->fg('#rrggbb')` was measured emitting
  `\e[38;2;…` byte-verbatim under every theme.
- **The cure.** `Theme` gains the content-widget role palette — roles
  `star`/`badge`/`title`/`danger` + a six-hue avatar ramp, mapped per theme
  — and two style factories following the house `brandStyle()` idiom
  (`Color::hex()` + `resolveProfile()`): `widgetStyle(role, reversed:)` and
  `avatarStyle(slot)`. Nocturne carries the historical hexes in the same
  emission order, so the default theme stays byte-identical (all four
  widgets' pre-fix renders are pinned golden); Daylight remaps every role
  that was illegible on a light field (dark gold, its own accent, an
  honest terminal-default title, dark red, pastel avatar chips); Midnight
  lifts the badge onto its accent. Unknown role/palette-less theme/negative
  slot fail loud at the boundary.
- **The law.** `ThemePaletteSoleSourceTest` censuses src/ for colour hexes
  and raw `38;2` sequences outside `Theme.php` (the sole legal palette home
  — red on the 14-offender parent) and carries the byte-goldens, the
  daylight legibility sweep, full preset coverage and the fail-loud arms.
  Re-adding one bypass reddens the census leg by filename.
- **Numbers.** Unit suite 3264→3275 tests (+11), 18702→18867 assertions
  (+165), skips 9 held, measured serial at the 65a31fa base; phpstan
  prod+tests identical to parent (sole error remains the inherited
  AdminClient:2697 return-shape); phpcs src+tests+PSR12 on every touched
  file at 0 errors and no new warnings; i18n hardcoded + 6-catalog parity
  gates green; mutation probe (bypass re-added to RecommendationCard) → the
  named census failure. Capability-posture disclosure: the app never
  negotiates a terminal profile at startup (`Style::setDefaultProfile()`
  has no call site outside `phlix doctor`), so `resolveProfile()` is a
  pass-through today — the cure matches the existing chrome idiom exactly;
  startup negotiation is a separate decision.

### Fixed — truncation honors display cells at the shared choke; the codepoint-counting admin family is extinct (review console__uxdesign, M-CONSOLE-47) — 2026-10-29

- **The defect.** `AdminDuplicatesScreen`, `AdminWatchHistoryScreen` and
  `AdminWebhooksScreen` each carried a byte-identical private `truncate()`
  counting CODEPOINTS (`mb_strlen`/`mb_substr`) where the terminal bills
  CELLS: the review measured `怪物映画の非常に長いタイトル` (28 cells, 14
  codepoints) coming back 19 columns wide on a 10-cell budget — every CJK or
  emoji media title blew its table column ~2×. The same codepoint cut can
  split a ZWJ family emoji or orphan a combining mark, and
  `ExceptionSentences::clamp()` shared that weakness via `mb_strimwidth`.
- **The choke.** New `Ui\Truncate::withEllipsis(string $text, int $maxCells)`
  over the vendor's grapheme + east-asian-width `Width` splitter (the same
  helper Sidebar/DetailScreen/Playlists already call directly): result never
  exceeds the budget, surviving clusters are always whole, the ellipsis
  appears exactly when a cut happened, `$maxCells <= 0` yields `''`.
  All three screens' cells and the exception-sentence clamp now route through
  it; the private copies are deleted and the `ScreenConcernSingleSourceTest`
  ratchet baseline drops its `truncate:189b1d7818ff => 3` row.
- **Pins.** +2 files / +13 tests / +1027 assertions (suite 3264 → 3277,
  deprecation and skip counters unchanged): width tables (CJK 28-at-10, ZWJ
  never severed, no lone trailing combining mark at any budget, invariant
  sweep over a mixed corpus at budgets 1..40), per-screen cell pins driven
  through the public `update(LoadedMsg)` seam (red on the old helpers:
  46 vs 28 and 52 vs 40 cells measured), and an extinction + caller-route
  census over `src/`. Mutation probe: reverting one caller reddens exactly
  its three named pins.

### Fixed — compositor honors single-logical-line graphics frames; overlays measure display width, not blob lines (review console__tuispec, M-CONSOLE-42) — 2026-10-29

- **The defect.** `PlayerScreen::renderBase()` deliberately keeps a graphics-mode
  frame on ONE logical line (`$blob . graphicsChrome()` — cursor moves only, no
  `"\n"`, docblock-player). Every App- and player-level compositor disagrees:
  `compositeNowPlayingBar()` `explode("\n")` + last-line replace swaps the whole
  video+chrome for the 1-row bar; `MetricsOverlay::overlay()` splices row 0 and
  `Width::dropAnsi` (which passes only CSI+OSC through) severs the DCS/APC sixel
  payload mid-blob; all eight `Veil::composite` menus resolve their canvas from
  newlines and so see a 1-row screen; the vendor toast splices the same way.
  Reachable today: `App::openPlayer()` never tears down the App-owned
  now-playing session, so music + sixel video co-exist by design.
- **The model.** A graphics frame is OPAQUE-FIRST-LINE and stays canonical.
  New `Screen\LineAligned` contract (PlayerScreen: false only with a graphics-mode
  inner mounted); new `Ui\Graft` writes each overlay row via
  `Ansi::cursorTo(row, col)` with the anchors mirroring sugar-overlay's
  `Position::CENTER` (`floor((bg − fg) / 2)`) and the top-right splice
  (`max(0, cols − boxWidth)`) 1:1 — same box, same cells, never byte-splitting
  the blob. `render($background, bool $opaqueFrame = false)` threads the seam
  through the 7 reachable overlays (chapter/audio/subtitle/quality/sleep-timer
  menus, SyncPlay modal, command palette) + `SyncPlayOverlay::render` +
  `MetricsOverlay::render`; the now-playing bar writes the bottom row with an
  absolute move + erase after the chrome (bar wins its row); the sugar-toast
  splice, having no graft path in the vendor, is skipped over opaque frames —
  queued toasts wait the video out (the review's sanctioned alternative).
- **Pins.** `tests/Ui/GraftTest.php` +6 (anchor math incl the live Veil-center
  numbers, DCS byte-fidelity, 1-line invariant, clamp legs);
  `tests/Screen/GraphicsFrameCompositingTest.php` +9 (App-level HUD/bar/palette/
  toast graft vs a live mounted `Player::fromDecoder(mode: Mode::Sixel)` frame —
  the sixel view really is one `"\x1bP"`-headed line — legacy-splice-unchanged
  control over plain frames, text-mode control). Red-on-parent doubly proven:
  parent `MetricsOverlay::render` replaces the blob head live, and the new files
  fatal-load on 9cd33c2.
- **Gates (measured at this commit).** Full suite 3234 tests / 17,845 assertions,
  0 failures / 0 errors / 9 skipped (shared tree also carries sibling-lane docs
  edits, +14 tests over the clean 3205/17,239 base). The lane adds exactly +15
  tests / +51 assertions, measured per-file: `GraftTest` 6/18,
  `GraphicsFrameCompositingTest` 9/33; the docs content-scan tripwires re-derive
  their loop counts from this CHANGELOG/README text itself and shift by a few
  assertions with each prose pass (never pin them from memory). phpstan: 1 error
  = the known `AdminClient::alternatePosters()` inherited-red (identical at
  parent). phpcs both repo standards exit 0. i18n: zero new user strings
  (hardcoded + catalog checks pass).
### Added — run entrypoint enables bracketed-paste terminal mode 2004 so the M44 replay actually fires (review console__tuispec, M-CONSOLE-44) — 2026-10-29

- **The missing half.** `8793a43` shipped the consumption seam (`App::dispatch()`
  PasteMsg → typed-key replay, sanitizer law, 4096 cap) but the shipped app
  never entered it: `bin/phlix` constructed `Program` with the default
  `ProgramOptions` (`bracketedPaste = false`), and Program writes `ESC[?2004h`
  only when the option is set — terminals never wrapped pastes, InputReader
  never emitted a `PasteMsg`, and the replay seam stayed inert (raw pasted
  newlines also keep auto-submitting half-filled forms without mode 2004).
- **The cure.** The `run` case now passes `new ProgramOptions(bracketedPaste: true)`
  as Program's second argument, with a rationale docblock; the consumption
  law is untouched.
- **New pin.** `tests/AppPasteTest.php` +1:
  `testBracketedPasteModeIsEnabledAtTheEntrypoint` — a source-content regex on
  `bin/phlix` (precedent: `UpgradeGuideV1DocsTest` parses the same entrypoint).
  Red-on-parent measured at `19b2d3e` (1/1); mutation: deleting the option
  reddens exactly this pin while the 7 consumption pins stay green.
- **Verification.** Suite 3248→3249 tests / 18649→18650 assertions (+1/+1
  exact, both sides measured serial at this head), 0 failures, 9 skips,
  14 PHPUnit deprecations held. phpstan src config = the pre-existing
  `AdminClient.php:2697` inherited finding only (measured at parent; separately
  owed); phpstan-tests clean; phpcs `phpcs.xml` src + `phpcs-tests.xml` tests
  exit 0 with zero new findings (`bin/phlix` bare-PSR12 delta 9→9, all
  pre-existing); i18n catalogs (61 keys) + hardcoded scanner green — no
  user-facing strings added.

### Fixed — admin tables degrade by dropping named columns; the primary column never vanishes (review console__uxdesign, M-CONSOLE-46) — 2026-10-29

- **The defect.** `Table::render` passed the caller's column spec straight to
  sugar-table, whose width solver deducts every named column AND a 1-cell gap
  per column boundary before the `width: 0` flex column gets what remains —
  on narrow terminals the remainder went negative and the PRIMARY SILENTLY
  VANISHED (measured at HEAD on AdminUsersScreen's 68-col spec rendered into
  `cols - 4`: Username was a 4-cell stub at 76 content cols — 80-col terminal,
  the app's most common venue — deleted with its header at ≤72, and at 60 the
  clip ate even the last fixed header). No priority or degrade policy existed
  anywhere in the stack; ~31 call sites shared the pattern.
- **The cure.** One budget pre-pass at the same choke point:
  `Table::reservePrimaryColumns()` drops the RIGHTMOST named column until
  every kept column can show its own header (primary floor = its header's
  DISPLAY width via `Width::string`, grapheme/East-Asian aware, additionally
  floored at 4 cells for degenerate empty-title specs), spending the same
  gap-cell currency the vendored solver charges. Declaration order IS
  priority — every screen already lists its identifier first and its
  trailing metadata last. The primary is never dropped: at worst it renders
  at its own floor with sugar-table's honest `…`-marked truncation. Tables
  that fit (every wide-terminal render) and tables with no primary at all
  pass through byte-identical. No caller specs changed; no display strings,
  so the 7-locale catalogs are untouched.
- **Pins.** `tests/Ui/TableTest.php` +6 tests (red-on-parent: the 80-col-band
  stub test, the never-deleted sweep, and the ladder test — the other three
  are overreach guards); the sweep asserts the Username header and a full
  `alice` cell survive every content width 8..120 with every line exactly
  the requested width; the ladder pins the exact drop boundaries (Last login
  below 80, Status below 59, Role below 48, Email below 39); a 1..7 sweep
  pins the primary shrinking to its honest truncation instead of being
  deleted; the width-100 header line is pinned BYTE-IDENTICAL to the
  pre-cure render. Mutation probes: charging no gap cells reddens 3 tests;
  removing the pre-pass reddens 3; letting the ladder eat the primary itself
  reddens the degenerate-width pin (the first two law tests alone were
  blind to it — the sweep floor was lowered to expose it).
- **Verification.** Suite 3219→3225 tests / 17793→18501 assertions (both
  sides measured serial at this head; 14 deprecations / 9 skips unchanged),
  0 failures. phpstan src unchanged at the one pre-existing inherited
  `AdminClient::alternatePosters()` red (owner-reel-tracked, not this file);
  phpstan-tests clean. phpcs `phpcs.xml`/`phpcs-tests.xml` exit 0; bare PSR12
  shows only the signature-line warning inherited from HEAD. i18n hardcoded
  + catalogs gates green.

### Changed — Servers-screen `a` key wired to a real inline add-server form (review console__tuiarch, M-CONSOLE-40) — 2026-10-29

- **The defect.** The class docblock promised "'a' add a server manually (URL +
  label, via form that submits AddServerMsg)", but the handler toasted "Use the
  palette 'Add server' action to add manually." — and `staticActions()` contains
  no such palette action. The empty-state copy pointed at the same phantom, the
  footer never advertised `a`, and `AddServerMsg` → `App::onServerAdd()` was dead
  wiring nothing in the UI ever produced. The documented manual multi-server flow
  was broken end to end.
- **The cure (inline form per the docblock; a working form mechanism exists in
  the action system — the sugar-forms machinery ServerScreen already embeds).**
  `a` now opens an inline two-field form (URL required, label optional) owned by
  ServersScreen; while it is open every key routes to it, and Esc cancels back to
  the list instead of popping the screen. Submitting normalizes the URL via
  `Config::normalizeUrl` (blank → error + fresh form, mirroring ServerScreen's
  never-touched-Enter belt), falls a blank label back to the URL host, and emits
  `Cmd::batch(AddServerMsg, OpenServersMsg)` — persisting through the live
  `onServerAdd` path and re-rendering the list from the saved config. The toast
  dead-end is deleted; the empty-state copy and footer now advertise `a`
  truthfully. The screen gains `CapturesSlash` (same law ServerScreen carries for
  URL typing: the App must not hijack `:`/`/` — Ctrl-K still opens the palette).
- **Docs.** The manual's Screens-table Servers row now advertises the `a` add
  key with the same one-sentence story as the footer and docblock (the row
  previously listed only Enter/h/r).
- **Tests.** New `ServersScreenAddServerTest`: 9 tests / 24 assertions — all red
  on parent, green after (incl. the regression pin that `a` must not return a
  `ShowToastMsg`). phpstan src/tests, phpcs (both standards) and the i18n checks
  green; the one phpstan src error (AdminClient return.type) is pre-existing.

### Fixed — SyncPlayModal room-name backspace cuts a codepoint, not a byte (review console__tuispec, M-CONSOLE-43) — 2026-10-29

- **The defect.** `SyncPlayModal::backspace()` sliced the room name with
  `strlen()`/`substr()` — byte semantics. One keystroke on a UTF-8 name cut a
  single byte out of the tail codepoint and orphaned a partial sequence:
  "café" became "caf\xC3" and "Room 🚀" grew a dangling "\xF0\x9F\x9A", both
  rendering as a mojibake replacement glyph in the field.
- **The cure.** `mb_substr($name, 0, -1, 'UTF-8')` — the same idiom the
  palette/search backspace paths already use (`FilterBar::editSearch()`,
  `SearchScreen`), with the emptiness guard tightened from a byte-length
  probe to a plain non-empty comparison.
- **Granularity law.** Deletion is per codepoint, deliberately not per
  grapheme cluster: a decomposed "e + U+0301" or a ZWJ emoji sequence sheds
  one mark per keystroke. Grapheme clustering needs ext-intl, which
  `composer.json` does not require and the CI matrix does not install —
  mbstring is the safe, already-assumed floor (a dozen `src/` call sites use
  it today). The tradeoff is documented at the method and pinned by tests.
- **Tests.** New `tests/Ui/SyncPlayModalBackspaceTest` (7 cases): 4-byte
  emoji, 2-byte composed accent, decomposed combining sequence, ZWJ
  sequence — each asserting valid UTF-8 at every intermediate step — plus
  ASCII regression parity, empty-field no-op, and the non-creation-state
  no-op pins. Red-on-parent measured at commit base: 4 failures, one per
  multi-byte vector; green after.

### Added — bracketed paste replays as typed keys into every text surface (review console__tuispec, M-CONSOLE-44) — 2026-10-29

- **The defect.** sugar-core's InputReader delivers a bracketed paste as ONE
  `PasteMsg` (InputReader.php:124), while every text surface in this app —
  the command palette, Search, FilterBar, the SyncPlay room name, the
  sugar-forms fields — consumes only Char/Space `KeyMsg`s. `App::dispatch()`
  had no `PasteMsg` arm at all: the message fell through to the catch-all,
  each screen's model returned itself untouched, and Ctrl+Shift+V (or any
  OSC52 paste) was a silent no-op estate-wide. `grep -rn PasteMsg src/`
  returned zero hits at 1d42d37.
- **The cure.** A `PasteMsg` branch (after the `WindowSizeMsg` guard) hands
  the payload to `App::pasteAsKeys()`: line endings and tabs are FLATTENED
  (never replayed as Enter/Tab — a paste must not submit a half-filled form
  or jump focus), malformed UTF-8 is repaired before the Unicode sweep (the
  framework sanitizer keeps `\t\n\r`, so `/u` patterns would null-fail
  open on hostile bytes), invisible format chars (`\p{C}`: ZWSP, bidi
  overrides) are stripped, and the replay is capped at
  `MAX_PASTE_REPLAY_KEYS` 4096 (hostile-clipboard DoS valve). Surviving
  runes replay one `Cmd::send` per key — space as `KeyType::Space`, exactly
  what InputReader.php:499 emits for a typed 0x20, everything else
  `KeyType::Char` — batched via `Cmd::batch` (children are pure sends;
  Program.php:679-684 drains the batch FIFO, so order is preserved). State
  folds through the NORMAL dispatch path, so every capture gate keeps its
  teeth: palette modal capture, `CapturesSlash` skip-screens, `s`-arm. An
  all-filtered paste produces no Cmd at all.
- **New pins.** `tests/AppPasteTest.php` (7 tests, 92 assertions), every one
  RED on parent 1d42d37 measured (7/7 behavioral failures). Mutation teeth
  measured: dropping the 4096 cap reddens exactly the cap pin; replaying
  space as `Char` reddens exactly the Space-type pin; skipping the
  newline-flatten reddens the never-Enter/Tab and empty-noop pins (2).
- **Suite.** Full serial run 3210→3217 tests, 17248→17340 assertions
  (+7/+92 exact), deprecations 14 and skips 9 held. phpstan src level 9
  unchanged (the 1 inherited `AdminClient.php:2697` finding is present at
  pristine tip — measured); phpstan-tests level 2 clean; phpcs
  `phpcs.xml`/`phpcs-tests.xml` exit 0. i18n guards green, catalogs inert
  (61 keys; key-handling adds no user-facing strings).
### Fixed — status-line hints fit the terminal width by whole-word middle elision with an omission marker (review console__uxdesign, M-CONSOLE-45) — 2026-10-29

- **The defect.** `Chrome::frame()` put the hint on a borderless 1-row leaf
  that clips silently at `cols - 2` (measured at HEAD: cols=60 showed 58 hint
  cells; at 80 the worst case, `AdminLibrariesScreen`'s 135-col hint, rendered
  through "D clear-artwork D" and "elete-all s scan R rescan m match h history
  r refresh Esc back" was gone — right-clipping deletes exactly the tail
  tokens, and every hint in the app parks its safety key (`Esc  back`,
  `q  quit`) at the END. No `…`, no signal, on the 80-col default of most
  terminals.
- **The cure.** One helper at the choke point every ~25 `Chrome::frame` call
  sites already pass through: `Chrome::fitHint(string $hint, int $cols)` keeps
  a run of whole whitespace-delimited words from the front and from the back
  (tail capped at half the usable budget so the safety key always survives),
  joined by ` … ` — the omission signal. A hint that fits is returned
  BYTE-IDENTICAL (wide-terminal renders and the Docs key-table pins that read
  the shipped hint constants are untouched); degenerate widths and
  no-whitespace hints fall back to the canonical display-width
  `Width::truncateMiddle` (grapheme + East-Asian aware — no codepoint
  counting, per the same review's helper law). Hint constants across the
  screens stay verbatim; the fit happens at render time.
- **Pins.** `tests/Ui/ChromeTest.php` +8 tests (byte-identity incl the exact
  `cols - 2` capacity boundary, tail-safety-key at 60/80, marker + head-kept,
  width-invariant sweep cols 1..120 for both quoted hints, whole-words-only
  invariant, wide-CJK cell budget, degenerate widths, frame integration —
  red-on-parent: the probe lost `Esc` at both 60 and 80 before the cure);
  `tests/Docs/ScreenGuideDocsTest.php` +1 (the guide now teaches
  `Chrome::fitHint` and the ` … ` law; red-on-parent: neither string nor
  method existed). Mutation probes: dropping the frame's fit call reddens the
  integration pin; always-passthrough reddens 2; right-truncation reddens 5.
- **Verification.** Suite 3210→3219 tests / 17248→17793 assertions (both sides
  measured serial at this head; the sibling M-CONSOLE-38 lane landed `1d42d37`
  mid-lane and its 331-test file is inside both counts), 0 failures, 9 skips
  and 14 deprecations held. phpcs: src corpus unchanged (one inherited
  LineLength warning; the new multi-line status call is clean), tests corpus +2
  warnings — the two verbatim long hint literals restating the review's quote,
  deliberate. phpstan src: only the known pre-existing `AdminClient:2697`
  return-type red (not this file's); phpstan-tests corpus [OK]. i18n: catalogs
  untouched; both checks pass (61 keys, parity held).

### Changed — dead config vocabulary purged; manual & dev guide to persisted-key truth with runtime-derived pins (review console__tuiarch, M-CONSOLE-38) — 2026-10-29

- **The defect.** `Config` carried a wholly invented vocabulary:
  `DEVICE_LOCAL_KEYS` (`terminal_render_mode`, `colour_palette`, `cell_size` —
  with fabricated value sets that matched no real mode list) was declared
  public and read by zero code anywhere; the class docblock also advertised
  `preferred_library_ids` and `parental_controls_pin` as "server-persisted"
  although no client path sends, receives, or parses them. Meanwhile the
  manual told users `config.json` holds "render mode preferences" (it never
  did — the mode is a per-invocation `--mode` choice) and the dev guide
  re-listed the dead device-local keys. Two docblock cites named the settings
  endpoint as `/api/v1/me/settings`; the live path is
  `/api/v1/users/me/settings` (ApiClient's own literals). A queue
  `cured-by` note claiming a prior fix (5e33c84) was verified false — that
  commit cured the token.json filename, a different item.
- **The cure (docs/vocabulary arm of the review's two options; wiring a
  persisted-mode ladder is a behavior decision outside a docs lane).**
  `DEVICE_LOCAL_KEYS` deleted; the SETTING PERSISTENCE SPLIT docblock
  rewritten to the provable buckets (device-local: `servers` +
  `active_server_id`; server-synced: `theme` + `slideshow_interval`, honest
  allowedFields NOTE kept) with corrected endpoint cites and an explicit
  "render mode is not persisted" statement; `withServerSettings()` docblock
  rewritten; the manual's `config.json` row and Render modes section, and the
  dev guide's Config split, all moved to runtime truth.
- **New pin.** `tests/Docs/ConfigVocabularyDocsTest.php` (5 tests,
  9 assertions), each RED on parent 9cd33c2 (measured): code and prose scans
  for the dead vocabulary (src/bin/docs/README), a config.json row that must
  match the persisted-key set DERIVED by running `Config::save()` into a
  scratch file, the manual's never-persisted render-mode statement, and
  settings-endpoint cites verified against the paths derived from
  `ApiClient.php` itself. Mutation teeth measured: planting a dead key into
  the dev guide reddens the docs pin; sneaking a fifth key into `save()`
  reddens the runtime-derived set with it named.
- **Verification.** Suite 3205→3210 tests / 17239→17248 assertions,
  0 failures; 9 skips and 14 deprecations held. PHPStan src corpus: the one
  pre-existing `AdminClient.php` return.type error is byte-identical at
  parent and tip (non-attributed); phpstan-tests.neon [OK]. phpcs: repo src
  and tests standards exit 0; plain PSR12 clean on the new test file (the
  lone 122-char Config.php warning pre-exists at parent, untouched). i18n
  hardcoded + catalogs checks exit 0 (no lang surface touched). No tags, no
  branches.

### Changed — byte-identical screen helper families single-sourced into concern traits; drift ratchet pin (review console__srphp, M-CONSOLE-37) — 2026-10-29

- **The defect.** A token census (visibility + signature + body, comments
  normalized) found the review's copy-paste families alive and GROWN at HEAD:
  `resizedTo` 37 byte-identical private copies across `src/Screen/` (raw text
  identical at every site), `resolveUrl` 11 (the review-era inline comment
  included), `selectPrev` 9, and the `items`-shaped `selectNext` 5. Exactly the
  bodies the review named as fix-prone (resize bounds, URL-join edge cases,
  selection wrap-around) — each future cure had to be hand-applied 5–37 times.
- **The cure.** Four concern traits next to the existing `ThemedScreen` /
  `PosterFetchPolicy` / `ShimmeringScreen` trio: `ResizesTo`, `ResolvesUrls`,
  `SelectsPrevious`, `SelectsNext`. 62 local copies deleted from 46 screens,
  each `use` line appended in place; bodies moved verbatim (method text
  raw-identical, docblocks included). Behavior byte-identical: every class
  keeps the same method set, visibility and bodies as before. `HasSelection`
  ships split (the four admin screens share `selectPrev` but their `selectNext`
  bodies differ by collection property — one both-directions trait would hand
  them a shadowed member).
- **Deliberately NOT extracted.** `withError` is six distinct state-machine
  shapes under one name (x9/x8/x5/x5/x4/x2; each resets a different field set)
  and `onActionDone` six message-typed signatures share one body — either
  consolidation would change behavior or types, so both are ratchet-pinned
  instead, alongside everything else the sweep found (the review missed
  `withCrumbs` x46, `error()` x37, `isLoaded` x24, `init` x20).
- **New pin.** `tests/Unit/Screen/ScreenConcernSingleSourceTest.php` (3 tests,
  222 assertions): the four canonical families must exist exactly once, in
  their trait file (red-on-parent: 37/11/9/5 copies, traits absent), and the
  remaining 104-family duplicate census over `src/Screen/` must match the
  pinned (name, hash) → count baseline exactly — a planted byte-identical twin
  reddens both guards; partial peels must re-pin from a measured red.
- **Verification.** Suite 3202→3205 tests / 17005→17239 assertions, 0 failures,
  9 skips and 14 deprecations held; the +234 asserts are this entry's 222 plus
  12 from two pre-existing per-file scan pins (ScreenGuideDocsTest's navigation
  contract, SessionExpiredCopyTest's expiry-wording scan) simply iterating the
  four new trait files — both green on them. phpstan src keeps its single known
  inherited red (`AdminClient::alternatePosters` return.type, same signature as
  parent), phpstan-tests clean; phpcs src holds the declared 236-warning
  baseline exactly, tests gate clean; i18n catalogs untouched (traits carry no
  strings).

### Changed — console manual linked from the README; front-door section + link-integrity pin (review console__newcomer, M-CONSOLE-31) — 2026-10-29

- **The defect.** `docs/clients/console.md` is the actual newcomer guide —
  config-file layout, full keybinding tables, the render-mode reference,
  genuine Troubleshooting — yet the README named it only as backticked
  prose (3 mentions, 0 links; backticks are not clickable on GitHub).
  The tuiarch twin (`watch` absent from both docs) was already cured by
  the WatchCommandDocsTest era; its unclaimed residue — `version`/`help`
  missing from the README command inventory — lands here.
- **The cure.** README gains a `## Documentation` front-door section
  (manual deep-links: Configuration, Keybindings, Screens, Watching &
  ratings, Hub relay consumer, Troubleshooting, plus i18n /
  terminal-graphics / upgrade-notes); the three backticked mentions
  became real anchor links; the diagnostics inventory now names all
  seven commands (`run doctor poster frame watch version help`) —
  `version` (`-V`/`--version`) and `help` print and exit, no TTY
  (bin/phlix:734-742). The manual's Installation gains a reciprocal
  pointer to the README front door. The README↔manual passage
  duplication (install lists, watch prose, palette census, key loops) is
  the estate's ratified lockstep — each pair is pinned to the same code
  source by its own tests/Docs gate — so it is kept, now with doors both
  ways instead of orphan copies.
- **New pin.** `tests/Docs/ManualLinkingDocsTest.php` (4 tests, 6
  assertions): the README must carry the front-door section, every
  manual mention must be inside a link, and every relative link in
  README.md / docs/clients/console.md must resolve (file exists +
  GitHub-slugified heading anchor). Red-on-parent proven: on `3c54ff3`
  both law tests fail; the resolver also caught (and fixed) a
  `../README.md` one-level error in the pointer itself —
  two-levels-up is the correct relative path from docs/clients/.
- **Measured.** Full suite `3198→3202` tests / `16999→17017` assertions
  / skipped 9 held (+1 PHPUnit deprecation 13→14 is the new
  `@dataProvider` annotation count — repo-wide config migration stays
  owed separately); phpstan prod carries only the inherited
  `AdminClient:2697` red (non-attribution: diff touches no `src/`);
  phpstan-tests OK; phpcs `phpcs.xml` src + `phpcs-tests.xml` tests +
  bare PSR12 on the new file all 0. i18n catalogs untouched.

### Fixed — ci-baseline-C9 gate coordinates re-anchored to workflows on disk; claims pin (review console__ipd, M-CONSOLE-27) — 2026-10-29

- **The defect.** The four phantom gates this item originally filed (coverage
  floors, uniform bare-PSR12 phpcs, the `ORIGINAL` grep, a `help` smoke leg)
  were cured by the M-CONSOLE-53 currency pass (`8854648`, anchored at
  `759d7c5`) — but the pass's own `path:line` contract then broke: `7b08db5`
  expanded the two phar release-body texts in `build.yml`, shifting lines by
  +2 (from old `:126`) and +4 (from old `:212`), leaving five release-job
  coordinates stale at HEAD (`build.yml:76-135`→`:76-137`, `:137-218`→
  `:139-222`, `:170-174`→`:172-176`, `:176-199`→`:178-201`, `:201-216`→
  `:203-220`). The line-4 blanket header "All items below are enforced in CI"
  also sat over sections the doc itself labels historical.
- **Cure.** The five coordinates re-anchored to `65f5f23`, the header scoped
  to "gate claims cited to disk; labelled sections are point-in-time records",
  and the currency note records pass 2 naming the drift cause. New
  `tests/Docs/CiBaselineClaimsDocsTest.php` (family shape) makes the doc's
  promise executable: gate headings must equal the ci.yml/build.yml job-key
  inventory (phantom or missing gates go red), and every `path:line` citation
  in the anchor table is re-derived from the file on disk — stale coordinates
  fail CI. Proven red-on-parent: three assertions trip on the pre-fix doc.
- **Non-attribution.** Zero workflow/src files touched; the phpstan prod
  suite carries exactly the inherited `AdminClient:2697 return.type` red
  (byte-ident at parent — this change adds no src). Suite census: 3190 at
  `65f5f23` → 3193 after the concurrently landed M-CONSOLE-29 (+3) → **3198
  here (+5 mine, assertions +61)**; 0 failures, Skipped 9, same 13
  pre-existing deprecation notices.

### Fixed — README feature intro to the shipped registry surface; coverage pin (review console__newcomer, M-CONSOLE-29) — 2026-10-29

- **The defect.** The intro undersold the product. The palette sentence
  still carried a Phase-5-era shortlist ("fuzzy-ranked actions — search,
  jump to any library, open any screen, log out, quit") while
  `App::staticActions()` registers twenty-three labels across the whole
  screen registry — fifteen of them appeared nowhere in the feature intro
  (measured at 65f5f23: Collections, Favorites, Federation Shares, Go to,
  Hide metrics, Home, Invite Links, Music Artists, Pause playback,
  Playlists, Resume playback, Servers, Shared With Me, Show metrics,
  Stop playback) — and the sentence deferred "the full list" to
  "*Controls* below", a section the README never had (heading census:
  Render modes / Requirements / Install / Run it / Test / Static
  analysis / License). The opening pitch omitted shipped subsystems
  outright: SyncPlay watch parties (`src/Api/SyncPlay/SyncPlayService.php`,
  `y`), casting (`CastScreen`), item downloads
  (`src/Download/DownloadService.php`, `d` on DetailScreen), the admin
  client (twenty-three `Admin*` screens, palette action gated on
  `isAdmin`), and trickplay scrub previews (`src/Media/TrickplayCache.php`
  + the lazy first-scrub fetch in `PlayerScreen`) — "trickplay" appeared
  zero times in the README. The *Run it* census also split four registry
  labels into non-literal forms ("Show/Hide metrics", "Resume/Pause").
- **Cure (docs-truth, every named feature cited).** The opening pitch now
  names the full subsystem set; the palette sentence enumerates all
  twenty-three registry labels verbatim — both ternary arms included
  (**Show metrics** / **Hide metrics**, **Resume playback** / **Pause
  playback**) — with the admin and playback-session gates stated honestly,
  the dynamic `Go to <library>` jump, and the dead *Controls* pointer
  replaced by its real targets (*Run it* + the manual's "Screens" table);
  the player paragraph gains its trickplay sprite thumbnails, scoped to
  "where the server publishes them" (the fetch is lazy and resolves null
  when absent); *Run it* labels un-split to match the registry.
- **Pin.** New `tests/Docs/ReadmeFeatureIntroDocsTest` (3 tests /
  3 assertions), sibling of `ScreenInventoryDocsTest` (which pins the
  same live `PaletteAction` census against the manual): the token walker
  re-derives every registered label from `src/App.php` and requires it in
  the README feature intro (H1 → "## Requirements"); the intro must name
  the shipped subsystems (command palette / direct-play / SyncPlay /
  watch party / trickplay / download / cast / admin); and every
  "under *X* below"-style pointer must resolve to a real README heading —
  the dead-pointer class itself is what that leg kills. Red-on-parent
  proven 3/3 at 65f5f23 (15-label gap; `trickplay` missing; `Controls`
  dead); tooth probe: deleting **Favorites** from the new enumeration
  reddens leg one, restore greens.
- **Measured gates.** Full suite 3190 → 3193 tests / 16935 → 16938
  assertions (+3/+3 = the new pin exact; isolated HEAD worktree + this
  change, skips 9 and the 13 pre-existing PHPUnit XML-deprecation notices
  unchanged on both sides); phpstan prod holds the byte-identical
  inherited AdminClient.php:2697 `return.type` red at parent and tip
  (zero src/ touched), phpstan-tests `[OK]`; phpcs clean under
  `phpcs.xml` (src), `phpcs-tests.xml` (tests) and PSR12 on the new test
  file; i18n checks untouched and green (no catalog or PHP string
  surface changed).

### Fixed — README answers "What is Phlix?" and states the server prerequisite; claims pin (review console__newcomer, M-CONSOLE-28) — 2026-10-29

- **The defect.** The README introduced itself as "A full-window terminal
  (TUI) client for Phlix" and never answered what Phlix is; the
  "## Requirements" list named PHP, ffmpeg and a terminal but not the one
  thing this client cannot run without — a running Phlix server — and no
  link to the server project appeared anywhere in the file (grep for
  `phlix-server`: zero hits at tip 72096b8; the review-era :132-138 block
  had drifted, the gap stayed).
- **Cure.** The opening paragraph now leads with the definition — an
  open-source media server you run yourself — names
  [`phlix-server`](https://github.com/detain/phlix-server) as the separate
  project, and surfaces the already-true "direct-plays HEVC/AV1 the
  browser can't" (previously buried in the Status block); the Requirements
  list leads with the server prerequisite and its link. All claims are
  estate-true (server README "Phlix Media Server", MPL-2.0; the client is a
  pure remote HTTP client — every screen reads through
  `src/Api/ApiClient.php`'s configured `baseUrl`, no local-library mode).
- **Pin.** New `tests/Docs/WhatIsPhlixDocsTest` (4 tests / 7 assertions):
  the opening block must carry the media-server definition, the
  run-it-yourself statement and the canonical server URL; the Requirements
  section's first bullet must state the server prerequisite with the link;
  the URL census is pinned at exactly its two sites. Red-on-parent proven
  (4/4 failures against the pristine 72096b8 README); mutation probes
  M1 strip opening link → 2 red, M2 strip definition → 1 red, M3 drop the
  bullet → 2 red; all restored green.
- **Measured gates.** Full suite 3186 → 3190 tests / 16928 → 16935
  assertions (+4/+7 = the new pin exact), Skipped 9 and the 13 pre-existing
  PHPUnit XML-deprecation notices unchanged on both sides; phpstan prod
  holds the byte-identical inherited AdminClient.php:2697 `return.type` red
  at parent and tip (zero src/ touched), phpstan-tests `[OK]`; phpcs clean
  under `phpcs.xml`, PSR12 and `phpcs-tests.xml`; i18n checks untouched and
  green (README is not a converted file).

### Fixed — README static-analysis posture to the measured suppression census; claims pin (review console__docmaint, M-CONSOLE-26) — 2026-10-29

- **The defect.** README.md claimed "**no baseline and no
  suppressions**: the whole tree is level-9 clean" and
  `docs/dev/client-console.md` repeated "No baseline, no
  suppressions." The enforced half is still true — no baseline FILE
  and no `ignoreErrors` in either config — but `src/` carries
  **five** inline `@phpstan-ignore-next-line property.onlyWritten`
  suppressions (three write-only SyncPlayService ingest mirrors,
  two re-stamped SyncPlayModal dimensions). The queue's "six" was
  the 60ac303-era count; the sixth died with the admin-server-restart
  rail at a944cab.
- **Liveness (mutation, not grep).** Stripping all five ignores moves
  CI-faithful `phpstan analyse` from the known 1 inherited
  AdminClient error to exactly 6 — every suppression still fires, so
  the cure is to document, not delete. The `$onMemberLeft` row
  discloses the genuine gap (the setter is wired from PlayerScreen
  yet the service never dispatches it) as an owed code-plane item,
  not silently fixed under a docs scope.
- **Cure.** Both doc surfaces reworded to the true posture plus a
  five-row table (site, field, why). New
  `tests/Docs/StaticAnalysisClaimsDocsTest` (5 tests / 23 assertions)
  re-derives the census from the tree — fail-loud on unclassifiable
  suppression shapes — and pins the README table, stated count,
  per-site identifiers, the false-phrasing ban, and the config-truth
  half in both directions. Measured probes: restoring the old README
  reddened 4 of 5 tests; planting a sixth live-shaped suppression
  reddened exactly the census and count pins with targeted messages.
- **r2 registry cure.** `ScreenGuideDocsTest`'s guide-file registry
  widened from src/ alone to src/ + tests/: the guide's new pointer
  names a REAL `tests/Docs/` file, which a src-only index could never
  resolve (full suite reddened 1/3186). The law is "a file named in
  the guide resolves against the tree"; teeth verified kept — a
  planted phantom name still reddens the guard.

### Fixed — Collections/Playlists rows to shipped membership truth; Series/Stats row attribution (review console__enduser, M-CONSOLE-22 round 2) — 2026-10-29

- **The defect.** The r1 review proved the Collections row ("items are
  added/removed from the collection's detail screen") a phantom:
  `DetailScreen.php` carries zero membership surface, the `a`/`r` keys on
  CollectionsScreen/PlaylistsScreen only raise the
  `ADD_ITEM_NOT_IMPLEMENTED` notice, and ApiClient's
  `addPlaylistItem`/`removePlaylistItem`/`createPlaylist` have no caller
  anywhere in `src/`. The notice string itself points at that detail
  screen — an in-code mislabel (ledger-noted; fixing the app's own toast
  text is out of this docs scope). The Playlists row inherited the claim
  through "with the same keys". Sweeping the same manual pass for
  sibling attribution phantoms caught two more: the **Series** row named
  a screen that does not exist (the seasons→episodes drill-down is
  nested Detail screens in container mode, breadcrumbs via the
  `Breadcrumbed` trait), and the **Stats** row claimed the metrics HUD
  (StatsScreen is a read-only server-statistics view; the HUD is the
  palette's Show/Hide metrics overlay).
- **Cure.** All four rows reworded to handler-walked truth — membership
  is managed on the server's web portal, not in the console. New
  `tests/Docs/CollectionsClaimsDocsTest` (7 tests / 20 assertions) pins
  the four row texts verbatim, bans the phantom sentence across the
  table, re-derives the notice + `a`/`r` producers on both list
  screens, fails loud the moment DetailScreen wording or a src/ caller
  contradicts "not implemented", and pins the row-label set so an orphan
  row (the Series failure mode) cannot reappear unannounced. Mutation
  probes measured: re-planting the phantom reddens exactly the pin +
  ban tests; a planted caller reddens the tripwire.
- **Also r1's MINOR-1** (Recently Watched "opens where you left off")
  was already cured forward in a2ae65d.

### Fixed — detail-screen manual promises to rendered truth; new claims-pin guard (review console__enduser, M-CONSOLE-23) — 2026-10-29

- **The defect.** The Overview bullet promised a "Media detail
  screen with cast, chapters, and recommendations" and the Screens
  row "Hero poster, metadata, synopsis, cast, chapters,
  recommendations" — but `src/Screen/DetailScreen.php` renders
  neither: chapters are the player's `C` overlay
  (`PlayerScreen::openChapterMenu()`) and "For You" recommendations
  are a separate screen opened only from the player's `w`
  (`OpenRecommendationsMsg` → `App`'s `RecommendationsScreen`). The
  two `cured-by` queue marks (C24/C25) were verified to belong to
  other items — `a96ae71` fixed the `detail.loading_hint` i18n key
  and `5e33c84` docs token naming — neither touched these lines.
  A third false site: the `docs/dev/client-console.md` file-tree
  comment listing "chapters" under DetailScreen.
- **Cure.** Bullet and Screens row reworded to what the column
  actually draws — hero, metadata, genres, crew, cast, a scrollable
  synopsis, and the conditional "More Like This" rail (`fetchSimilar()`
  → `GET /api/v1/media/{id}/similar`, rendered only when the server
  returns a non-empty list); the dev-doc comment now names the rail.
  The true chapter/`w` player story (M-CONSOLE-22-era rows) was left
  untouched.
- **Guard.** New `tests/Docs/DetailScreenClaimsDocsTest.php` (5
  tests/15 assertions): banned-vocabulary check on both detail-side
  promises, verbatim pins of the two sentences, a promised-noun →
  DetailScreen producer-regex map, the rail label pinned to
  `Lang::t('detail.more_like_this')` + the `en.php` string, and
  anti-erasure pins that the player `C`/`w` rows and their producers
  stay documented. Mutation-proven: parent's row re-added → 2 reds;
  `appendCastLines` renamed → 1 red; the `C` key row deleted → 1 red.
  Suite 3174 tests/16884 assertions (+5/+15 exact), 0 failures.

### Fixed — three manual screen rows to their handlers' exact truth (review console__enduser, M-CONSOLE-22 follow-through) — 2026-10-29

- **The defect.** The freshly added rows overstated or omitted key
  arms in three places: Recently Watched claimed `Enter` "opens where
  you left off" while the handler sends `OpenDetailMsg` (the recorded
  item's detail screen, not direct playback); Settings documented `s`
  to Servers but omitted its own `l` log-out arm (`SettingsScreen`
  dispatches `LogoutMsg`); and the Cast row hid that `C` on Detail is
  gated on the item having a stream URL.
- **Cure.** The three rows reworded to the code truth; no test pins
  moved (the strings were unpinned — verified by grep before editing).

### Fixed — env-var guide covers the real shipped inventory; poster/frame mode lists pinned to the entrypoint arms (review console__docmaint, M-CONSOLE-17 round 3) — 2026-10-29

- **The defect.** r2 left two r1 asks open. (a) `ScreenGuideDocsTest` still
  pinned the guide's Debugging section to a hand-kept six-item `BIN_ENV_CENSUS`
  and asserted guide-tokens ⊆ that list, so truthfully naming the two env vars
  `src/` actually honours — `PHLIX_POSTER_CONCURRENCY`
  (`PosterLoader::concurrencyLimit()`, default 6) and `PHLIX_DOWNLOAD_DIR`
  (`DownloadService::resolveDownloadDir()`, default `~/Downloads`) — reddened
  the guard: the undercount was structurally locked. (b) The poster `--mode`
  sentence omitted the shipped `iterm2` arm and claimed `frame` "likewise",
  overclaiming — bin/phlix:681 accepts nine poster modes
  (`auto|halfblock|quarterblock|ascii|ansi256|truecolor|sixel|kitty|iterm2`)
  while frame:690 accepts only five (`auto|halfblock|sixel|kitty|ascii`).
- **Cure.** The Debugging prose now names all eight shipped vars (six
  entrypoint + two src-side) with their real defaults. The mode sentence
  distinguishes poster's nine from frame's narrower five.
- **Pin.** `BIN_ENV_CENSUS` is deleted; `shippedEnvVars()` derives the
  inventory by scanning every quoted `'PHLIX_*'` literal across `bin/*` and
  `src/**/*.php` (entrypoint `getenv()`, src `$_ENV`/`$_SERVER`, and
  `const ENV_X = 'PHLIX_X'` registrations alike; the unquoted `PHLIX_VERSION`
  and docblock prose carry no quotes and correctly do not count). A second
  test re-blesses that derived list so a code change reddens a pin, not the
  guide. `testPosterAndFrameModeListsMatchTheEntrypointUsage()` parses both
  `--mode` arms straight out of `bin/phlix` and pins the guide's rendered list
  verbatim; if either arm moves, the fail-loud names it.
- **Mutation proofs.** (1) r2's bin-only guard run against the corrected guide
  reddens exactly on `names PHLIX_POSTER_CONCURRENCY, which no shipped
  entrypoint reads` — the structural lock, demonstrated; my derived guard passes
  it (8 guide tokens, all in census). (2) Planting `PHLIX_FAKE_TELEMETRY` in the
  guide → 1 failure (not-in-census). (3) Dropping `PHLIX_DOWNLOAD_DIR` from the
  guide → 1 failure (completeness arm). (4) Removing `iterm2` from the guide's
  mode sentence → 1 failure (verbatim-match). All restored to green (12 tests).
- **Suite.** Parent `8e8b068` full serial 3167/16858/9; with this round +2 tests
  /+11 assertions = 3169/16869/9 (two new tests, the rewritten env test's
  census re-bless + both-direction checks). phpstan tests corpus [OK]; src leg
  byte-identical to parent (lone pre-existing `AdminClient::alternatePosters()`
  return.type, unchanged — this lane touches no `src/`/`bin/` code); phpcs clean
  under both PSR-12 and `phpcs-tests.xml`; i18n gates pass (no catalog moved).

### Added — the manual now covers every live screen, pinned to the App registry (review console__enduser, M-CONSOLE-22) — 2026-10-29

- **The defect.** The "Screens" table in `docs/clients/console.md`
  stopped at fourteen rows while `src/App.php` instantiated 55 screen
  classes: ten live, reachable screens had no row anywhere in the manual
  — Collections, Playlists, Favorites, the watch-history screen
  (Recently Watched), Recommendations ("For You"), Servers, Shared With
  Me, Invite Links, Federation Shares, and Register (`s` at the login
  prompt) — plus Server Setup, Music Artists, and Cast as adjacent
  casualties. The Command palette row still advertised the Phase-5-era
  "search, jump, settings, stats, admin" shortlist while
  `staticActions()` ships 23 labels, and the Admin row named nine admin
  surfaces while the family is 23 screens deep.
- **Cure.** `docs/clients/console.md` gains honest rows for every
  missing screen — each describing only shipped behavior walked from the
  screen's own key handlers and endpoints (Collections/Playlists as the
  `GET /api/v1/collections` twins with `d` + typed-`delete` removal;
  Recommendations reached solely by the player's `w`; Servers'
  `Enter`/`h`/`r` switcher; Shared With Me, Invite Links and Federation
  Shares truthfully flagged as placeholder views whose handlers act
  without a rendered list) — rewrites the palette and Admin rows to the
  real inventories, teaches `s`-to-register in the first-run paragraph,
  and points Settings at Servers. README.md's palette sentence now
  enumerates the actual action set and defers to the manual's Screens
  table.
- **Pin.** `tests/Docs/ScreenInventoryDocsTest` (8 tests/10 assertions;
  red-on-parent 4 failures): the live registry is re-derived AT TEST
  RUNTIME from App's `new XScreen(` / `XScreen::create(` instantiation
  points via `token_get_all`, the palette census from its
  `PaletteAction` literals, and both pinned against the table — a screen
  or action added without its manual row reddens the suite (the
  PlayerKeyDocsTest / WatchStateLoopDocsTest doctrine).
- **Suite.** 3159 → 3167 tests, 16848 → 16858 assertions (+8/+10; local
  PHP 8.3, serial). phpstan unchanged (the one pre-existing
  `AdminClient::alternatePosters` return.type error is untouched — no
  src changes); phpcs clean under both standards; docs/tests-only commit,
  i18n gates inert.

### Added — the manual teaches the watch-state core daily loop, pinned to the shipped keys (review console__enduser, M-CONSOLE-21) — 2026-10-29

- **The defect.** `docs/clients/console.md` documented
  arrows/Enter/Esc/Tab/Ctrl-C/A–Z/`/`/Ctrl-K plus the player keys, and
  nothing for the watch-state layer: `r` rate, `F` favorite, `w` watched,
  `l` thumbs up, `j` thumbs down (`src/Screen/DetailScreen.php:457,461,465,
  470,475`), the home watch-filter cycle `a` All → Watched → Unwatched →
  ♥ Favorites (`src/Screen/BrowseScreen.php:620-642`) or the sidebar `H`
  history / `P` playlists jumps (`src/Screen/BrowseScreen.php:570-577`).
  The app itself teaches every one of them in its footers (`detail.hint`,
  `SIDEBAR_HINT`, `railsHint()`) — the product's self-documented help had
  outgrown the manual. README.md's global Keys line taught the sibling
  detail keys `p`/`C`/`d` while omitting the same loop.
- **Cure.** `docs/clients/console.md` gains a "Watching & ratings"
  section: the per-key table in footer case, the optimistic flip /
  revert-on-failed-save semantics (`DetailScreen` failure handlers,
  :222-301), the per-user server writes each key performs (favorite /
  watched / unwatched / like −2…+2 / ratings + singular-`/rating` clear —
  cross-read against the server's route registrations), and where the
  state surfaces back: Continue Watching and Up Next rails read your own
  positions, the ♥ Favorites filter rail serves from
  `/api/v1/users/me/favorites`, `H` opens the `recently-watched` history
  screen; **Most Watched** is named as the server-wide trending rail it
  is, not a personal one. README.md gains the matching "**Watch state**"
  paragraph.
- **Pin.** `tests/Docs/WatchStateLoopDocsTest` (8 tests/18 assertions;
  red-on-parent 4 errors): the loop key set is parsed from the
  `$msg->rune ===` handler arms via `token_get_all` and from the real
  footer strings — never restated from prose — and pinned against both
  docs surfaces; dropping a shipped key from a handler, a hint, either
  doc, or the pinned census reddens its row (the PlayerKeyDocsTest /
  TokenFileNameDocsTest doctrine).
- **Suite.** 3150 → 3158 tests, 16824 → 16842 assertions (local PHP 8.3,
  exact +8/+18 from the new class); Skipped 9 and the 13 pre-existing
  suite-wide PHPUnit deprecations held. Foreign reds present at the tip
  and untouched here: the `phpstan` prod leg
  (`AdminClient::alternatePosters` return.type, all three CI PHP legs) and
  `ScreenGuideDocsTest::testBootSignatureIsPinnedVerbatimToTheGuide`
  (CI 8.5 only).

### Fixed — dev-guide worked-example attribution corrected; boot-return pin made PHP 8.5-stable (review console__docmaint, M-CONSOLE-17 follow-through) — 2026-10-29

- **The defect.** Two residuals survived the landing commit above. (1) The
  rewrite kept the Step-1 example's "modeled on src/Screen/StatsScreen.php
  (the smallest shipped screen exercising the full contract): ... render
  through the shared Chrome" sentence, but StatsScreen renders a raw string
  (zero `Chrome::frame` in the file) and injects an `AdminClient` — the
  example's true shipped model is `RecommendationsScreen.php` (same
  `implements Model, Themed` + `use SubscriptionCapable, ThemedScreen`, the
  `(ApiClient, cols, rows)` constructor, the `Cmd::promise` fetch resolving
  to a Msg, the seven-argument `Chrome::frame` render, Esc returning through
  `NavigateBackMsg`). (2) CI's `test (8.5)` leg reddened on
  `ScreenGuideDocsTest::testBootSignatureIsPinnedVerbatimToTheGuide`: PHP 8.5
  reflection resolves the `): self` return literal to the declaring FQCN
  (`Phlix\Console\App`), where 8.3/8.4 report the token `self` — the
  `assertSame('self', ...)` could not pass on the 8.5 matrix leg (run
  40888044454; the 8.3/8.4 test legs and every other gate stayed green).
- **Cure.** Docs-truth: the docblock now cites `RecommendationsScreen.php`
  with the superlative dropped. Test-stability: the pinned return literal is
  re-read from the `src/App.php` source text (the version-stable ground
  truth), and reflection is demoted to a cross-check accepting `self` or
  `App::class`.
- **Pinned.** New `testTheWorkedExampleIsModeledOnAScreenThatMatchesTheExample`:
  whatever screen the guide's "modeled on src/Screen/X.php" names must itself
  exhibit the example's shape (`Chrome::frame(`, `ApiClient $api`,
  `Cmd::promise`, `NavigateBackMsg`) — red exactly on `StatsScreen`, green on
  the true model — so a future re-attribution that breaks the shape reddens
  the suite instead of shipping fiction.
- **Measured at HEAD.** Suite 3150 → 3151 tests (+1 exact), assertions
  16824 → 16830 (+6 exact), skips 9 → 9, exit 0 (the 13 PHPUnit deprecations
  are the pre-existing venue state). Red-on-parent: the attribution pin fails
  1 test against the landing document ("StatsScreen does not render through
  the shared Chrome..."); the boot-pin 8.5 red is attested by run 40888044454
  itself. phpstan (tests config) [OK]; phpcs exit 0 under both CI standards
  and bare PSR-12 on the changed test file. The src phpstan leg is UNCHANGED
  — its single `AdminClient::alternatePosters()` return.type error is the
  pre-existing red recorded by the M-CONSOLE-19 entry; this change touches no
  `src/` file. `resources/lang/` untouched (no catalog writes); both i18n
  gates re-run green.

### Fixed — the dev guide's "Adding a Screen" recipe rewritten to the shipped screen architecture (review console__docmaint, M-CONSOLE-17) — 2026-10-29

- **The defect.** `docs/dev/client-console.md` contradicted HEAD at eight
  points and the recipe could not compile: a `HomeScreen.php` tree entry
  (no such file — the home screen is `BrowseScreen.php`: poster rails +
  sidebar, Tab/Shift-Tab focus per its own docblock); `Loadable` described
  (and `use`-d in the example) as a trait — it is an interface extending
  `Model` declaring `isLoading()`, with no `load()` hook called anywhere; a
  `ThemedScreen` "Base for all screens" table row — it is the trait that
  implements the `Themed` interface; `App::boot(...): ?App` six params when
  src/App.php:280-288 takes seven (`?\Closure $audioFactory = null`) and
  returns `self`; registration into a `$messageHandlers` array in `boot()`
  — that mechanism never existed; real routing is the App-private
  `dispatch()` (App.php:341) plus `push(Route…)` openers; Step 3/4 told
  screens to call `$this->dispatch(...)` — private to the App, unreachable;
  `tests/phpunit/` — the suite is flat `tests/` (phpunit.xml.dist);
  `composer phpcs` — the scripts are `cs`/`cs:fix`.
- **Cure.** Docs-truth pass re-verified every named class, method, file and
  step against HEAD. The worked example now implements the real contract
  (`init(): \Closure`, `update(Msg): [self, ?\Closure]`, `view(): string`,
  `Cmd::promise` resolving to a Msg, `Chrome::frame($title, $body, $hint,
  $cols, $rows, $trail, $theme)`) and is modeled on `StatsScreen` with the
  grid/shimmer variant pointed at `BooksScreen`; Step 2 registers a `Route`
  enum case + one `instanceof` arm in `dispatch()` + a private `open*()`
  that pushes the frame and runs `init()`; Step 3 emits navigation via
  `Cmd::send(...)` returned from a screen; Step 4 splits global keys (App)
  from screen keys (`$msg->rune` / `SugarCraft\Core\KeyType`). Secondary
  truths fixed in the same file: the `Route.php` tree line (was "screen →
  URL mapping"), the diagram's "Routes Msg::* messages to Screen handlers"
  box, the `app->run()` phantom (the loop is sugar-core `Program`: bin/phlix
  :721-728), the `Config` key fields (real readonly props `servers`,
  `activeServerId`, `theme`, `slideshowInterval`; `serverUrl`/`renderMode`
  never existed as properties), the `Coerce::str(...) ?? ''` fiction
  (`str()` returns non-null `string`), the phantom `PHLIX_DEBUG` env var
  (replaced by the shipped six-var `PHLIX_*` census), and the counts
  (79 screen files, 23 admin screens).
- **Disposition vs review M4.** Seven of the eight enumerated points fixed
  as above. The eighth (":112 tree `SugarCraft/` — no such directory") is a
  FALSE POSITIVE: `src/SugarCraft/Screen/` exists and carries the local
  `Breadcrumbed.php` + `Themed.php` wrappers; the tree entry stays. The
  frame-diff claim ("App diffs against the previous frame") verified TRUE
  (sugar-core `Program.php:1423` line-diff repaint) and is kept, tightened
  to name `Program::renderFrame`.
- **Pinned.** New `tests/Docs/ScreenGuideDocsTest.php` (9 tests,
  tests/Docs venue): `App::boot()` and `Chrome::frame()` signatures
  re-derived by reflection and pinned verbatim into the guide; the ten-row
  screen-contract table must match `interface_exists`/`trait_exists` verdicts;
  every `*.php` token the guide names must exist under `src/` (the recipe's
  own example files allow-listed; `HomeScreen` regression-pinned forbidden);
  navigation truth — `dispatch()`/`push()` stay private, zero
  `$this->dispatch(` in `src/Screen/`, `$messageHandlers` forbidden;
  composer script keys, the flat `tests/` suite directory, and the
  `PHLIX_*` census pinned against the guide; and every complete PHP block
  in the guide is syntax-linted with the running binary (minimum-4
  non-vacuity assertion) so "the recipe cannot compile" is now structurally
  impossible for this document.
- **Measured at HEAD.** Suite 3141 → 3150 tests (+9 exact), assertions
  16584 → 16824 (+240 exact), skips 9 → 9, exit 0 (the "but there were
  issues" 13 PHPUnit deprecations are pre-existing venue state — identical
  on the sibling `TokenFileNameDocsTest` filter run). phpstan (tests config)
  [OK]; the src phpstan leg is UNCHANGED — its single error
  (`AdminClient::alternatePosters()` return.type) is the pre-existing red the
  M-CONSOLE-19 entry above records with the CI-greening lane owed; this lane
  touched no `src/` file. phpcs exit 0 under both CI standards and bare
  PSR-12 on the new test file (0 errors, 0 warnings after reflow). i18n:
  `resources/lang/` untouched (zero catalog writes — no en.php scope).

### Fixed — docs/upgrade/v1.md method cites and CLI compatibility claims match the shipped truth (review console__docmaint, M-CONSOLE-19) — 2026-10-29

- **The defect.** The guide told readers migrating off the `exists()` change to
  "update your logic to explicitly call `TokenStore::fileExists()`" — a method
  TokenStore never had (its public API is `default()`, `path()`, `exists()`,
  `load()`, `save()`, `clear()`, `getForServer()`, `setForServer()`,
  `removeForServer()`). It promised "existing workflows using `run`, `browse`,
  `search`, and other commands will continue to work" — `browse` and `search`
  were never CLI commands: bin/phlix's `switch ($cmd)` dispatches
  doctor/poster/frame/run/watch/version/help, and `git log --all -S` finds no
  browse/search case label in any commit. And its "Config Migration Data
  Format" section described a `var_export`-to-PHP-array storage change that
  never existed (zero `var_export` history in src/, bin/, or scripts/; the
  config is JSON).
- **Cure.** Docs-truth pass only: the `exists()` section now states the
  shipped semantics (cache-backed, valid-bundle-gated, expiry-unaware) and
  offers a working file-based check (`is_file()` on `TokenStore::path()`)
  instead of the phantom method; the fabricated var_export section was
  replaced by the REAL auto-migrations (legacy `server_url` → `servers[]` in
  `Config::load()`, legacy flat bundle → reserved `legacy` server id in
  TokenStore); the compatibility section became a "CLI Commands" section
  listing the actual command set, the unknown-command stderr + exit 2
  behavior, and the honest note that Browse and Search are in-app screens
  only. The feature list and PSR-12 sections are untouched (verified true).
- **Pinned.** New `tests/Docs/UpgradeGuideV1DocsTest.php` (5 tests): every
  `Class::method()` cite in the guide resolves via reflection; the guide's
  command list is checked against bin/phlix's `switch ($cmd)` case labels in
  both directions; `fileExists`, `browse`, and `search` are regression-pinned
  as forbidden; docs/upgrade/v1.md joined TokenFileNameDocsTest's DOC_FILES
  (+1 provider case). Red-on-parent: 4 of the 5 new tests are red against the
  pre-fix guide.
- **Measured at HEAD.** Suite 3135 → 3141 tests, assertions 16572 → 16584,
  skips 9 → 9, exit 0. phpstan (tests config) [OK]; phpcs exit 0 under both
  `phpcs-tests.xml` and bare PSR-12 on the two changed test files; i18n gates
  untouched and green. The prod `src/` phpstan leg is a PRE-EXISTING
  estate-wide CI red streak (sole error: `AdminClient::alternatePosters()`
  return.type at src/Api/Admin/AdminClient.php:2697, phpstan 2.3.1,
  byte-identical local vs CI at `6b640ad`; last all-green run `081ca0d`,
  2026-10-14) — untouched by this docs/test-only change; a separate
  CI-greening lane is owed.

### Fixed — the [Unreleased] SugarCraft-rename deferral note contradicted the tree; closed out forward-only (review console__docmaint, M-CONSOLE-15) — 2026-10-29

- **The defect.** The 2026-10-17 "SugarCraft dependency rename (campaign
  Phase 11.3)" entry still claimed — inside [Unreleased], where prose must
  be true at HEAD — that "`composer.lock` still pins the OLD package
  names", with the lock + `build/phlix.phar` regeneration "Deferred to
  campaign Phase 12 (known red window)". The same day the note was
  written, `5ba0c6b` ("build: regenerate composer.lock from renamed
  packagist slugs and rebuild phar") landed: "Lock moves 27 old-name
  entries to 26 new-name entries; zero candy-/honey- names remain", phar
  rebuilt 26,829,132 → 28,084,683 bytes. The note was never closed out and
  still sat in [Unreleased] at tip `230d1a23`.
- **Cure.** Docs + CHANGELOG only; no history deleted. Per the house
  forward-only precedent (the 2026-10-02 bridge entry's "superseded by the
  … entry above" correction), the stale deferral bullet now carries an
  inline supersession pointer naming `5ba0c6b`, and this entry records the
  closure. The surrounding Phase 11.3 narrative is untouched.
- **Measured at HEAD.** `grep -c '"name": "sugarcraft/candy-'
  composer.lock` = 0; `grep -c '"name": "sugarcraft/sugar-'` = 26;
  `build/phlix.phar` committed (last rebuilt at `2ee2735`, 8,981,867
  bytes — the dev-group de-grouping shrank it). No other surface repeats
  the claim: `grep -rn "still pins" docs/ README.md CHANGELOG.md` names
  only the now-pointered bullet.
- **No pin (disclosed).** The repo's `tests/Docs/` doctrine pins README /
  console.md / build.yml surfaces and never CHANGELOG prose (`grep -rln
  CHANGELOG tests/ scripts/` = zero hits); a self-referential pin would
  rot on the next top-prepend. This fix is deliberately prose-truth only.
- **Gates.** Full suite serial unchanged at 3129 tests / 16566 assertions
  (worktree-measured on this edit; zero PHP/test files touched → phpstan/
  phpcs N/A by lane rule).

### Fixed — player feature narrative omitted the shipped feature areas behind the six player keys (review console__docmaint, M-CONSOLE-16) — 2026-10-29

- **The defect.** The M-CONSOLE-02 cure (`d8c1d2d` + `7335185`) extended both
  player KEY lists — the README "**In the player:**" line and the
  docs/clients/console.md "Media playback" table — and pinned them against
  `PlayerScreen.php`'s handler arms via `PlayerKeyDocsTest`, but the FEATURE
  narrative stayed silent: the README Status blockquote narrated Phases 0–8
  plus Cast while naming none of SyncPlay watch parties, the in-player sleep
  timer, or the track pickers, and the console.md Overview "Key features"
  list omitted the same three shipped feature areas.
- **Cure.** Narrative prose only, quoted from shipped code: the README
  Status blockquote gained an "Also working today, inside the player"
  paragraph — `a`/shift-`S`/shift-`C` track pickers (chapter picks seek via
  `applyChapterSelection`; a subtitle pick turns the caption overlay on via
  `applySubtitleTrackSelection`), `v` transcode quality, `w` "For You"
  recommendations (`OpenRecommendationsMsg` → `App` screen push), the `y`
  SyncPlay watch-party modal (create a public/private room — `p` toggles —
  or join a listed one; room/member-count/sync-status overlay; the room's
  play/pause/seek commands drive the local player through
  `onSyncPlayPlaybackCommand`), and the `z` sleep timer (presets
  15/30/45/60/90/120 min, pause-on-expiry via `onSleepTimerFire`, last
  preset persisted through PlayerPrefs). console.md's Key features list
  gained the same three areas. No absent feature is promised: the local
  transport never broadcasts to the room (`SyncPlayService::sendPlay/
  sendPause/sendSeek` have zero production callers), so the prose claims
  only the receive-side sync truth.
- **Pin.** `PlayerKeyDocsTest` gained narrative-family pins:
  `NARRATIVE_FEATURE_AREAS` (SyncPlay watch parties / sleep timer / track
  pickers, each a list of required phrases) crossed with the two narrative
  surfaces (README Status blockquote line-range, console.md Overview
  section) as a 6-row data provider — all six red on the unfixed narrative
  (measured: filtered run went 3 tests / 3 assertions at parent to 9 / 9
  green after the cure), green on the cured prose.
- **Measured.** Full suite serial: 3135 tests / 16572 assertions / OK
  (parent derived from the exact +6 tests / +6 assertions pin delta; the
  13 PHPUnit deprecations and 9 skips held). phpstan tests config [OK];
  the prod config carries one INHERITED error (`src/Api/Admin/
  AdminClient.php:2697` `alternatePosters()` return shape — stash-proven
  present on the clean parent; this commit touches zero src/ files). phpcs
  `phpcs-tests.xml` and bare `PSR12` both clean on the changed test file.
  i18n gates untouched; no en.php edits.

### Added — `watch` documented to code truth in the two remaining doc surfaces (review console__docmaint, M-CONSOLE-14) — 2026-10-29

- **What.** `README.md` gained a "### Hub relay watch" section (between Render
  diagnostics and Test): the `watch` invocation, the four env vars
  (`PHLIX_HUB_URL`, `PHLIX_HUB_SERVER_ID`, `PHLIX_HUB_TOKEN`,
  `PHLIX_RELAY_TOKEN`), the overriding flags, the STDIN carriers, the
  deprecated-argv warning (CWE-214), `--once` / `--timeout` (default 30), and
  the 0/1/2 exit codes — every fact read off `bin/phlix` (usage :22-24, options
  :36-50, `parseWatchArgs` env ladder :292-296 with flag-over-env assignment,
  `runWatch` docblock exit codes :481-484) and `src/Api/SyncPlay/
  HubRelayConsumer.php` (`:8804`, `/syncplay/{server_id}`, :57/:300).
  `docs/dev/client-console.md:14` diagram now lists `watch` in the CLI
  entrypoint row.
- **Already cured, verified this lane.** `docs/clients/console.md` carries the
  four env-var rows (:130-133) and the "Hub relay consumer (`watch`)" usage
  section (:153+) since `93c2ad4` (M-CONSOLE-35); those sites were confirmed
  against code, not rewritten.
- **Teeth.** New `tests/Docs/WatchCommandDocsTest.php` (15 tests, 24
  assertions): derives the four names from `parseWatchArgs`' own `getenv()`
  calls plus a six-name `bin/phlix` env census, and pins README/console.md/
  dev-diagram against them; a diagram-column alignment pin guards the
  fixed-width box. Red-on-parent: exactly the 5 README errors + 1 diagram
  failure; the console.md/bin-phlix pins held green (cure attribution). Full
  suite serial 3114 → 3129 tests, 16542 → 16566 assertions (+15/+24 exact,
  the new file alone; 13 PHPUnit deprecations and 9 skips held at the
  worktree-measured `7b08db5` baseline); phpstan src error-set IDENTICAL to
  parent (the documented pre-existing `AdminClient::alternatePosters`
  return.type only — no `src/` changes this lane); phpstan-tests `[OK]`;
  phpcs `phpcs-tests.xml` and `PSR12` both exit 0 on the new test.

### Fixed — README extension requirements restated to measured truth, both directions (review console__devops, M-CONSOLE-13) — 2026-10-29

- **What.** `README.md` "## Requirements" claimed `pcntl` + `posix` were
  needed for "TTY/raw mode" while naming only `ext-gd` — yet `src/` and
  `bin/` contain zero `pcntl_*`/`posix_*` calls (raw mode is
  `shell_exec('stty …')` in sugar-core `Util/RawMode.php`; pcntl/posix exist
  only behind `function_exists` guards in vendor signal paths and in one
  self-skipping fork test), and composer's production graph hard-enforces
  **five** extensions no requirements doc mentioned: gd (sugar-image),
  mbstring (sugar-image, league/commonmark; 11 src/ files call `mb_*`
  directly), intl (sugar-core), ffi (sugar-pty, in the prod set via
  sugar-core/quickpick/animation), json (workerman; 14 src/ files).
  `ext-curl` — called unguarded by `doctor` (`bin/phlix:653`) and
  `run --selftest` (`:219`) — appeared nowhere either.
- **Cure.** docs-truth on all four surfaces: README source-install list,
  README PHAR list, `docs/clients/console.md` PHAR list, and both
  `build.yml` release-note bodies now carry the enforced five + curl
  diagnostics note, with pcntl/posix restated as *optional* (Ctrl-Z suspend,
  test harness). No code or `composer.json` change: the transitive platform
  requires already guard source installs; the PHAR lists matter because a
  PHAR bypasses composer's platform check entirely.
- **Guard.** New `tests/Docs/RuntimeRequirementsDocsTest` (7 tests, 35
  assertions) extends the in-repo docs-pin doctrine: the enforced set is
  *derived from composer.lock* (never restated from prose), every list is
  pinned to name it, pcntl/posix mentions must say "optional", and a src/
  scan pins "the TUI itself needs no curl". Mutation-proven: reverting the
  old prose reddens 5/7.
- **Suite.** 3107→3114 tests, 16507→16542 assertions, 13 deprecations/
  9 skips held; phpstan tests-L2 `[OK]`; phpcs both standards exit 0
  (PSR-12 too on the changed test file); i18n gates pass. Disclosed
  inherited: phpstan src-L9 carries 1 pre-existing `return.type` error at
  `src/Api/Admin/AdminClient.php:2697` — byte-identical on a clean worktree
  of parent `2ee27359`, zero src/ files in this diff.

### Fixed — humbug/box dev tree de-grouped from the production lock — `--no-dev` installs and the shipped PHAR are now clean (review console__seceng, M-CONSOLE-12) — 2026-10-29

- **What.** `humbug/box` sat correctly in `require-dev`, but the committed
  `composer.lock` pinned the whole box tree (55 packages: box, php-scoper,
  amphp/*, nikic/php-parser, jetbrains/phpstorm-stubs, symfony/console …) in
  the *production* group — so `composer install --no-dev` installed it and the
  checked-in `build/phlix.phar` bundled 1,651 of its files. Root cause:
  `league/commonmark` (prod, via sugar-markdown) requires
  `symfony/polyfill-php80`, and box 4.7 `replaces` it with `*` — the solver
  satisfies that prod edge through the already-installed dev root, structurally
  re-polluting on every re-resolve (reproduced with a from-scratch
  `composer update`; a fresh `--lock` regeneration is a no-op).
- **Cure.** Root `"provide": {"symfony/polyfill-php80/81/82": "*"}` — truthful
  on this platform (`php >= 8.3`: the polyfills are no-ops), giving the virtual
  a non-removable provider so the box tree falls back to the dev group. Lock
  re-derived via a scoped re-resolve (`composer update humbug/box
  league/commonmark -W` with temporary exact pins holding `nette/schema`
  `v1.3.6` / `nette/utils` `v4.1.5`): the prod group is now exactly the true
  46-package closure, versions AND dist refs byte-identical to tip (zero prod
  drift; the 13 dev-side bumps — box 4.7.0→4.7.1 et al. — are dev-tooling
  only). `provide` must stay in `composer.json`: deleting it lets the next
  `composer update` re-promote the tree.
- **Artifact.** `build/phlix.phar` rebuilt with box's default (no `--dev`)
  vendor selection: 4,416 → 1,920 files, 28,084,683 → 8,981,867 bytes (−68%);
  smoke legs `--version`→0, `bogus`→2, non-TTY `run`→CON-32 guard 2 pass on
  both the phar and a fresh `composer install --no-dev` tree, where vendor
  contains zero `humbug`/`amphp`/`jetbrains` directories.
- **Consumers.** `.github/workflows/build.yml` unaffected (box comes from
  setup-php `tools: box`, its `composer install --no-dev` leg now installs 46
  instead of 101 packages); `ci.yml` dev legs unaffected; `vendor/bin/box`
  still present after a plain `composer install` (`scripts/build-phar.sh`,
  README:196 and docs/clients/console.md:83 "declared dev dependency" guidance
  — copy-paste-true, now lock-honest too).
- **Gates.** `composer validate --strict` OK; phpunit full serial
  3,107/16,507/0F/9S — exact M11-era baseline (prod universe unchanged);
  phpstan-tests, phpcs (both configs), i18n checks green. PHPStan *prod* shows
  one inherited error (`AdminClient::alternatePosters()` return type, :2697,
  from d8a7218) — reproduced identically at tip with the old lock; CI's
  phpstan job has been red on master since the M9 era; re-green owed as its
  own lane.

### Fixed — exception→toast internals leak cured via typed sentences + prefix dedup (review console__copywriter, M-CONSOLE-11) — 2026-10-29

- **What.** `friendlyError()` echoed any throwable's raw `getMessage()` into
  the LoginScreen headline (PHP/socket/JSON prose under "Sign in to Phlix."),
  `ApiClient` minted `NetworkError('Could not reach the server: ' . raw)` —
  and because `NetworkError extends ApiError`, every `instanceof ApiError`
  display arm re-echoed that cURL/socket tail. Composition sites then nested
  two sentence prefixes ("Could not add server: Could not reach the server:
  cURL error 7…"), and two toasts embedded the config file path.
- **Cure.** New `src/I18n/ExceptionSentences.php` (150 lines, beside the
  `SyncPlayErrors` error→copy precedent): `sentence()` typed ladder —
  NetworkError → curated `errors.network` house sentence; ApiError wire prose
  (server-authored, boundary-sanitized by the C22 `untrustedForDisplay`
  lineage) passes through flattened and capped at 160 cells; any other
  throwable → generic `errors.unexpected` / screen-supplied curated fallback.
  `composed()` enforces never-nest-two-prefixes (network → curated sentence
  alone); `contextOnly()` parks local-throw prose in `error_log()` (with the
  `previous`-chain unwrap) and renders the context sentence alone.
- **Sites.** App.php: `friendlyError` delegation + 8 toasts (server URL/
  selection/add/remove saves — config path moved to the log context; boot
  merge/fetch fallbacks; settings sync notice). ApiClient :771/:1394 mint the
  curated message, raw tail rides `previous` only. PlayerScreen: playback
  start + 4 watch-room sites (load/create/join/socket-join) via `composed`/
  `contextOnly`. ParentalControlsScreen :173/:195 routed through the ladder
  (the `instanceof ApiError` guard let NetworkError through — NetworkError
  IS-A ApiError). SyncPlayService :730 producer fix: the
  `websocket_connect_failed` error-channel message is now composed-safe
  (code absent from `SyncPlayErrors::CODE_KEYS` → `localize()` passthrough
  made it a visible toast). Catalog: `errors.network` + `errors.unexpected`
  × 7 locales (61 keys, parity green).
- **Tests.** `tests/I18n/ExceptionSentencesTest.php` (14 tests): SQLSTATE /
  home-path / cURL / mpv hostile payload asserted absent from ladder output
  and from a `Chrome::frame` render capture; nested-prefix regex pin; wire
  prose byte-identity + 160-cell cap; 2 new AppTest pins (login headline
  integration + reflection-pinned `friendlyError`). 8 pre-fix pins flipped to
  the sanitized truth with rationale comments (red-flip-then-update, none
  deleted): 2× InviteLinks, 2× SharedWithMe, Stats, PlayerScreen factory,
  SyncPlay socket-join, SyncPlayService ladder-rung. Mutation matrix: M1
  friendlyError reversion → 1 named red; M2 source-fix reversion → 1 named
  red (exact-shape mint pin); M3 dedup removal → 1 named red; M4
  contextOnly-leak reintroduction → 3 named reds incl. the render probe.
- **Measured.** Suite 3091 → 3107 tests (+16), 16316 → 16507 assertions;
  0 failures, 9 skips held, 13 pre-existing deprecations held. Tracked diff
  +145/−41 across the 20 changed code/catalog/test files plus two new files
  (380 lines); this entry rides the same commit. phpstan (both configs):
  touched files 0 errors (`AdminClient.php` `return.type` red is
  pre-existing HEAD-state, non-attributed); phpcs src 0 errors / tests exit
  0; i18n catalogs + hardcoded-string gates pass.
- **Boundary.** Server wire prose stays (intentional, envelope-sanitized);
  the WS-inbound control-char path was already C22/C23/C24-cured and was not
  re-touched. The ~40 unguarded bare `new XFailedMsg($e->getMessage())` arms
  and the DetailScreen/DownloadService double-prefix composition are
  follow-up sweep input (their raw tails are now curated at the
  NetworkError source for the transport family; non-Api throwables remain
  raw there) — full derivation in `.reviews/fixlog/` (lane-C census).

### Fixed — group_limit_reached invented a sixth group synonym in every non-en catalog; family pin added (review console__copywriter, M-CONSOLE-10) — 2026-10-29

- **What.** `syncplay.group_limit_reached` was the lone key in each of the
  six non-en catalogs naming the group with a term no sibling key uses —
  per-locale census of the `syncplay.*` cluster (family term ← invented
  outlier at `:82`, pt-br `:87`): de *synchronisierte Gruppe* ←
  "Watch-Parties"; es *grupo de visionado* ← "salas de visionado"; fr
  *groupe synchronisé* ← "soirées synchronisées"; it *gruppo di visione*
  ← "sale di visione"; ja *ウォッチグループ* ← "ウォッチパーティ"; pt-br
  *grupo de exibição* ← "sessões sincronizadas". en itself is consistent
  ("watch groups") and stays untouched; the CON-07 room-vs-watch-group IA
  ruling is owner-gated, so no established family was renamed — the
  outlier keys were aligned TO their own catalogs' majority usage.
- **Cure.** de → 'Der Host hat die maximale Anzahl an synchronisierten
  Gruppen erreicht.'; es → 'El anfitrión alcanzó el límite de grupos de
  visionado.'; fr → 'L’hôte a atteint la limite de groupes
  synchronisés.'; it → 'L’host ha raggiunto il limite di gruppi di
  visione.'; ja → 'ホストのウォッチグループが上限に達しました。'; pt-br →
  'O anfitrião atingiu o limite de grupos de exibição.' — every locale's
  host term (the M-CONSOLE-08 `HOST_ROLE_TERMS` guard) and the typographic
  U+2019 apostrophes preserved; no placeholders in play. The two byte-pins
  of the old outlier text in `SyncPlayErrorsLocalizationTest` (es/ja rows
  of `group_limit_reached`) rode the cure to the new strings.
- **Pin.** New `LocaleCatalogsTest::testGroupLimitReachedUsesTheCatalogsOwnGroupTerm`
  (family term PRESENT in the key, one regex per locale) and
  `::testInventedGroupSynonymsAppearNowhereInCatalog` (absolute tripwire:
  the outlier family appears in NO value — pt-br's net is the compound
  'sessões sincronizadas' because bare 'sessão'/'sincronização' are
  legitimate elsewhere; probed at the parent catalogs). Deliberately not
  derived en-wide: siblings like ja not_in_group 'グループ' and de
  join_failed 'Der Gruppe' are legitimate anaphoric shortening, and
  broadening the family to every mention would be the owner-gated rename.
  Red-on-parent measured: all 12 new rows (2 × 6 locales) fail at `fc1611c`
  catalogs, exact reds `de/fr/es/it/ja/pt-br` quoted in the fixlog;
  mutation-toothed: reverting just the es string reddens exactly its 2
  rows, all 10 others stay green.
- **Gates.** Suite 3079→3091 tests / 15956→16316 assertions (+12/+360
  exact: 12 data rows; 6 family rows × 1 + 6 tripwire rows × 59 keys);
  Skipped 9, PHPUnit deprecations 13 held. `check-i18n-catalogs.php`
  (59 keys, placeholders in sync) and `check-i18n-hardcoded.php` green;
  phpstan prod + tests [OK] 0; phpcs `phpcs-tests.xml` and bare `PSR12`
  both exit 0 on the changed test files (`resources/` is outside both CI
  phpcs paths). Maybe-cured check: `0846107` (WS-ingest) and `5e33c84`
  (docs) touch no lang file — item was live.

### Fixed — Spanish missing-episodes warning said "sin ver" (unwatched); semantic missing/unwatched guard added (review console__copywriter, M-CONSOLE-09) — 2026-10-29

- **What.** `resources/lang/es.php:56–57` rendered the detail-screen
  missing-episodes warning as "episodio(s) sin ver" — literally "episode(s)
  left to watch" — where en says "episode(s) missing" (`en.php:53–54`): the
  opposite diagnostic for a gap-in-your-library alert, and contradicting
  es's own correct term for the same feature one section above (`:35` "No se
  pudieron cargar los episodios que faltan."). Sibling census, this key
  family only (`missing_episodes_one`/`_many`/`_load_failed`, both sides
  quoted): `de:56–57` "Folge fehlt"/"Folgen fehlen" ✓, `fr:56–57` "épisode
  manquant"/"épisodes manquants" ✓, `it:56–57` "episodio mancante"/"episodi
  mancanti" ✓, `ja:56–57` "欠落エピソード" ✓, `pt-br:61–62` "episódio
  faltante"/"episódios faltantes" ✓ — es the sole defect; nothing else to
  cure.
- **Cure.** es `sin ver` → the catalog's own established term: `'⚠  {count}
  episodio que falta'` / `'⚠  {count} episodios que faltan'` (`{count}`
  token and `⚠  ` double-space prefix preserved exactly; placeholder-parity
  check green). New
  `LocaleCatalogsTest::testMissingEpisodeStringsSayMissingAndNeverUnwatched`
  — the M-CONSOLE-08 host/guest idiom applied to this family, derived from
  en.php both directions: values whose English says "missing" must carry the
  locale's missing term (`que falt|faltante` / `manquant` / `fehl` /
  `mancant` / `faltant` / `欠落`); unwatched ("left to watch") stems may
  appear only where English itself says "unwatched" (en never does —
  absolute tripwires). pt-br's loose "a assistir" form deliberately excluded
  from the ban set: it collides with the benign "comece a assistir" copy in
  `recommendations.empty` (probed at `0ea9bdf`). Red→green proven (es red on
  the parent catalog at `0ea9bdf`, 5 siblings green = non-vacuous);
  mutation-toothed (reverting just `_many` reddens exactly the es row).
  Suite 3073→3079 tests / 15584→15956 assertions (+6/+372 exact, one row
  per locale), Skipped 9 and deprecations 13 held; phpstan-tests [OK] 0;
  phpcs BOTH standards 0E/0W on the changed test file (`resources/` is
  outside both CI phpcs paths); `check-i18n-catalogs.php` all 6 locales in
  sync (59 keys); `check-i18n-hardcoded` both legs pass. Pre-existing and
  untouched: phpstan src leg red at `src/Api/Admin/AdminClient.php:2697`
  (same error as recorded by the M-CONSOLE-08 entry).

### Fixed — Italian SyncPlay host-role strings said "ospite" (guest); semantic host/guest guard added (review console__copywriter, M-CONSOLE-08) — 2026-10-29

- **What.** All four host-role values in `resources/lang/it.php` used
  `ospite`, which means GUEST in Italian — the precise opposite of the
  permission being described (`:72` "Solo l'ospite del gruppo può farlo."
  for en "Only the group host can do that.", `:76` invalid-new-HOST,
  `:78` already-the-HOST, `:82` HOST-reached-limit). The both-directions
  census: en.php contains zero `guest` values, and `ospite` matched zero
  correctly-used lines — all 4 occurrences were inversions, none kept.
  The five sibling catalogs were probed for the same class and are clean
  (`de:72,76,78,82` Gruppenhost/Host, `es:72,76,78,82` anfitrión,
  `fr:72,76,78,82` hôte, `pt-br:77,81,83,87` anfitrião, `ja:72,76,78,82`
  ホスト; zero hits for huésped/invité/Gast/hóspede/ゲスト anywhere).
- **Cure.** `ospite` → `host` — the established Italian software loanword
  (register-consistent with ja ホスト and de Gruppenhost), grammar repaired
  per line (`l'ospite` → `l'host`, elision kept; `Il nuovo host richiesto`,
  `già l'host`, `L'host ha raggiunto`), one uniform term across it.php.
  `sale di visione` on `:82` left untouched — separate finding (M5 drift).
  New `LocaleCatalogsTest::testHostRoleStringsSayHostAndNeverTheGuestTerm`
  pins both directions per locale, derived from en.php: host-valued keys
  must match the locale's host-term pattern; guest-term stems
  (morphological: `ospit` catches ospite/ospiti) may never appear where
  English says no guest. Red→green proven (`it` red on the inverted
  catalog, 5 siblings green = non-vacuous); mutation-toothed (reverting
  one line reddens the pin). Suite 3067→3073 tests / 15206→15584
  assertions (+6/+378 exact), Skipped 9 held; phpstan-tests [OK] 0;
  phpcs src 0E and tests 0E; `check-i18n-catalogs.php` all 6 locales in
  sync (59 keys); `check-i18n-hardcoded` both legs pass. Pre-existing and
  untouched: phpstan src leg red at `src/Api/Admin/AdminClient.php:2697`
  (CI already red at the parent `7335185`); `it.php` file-header docblock
  phpcs error + 2 long-line warnings (`resources/` is outside both CI
  phpcs paths; byte-identical at HEAD).

### Fixed — the player-keys-inert prose now matches the code: TRANSPORT keys are inert, `q`/`Esc` always close (follow-up to M-CONSOLE-02) — 2026-10-29

- **What.** The prose shipped beside the six-key tables read "All player
  keys are inert until the stream is up" (`docs/clients/console.md`) /
  "Player keys are inert until the stream is up" (README). Overbroad:
  in `PlayerScreen::handleKey()` the `Escape`/`q`/`Q` exit arm (`:1411`–
  `:1423`) precedes the `if ($this->inner === null) return` guard
  (`:1424`, whose own comment reads "transport keys do nothing until the
  player is ready") — so `q`/`Esc` close the player even before the
  stream is up.
- **Cure.** Prose-only, both files, code's own vocabulary: "Transport
  keys are inert until the stream is up (`q`/`Esc` always close …)".
  `tests/Docs/PlayerKeyDocsTest.php` untouched and still green — the
  edit adds no census key and removes none (`q` was already listed in
  both tables); no `src/` change.

### Added — six shipped player keys documented in both key tables + a token-pinned docs guard (review console__a11y, M-CONSOLE-02) — 2026-10-29

- **What.** `a`/`A` (audio-track picker), `S` (subtitle-track picker),
  `C` (chapter picker), `w`/`W` ("For You" recommendations), `y`/`Y`
  (SyncPlay room modal) and `z`/`Z` (sleep timer) are handled by
  `src/Screen/PlayerScreen.php` (arms at `:1449`/`:1454`/`:1459`/`:1491`/
  `:1496`/`:1501` as of `8854648`) yet appeared in NO documentation table:
  the README "**In the player:**" line and the `docs/clients/console.md`
  "Media playback" table both stopped at the eight siblings. The shift
  semantics are also non-obvious — `S`/`C` are picker-only arms that
  consume the shift rune before the unshifted `s` skip / `c` captions
  arms can see them.
- **Cure.** Truth read off the code, into both tables: all six arms with
  their preconditions (the three pickers open only when the item actually
  has audio tracks / subtitle tracks / chapters; `z` presets are
  15/30/45/60/90/120 min and pause playback at expiry; `y`'s modal toggles
  public/private with `p` while naming a new room; every player key is
  inert until the stream is up; an open picker/modal captures keystrokes).
  New `tests/Docs/PlayerKeyDocsTest.php` parses the handler's single-letter
  `$msg->rune` arms from the token stream (census pin: 14 keys — `q f v a
  S C s o c n p w y z`) and requires each in both tables, failing loudly
  when a section marker moves. Red-on-old proof: against the `8854648` doc
  blobs it reports missing exactly `[a, S, C, w, y, z]`. Suite
  3061→3064 tests / 14068→14071 assertions (+3/+3 exact; skips 9 and the
  13 pre-existing deprecations held); phpstan-tests, both phpcs standards
  and the i18n checks green; `src/` untouched (the lone phpstan-prod red at
  `AdminClient::alternatePosters` pre-dates this change, fix lane owed).

### Fixed — one session-expiry sentence: three divergent wordings unified onto a single translated catalog key (review console__copywriter, M-CONSOLE-06) — 2026-10-29

- **What.** The same event ("your auth died") rendered in three different
  ways: the catalog sentence `Your session expired. Please sign in again.`
  (reachable via `recommendations.session_expired`/`detail.session_expired`
  on only those 2 screens), 44 hardcoded English copies of it (41 screens'
  `private const SESSION_EXPIRED`, `App::fetchTrackCmd`, `PhotosScreen`,
  plus a stray inline each in `LibraryScreen`/`BrowseScreen`), and the
  em-dash variant `Session expired — please log in again.` thrown from
  `ApiClient::authed()`/`retryOnAuthError()` — so under `de` a DetailScreen
  expiry spoke German while a Favorites/Cast/Search expiry stayed English,
  and a raw error pass-through could surface the third wording.
- **Cure.** One catalog key `auth.session_expired` (localized in all 7
  locale files, value held identical to the previous two keys' per-locale
  strings; the `recommendations.`/`detail.` keys removed). All 41 const
  screens now follow the pre-existing DetailScreen idiom
  (`SESSION_EXPIRED_KEY` + `Lang::t(...)`): 78 `self::SESSION_EXPIRED`
  call sites and 4 inline literals rewrapped, `Lang` import added to the
  41 screens plus `App.php`/`ApiClient.php`. The 2 `ApiClient` throw sites
  reuse the same key (per the review's sanctioned option) so the message
  that may reach a raw pass-through matches the catalog. Test pins
  re-anchored: `TranslatorTest` ×2 key refs, `ApiClientTest` refresh-failure
  message pin to the canonical sentence.
- **Teeth.** New `tests/I18n/SessionExpiredCopyTest.php`: the catalog must
  carry exactly one `*.session_expired` key; no English wording (canonical
  or retired em-dash) may exist as a literal anywhere under `src/`; every
  `new SessionExpiredMsg(` dispatch must wrap a `Lang::t(` call.

### Changed — CI baseline doc re-anchored to the commands the workflows actually run (review console__writer, M-CONSOLE-53) — 2026-10-29

- **What.** `docs/steps/ci-baseline-C9.md` had drifted against `ci.yml`/
  `build.yml`/`deps.yml`: the phpcs gate was described as bare `--standard=
  PSR12` on both trees when the live gate is `phpcs.xml` on `src/` plus
  `phpcs-tests.xml` on `tests/` (the 2026-10-02 split); the 66%/70% coverage
  floors were still stated as "enforced" though PHPUnit 11 schema rejection
  removed them on 2026-08-22 (`09b4228`/`0e3dbce`); the vendor-patches marker
  list still named bare `ORIGINAL` (deliberately dropped — legitimate vendor
  constants match it) and missed the ANSI-red `PATCH` marker; the phar smoke
  step claimed a `help` invocation that does not exist (actual: `--version`,
  unknown-command exit-2 probe, stub-server `run --selftest`); and the job
  inventory missed the phpstan-tests, i18n, composer-audit and release-latest
  gates that postdate C9, while the deps bullet still implied the workflow
  could land `composer.lock` on master (it opens a PR since `6fba622`).
- **Cure.** Docs follow code: every command claim restated to the workflow
  text at `759d7c5` with `path:line` citations so the next drift is catchable
  by reading the citation; historically-true records (20-run table, C9.1
  coverage snapshot) kept verbatim with dated notes. Workflow files untouched.

### Fixed — nested event-loop drains on the share/invite screens (review console__srphp, M-CONSOLE-36) — 2026-10-29

- **What.** `SharedWithMeScreen` and `InviteLinksScreen` each carried a
  ~28-line near-identical triplicate of a blocking drain: the command
  closures re-entered `Loop::get()->run()` and called `Loop::stop()` to wait
  synchronously on a hub promise. Program::scheduleCmd() invokes command
  closures from a tick INSIDE that same already-running global loop, and the
  shared StreamSelectLoop has no re-entry guard — the drain's `stop()` clears
  the single running flag and the app's event pump exits early, hijacking or
  killing the UI mid-frame. The drained closures then returned raw
  `array{0: self, 1: ?Closure}` values that Program's Msg dispatch can never
  consume, so every fetch and action was dead on arrival regardless.
- **Cure.** All six drain sites (init fetch + two key actions per screen)
  now use the estate idiom the other 30+ async UI sites already prove safe:
  the promise resolves to a `Loaded/Failed/ActionDone/Created/Revoked` Msg
  and is handed to the Program as an `AsyncCmd` via `Cmd::promise(...)`
  (`AdminUsersScreen` action pattern), riding the OUTER loop with the
  runtime-generation teardown guard. `src/Screen/` now contains zero
  references to `React\EventLoop` outside comments; `InviteLinksLoadedMsg`'s
  aspirational tuple `@param` was restated to the honest wire-passthrough
  `list<array<string, mixed>>` (the sibling `SharedWithMeLoadedMsg` already
  documented loose rows; consumers guard per-field as before).
- **Tests.** +15 tests / +66 assertions: `tests/Screen/SharedWithMeScreenTest`
  and `tests/Screen/InviteLinksScreenTest` assert every command yields an
  `AsyncCmd` (never a drained array) resolving to the right Msg, request
  routes, failure mapping, and no-op guards; each carries a `run()`-re-entry
  tripwire (`tests/Support/RunCountingLoopSpy` installed via `Loop::set()`)
  proving the command closure never re-enters the loop from a live tick.
  `tests/Unit/Screen/ScreensNeverReferenceEventLoopTest` is the class gate: a
  `token_get_all` walk forbidding any non-comment `EventLoop` reference in
  `src/Screen/`. Red-on-parent measured at 93c2ad4: 11 of the 15 new tests
  fail (8 AsyncCmd contract, 2 tripwires, 1 gate — gate names all six drain
  sites); all 15 green on the cure.
- **Gates.** Full serial suite 3046→3061 tests, 14002→14068 assertions,
  skipped 9→9, exit 0; phpstan CI-faithful shows only the pre-existing
  `AdminClient::alternatePosters` return-shape red (disclosed by the
  CONSOLE-34 review, not this lane); phpcs PSR12 + repo `phpcs.xml` on
  changed src and `phpcs-tests.xml` on all new tests: 0/0; i18n hardcoded +
  catalogs gates: exit 0 (no user-visible strings added).

### Security — `watch` bearer/JWT secrets pushed out of process argv (review console__secaudit, M-CONSOLE-35) — 2026-10-29

- **What.** `phlix watch --hub-token JWT --relay-token TOKEN` accepted live
  bearer secrets as command-line literals. Every argument is visible in
  `ps(1)` / `/proc/<pid>/cmdline` to all local users for the process
  lifetime and persists in shell history (CWE-214). The env fallbacks
  (`PHLIX_HUB_TOKEN` / `PHLIX_RELAY_TOKEN`) already existed but the silent
  flags were the documented headline form.
- **Cure (carrier ladder, safest first).** (1) env — unchanged, now the
  documented preference; (2) NEW `--hub-token-stdin` / `--relay-token-stdin`
  read the whole STDIN as the token (trailing newlines trimmed; pipes /
  process substitution / secret-file redirection; at most one may be used,
  an empty STDIN is a loud exit-2 usage error); (3) the literal argv flags
  are DEPRECATED but kept — breaking scripts silently is its own honesty
  violation — and now emit a `warning:` line on stderr on EVERY use
  (before validation, so it is never silent), naming the env variable and
  the stdin flag, never echoing the secret itself. Help text and
  `docs/clients/console.md` (previously watch carried no user-doc surface
  at all) document the ladder and add the four `PHLIX_*` env rows. The
  minting hop itself always sent the hub token as an `Authorization:`
  header (never argv/URL) and is untouched; no other in-repo process launch
  carries secrets (ffplay/mpv spawn is the vendor array-form `proc_open`,
  stream URLs are server-signed paths, the audit script is argv-array).
- **Tests.** `tests/BinPhlixTest.php` +9 tests/+37 assertions
  (3037→3046, 13965→14002; deprecations 13 and skips 9 held): both argv
  literals still function (exit 1, not 2) but warn from line start on
  stderr; the warning survives a later usage error; env and both stdin
  carriers are warning-silent and reach the dial ladder; empty-stdin →
  exit 2; both-stdin flags → exit 2; inline `--*-stdin=value` → exit 2;
  help-text pins. No secret literal ever appears in the child's output.
  Venue law noted in the test comment: the hub-token path mints via curl and
  this box's PHP 8.3.6+curl 8.5.0 segfaults at shutdown after any
  `curl_exec` (bare-`php -r` reproducible, zero repo code), so every
  hub-carrier test shadows minting with a relay token via a non-minting
  carrier; the ws dial (:8804, closed) is socket-only. No test executes
  `mintRelayToken()`.
- **Gates (measured).** Full suite serial OK 3046/14002 (+9/+37 exact vs
  `6fba622` worktree baseline); phpstan src error-set IDENTICAL to parent
  (1 pre-existing `AdminClient::alternatePosters` error since `5ba0c6b`,
  not this lane); phpstan-tests `[OK]`; phpcs both standards exit 0;
  `scripts/check-i18n-hardcoded.sh` clean (bin/phlix stderr prose is the
  file's raw-English convention; no `src/` strings added, catalogs held).

### Security — `dev-master` supply chain put under human review + whole-lock audit gate (review console__devops, M-CONSOLE-34) — 2026-10-29

- **What.** All 26 `sugarcraft/*` packages resolve to `dev-master`, and the
  weekly `Dependencies` workflow ran `composer update` and pushed the refreshed
  `composer.lock` **straight to `master`** whenever its gates were green — a
  recurring, unreviewed auto-merge of tens of upstream commits into mainline.
  This repository also had **no security audit gate at all**: nothing in CI
  ever asked whether a locked dependency carried a published advisory.
- **Tag investigation (measured 2026-10-29, read-only `git ls-remote` +
  ancestry over all 26 upstreams).** No upstream exposes a single semantic
  version tag; 23 carry one cosmetic `candy-*-final`-style tag each and
  `sugar-gallery`/`sugar-table`/`sugar-toast` carry none; **all 23 tags are
  non-ancestors of their repository's current `master`** (histories rewritten
  after tagging) and lag it by 4–85 commits, while **every locked ref sits on
  `master`**. Pinning a tag would freeze upstream-abandoned, off-mainline code
  and cannot interoperate with the remaining moving-dev-master siblings — the
  route is structurally impossible, so the constraint stays `dev-master` as a
  documented, measured exception (`docs/dev/dependencies.md`, per-package
  table). A coordinated upstream retag cascade is out of scope for this repo.
- **Cure (the two review points that were missing, now added).**
  `.github/workflows/deps.yml` no longer writes `master`: all gates run
  in-workflow against the proposed lock (a `Security Audit` step added) and the
  result is published as a **pull request** for human diff-review — the weekly
  refresh can propose, never merge. `.github/workflows/ci.yml` gained the
  estate-standard S246 whole-lock gate as its last job (`composer-audit:` →
  `php scripts/security-audit-check.php`): blocks on any advisory in runtime
  *or* development dependencies, prints and floors the audited corpus
  (129 locked = 101 require + 28 require-dev, floors 100/24), and fails loudly
  when it cannot measure (missing/unparseable lock or payload, unreachable
  advisory source, composer < 2.4). The script and its 30-test guard suite
  `tests/Unit/SecurityAuditCheckTest.php` (lane token
  `S440CONSOLEGUARDW9T4`) are ported from the hardened family template
  (phlix-plugin-trakt), with only floors and repository narrative adapted.
- **Evidence.** Gate live-green on the committed lock (`composer audit
  --locked`: 0 advisories, 0 abandoned, corpus line printed); mutation probes
  all killed — planted `continue-on-error` / `|| true` on the audit step and an
  inline-argv spawn each redden exactly their guard test, floor-lowering
  reddens `testFloorsMatchTheScript`, restored tree 30/30 green.

### Fixed — four admin-DTO render-boundary bypassers Coerce-routed (review console__tuispec, M-CONSOLE-33 r3) — 2026-10-29

- **What.** The r1 review proved (live `Input::view()` probes at 4608a92) that
  sugar-forms `Input` has NO render-boundary sanitizer — unlike sugar-table
  cells — so four DTO parse boundaries still painted server-sourced control
  sequences verbatim into admin edit prefills: `AccessSchedule::fromArray()`
  (raw `is_string` days loop → ParentalControlsScreen days field),
  `ServerSetting::render()` and the identical `PluginSettingField::render()`
  (`(string) json_encode($value)` / `(string) $value` raw → the two settings
  screens' `Input::withValue` arms), and `MusicArtist::fromArray()` albums
  (raw after `Coerce::map`, which is only an is_array gate). This entry also
  corrects the 2026-10-29 entry's "the only DTO bypassing the Coerce law"
  claim — it was not the only one (old entry kept verbatim per house law).
- **Cure (ingest, C22 law).** All four route through the `Coerce` SSOT: days
  and albums via `Coerce::stringList()`; the render arms via `Coerce::str()`
  plus a new `Coerce::sanitizedTree()` that neutralises every string key/leaf
  of json-typed values BEFORE encoding — required because `json_encode`
  leaves DEL raw and returns false on malformed UTF-8 (folding the whole
  display to `''`), while the deep-sanitised result is inert terminal text
  AND valid JSON for the editor round-trip (non-string leaves keep their
  types). Law note: `stringList` coerces scalars (int 7 → `'7'` survives;
  null/false fold), so the pre-existing `testFromArrayFiltersNonStringDays`
  contract legitimately changed and is renamed and re-pinned accordingly.
- **Proof.** `ServerTextControlInjectionTest` +6 tests / +51 assertions:
  hostile-payload-in-through-the-real-`Input::view()`-assert-inert pins for
  all four named chains (four carried from the r2 lane, their two exact-list
  expectations corrected to measured Sanitize behavior: raw-C1 residue
  `'2Jsat'`/`'31mNeon'`, `'7'` kept) plus a family guard that token-scans
  `src/Api/Dto/` and registry-pins every remaining `is_string` site per file
  with counts (the three table-cleared classes r1 re-probed inert through
  sugar-table's render boundary, and the two decode guards) — new sites,
  count drift, stale exemptions, and cured-class regressions all fail loud.
  Red measured with the src cures stashed: 4 bypasser pins + guard + helper
  = 5 failures + 1 error; green restored. Full suite 3007 tests / 13832
  assertions / 9 skipped, OK (13 PHPUnit deprecations identical to the
  worktree-measured 4608a92 baseline); phpstan unchanged (sole pre-existing
  AdminClient return.type) + tests config clean; phpcs src 0E/236W and tests
  0E/461W exactly at baseline; bare PSR12 on changed files 0 errors (the one
  >120 line is a pre-existing AccessSchedule docblock); i18n untouched
  (catalogs + hardcoded checks pass).

### Fixed — escape-sequence trust boundary completed per tuispec census (review console__tuispec) — 2026-10-29

- **What.** The C22 WS-sanitize chain closed the big ingest holes; this lane
  re-verified every site the review cites and finished the remaining
  same-class ones. At HEAD the three cited sites are NOT gaps:
  `I18n/Locale.php:102` reads env locale vars (terminal-owner, never server
  data) and `resolve()` returns only a SUPPORTED whitelist member — hostile
  bytes structurally cannot exit; `Download/DownloadService.php` filenames
  derive solely from a `Coerce::str`-sanitized URL through
  parse_url/basename (which cannot reconstitute an ESC), and the repo has no
  OSC-8 `file://` hyperlink producer at all; `Ui/Chrome.php` BRAND/BRAND_SEP
  are app constants feeding a sink the repo law deliberately does not
  re-escape. Each rationale is now documented at the site.
- **Cure (two real same-class gaps).** `SyncPlayService::handleGroupState()`
  stored WS `current_media_id`/`playback_state` as raw wire bytes — today
  they only feed `===` comparisons and `getSyncStatus()` literal arms, but
  ingest law says no raw server string enters state, so both now pass
  `Sanitize::untrustedForDisplay()` at parse. `Dto/Trickplay::fromArray()`
  and `ApiClient::trickplay()` parsed the two server URLs with a bare
  `is_string` — the only DTO bypassing the Coerce law — and those values
  round-trip the on-disk TrickplayCache blob; both parse sites collapsed
  into the one `fromArray` choke routed through `Coerce::nstr` (an empty or
  all-noise URL now folds to null, exactly the "unavailable" contract).
- **Proof.** `ServerTextControlInjectionTest` +2 tests / +14 assertions
  driving the REAL paths (private `handleMessage` GROUP_STATE dispatch, real
  `trickplay()` promise through `FakeTransport`); mutations: stripping the
  `playback_state` sanitizer or restoring the raw URL parse reddens exactly
  the new pins. Full suite 3001 tests / 13781 assertions / 9 skipped, OK;
  phpstan unchanged (sole pre-existing AdminClient return.type); phpcs
  src/tests standards and bare PSR12 on changed files 0 new findings; i18n
  untouched (catalogs + hardcoded checks pass).

### Fixed — `phlix run` refuses non-TTY stdin with a clean exit instead of freezing (review console__qa M-1) — 2026-10-29

- **What.** With stdin a pipe, a file, or `/dev/null`, `phlix run` never
  exited: the SugarCraft `Program` painted roughly 14KB of terminal escape
  sequences into the pipe while the input reader spun forever against a dead
  stream, and the process ended only when something external killed it
  (`timeout 10` → exit 124). The help text and README had always promised
  "needs a TTY" — but neither `bin/phlix` nor the vendored `Program` guarded
  it (vendor defaults `input = STDIN` unconditionally; its `openTty` option
  ships off).
- **Cure.** A guard at the boundary in `bin/phlix` — the only
  `new Program(...)->run()` launch site; the repo carries no composer-patches
  idiom, so the app layer holds the check instead of a vendor edit. When
  `stream_isatty(STDIN)` is false, the entrypoint prints a two-line usage
  error to STDERR mirroring the existing unknown-command/bad-watch-flag idiom
  and exits 2 — the code already reserved for that class of problem. The
  check sits after the `run --selftest` branch (the headless check stays
  eligible by design) and before container construction, so the refusal has
  zero config side effects. No fake headless run was shipped.
- **Proof.** `tests/BinPhlixTest.php` +3 tests / +11 assertions driving the
  real binary through `proc_open`: bare `run` on non-TTY stdin under a 10s
  deadline (SIGKILL past it) — red-before is an honest freeze catch (the
  deadline fires; pre-fix probe exited 124), green-after is exit 2, zero
  stdout bytes, and the "needs a TTY" refusal (the freeze leaked 14KB of
  escapes to stdout); `run --selftest` stays headless under the same
  non-TTY stdin with a quarantine HOME that stays empty; and a pin that the
  help-text promise matches the refusal wording. CI runners are non-TTY;
  the suite never spawned a bare `run` before, so the freeze was CI-invisible
  — the new test exercises that exact path and can only ever fail at CI,
  never hang it. Full suite 2996→2999 tests / 13756→13767 assertions
  (+3/+11 exact, measured in-lane at the clean tip and at head; 13
  pre-existing deprecations and 9 skips unchanged); phpstan tests corpus
  `[OK]`, prod count unchanged (the sole pre-existing
  `AdminClient::alternatePosters()` error, byte-ident to the CI red at
  `48385e7`); phpcs `phpcs-tests.xml` and strict `PSR12` on the changed test
  file 0 errors 0 warnings (the five long-line warnings from the first
  draft were wrapped); `bin/phlix` untouched pre-existing long lines, all
  guard lines ≤120; i18n catalogs untouched — the plain-ASCII STDERR error
  follows `bin/phlix`'s existing untranslated usage-error precedent and lies
  outside the pinned `check-i18n-hardcoded.php` file list.

### Fixed — SyncPlay WebSocket ingest sanitized at the parse boundary; vacuous C1 decode test rebuilt (fix campaign C22 r2) — 2026-10-29

- **What.** The r1 review (console__tuispec) found the C22 sanitize law
  stopped at the HTTP/DTO/relay boundaries and missed the SyncPlay WebSocket
  ingest. `SyncPlayService::handleError()` forwarded raw server
  `syncplay_error` frame text (and the deprecated
  `{type:'error', data:{message}}` envelope) to `onError`, and
  `SyncPlayErrors::localize()`'s unknown-code fallback passes that text
  through verbatim into PlayerScreen's error toast — a server-emitted (or
  hostile-room-name-echoed) ESC/CSI/OSC payload executes on the operator's
  terminal, since `Width::truncateAnsi` forwards control sequences with zero
  width. `handleInfo()` additionally built its member DTO through the raw
  `SyncPlayUser` constructor, bypassing the `Coerce` boundary every other
  member construction uses. And one of r1's twelve tests,
  `testDecodeSanitisesEightBitC1ErrorText`, was vacuous: its raw-`0x9b`
  payload made `json_encode` fail, the response body arrived empty, and the
  test passed on the generic fallback branch even with the ApiClient
  sanitizer reverted.
- **Cure.** Neutralize once where server WS text enters trusted state:
  `handleError()` runs the message through
  `Sanitize::untrustedForDisplay()` at the parse boundary — the placement
  mirrors `ApiClient::decode()`'s error-envelope extraction and
  `Coerce::str()`'s DTO construction (quoted in the docblock), so
  `SyncPlayErrors::localize` and every toast consumer render trusted text by
  construction. `handleInfo()` maps `member_id`/`member_name` onto
  `SyncPlayUser::fromArray()`'s canonical keys, making WS-built and
  HTTP-built member DTOs identically sanitized.
- **Proof.** `ServerTextControlInjectionTest` +3 tests / +18 assertions:
  hostile messages driven through the real `handleMessage` path for both the
  `syncplay_error` and legacy envelopes — including the verbatim-passthrough
  `localize` sink — plus a WS-vs-HTTP DTO sanitization-parity pin; red
  before the rework (3 of 3), green after. The C1 decode test is rebuilt on
  the well-formed UTF-8 spelling (`\xC2\x9B`) behind a `JSON_THROW_ON_ERROR`
  harness with a payload-survival assert; mutation-checked: reverting the
  ApiClient sanitizer reddens it (the vacuous version passed). Boundary
  probes: reverting the `handleError` sanitize reddens exactly its 2 tests;
  restoring the direct-ctor bypass reddens exactly the parity test. Full
  suite 2993→2996 tests / 13738→13756 assertions (+3 tests / +18 assertions
  exact over the clean `a96ae71` baseline — the figures first printed here,
  2991→2994 / 13717, were measured against a pre-C24/C25 sibling baseline
  and restated to the re-verified tip truth); phpstan error count
  unchanged (1 pre-existing in `AdminClient::alternatePosters()`), phpstan
  tests corpus `[OK]`, phpcs PSR12 on the changed files 0 errors (the one
  remaining warning is a pre-existing untouched line shifted by the import),
  i18n catalog/hardcoded checks green, `resources/lang` untouched. r1's
  entry absolute counts restated to the landed baselines.

### Fixed — detail loading frame shows the translated hint, not the raw catalog key (fix campaign C24) — 2026-10-29

- **What.** While a detail page loaded, the status bar rendered the literal
  string `detail.loading_hint` instead of the translated hint (`Esc  back`
  and its six mirrors). The loading branch of `DetailScreen::view()` passed
  `self::LOADING_HINT_KEY` straight to `Chrome::frame()`, which renders its
  hint argument verbatim — while the adjacent error and loaded branches
  correctly translate their hint keys through `Lang::t()`. The key itself
  was present and correct in all seven locale catalogs, so the parity
  checker could never see this; only the call site was wrong.
- **Cure.** `Lang::t(self::LOADING_HINT_KEY)` at the loading frame
  (`DetailScreen.php:392`), matching the protocol of both sibling frames.
  Census of every other `Chrome::frame()` hint site in the repo: all pass
  either `Lang::t(...)` results or literal display strings — no sibling of
  this raw-key mechanism remains.
- **Guard.** `tests/Screen/DetailScreenTest.php` gains two tests: the
  not-yet-loaded `view()` must contain the English hint text and must NOT
  contain the raw `detail.loading_hint` key (red pre-fix, verified against
  the rendered frame dump), and the key must exist in every locale catalog
  as a non-empty, non-key-shaped string (presence pin complementing
  `LocaleCatalogsTest`'s parity law). Suite 2988 → 2990 tests / 13694 →
  13733 assertions, zero failures.

### Changed — token-file name in the docs matches the file the code writes (fix campaign C25) — 2026-10-29

- **What.** Three doc sites named the auth token file `tokens.json` (plural)
  while `TokenStore::default()` persists `token.json` (singular): the
  config-directory table and the expired-session troubleshooting step in
  `docs/clients/console.md`, and the `TokenStore` section of
  `docs/dev/client-console.md`. The critical one was the troubleshooting
  step — a user with a dead session followed it, deleted a file that does
  not exist, and the re-auth silently did nothing.
- **Cure.** Docs follow code: all three sites now say `token.json`, the
  config table notes the file is keyed by server id, and the dev doc mirrors
  the actual legacy-format migration behavior (flat bundles are migrated
  under the `legacy` server id on load).
- **Guard.** `tests/Docs/TokenFileNameDocsTest.php` derives the real
  filename from `TokenStore::default()` under an isolated `XDG_CONFIG_HOME`
  (pure path building; the real config is never touched) and pins every doc
  that names the token file to it — wrong spelling red, doc moved red, and a
  future code rename red with a message directing docs+pin to update
  together. Mutation-proven: re-introducing the plural reddens exactly one
  test.

### Fixed — server-sourced text is sanitized for terminal injection at the parse boundary (fix campaign C22) — 2026-10-29

- **What.** ESC/CSI/OSC/DEL/C1 control sequences arriving inside
  server-/hub-controlled strings (media titles, SyncPlay room names,
  `success:false` error text, hub-relay `play_media` frame titles) reached the
  render surface and the `bin/phlix watch` stdout unsanitized. The framework
  documents the outcome (`SugarCraft\Core\Util\Sanitize`): a raw ESC desyncs
  the frame-diff renderer's line model, `\x1b[2J` erases regions mid-diff, OSC
  `\x1b]0;…\x07` re-titles the operator's window, and `Width::truncateAnsi`
  passes CSI sequences through untouched.
- **Cure.** Sanitize where server text is PARSED, never as a global output
  filter (the app's own styling still emits its intentional escapes):
  `Coerce::str()`/`Coerce::nstr()` — the choke point behind every DTO string
  field — now run `Sanitize::untrustedForDisplay()` (strips 7-bit and 8-bit
  escape sequences, raw + UTF-8-encoded C1, DEL, stray C0; folds CR to LF;
  values that neutralise to empty become absent), which makes the
  `Chrome::frame` header, `SyncPlayOverlay`, `NowPlayingBar`, and every toast
  fed by DTO text inert by construction. The same policy guards the
  `ApiError`/`AuthError` message extraction in `ApiClient::decode()`, the
  register-pending message, `AdminClient::reThrowFriendly()`, and all four
  string fields of `PendingPlayMediaCommand` at
  `HubRelayConsumer::parsePendingCommandFrame()` — the boundary that feeds both
  the TUI and `bin/phlix watch`'s raw `fwrite(STDOUT, …)`.
- **Proof.** `tests/Api/ServerTextControlInjectionTest` (12 tests, 36
  assertions): one hostile payload covering SGR, OSC, `CSI 2J`, BEL, DEL, NUL
  and both C1 spellings fed through Coerce (incl. `stringList`),
  `MediaItem`→`Chrome::frame`, `SyncPlayGroup`→`SyncPlayOverlay`, the decode
  error envelope, `reThrowFriendly`, and a relay frame — each boundary asserted
  terminal-inert with the visible payload preserved, plus a byte-identical
  no-op pin for legitimate multibyte/emoji text. Red before the fix (10 of 12
  failed), green after; full suite 2976→2988 tests (+12 exact), phpstan error
  count unchanged (1 pre-existing in `AdminClient::alternatePosters()`),
  phpcs src/tests/PSR12 all exit 0, i18n checks green. Historical entries
  above left verbatim.

### Changed — install docs re-anchored to the download paths that actually work (fix campaign C18) — 2026-10-29

- **What.** `README.md` and `docs/clients/console.md` advertised the PHAR
  install via `releases/latest/download/phlix.phar` and a `SHA256SUMS.txt`
  asset — both 404 as written: the only published release is the rolling
  **prerelease** tagged `latest` (GitHub's `/releases/latest` shortlink skips
  prereleases), and the build uploads the checksum asset as plain `SHA256SUMS`
  (`build.yml`). No stable `v*.*.*` release has ever been cut, so the primary
  end-user install path failed with an opaque `curl: (22) 404` for every
  self-hoster following the docs.
- **Cure.** Docs-truth only, no release/pipeline changes (cutting a versioned
  release stays an owner decision): both install sections now name the
  **verified working** tag-path URLs
  (`releases/download/latest/phlix.phar` + `…/SHA256SUMS`), state honestly that
  the artifact is a prerelease rolling `master` build and that a stable release
  does not exist yet, and replace the hand-compare checksum step with a real
  `sha256sum -c SHA256SUMS` flow. The dev path gains explicit verified steps
  (`git clone` over HTTPS — the SSH URL required keys — `composer install`,
  `bin/phlix run`); the build-from-source section drops the bogus
  `composer require --dev humbug/box` step (box is already a declared dev
  dependency and `scripts/build-phar.sh` auto-detects `vendor/bin/box`) and
  notes the `phar.readonly=0` requirement. The README version badge moves from
  `v/tag?sort=semver` (which resolved the non-semver `latest` tag) to
  `v/release?include_prereleases` linking the releases page.
- **Proof.** Every published command was probed live from scratch: tag-path
  downloads returned 200, `sha256sum -c SHA256SUMS` verified `phlix.phar: OK`,
  `php phlix.phar --version` and the in-tree `php bin/phlix --version` both
  print `phlix 1.0.0`, `bin/phlix bogus` exits 2, and `git ls-remote` resolves
  the HTTPS clone URL at master. Historical entries above left verbatim.

### Fixed — PSR-4 misplaced tree fatals two screens (fix campaign C10) — 2026-10-29

- **What.** `src/Phlix/Console/SugarCraft/Screen/{Breadcrumbed,Themed}.php` declared
  namespace `Phlix\Console\SugarCraft\Screen` while composer.json maps
  `"Phlix\\Console\\"` to `src/` — under that mapping the autoloader looks at
  `src/SugarCraft/Screen/`, so in a plain `composer install` checkout opening
  "Shared with me" or "Invite links" threw the unrecoverable
  `Error: Interface "Phlix\Console\SugarCraft\Screen\Breadcrumbed" not found` at
  class-link time (commit 4f24749 had moved the files the wrong way; phpstan
  scans src/ by path and the box PHAR embeds a forgiving classmap, so no gate
  saw it). Both files are back at their PSR-4-correct paths; composer.json — the
  authority — and the declared namespaces are unchanged, consumers untouched.
- **Cure.** `tests/Unit/AutoloadMapTest.php`: a static path↔namespace↔primary-symbol
  guard over the whole src/ tree plus link-time resolution probes for every
  `src/Screen/` class and the two affected screens — path/namespace drift can
  never ship silently again. Red on the old tree (2 errors + 2 failures), green
  after the move; suite 2969 → 2973 tests, 13646 → 13652 assertions, 0 errors,
  PSR-12 and phpstan (src + tests) clean on all changed files.

### Changed — SugarCraft dependency rename (campaign Phase 11.3) — 2026-10-17

- **What.** Every `sugarcraft/*` requirement moved to its renamed package:
  `candy-core`→`sugar-core`, `candy-focus`→`sugar-focus`, `candy-forms`→`sugar-forms`,
  `candy-fuzzy`→`sugar-fuzzy`, `candy-hermit`→`sugar-quickpick`, `candy-mosaic`→`sugar-image`,
  `candy-palette`→`sugar-colorprofile`, `candy-shine`→`sugar-markdown`,
  `candy-sprinkles`→`sugar-style`, `candy-testing`→`sugar-testing` (dev),
  `sugar-boxer`→`sugar-panels`, `sugar-crumbs`→`sugar-navstack`, `sugar-reel`→`sugar-video`,
  `sugar-veil`→`sugar-overlay`. Namespaces follow (`SugarCraft\Reel`→`\Video`,
  `\Mosaic`→`\Image`, `\Sprinkles`→`\Style`, `\Veil`→`\Overlay`, `\Boxer`→`\Panels`,
  `\Palette`→`\ColorProfile`, `\Hermit`→`\QuickPick`, `\Shine`→`\Markdown`,
  `\Crumbs`→`\NavStack`, `\Core` unchanged); require statements, `use` imports,
  doc-comments, the CI libsixel comment and the `SugarCraft\Reel\Tests` autoload map
  flipped accordingly. The phlix-owned `Phlix\Console\SugarCraft\Screen` traits are
  untouched — they were never a library namespace.
- **API follow-through.** The renamed upstream packages also drifted since the lock era:
  `Hermit` is now the `QuickPick` class, `RendererFactory`/`DecoderFactory` expose
  `new()` (no `create()`), and `tests/Reel/` became `tests/Video/` (namespace, phpstan
  exclude path). The vendor `stopAll` watchdog pin in `WorkermanEventBridgeTest` is now
  version-tolerant (asserts the crash stack names `Workerman\Worker::stopAll` instead of
  the 5.2.2-only `feof()` message) — workerman 5.2.3's crash site differs.
- **Deferred to campaign Phase 12 (known red window).** `composer.lock` still pins the
  OLD package names: a `composer update` cannot resolve the new names until the
  renamed packages' packagist `dev-master` syncs land (the 406-lag family), so the
  lockfile and the committed `build/phlix.phar` are regenerated at the P12 batch
  verification, together with a post-rename CI green run. Until then CI `composer
  install` resolves old code and the renamed namespaces are absent — expected, not a
  regression. (**Superseded — closed out the same day it was written:** `5ba0c6b`
  regenerated the lock from the renamed packagist slugs and rebuilt the phar
  ("27 old-name entries to 26 new-name entries; zero candy-/honey- names
  remain"); the premise never held past that commit. Text kept verbatim as
  history per the house forward-only precedent — see the 2026-10-29
  correction entry at the top of [Unreleased].)

### Fixed — settings saves send canonical lowercase theme ids to the server — 2026-10-14

- **The defect.** phlix-server commit `5072cb18` made `PUT
  /api/v1/users/me/settings` strict about `theme`: the value must be one of
  the canonical lowercase ids `nocturne` / `daylight` / `midnight` (or an
  enabled plugin-theme slug) or the request is rejected with a `400` before
  anything is written. The console had always PUT the *display* names from
  `Ui\Theme` — `Nocturne`, `Daylight`, `Midnight` — so every settings save
  from this client began failing with the "saved locally, server sync
  failed" toast. Per estate law the wire contract (lowercase ids) is the
  authority and the outdated client is the side that moves; no server-side
  normalization was added.
- **The fix.** `Theme` now carries a second, wire-facing identity: the
  constructor takes `(name, id)` and each factory passes its canonical id
  (`nocturne`, `daylight`, `midnight`) while `name` stays the display label
  for the UI. `App::saveSettings()` resolves the picker's display selection
  through `Theme::byName()` immediately and persists/PUTs `$theme->id`, so
  the local config and the wire payload agree on the lowercase id.
  `byName()` — the single parse point for any incoming theme value — now
  accepts both ids and display names case-insensitively and keeps its
  fail-soft fallback to `nocturne` for unknown, legacy (`phlix-dark`-era
  fossil) or absent server values. `SettingsScreen::create()` seeds the
  picker through the same parse, so a config holding a wire id renders the
  right human option.
- **Read path.** `Config::withServerSettings()` already preferred the server
  theme string when non-empty; with `byName()` id-tolerant, a GET returning
  `midnight` (new truth), `Midnight` (stale local), `phlix-dark` (fossil row)
  or nothing (key absent) all resolve sanely.
- **Known local-only field (unchanged behavior, now documented).** The same
  PUT carries `slideshow_interval`, which is *not* in the server's
  `allowedFields` for that endpoint — it is accepted-then-dropped and never
  echoed back, so the console's slideshow value remains local-only. The
  server dropping it was pre-existing theater; the `Config` docblock now
  states this honestly instead of implying persistence.
- **Tests.** New wire-law pins: `ThemeTest` pins `Theme::all()` ids to
  exactly `['nocturne','daylight','midnight']` and that each id is the
  lowercase of its display name; `AppTest` drives the real save path for all
  three themes and asserts the PUT body's `theme` is byte-exactly the
  lowercase id; `SettingsScreenTest` pins picker-seed normalization for
  wire ids, legacy display names, and fossils. Suite: 2962→**2969 tests**,
  13602→**13646 assertions**, 0 failures; phpstan (src + tests), phpcs
  (src + tests), and the i18n catalog gates all green.

### Fixed — `phpcs-tests.xml` exit-code prose aligned to the pinned phpcs 4.0.4 bitmask — 2026-10-02

- Prose-currency follow-up to the gate repair below, found by the 2026-10-02
  estate intelligence pass. The ruleset `<description>` and its `<!-- -->`
  comment framed exit codes in generic nonzero/zero terms (pre-4.x register),
  unlike the already-corrected `phpcs.xml` and `ci.yml`. Not a behavioral fix —
  the wording was not false for 4.0.4, just unpinned — so both passages now
  state the pinned 4.0.4 bitmask (`Util/ExitCode.php`: 1 fixable / 2 non-fixable
  / 3 both) and explicitly retire the 3.x-era "errors exit 2, warnings exit 1"
  reading. Verification: `phpcs --standard=phpcs-tests.xml -e` loads unchanged
  (60 sniffs); tests gate re-measured **0 errors / 460 warnings, exit 0**,
  identical to the pre-edit run; the `ci.yml` tests step command is untouched.

### Fixed — the phpcs CI gates were structurally dead; PSR-12 backlog burned down — 2026-10-02

- **The defect.** Both `ci.yml` phpcs steps had the shape
  `output=$(./vendor/bin/phpcs ...) || true` followed by a grep for
  `A TOTAL OF [0-9]+ ERROR`. Two independent killers: `|| true` swallowed
  the exit code, and the grepped line exists ONLY in phpcs's `summary`
  report — the default `full` report the steps actually ran prints
  `FOUND n ERRORS AFFECTING m LINES` — so the grep could never fire and the
  steps stayed green no matter what phpcs found. Same defect class as
  phlix-server S146; the 2026-10-02 estate audit proved it with a planted
  violation.
- **The hidden backlog, measured at 7a1763c** (phpcs 4.0.4, the PSR-12
  standard the steps named): `src/` **522 errors / 239 warnings** across
  517+ files, `tests/` **25 errors / 460 warnings**. Dominated by one
  systematic class: 524× `PSR12.Files.FileHeader.IncorrectOrder` — every
  file's `@copyright/@license` docblock sat *below* `declare(strict_types=1);`
  instead of directly after the opening tag (PSR-12 §4.1).
- **The burn (fa48fe5 + 3c9a745).** Scripted docblock-above-declare swaps in
  524 files — each verified line-multiset-identical to its parent, comments
  moved, nothing rewritten; phpcbf for the mechanical fixes (2 end-file
  newlines, 1 call-signature space, 12 inline empty closures in
  WorkermanEventBridgeTest); six secondary top-level classes split into
  PSR-4 files with no consumer import changes (same namespace):
  `PosterLoadResult`, `AcceleratorInfo`, and the four `Parental*Msg`; and the
  three underscore-prefixed private properties in `SyncPlayService` renamed
  camelCase, with the Reflection lookup string in `SyncPlayServiceTest` that
  pinned the old name.
- **After:** `src/` **0 errors / 236 warnings**, `tests/` **0 errors /
  460 warnings** — every residual warning is `Generic.Files.LineLength`
  (single-line UI hint constants whose bytes are the rendered text, long
  fluent chains, `@param` docblocks): a house-style tradeoff, resolved by
  policy, not silence.
- **The live gates (5740acd).** Steps now invoke phpcs and let the nonzero
  exit code gate — no `|| true`, no prose grep. New `phpcs-tests.xml` mirrors
  phlix-server's S128 doctrine (measure → classify → justify; warnings stay
  printed via `ignore_warnings_on_exit`, which is exit-code policy, not `-n`
  suppression): exactly one exclusion, `PSR1.Classes.ClassDeclaration.MultipleClasses`,
  for the two recording doubles in `AppTest.php` kept beside their consumer.
  `phpcs.xml` (previously dead config no CI step ever invoked) is now the src
  gate: zero sniff exclusions, documented warning policy. Exit-code semantics
  were read from the vendored `Util/ExitCode.php` — 4.0.4 uses a bitmask
  (1 fixable, 2 non-fixable, 3 both) — not trusted from 3.x-era prose.
  Falsifiability proven both directions: a planted violation reds each step;
  removing it greens them.
- **Behavior truth.** `phpunit` 2962 tests unchanged (the 9 PosterLoaderTest
  "settle" errors are host-only timing flakes, present identically pre- and
  post-, passing in isolation and in CI); `phpstan` src+tests corpora both
  OK; both i18n guards exit 0; `php -l` clean on all 530 touched files.

### Fixed — relay dial installs the per-connection errorHandler (22faf00 idiom mirrored) — 2026-10-02

- **Bridge-review advisory (ledger P3).** `HubRelayConsumer::connect()` dialed
  the relay socket without a per-connection `errorHandler`, so a throwing
  user callback on that socket funneled through `ConnectionInterface::error()`
  → `Worker::stopAll(250)` — whose child branch logs the original through
  `safeEcho`, dies on `feof(null)` (Worker.php:2427) eating the original, and
  lets the secondary TypeError reach the pump watchdog (c28395e): the bridge
  drains and the relay lane goes down for one bad handler. The syncplay socket
  got its attach at 22faf00; the relay socket never did.
- **The fix.** `connect()` now sets `$socket->errorHandler` to a logging
  closure at the dial site — same shape and register as SyncPlayService's:
  the connection stays alive, handler bugs log instead of funneling. Placed
  per-consumer rather than in `WebSocketDialer`: the dialer is scoped to
  URL→socket construction translation, and every consumer test injects a
  fake connection factory that bypasses the dialer — a dialer-level attach
  could not be pinned by the tests that protect the behavior.
- **The pin.** `HubRelayConsumerTest::testDialInstallsLoggingErrorHandlerOnTheConnection`
  mirrors the syncplay-path test; mutation (attach removed) reds exactly it.

### Fixed — pump watchdog: interactive bridge gains watch-path error-handler parity — 2026-10-02

- **Review follow-up (P2 close, second-pass addendum of the bridge review).**
  `runWatch` arms its `Select` loop with an error handler that "logs and stops
  cleanly instead of escaping run() with a raw trace" (bin/phlix:479-484);
  `WorkermanEventBridge::installOnce()` armed none, so a throwing
  pump-dispatched callback only reached `safeCall`'s bare `error_log()`
  fallback and the pump kept ticking. On the vendor funnel
  `ConnectionInterface::error()` (no per-connection `errorHandler`) →
  `Worker::stopAll(250, $e)` the child branch first `log()`s the original
  through `safeEcho`, which dies on `feof(self::$outputStream)`
  (Worker.php:2427 — `runAll()` never ran interactively, the stream is null):
  the original exception is swallowed, `stopAll` aborts before arming its
  exit watchdog, and the TUI continues pumping in `STATUS_SHUTDOWN`.
- **The watchdog.** `installOnce()` now arms
  `setErrorHandler(self::pumpWatchdog($bridge))`: it `error_log`s the
  throwable in full (class, message, file:line, stack — the diagnostics the
  zombie eats; into `error_log`'s configured sink, never the TUI canvas),
  then calls the existing non-throwing `stop()` — the bridge's
  cancel-everything path — so timers/streams/signals drain and late work is
  refused loudly. **No `exit()`:** interactive code never ends the process
  from a loop callback — the SugarCraft Program owns shutdown; the watch
  path likewise stops its loop rather than killing the process. A bare
  bridge (unit tests, manual construction) keeps the log-only fallback,
  now pinned as-is.
- **P3 was already closed at tip; verified, not re-done.** The addendum's
  doc-correction follow-up — the `deleteAllTimer()` "diverges from Select"
  claim — had landed the same evening in the `stop()`-never-throws rework:
  docblock corrected to "FAITHFUL to Select", the 2026-10-01 entry carries
  the forward-only dated correction above, and
  `testSelectDeleteAllTimerNeverStopsItsLoopPinningTheDocblockTruth` pins
  the vendor truth (Select.php:376-381 resets only the scheduler/eventTimer
  tables). Repo-wide grep: no residual divergence claim survives in
  src/tests/docs/bin.
- **Proof.** `WorkermanEventBridgeTest` grows 26 → 29: watchdog install via
  `installOnce` (original message/class/file:line in `error_log`, both
  timers drained, the periodic can never re-fire, late work refused);
  no-handler baseline pinned (logs, never drains, pump stays alive); and
  the reviewer's exact funnel reproduced against real vendor code —
  dispatched callback → `Worker::stopAll(250, $original)` with
  `Worker::$outputStream = null` — where the `feof(): Argument #1 ($stream)
  must be of type resource, null given` TypeError escapes `stopAll` into the
  watchdog, which logs it and drains the pump (the test's
  `popToErrorHandler` mirrors the handler `safeEcho` leaks when its
  pre-`feof` `set_error_handler` is skipped). The original's absence from
  that capture is asserted honestly — no loop-layer handler can resurrect
  what `stopAll` ate; the per-connection `errorHandler` (22faf00) prevents
  the funnel, the watchdog guarantees the drain. Mutation proof: deleting
  the `setErrorHandler` line from `installOnce` reddens both new watchdog
  tests with exactly the zombie's signature (fallback log, no marker, no
  drain). Full suite 2961/13599/9-skip (baseline 2958/13577/9 measured at
  22faf00 +3 tests/+22 assertions, 13 pre-existing deprecations unchanged),
  phpstan both corpora OK, phpcs PSR12 zero-new vs tip.

### Fixed — bridge `stop()` never throws: Workerman's stop-before-exit shutdown ordering — 2026-10-02

- **The zombie-TUI defect (P2, adversarial review of the 2026-10-01 bridge
  lane).** `WorkermanEventBridge::stop()` threw by design, mirroring `run()`.
  But `Worker::stopAll()`'s child branch arms a `Timer::repeat(0.01, …)`
  watchdog whose callback calls `static::$globalEvent?->stop()` **before**
  its `try { exit($code) }` (Worker.php:2087-2090, verified on the pinned
  v5.2.2). Every vendor callback-error funnel — `ConnectionInterface::error()`
  with no `errorHandler` set routes to `Worker::stopAll(250, $e)`
  (ConnectionInterface.php:174-186) — therefore passed through the throwing
  `stop()`: the throw was caught by the bridge's own `safeCall`, `exit()`
  became unreachable, the 0.01 s watchdog kept re-firing, and the process
  rotted as a `STATUS_SHUTDOWN` TUI flooding `error_log` at ~100 Hz.
  Pre-bridge, `Select::stop()` (Select.php:443-457) merely cancelled and
  returned, so the identical path exited cleanly.
- **New semantics (owner-sanctioned middle option).** `stop()` is now
  non-throwing, idempotent and self-cancelling: it cancels every
  bridge-owned timer, removes every read/write stream and signal from the
  React loop, clears its tables and sets a stopped flag — then **late work
  is refused loudly**: `delay()`/`repeat()`/`onReadable()`/`onWritable()`/
  `onSignal()` after `stop()` throw `LogicException` ("… after stop() …")
  instead of silently leaking onto a winding-down loop. `run()` keeps
  throwing (grep-proven no vendor or console path calls it).
  `deleteAllTimer()` and the `off*` family stay honest no-ops post-stop.
- **Per-connection errorHandler.** `SyncPlayService::connectWebSocket()`
  installs a logging `$conn->errorHandler` at dial so a throwing user
  callback logs (`error_log`, stdout is the TUI canvas) instead of funnelling
  to `Worker::stopAll(250)` — the same "one bad handler must not kill the
  pump" law the bridge's `safeCall` already enforces. `error()` only reads
  the property; no handshake/TLS path touches it (verified across
  v5.2.2 vendor sources).
- **Finding 2 (P3 doc truth).** The bridge docblock and the 2026-10-01
  entry below both claimed `deleteAllTimer()` diverges from `Select` by not
  stopping the loop. FALSE for v5.2.2: `Select::deleteAllTimer()`
  (Select.php:376-381) only resets the scheduler/eventTimer tables —
  stopping is `Select::stop()`'s job, which itself calls `deleteAllTimer()`.
  The bridge behavior was always faithful; only the prose was wrong.
- **Proof.** `WorkermanEventBridgeTest` grows 21 → 26: the old
  `stop()`-throws pin converted to the new no-throw semantics (it pinned
  the design being fixed); full-detach sweep (timers/streams/signals,
  zero loop involvement); idempotent double-stop detaches once; the actual
  vendor failure mode reproduced — `repeat(0.01)` callback calling
  `Worker::$globalEvent?->stop()` then reaching the exit marker, with
  self-cancel freezing the flood (mutation-proven red if `stop()` throws
  again: `Failed asserting that null is identical to 250`); late-work
  refusal across all five registration methods; and a vendor-parity pin
  proving `Select::deleteAllTimer()` never stops its own loop.
  `SyncPlayServiceTest` +1: dial installs the logging errorHandler and the
  installed handler writes to `error_log` rather than funnelling.

### Fixed — interactive SyncPlay WS is alive: Workerman→React event bridge + fail-loud stopguard — 2026-10-01

- **Prod-dead feature, root cause.** The interactive TUI (`bin/phlix run`)
  pumps a React loop; Workerman's `AsyncTcpConnection::connect()` resolves
  its loop from `Worker::getEventLoop()` → `Worker::$globalEvent`, which
  only the `watch` command installs (`new Select()`, bin/phlix:479). In
  interactive mode it is null → TypeError at connect → **every** room join
  silently failed regardless of port/URL, the rejection discarded with the
  join promise (`PlayerScreen::onSyncPlayJoined` dropped it; the
  reconnect-ladder timer callback called `connectWebSocket()` bare).
- **The bridge (owner ruling option-a).** New `Api\SyncPlay\WorkermanEventBridge`
  implements the pinned Workerman v5.2.2 `Events\EventInterface`
  (15 methods) by delegating every concern to an injected React
  `LoopInterface`: one int-id timer table mirroring `Select` (delay/repeat
  share a counter; fired one-shots self-forget), streams keyed by
  `(int)$stream`, signals via `addSignal`/`removeSignal` (wrapper stored so
  React's identity contract holds), and a `safeCall` mirror — one throwing
  handler must never kill the shared pump (fallback `error_log`, not
  `echo`: stdout is the TUI canvas). `run()` refuses (throws): the
  SugarCraft Program owns the loop. (This entry originally had `stop()`
  refusing too and `deleteAllTimer()` a "documented divergence from
  Select" — both superseded by the 2026-10-02 entry above: `stop()` must
  never throw per Worker.php:2087 shutdown ordering, and
  `deleteAllTimer()` is in fact **faithful** to Select, which likewise
  never stops its loop there — Select.php:376-381.)
- **Boot install.** `App::openPlayer()` — the sole interactive
  `SyncPlayService` construction site — calls
  `WorkermanEventBridge::installOnce(Loop::get())` before wiring the
  service: idempotent, never clobbers a pump that exists (watch path
  untouched), and on first install wires `Workerman\Timer::init($bridge)`
  so vendor-internal `Timer::add` (e.g. `AsyncTcpConnection::reconnect`)
  rides the React loop instead of falling through to the SIGALRM/throw
  path in a no-worker process.
- **Fail-loud stopguard.** `WebSocketDialer::dial()` (the shared choke
  point for BOTH consumers — SyncPlayService and HubRelayConsumer default
  factories) calls `WorkermanEventBridge::pumpOrThrow()` after the
  deterministic URL-argument check: `Worker::$globalEvent === null` now
  throws `RuntimeException` with the actionable law ("interactive boot
  installs it — this call site bypassed App boot") instead of dying as a
  swallowed vendor TypeError. Predicate is "a pump exists for this
  process" — a watch-path `Select` passes; unit fakes injected through the
  `connectionFactory` seam bypass dialing entirely.
- **Silence closed at both seams.** `onSyncPlayJoined` now returns a
  `Cmd::promise` mapping join rejection → `SyncPlayFailedMsg` (rides the
  Cmd channel, not the service-callback queue, which writes to the
  instance captured at init time while `update()` stacks clones);
  `onSyncPlayFailed` with the modal closed toasts instead of vanishing;
  the reconnect-ladder rung wraps the dial in try/catch → `onError
  ('websocket_connect_failed', …)` and climbs the next rung (technical,
  non-localized text per the `reconnect_exhausted` precedent).
- **Proof.** New `WorkermanEventBridgeTest` (21 tests: exact interval
  delegation, shared id space, arg forwarding, periodic repeat/cancel,
  oneshot self-forget, stream re-registration ordering, signal listener
  identity, safeCall routing on both timer+stream paths, run/stop refusal
  (stop's pin superseded same day — see the 2026-10-02 entry above),
  installOnce set/idempotent/non-clobber + Timer-facade wiring,
  pumpOrThrow accept/reject). New `tests/Api/RecordingEventLoop.php`
  double (sibling of `FakeClockLoop`, which stays stream-strict).
  `WebSocketDialerTest` +3 (stopguard throws loud, argument errors precede
  the pump guard, Select pump accepted) with setUp/tearDown install
  discipline. `SyncPlayServiceTest` +2 (default factory + null pump → loud
  join rejection; throwing ladder rung reports and climbs, never escapes).
  `PlayerScreenSyncPlayTest` +2 (rejection surfaces via the Cmd promise
  end-to-end; failed-msg toasts without modal). `AppTest` +1 (player open
  installs the bridge exactly once). The forked
  `SyncPlayBearerCarrierHandshakeTest` child now completes the REAL WS
  handshake through the bridge over the React loop (was Select) —
  end-to-end pump proof; the TLS round-trip test stays on Select.
- **Contracts pin (v0.5.2-era consumer).** Vendored
  `server-route-manifest.json` re-vendored byte-for-byte from contracts
  tag `v0.5.3` (410→412 tuples, md5 `915796837d38a77733c169996d97640c`,
  server `758f9149`); gate pins rotated. `SyncPlayErrors` gains the 8th
  dotted row `syncplay.queue_limit_exceeded` (LIVE on server since
  `7baa398a`) with the catalog key added to all 7 locales
  (order-sensitive parity holds: 60 keys).

### Fixed — `wss://` dials no longer throw at construction (Workerman has no `Protocols\Wss`) — 2026-09-30

- **Prod-latent crash class, both WS consumers.** The pinned Workerman
  v5.2.2 `AsyncTcpConnection` maps a URL scheme to EITHER a built-in
  transport (`BUILD_IN_TRANSPORTS` = tcp/udp/unix/ssl/sslv2/sslv3/tls,
  AsyncTcpConnection.php:58-68) OR a `\Workerman\Protocols\{Scheme}`
  framing class (:212-224). `Protocols\Ws` exists, `Protocols\Wss` does
  NOT — so every `https:`-based dial (`SyncPlayService::buildWebSocketUrl()`
  and `HubRelayConsumer::buildRelayUrl()` both emit `wss://` for https
  bases) died with `RuntimeException("class \Protocols\Wss not exist")`
  at construction, before a socket existed. Only `ws://` (http bases)
  worked; the syncplay path had shipped unreviewed for this class.
- **Fix at the shared construction seam.** New `Api\SyncPlay\WebSocketDialer`
  implements the vendor's sanctioned two-layer TLS form — keep the `ws`
  scheme so `Protocols\Ws` framing is chosen, then set the PUBLIC
  `$transport = 'ssl'` (:87) before `connect()`; `connect()` dials a plain
  `tcp://` async socket with the stream context applied (:289-292) and
  `checkConnection()` upgrades it via `doSslHandshake()` /
  `stream_socket_enable_crypto()` when `transport === 'ssl'` (:476-478 →
  TcpConnection.php:924). SNI (`SNI_enabled`) and CA-verified
  `peer_name` are pinned to the URL host by default; loosening trust is
  only possible through the explicit `$sslOptions` parameter (harness use).
  `SyncPlayService`'s default connection factory and a new
  `HubRelayConsumer` construction seam (mirrors the S414 SyncPlayService
  seam) both route through it. Canonical `wss://` URL notation is
  unchanged at both builders (spec-facing tests keep pinning it).
- **Proof.** New `WebSocketDialerTest` (12 tests: raw vendor `wss://`
  construction throws — the regression pin; dialer returns an armed
  connection with `ssl` transport, `Protocols\Ws` framing, host/port/URI
  and SNI context intact; both consumers' default factories route through
  the dialer; non-ws schemes fail fast). New
  `SyncPlayTlsDialRoundTripTest` forks a real self-signed TLS WebSocket
  responder (b620e4e1/04a1590 harness idiom) and drives the PRODUCTION
  `createRoom()` path over `wss://`: real TLS handshake, HTTP upgrade read
  inside the encrypted layer (bearer offer present, no `token=`, clean
  room path), 101, buffered join replayed masked through TLS, and
  post-101 `group_state` delivered to the production handler. Mutation
  proof: swapping the dialer back to `new AsyncTcpConnection($url)` in the
  harness turns the test red at the dial (child dies at construction).
- **Gates:** PHPUnit 2923 tests green (13 new), phpstan level 9 (src) and
  tests corpus clean, phpcs baseline-parity (533 errors / 696 warnings —
  zero new), i18n hardcoded + catalogs checks pass.

### Changed — SyncPlay handshake carrier flipped to `Sec-WebSocket-Protocol: bearer, <jwt>` — 2026-09-30

- **The JWT left the URL.** `buildWebSocketUrl()` no longer appends the
  retired `?token=` query carrier (phlix-server 424c14d0,
  `docs/dev/WEBSOCKET_AUTH_CARRIERS.md`); the room path, host derivation and
  dedicated `:8097` worker law are unchanged. `connectWebSocket()` now sets
  the vendor-native `websocketClientProtocol` property on the
  `AsyncTcpConnection` **before** `connect()`, so the vendored client
  handshake builder (`Protocols\Ws::sendHandshake()`, Workerman v5.2.2
  Ws.php:372/:379) emits `Sec-WebSocket-Protocol: bearer, <jwt>`.
- **No transitional fallback needed — echo-strictness verdict: LENIENT.**
  The pinned vendor's 101 handler (`Ws::dealHandshake()`, Ws.php:398-417)
  validates only `Sec-WebSocket-Accept` and never inspects the echoed
  protocol, so the server's subset echo of `bearer` (without the credential)
  is accepted. Mutation-proven: forcing the vendor client to strict-match the
  full offer turns the new harness red at exactly the buffered-join read.
- **Empty-token posture:** no token ⇒ no offer header and no query — the
  server rejects such a handshake pre-101 exactly as it rejected the legacy
  empty `?token=`; there is no silent-anonymous path.
- **Proof:** new `SyncPlayBearerCarrierHandshakeTest` (forked loopback
  listener, phlix-server `NatPmpClientTest` idiom b620e4e1) asserts on wire
  bytes: offer header present, `token=` absent from the whole handshake,
  clean `/syncplay/{room}` request target, and the pre-101-buffered join
  frame flushed by the vendor ONLY after the subset-echo 101 — then drives a
  post-handshake `group_state` through the production message path in the
  child. Wire-shape/gate pins updated honestly (new dial literal, carrier
  pins, no-token pin); `docs/clients/console.md` ws_port row updated.

### Fixed — Workerman callback arity (websocket_error was a guaranteed TypeError) — 2026-09-29

- **`SyncPlayService`'s socket handlers now match Workerman's real invocation
  shapes.** The vendor emits `onError` as `($connection, $code, $message)`
  (`AsyncTcpConnection.php:336`, plus the `SEND_FAIL` paths in
  `TcpConnection.php:513/:1130`) and `onMessage` as `($connection, $data)`
  (`TcpConnection.php:715-831`). The service had registered `onError` typed
  `function (\Throwable $e)` and `onMessage` typed `function (string $_, …)`
  — every genuine connection error was therefore a `TypeError` thrown inside
  the vendor's own try/catch, routed to `ConnectionInterface::error()` and
  `Worker::stopAll(250)`: the service-level `websocket_error` event never
  reached `PlayerScreen`, the initial-dial join promise never rejected, and
  inbound frames would have died the same way. `onError` now accepts the
  vendor triple (house convention per `HubRelayConsumer`), normalizes the
  `(int code, mixed message)` pair into one detail line via
  `describeConnectionError()`, and still surfaces `websocket_error`, rejects
  the pending dial promise, and enters the capped ladder. `onMessage` takes
  the connection object as its first parameter. `onConnect`/`onClose` were
  verified safe (the vendor sends one argument; zero-parameter closures
  legally ignore it), and the stale-socket identity guards are unchanged.
- **Test-freeze retired.** The 2d3557a ladder pins invoked the handlers with
  the WRONG (Throwable/string) shapes and stayed green while production threw;
  they now fire with the vendor arity, plus three new pins: a
  `ReflectionMethod::emitError` drive of the vendor's real error funnel
  (proving both the surfaced event and the once-dead initial-dial rejection),
  a vendor-shaped `onMessage` dispatch, and a closure-signature assertion so
  a wrong-type first parameter cannot silently recur.

### Fixed — independent audit (syncplay WS endpoint law, capped ladder, genre chips) — 2026-09-29

- **C1 — SyncPlay WS dial moved to the dedicated worker.** `buildWebSocketUrl()`
  used to re-use the HTTP API base verbatim (`https://host:8096/api/v1/syncplay/…`),
  a socket the server never opens: the SyncPlay WebSocket lives on the plaintext
  `:8097` worker (server `config/server.php` → `websocket.port`). The console now
  dials `ws(s)://{host}:{ws_port}/syncplay/{room}?token=…` — scheme/host derived
  from the configured base, port defaulting to `SyncPlayService::DEFAULT_WS_PORT`
  (8097), per-server override via the new `ws_port` key on `config.json` server
  entries (`ServerEntry::$wsPort`, parsed at the Config boundary, documented in
  `docs/clients/console.md`). The `?token=` query carrier is current server
  handshake law; the bearer sub-protocol (tracked estate debt) is deliberately
  NOT adopted.
- **C6 — the reconnect ladder is now capped exponential and actually wired.**
  The old fixed-3s one-shot silently stalled (retry close never re-armed because
  `reconnecting` stayed true) and never ran at all in production (the service was
  constructed without a loop). `App::openPlayer()` now passes the global react
  loop, and `attemptReconnect()` mirrors the `HubRelayConsumer` budget idiom:
  1s×2^n, at most `MAX_RECONNECT_ATTEMPTS` (5), terminal loud
  `reconnect_exhausted` onError instead of an infinite retry, budget reset per
  (re)join, stale-socket identity guards on close/error, and single-arm ping
  timer across reconnects.
- **C3 — genre facet chips are reachable.** `FilterBar` renders facet chips but
  had no control that could select one (`toggleGenre()` had zero call sites) —
  a dead affordance. GENRE joins the Tab cycle only while facets are present
  (`cycleSize()` 3↔4): ←/→ move the chip cursor, Space/Enter toggles the chip
  under it. New `filter.genre_label` key added to all seven locale catalogs in
  the same commit (key-set parity gate is order-sensitive).
- **Gate re-pins (legitimate moves, same commit):** `GateScanner::ws()` now
  recognises the dedicated-worker literal (path pin `/api/v1/syncplay/{P}` →
  `/syncplay/{P}`) and `SWEEP_TOKEN_COUNTS` drops the
  `src/Api/SyncPlay/SyncPlayService.php` entry — the file no longer contains a
  single `/api/v1` string token (its old one WAS the bug). Frames pin stays 6.
  `SyncPlayEnvelopeWireShapeTest` asserts the new URL shape.
- Gates: phpunit 2897/2897 (13 pre-existing deprecations, 9 pre-existing skips),
  phpstan OK, phpcs net −4 warnings vs the pristine same-tree control,
  `i18n:hardcoded` + `i18n:catalogs` pass, no new PHP files.

### Changed — W111 (cs47b): route-manifest CONTENT re-vendor (404→410 tuples) — 2026-09-17

- **cs#47 currency re-vendor (lane cs47b) — CONTENT regen, console is NOT pure this
  wave.** `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  the `@phlix/contracts` canonical master export (untagged regen #34), and
  `ServerRouteManifestGateTest.php` advances its header cite, `EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, the contracts-drift failure message and the three tuple
  counts (`total`/route-count/unique all RISEN 404→410 — six new quick-connect
  pairing + consent-gated telemetry routes) in the same commit. The client-side
  inventories are HELD: `SWEEP_TOKEN_COUNTS` (`src/Api/ApiClient.php` = 68),
  `PER_CLASS_ANCHORS` (67) and `TOTAL_COMPARED` (223) — no console request site
  moved this wave; none of the six new server tuples is issued client-side. The CS46
  ritual token constant is untouched; full suite 2776 tests / 11586 assertions with
  zero delta vs the pristine same-tree control.

### Changed — W96 (cs46c): route-manifest PROVENANCE re-vendor (404 tuples — route bytes unmoved) — 2026-09-15

- **cs#46 currency re-vendor (lane cs46c) — PROVENANCE-only, not a content regen.**
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from the
  `@phlix/contracts` canonical master export (untagged regen #33), and
  `ServerRouteManifestGateTest.php` advances its header cite, `EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, and the contracts-drift failure message to the current
  phlix-server master tip in the same commit. The server span since the previous
  pin is bundle-only: no route-registration file and nothing under the server's
  `include/` or `src/` moved, so the `[method, path]` tuples are byte-for-byte
  identical and the `total`/route-count/unique all HOLD at 404 — only the embedded
  provenance moves, which rotates the vendored blob while the described route
  surface is unchanged. The client-side inventories are HELD:
  `SWEEP_TOKEN_COUNTS` (`src/Api/ApiClient.php` = 68), `PER_CLASS_ANCHORS` (67),
  and `TOTAL_COMPARED` (223) — no client request site moved this wave. The two
  S240 `isServed` query-rail assertions (album / artist) survive untouched as
  preservation checks. `build/phlix.phar` is NOT rebuilt (cs#42/#43/#44/#45
  precedent — the gate tolerates the stale phar). This leg additionally plants the
  lane ritual token as a public class constant beside the pins (cs#46 ceremony;
  no behavior change), giving this repo a survival-token home for the merge gate.

### Changed — W85 (cs45): route-manifest PROVENANCE re-pin (404 tuples — route bytes unmoved) — 2026-09-13

- **cs#45 currency cascade (lane cs45) — PROVENANCE-only, not a content regen.**
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from the
  `@phlix/contracts` canonical master export (untagged regen #32), and
  `ServerRouteManifestGateTest.php` advances its header cite, `EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, and the contracts-drift failure message to the current
  phlix-server master tip in the same commit. The server span since the previous
  pin is bundle-only: no route-registration file and nothing under the server's
  `include/` or `src/` moved, so the `[method, path]` tuples are byte-for-byte
  identical and the `total`/route-count/unique all HOLD at 404. Only the embedded
  provenance moves, which rotates the vendored blob while the described route
  surface is unchanged. The client-side inventories are HELD:
  `SWEEP_TOKEN_COUNTS` (`src/Api/ApiClient.php` = 68), `PER_CLASS_ANCHORS` (67),
  and `TOTAL_COMPARED` (223) — no client request site moved this wave. The two
  S240 `isServed` query-rail assertions (album / artist) survive untouched as
  preservation checks. `build/phlix.phar` is NOT rebuilt (cs#42/#43/#44
  precedent — the gate tolerates the stale phar). No survival-token home in this
  repo — the wave token lives in its two verified code homes.

### Changed — W83 (cs44): route-manifest PROVENANCE re-pin (404 tuples — route bytes unmoved) — 2026-09-13

- **cs#44 currency cascade (lane cs44) — PROVENANCE-only, not a content regen.**
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from the
  `@phlix/contracts` canonical master export, and `ServerRouteManifestGateTest.php`
  advances its header cite, `EXPECTED_MD5`, `EXPECTED_SERVER_SHA`, and the
  contracts-drift failure message to the current phlix-server master tip in the
  same commit. The server span since the previous pin is bundle-only: no
  route-registration file and nothing under the server's `include/` or `src/`
  moved, so the `[method, path]` tuples are byte-for-byte identical and the
  `total`/route-count/unique all HOLD at 404. Only the embedded provenance moves,
  which rotates the vendored blob while the described route surface is unchanged.
  The client-side inventories are HELD: `SWEEP_TOKEN_COUNTS`
  (`src/Api/ApiClient.php` = 68), `PER_CLASS_ANCHORS` (67), and `TOTAL_COMPARED`
  (223) — no client request site moved this wave. The two S240 `isServed` query-rail
  assertions (album / artist) survive untouched as preservation checks. `build/phlix.phar`
  is NOT rebuilt (cs#42/#43 precedent — the gate tolerates the stale phar). No
  survival-token home in this repo — the wave token lives in its two verified code
  homes.

### Changed — W81 (cs43): route-manifest CONTENT regen (402→404) + S240 album query-param migration — 2026-09-12

- **cs#43 currency cascade (lane cs43) — a CONTENT regen.** phlix-server S240
  merged two ADDITIVE query-param rails (`GET /api/v1/music/artist?name=` and
  `GET /api/v1/music/album?name=[&artist=]`) alongside the existing legacy
  path-param routes, so the vendored manifest grows **402 → 404 `[method, path]`
  tuples**. `tests/fixtures/server-route-manifest.json` re-vendored byte-identical
   from `@phlix/contracts` master (untagged regen #30 @ the then-current server
   tip; the blob is content-identical across the estate).
- **S240 album client migration (the pinned-broken-spelling reconcile).**
  `ApiClient::musicAlbum` previously built the LEGACY plural path
  `/api/v1/music/albums/{name}` (`rawurlencode`, space → `%20`). It now rides the
  S240 singular query rail `authed('GET', '/api/v1/music/album', ['name' =>
  $name])`, following the `musicAlbums` list method's existing `$query`-array
  building exactly (so `http_build_query` RFC1738-encodes the value, space → `+`,
  server-decoded to the same name). `ApiClientTest::testMusicAlbumHits…` is
  reconciled to the new URL `/api/v1/music/album?name=Abbey+Road`; reverting the
  client to the legacy plural form turns that assertion RED (verified — the exact
  S240 reconcile AC).
- **Gate moves with the content.** `ServerRouteManifestGateTest.php`:
  `EXPECTED_MD5` → the new contracts export md5, `EXPECTED_SERVER_SHA` → the
  era sha, the integrity header + `total`/`count`/uniqueness pins advance `402 →
  404`, the drift-message contracts cite advances to `@42f866f`, and two named
  S240 `isServed` AC checks (album + artist query rails) are added next to the
  S405 rail checks — they RED if the manifest regresses below S240. Every
  client-side count the gate derives from this repo's own code was RE-MEASURED and
  held unchanged: `SWEEP_TOKEN_COUNTS['src/Api/ApiClient.php']` = 68, the
  reconstruction anchor = 67, `TOTAL_COMPARED` = 223 — the migration swaps one
  `/api/v1`-carrying literal for another (the value now rides the query array), so
  the per-file token inventory does not move.
- `build/phlix.phar` deliberately NOT rebuilt (cs#42 precedent). PHPUnit baseline
  holds green at this tip: 2782 tests / 10010 assertions, 0 errors/failures
  (9 skipped); phpstan clean; phpcs introduces no new warnings.

### Changed — W79 (cs42): route-manifest currency re-pin to current server master — 2026-09-12

- **cs#42 currency re-pin cascade (lane cs42).** Vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #29 against the current phlix-server
  master tip). **Pure provenance re-pin, not a content change:** the server span
  since the prior pin is four commits of SyncPlay bridge/worker/room and
  WebSocket plumbing work, a catalog-pin bump and an AGENTS.md theming
  paragraph — an empty diff on the two route-bearing guard-constant
  files — so the manifest still carries exactly 402 `[method, path]`
  tuples and the stripped route content is unchanged (the estate fence digest
  measures equal old-vs-new); only `provenance.serverSha` / `generatedAt` move.
  Gate pins in `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, header cite, failure-message contracts cite) advance in
  the same commit; every client-side scan total the gate derives from this repo's
  own code stays exactly as pinned. No Console request surface changed;
  `build/phlix.phar` deliberately NOT rebuilt (unchanged source, cs31/cs32 held).

### Changed — W75 (cs41): route-manifest currency re-pin to current server master — 2026-09-12

- **cs#41 currency re-pin cascade (lane cs41).** Vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #28 against the current phlix-server
  master tip). **Pure provenance re-pin, not a content change:** the server span
  since the prior pin is one merge confined to the parallel-suite
  junit-merge tooling, two new guard tests and changelog/release-journal
  prose — an empty diff under the route-surface
  directories — so the manifest still carries exactly 402 `[method, path]`
  tuples and the stripped route content is unchanged (the estate fence digest
  measures equal old-vs-new); only `provenance.serverSha` / `generatedAt` move.
  Gate pins in `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, failure-message contracts cite) advance in the
  same commit; every client-side scan total the gate derives from this repo's own
  code stays exactly as pinned. No Console request surface changed;
  `build/phlix.phar` deliberately NOT rebuilt (unchanged source, cs31/cs32 held).

### Changed — W72 (cs40): route-manifest currency re-pin to current server master — 2026-09-12

- **cs#40 currency re-pin cascade (lane cs40).** Vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #27 against the current phlix-server
  master tip). **Pure provenance re-pin, not a content change:** the server span
  since the prior pin is three merges confined to parallel-harness
  suite-runner plumbing, an ignore-rule tidy and changelog/release-journal
  prose — an empty diff under the route-surface
  directories — so the manifest still carries exactly 402 `[method, path]`
  tuples and the stripped route content is unchanged (the estate fence digest
  measures equal old-vs-new); only `provenance.serverSha` / `generatedAt` move.
  Gate pins in `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, failure-message contracts cite) advance in the
  same commit; every client-side scan total the gate derives from this repo's own
  code stays exactly as pinned. No Console request surface changed;
  `build/phlix.phar` deliberately NOT rebuilt (unchanged source, cs31/cs32 held).

### Changed — W70 (cs39): route-manifest currency re-pin to current server master — 2026-09-11

- **cs#39 currency re-pin cascade (lane cs39).** Vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #26 against the current phlix-server
  master tip). **Pure provenance re-pin, not a content change:** the server span
  since the prior pin is one packaging-and-installation merge confined to the
  install script, release-process and changelog journals, and one third-party
  clone pin-guard test — an empty diff under the route-surface
  directories — so the manifest still carries exactly 402 `[method, path]`
  tuples and the stripped route content is unchanged (the estate fence digest
  measures equal old-vs-new); only `provenance.serverSha` / `generatedAt` move.
  Gate pins in `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, docblock + failure-message contracts cite) advance in the
  same commit; every client-side scan total the gate derives from this repo's own
  code stays exactly as pinned. No Console request surface changed;
  `build/phlix.phar` deliberately NOT rebuilt (unchanged source, cs31/cs32 held).

### Changed — W67 (cs38): route-manifest currency re-pin to current server master — 2026-09-11

- **cs#38 currency re-pin cascade (lane cs38).** Vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #25 against the current phlix-server
  master tip). **Pure provenance re-pin, not a content change:** the server span
  since the prior pin is two commits confined to CI workflow definitions, docker
  example files, helm chart value files, support test files and changelog
  prose — an empty diff under the route-surface
  directories — so the manifest still carries exactly 402 `[method, path]`
  tuples and the stripped route content is unchanged (the estate fence digest
  measures equal old-vs-new); only `provenance.serverSha` / `generatedAt` move.
  Gate pins in `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, docblock + failure-message contracts cite) advance in the
  same commit; every client-side scan total the gate derives from this repo's own
  code stays exactly as pinned. No Console request surface changed;
  `build/phlix.phar` deliberately NOT rebuilt (unchanged source, cs31/cs32 held).

### Changed — W63 (cs37): route-manifest currency re-pin to current server master — 2026-09-11

- **cs#37 currency re-pin cascade (lane cs37).** Vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #24 against the current phlix-server
  master tip). **Pure provenance re-pin, not a content change:** the server span
  since the prior pin touched only CI workflow definitions, one CI prerequisite
  script and three test files — an empty diff under the route-surface
  directories — so the manifest still carries exactly 402 `[method, path]`
  tuples and the stripped route content is unchanged (the estate fence digest
  measures equal old-vs-new); only `provenance.serverSha` / `generatedAt` move.
  Gate pins in `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, docblock + failure-message contracts cite) advance in the
  same commit; every client-side scan total the gate derives from this repo's own
  code stays exactly as pinned. No Console request surface changed;
  `build/phlix.phar` deliberately NOT rebuilt (unchanged source, cs31/cs32 held).

### Changed — W61 (cs36): route-manifest currency re-pin to current server master — 2026-09-11

- **cs#36 currency re-pin cascade (lane cs36).** Vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen against the current phlix-server
  master tip). **Pure provenance re-pin, not a content change:** the server span
  since the prior pin touched only a test file and the CHANGELOG, so the manifest
  still carries exactly 402 `[method, path]` tuples and the stripped route
  content is unchanged — only `provenance.serverSha` / `generatedAt` move. Gate
  pins in `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`,
  `EXPECTED_SERVER_SHA`, docblock + failure-message contracts cite) advance in the
  same commit; every client-side scan total the gate derives from this repo's own
  code stays exactly as pinned. No Console request surface changed.

### Changed — W59 (cs35): route-manifest full regen (401 → 402 tuples) — 2026-09-11

- **cs#35 currency re-pin cascade (lane cs35).** Vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen against the current phlix-server
  master tip). Genuine full regen, not provenance-only: the server gained one
  WebPortal route, so the manifest moves 401 → 402 `[method, path]` tuples
  (Application source count holds, WebPortal source count rises by one, shared
  overlap unchanged). Gate pins in `ServerRouteManifestGateTest.php`
  (`EXPECTED_MD5`, `EXPECTED_SERVER_SHA`, provenance.total / routes-count /
  uniqueness assertions, docblock + failure-message cites) advance in the same
  commit. No Console request site calls the new route, so the client-side scan
  totals the gate derives from this repo's own code stay exactly as pinned — the
  manifest simply becomes a superset. Test-only change — the tracked
  `build/phlix.phar` is NOT rebuilt and its content holds. Untagged wave: the
  dependency tag pin stays put.

### Prior era snapshot — W58 (cs34): PURE provenance re-pin (401 tuples)

### Changed — W58 (cs34): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-10

- PURE provenance re-pin, zero route bytes: vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #21 against the current
  phlix-server master tip; purity re-proven before regenerating — the server
  route-relevant span is empty and both generator-input guard blobs hash
  identically at both ends). 401 `[method, path]` tuples unchanged; the
  provenance-stripped route-content md5 and the sorted-tuple fence digest
  measure equal old-vs-new, only provenance bytes move. Gate pins in
  `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`, `EXPECTED_SERVER_SHA`,
  docblock + failure-message cites) advance in the same commit; counts
  untouched. Test-only change — the tracked `build/phlix.phar` is NOT rebuilt
  and its content md5 holds. Untagged wave: the dependency tag pin stays put.

### Changed — W57 (cs33): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-10

- PURE provenance re-pin, zero route bytes: vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #20 against the current
  phlix-server master tip; purity re-proven before regenerating — the server
  route-relevant span is empty and both generator-input guard blobs hash
  identically at both ends). 401 `[method, path]` tuples unchanged; the
  provenance-stripped route-content md5 and the sorted-tuple fence digest
  measure equal old-vs-new, only provenance bytes move. Gate pins in
  `ServerRouteManifestGateTest.php` (`EXPECTED_MD5`, `EXPECTED_SERVER_SHA`,
  docblock + failure-message cites) advance in the same commit; counts
  untouched. Test-only change — the tracked `build/phlix.phar` is NOT rebuilt
  and its content md5 holds. Untagged wave: the dependency tag pin stays put.

### Changed — W55 (cs32): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-10

- PURE provenance re-pin, zero route bytes: vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #19 against the current
  phlix-server master tip; purity re-proven before regenerating — the server
  route-relevant span is empty and both generator-input guard blobs hash
  identically at both ends). 401 `[method, path]` tuples unchanged; the
  provenance-stripped route-content md5 measures equal old-vs-new, only
  provenance bytes move. Gate pins in `ServerRouteManifestGateTest.php`
  (`EXPECTED_MD5`, `EXPECTED_SERVER_SHA`, docblock + failure-message cites)
  advance in the same commit; counts untouched. Test-only change — the tracked
  `build/phlix.phar` is NOT rebuilt and its content md5 holds. Untagged wave:
  the dependency tag pin stays put.

### Changed — W53 (cs31): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-10

- PURE provenance re-pin, zero route bytes: vendored
  `tests/fixtures/server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master (untagged regen #18 against the current
  phlix-server master tip; purity re-proven before regenerating — the server
  route-relevant span is empty and both generator-input guard blobs hash
  identically at both ends). 401 `[method, path]` tuples unchanged; the
  provenance-stripped route-content md5 measures equal old-vs-new, only
  provenance bytes move. Gate pins in `ServerRouteManifestGateTest.php`
  (`EXPECTED_MD5`, `EXPECTED_SERVER_SHA`, docblock + failure-message cites)
  advance in the same commit; counts untouched. Test-only change — the tracked
  `build/phlix.phar` is NOT rebuilt and its content md5 holds. Untagged wave:
  the dependency tag pin stays put.

### Changed — W50 (cs30 era-2): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-09

- Server moved mid-wave (`32183f5b` → `5986b61d`, S210 #749 — docker boot-gate bounds only,
  route-zero re-proven: Router/Application/guard blobs and Routes/+FastPath/ trees byte-identical).
  Vendored `server-route-manifest.json` re-vendored byte-identical from `@phlix/contracts` master
  `57a8528a` (era-2 regen; full-file md5 `cb53d53f` → `045c0984`, blob identity `dd0cbaca` verified
  against the contracts dist artifact; stripped route-content md5 `508a…` holds — 401 tuples).
  Gate pins advance in the same commit; counts unchanged.

### Changed — W49 (cs30): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-09

- **cs#30 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `767146a8` (untagged
  regen #17 against server master `32183f5b`; previous provenance
  `8697c099`/`e15d9543` — the cs#29 leg). The span `e15d9543` → `32183f5b` is
  two merges (S266 #747 deterministic Timer-probe outcomes, S171 #748 resolve
  the unserved `public/index.php` front controller), re-proven route-zero at
  the contracts leg: route-authority blobs/trees identical,
  `WebPortalRouter.php` comment-only, the deleted front controller carried zero
  route-wiring hits. The tuple set is byte-identical (stripped route-content
  md5 `508a6415` old = new, 401 both sides) — only provenance moves.
- `tests/Unit/Api/ServerRouteManifestGateTest.php` follows the currency pins:
  `EXPECTED_MD5` `27834ef4` → `cb53d53f…`, `EXPECTED_SERVER_SHA` → `32183f5b…`,
  the docblock server cite and the drift message contracts cite `8697c099` →
  `767146a8`; the three count assertions stay 401. `build/phlix.phar` is
  UNTOUCHED — md5 `9d57bfbc…` verified identical (bytes, `md5sum`) both sides.

### Changed — W48 (cs29): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-09

- **cs#29 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `8697c099` (untagged
  regen #16 against server master `e15d9543`; previous provenance
  `a1ca39d8`/`a5cde27e` — the cs#28 leg). The span `a5cde27e` → `e15d9543` is
  two merges (S211 #745 absolute config-dir resolution, S114 #746 stats_storage
  unique key), re-proven route-zero at the contracts leg: route-authority
  blobs/trees identical, zero route-wiring hunks in the moved `Application.php`.
  The tuple set is byte-identical (stripped route-content md5 `508a6415` old =
  new, 401 both sides) — only provenance moves.
- `tests/Unit/Api/ServerRouteManifestGateTest.php` follows the currency pins:
  `EXPECTED_MD5` `0331a2d8` → `27834ef4…`, `EXPECTED_SERVER_SHA` → `e15d9543…`,
  the docblock server cite and the drift message contracts cite `a1ca39d8` →
  `8697c099`; the three count assertions stay 401. `build/phlix.phar` is
  UNTOUCHED — md5 `9d57bfbc…` verified identical before and after this leg.

### Changed — W47 (cs28): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-09

- **cs#28 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `a1ca39d8` (regen
  against server master `a5cde27e`; previous provenance `28000fa4`/`afe54c7c` —
  the cs#27 leg). S187 whole-tree unused-import reflow is route-zero: the tuple
  set is byte-identical (stripped route-content md5 `508a6415` old = new,
  401 both sides) — only provenance moves.
- `tests/Unit/Api/ServerRouteManifestGateTest.php` follows the currency pins:
  `EXPECTED_MD5` `5c06306c` → `0331a2d8…`, `EXPECTED_SERVER_SHA` → `a5cde27e…`,
  the docblock server cite and the drift message contracts cite `28000fa4` →
  `a1ca39d8`; the three count assertions stay 401. `build/phlix.phar` is
  UNTOUCHED — md5 `9d57bfbc…` verified identical before and after this leg.
  Suite 2782/10008-era exact on this box.

### Changed — W46 (cs27): route-manifest provenance re-pin — PURE, 401 tuples unchanged — 2026-09-09

- **cs#27 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `28000fa4` (regen
  against server master `afe54c7c`; previous provenance `97c87f27`/`1e14b539` —
  the cs#26 leg). Seven server merges since `1e14b539`, all route-zero: the
  tuple set is byte-identical (stripped route-set md5 `508a6415` old = new,
  401 both sides) — only provenance moves.
- `tests/Unit/Api/ServerRouteManifestGateTest.php` follows the currency pins:
  `EXPECTED_MD5` `e3647899` → `5c06306c`, `EXPECTED_SERVER_SHA` → `afe54c7c…`,
  the docblock server cite and the drift message contracts cite `97c87f27` →
  `28000fa4`; the three count assertions stay 401. `build/phlix.phar` is
  UNTOUCHED — md5 `9d57bfbc…` verified identical before and after this leg.
  Suite 2782/10008-era exact on this box.

### Changed — W43 (cs26): route-manifest currency re-pin (REAL route add, 401 tuples) — 2026-09-08

- **cs#26 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `97c87f27` (regen
  against server master `1e14b539`; previous provenance `e837e31c`/`2746677e`).
  Not a pure provenance move this time: the server span added one real rail —
  `POST /api/v1/admin/updates/check` — so the tuple set goes 400 → **401**.
  That additive tuple is the only route-set delta; every pre-existing tuple is
  byte-identical modulo the provenance block.
- `tests/Unit/Api/ServerRouteManifestGateTest.php` follows the currency pins:
  `EXPECTED_MD5` `4f4dc687` → `e3647899`, `EXPECTED_SERVER_SHA` → `1e14b539…`,
  the docblock server cite, the three manifest-integrity count assertions
  (`provenance.total`, `count(routes)` and the unique-tuple count, each
  400 → 401) and the `contracts@e837e31c` failure cite → `contracts@97c87f27`.
- GATE_ID and every coverage pin (per-class anchors, sweeps, expansions, cast,
  hub negative partition, ws) untouched — the new rail is a server route the
  console does not call, so the client-side scan is byte-stable and an additive
  tuple cannot un-serve an existing site.
- The built `.phar` was NOT rebuilt (md5 `9d57bfbc…` unchanged — fixture is an
  unbundled test asset). CI-faithful run: phpunit 2782 tests / 10008 assertions
  (S448 era), both phpstan legs `[OK]`, phpcs adds no new findings (advisory in
  CI), `composer validate --strict` valid.

### Fixed — W43 (S448): phpstan-tests.neon gate made real — 2026-09-08

- **The gate now exists.** `phpstan-tests.neon` had been committed but was
  invoked by no CI job, and its own header claimed 8 (then 9) remaining
  findings. S448 fixed all nine at source and wired the leg into both
  workflows: a `Run PHPStan (tests)` step (`vendor/bin/phpstan analyse -c
  phpstan-tests.neon --no-progress`) now runs in the `phpstan` job of
  `ci.yml` and the `update` job of `deps.yml`, mirroring the server/hub
  two-leg pattern.
- **property.notFound ×6** — `LoginScreenTest` (`$cols`/`$rows`),
  `PlayerScreenTest` (`$item` ×2, `$ended`), `SettingsScreenTest`
  (`$error`): the old stub relied on `@property` tags on the
  `SugarCraft\Core\Model`/`Msg` stubs, but those are interfaces and
  PHPStan 2.2 ignores `@property` there — dead tags, deleted from
  `phpstan.stubs.php` (rationale left as comments). Fixes narrow types at
  the test site instead: `self::assertInstanceOf(...)` on the concrete
  screen and a `@template T of Msg` signature on
  `PlayerScreenTest::firstOfType()`.
- **phpDoc.parseError** — `MusicStoreTest`: malformed
  `list<array>` annotation → `array<int,array<string,mixed>>`.
- **parameter.phpDocType ×2** — `SidebarTest` (`list<string>` on a
  variadic → `string ...$names`) and `tests/Unit/Api/GateScanner.php`
  (malformed `array{...}|string` return docblock rewritten with keyed
  shape members).
- No `ignoreErrors` entries, no baseline: the leg is green at zero.
- `tests/Unit/Support/PhpstanTestsLegWiredTest.php` pins the wiring —
  delete either CI step and it goes RED (mutation-proven on both files).
  CI-faithful run: phpunit 2782 tests / 10008 assertions (delta +1 test
  file), both phpstan legs `[OK] No errors`, phpcs house gate clean,
  `composer validate --strict` valid, built `.phar` untouched (md5
  `9d57bfbc…`).

### Changed — W37 (cs25): route-manifest provenance re-pin (no route change) — 2026-09-08

- **cs#25 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `e837e31c` (regen
  against server master `2746677e`; previous provenance `59fd9b02`/`df6aa8e5`).
  All 400 tuples byte-identical — only provenance moves.
  `tests/Unit/Api/ServerRouteManifestGateTest.php` follows: `EXPECTED_MD5`
  `b6acafdf` → `4f4dc687`, `EXPECTED_SERVER_SHA` → `2746677e…`, the docblock
  server cite and the `contracts@59fd9b02` failure cite → `contracts@e837e31c`.
  GATE_ID, the 400-count pins and every coverage pin untouched; the built
  `.phar` was NOT rebuilt (md5 `9d57bfbc…` unchanged — fixture is an unbundled
  test asset). CI-faithful run: phpunit 2779 tests / 9997 assertions,
  phpstan clean under a fresh ini-scan dir.

### Changed — W36 (cs24): route-manifest provenance re-pin (no route change) — 2026-09-07

- **cs#24 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `59fd9b02` (regen
  against server master `df6aa8e5`; previous provenance `bcd27df`/`bab33ff2`).
  All 400 tuples byte-identical — only provenance moves.
  `tests/Unit/Api/ServerRouteManifestGateTest.php` follows: `EXPECTED_MD5`
  `e8b23b9b` → `b6acafdf`, `EXPECTED_SERVER_SHA` → `df6aa8e5…`, the docblock
  server cite and the `contracts@bcd27df` failure cite → `contracts@59fd9b02`.
  GATE_ID, the 400-count pins and every coverage pin untouched; the built
  `.phar` was NOT rebuilt (md5 `9d57bfbc…` unchanged — fixture is an unbundled
  test asset). CI-faithful run: phpunit 2779 tests / 9997 assertions,
  phpstan clean under a fresh ini-scan dir.

### Changed — W35 (cs23): route-manifest provenance re-pin (no route change) — 2026-09-06

- **cs#23 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `bcd27df` (regen
  against server master `bab33ff2`; previous provenance `876d0ea`/`e4853f0f`).
  All 400 tuples byte-identical — only provenance moves.
  `tests/Unit/Api/ServerRouteManifestGateTest.php` follows: `EXPECTED_MD5`
  `791235d4` → `e8b23b9b`, `EXPECTED_SERVER_SHA` → `bab33ff2…`, the docblock
  server cite and the `contracts@876d0ea` failure cite → `contracts@bcd27df`.
  GATE_ID, the 400-count pins and every coverage pin untouched; the built
  `.phar` was NOT rebuilt (md5 `9d57bfbc…` unchanged — fixture is an unbundled
  test asset). CI-faithful run: phpunit 2779 tests / 9997 assertions,
  phpstan clean under a fresh ini-scan dir.

### Changed — W35 (cs22): route-manifest provenance re-pin (no route change) — 2026-09-06

- **cs#22 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `876d0ea` (regen
  against server master `e4853f0f`; previous provenance `341fc6e2`/`e729d48a`).
  All 400 tuples byte-identical — only provenance moves.
  `tests/Unit/Api/ServerRouteManifestGateTest.php` follows: `EXPECTED_MD5`
  `7accd31d` → `791235d4`, `EXPECTED_SERVER_SHA` → `e4853f0f…`, the docblock
  server cite and the `contracts@341fc6e2` failure cite → `contracts@876d0ea`.
  GATE_ID, the 400-count pins and every coverage pin untouched; the built
  `.phar` was NOT rebuilt (md5 `9d57bfbc…` unchanged — fixture is an unbundled
  test asset). CI-faithful run: phpunit 2779 tests / 9997 assertions,
  phpstan clean under a fresh ini-scan dir.

### Changed — W35 (cs21): route-manifest provenance re-pin (no route change) — 2026-09-06

- **cs#21 currency leg.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `341fc6e2` (regen
  against server master `e729d48a`; previous provenance `f2e284b3`/`f35a5742`).
  All 400 tuples byte-identical — only provenance moves.
  `tests/Unit/Api/ServerRouteManifestGateTest.php` follows: `EXPECTED_MD5`
  `05db9e75` → `7accd31d`, `EXPECTED_SERVER_SHA` → `e729d48a…`, the docblock
  server cite and the `contracts@f2e284b3` failure cite → `contracts@341fc6e2`.
  GATE_ID, the 400-count pins and every coverage pin untouched; the built
  `.phar` was NOT rebuilt (md5 `9d57bfbc…` unchanged — fixture is an unbundled
  test asset). CI-faithful run: phpunit 2779 tests / 9997 assertions,
  phpstan clean under a fresh ini-scan dir.

### Changed — W34 (cs20retag): route-manifest provenance re-pin (no route change) — 2026-09-05

- **cs#20 currency leg of the combined re-tag wave.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `f2e284b3` (regen against server master
  `f35a5742` — the web-ui `@phlix/ui` v0.99.1 re-pin commit, zero PHP, zero route hunks; previous
  provenance `2250def2`/`3a253991`). All 400 tuples byte-identical — only provenance moves.
  `tests/Unit/Api/ServerRouteManifestGateTest.php` follows: `EXPECTED_MD5` `5bc7dd6d` →
  `05db9e75`, `EXPECTED_SERVER_SHA` → `f35a5742…`, the docblock server cite and the
  `contracts@2250def2` failure cite → `contracts@f2e284b3`. GATE_ID, the 400-count pins and
  every coverage pin untouched; the built `.phar` was NOT rebuilt (md5 `9d57bfbc…` unchanged —
  fixture is an unbundled test asset). CI-faithful run: phpunit 2779 tests / 9997 assertions,
  phpstan clean under a fresh ini-scan dir + tmpdir.

### Changed — W33 (cs19): route-manifest provenance re-pin (no route change) — 2026-09-05

- **cs#19 currency cascade.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `2250def2` (regen
  against server master `3a253991`; previous provenance `e74cdc88` — S431
  executable census, one commit, no route hunks). All 400 tuples byte-identical
  — only provenance moves. `tests/Unit/Api/ServerRouteManifestGateTest.php`
  follows: `EXPECTED_MD5` `9f69628d` → `5bc7dd6d`, `EXPECTED_SERVER_SHA` →
  `3a253991…`, the docblock server cite and the `contracts@51ed6cd3` failure
  cite → `contracts@2250def2`. GATE_ID, the 400-count pins and every coverage
  pin untouched; the built `.phar` was NOT rebuilt (untagged wave, no grants).

### Changed — W31 (cs18): route-manifest provenance re-pin (no route change) — 2026-09-05

- **cs#18 currency cascade.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `51ed6cd3` (regen
  against server master `e74cdc88`; previous provenance `4b620f59`). All 400
  tuples byte-identical — only provenance moves. The gate pins follow in
  `tests/Unit/Api/ServerRouteManifestGateTest.php`: `EXPECTED_SERVER_SHA`
  `4b620f59` → `e74cdc88`, `EXPECTED_MD5` `81eeef82` → `9f69628d`, and the
  fail-message contracts cite `55311c6` → `51ed6cd3`. No coverage or
  reconstruction pin moved; the phar is untouched (zero src/ changes).

### Changed — W29 (cs17): route-manifest provenance re-pin (no route change) — 2026-09-04

- **cs#17 currency cascade.** `tests/fixtures/server-route-manifest.json`
  re-vendored verbatim from `@phlix/contracts` master `55311c68` (regen
  against server master `4b620f59`; previous provenance `888a42b2`). All 400
  tuples byte-identical — only provenance moves. The gate pins follow in
  `tests/Unit/Api/ServerRouteManifestGateTest.php`: `EXPECTED_SERVER_SHA`
  `888a42b2` → `4b620f59`, `EXPECTED_MD5` `9727f2d3` → `81eeef82`, and the
  drift message now cites contracts `55311c68`. No site-count or anchor pin
  moved.

### Added

- **docs**: Add `docs/clients/console.md` user-facing page covering installation, configuration, key bindings, and common usage scenarios (C10.1)
- **docs**: Add `docs/dev/client-console.md` architecture page covering component layout, screen hierarchy, and data-flow patterns for developers (C10.2)
- **cli**: Complete `bin/phlix help` output with all commands, flags, and usage examples; `bin/phlix doctor` now checks PHP version, required extensions, server connectivity, and config validity (C10.4)
- **docs**: Reconstructed server contracts for books, audiobooks, and photos endpoints in `docs/dev/client-console.md`, clarifying request/response shapes and pagination behavior (C10.6)
- **docs**: Cross-repo documentation sweep across both `phlix` and `phlix-console-client` clarifying setup instructions, architecture docs, and user guides (C10.7)
- **cli**: Add `phlix watch`, a long-running consumer of the hub's SyncPlay relay `pending_command` surface. Connects to `ws(s)://<hub>:8804/syncplay/{server_id}` with the relay token in the `Authorization: Bearer` upgrade header (S237 — never the query string), minted via `POST /api/v1/me/servers/{id}/relay-token` or `--relay-token` and re-read per (re)connect. A capped exponential-backoff ladder keeps the socket open; each `pending_command`/`play_media` frame goes to a named, tested dispatch point that prints the play request. `--once` waits for one frame (or `--timeout`) then exits. New `HubRelayConsumer` + `PendingPlayMediaCommand` DTO; 16 + 6 tests; phar rebuilt. (S298)
- **tests**: Add a phpunit route gate that vendors the canonical server route manifest (400 tuples) and asserts every URL the console can put on the server wire is tuple-exact against it: per-class site-count pins, suffix helpers expanded from their call sites, the cast surface enumerated from the production backend enum, per-path hub negatives (the hub client rides the shared transport), the SyncPlay WebSocket pinned outside the HTTP manifest, and a per-file literal-blindness sweep — planted probes must and do fail it. The client's distributable phar was rebuilt from the production vendor tree, mirroring the CI build workflow. (S405)
- **tests**: Add six `AdminClientTest` wire-shape cases pinning the restored restart/filesystem rails to the real envelopes, and one `AdminFilesystemScreenTest` regression pinning that the roots-view `/` sentinel never reaches the wire — the deleted trio had zero coverage pre-S405. The route gate was re-pinned by measurement: `AdminClient` anchors 116→118, total compared 221→223, `AdminClient` sweep tokens 29→30, and a planted-red regression proof kept the gate sharp. The distributable phar was rebuilt from the production vendor tree (26741849→26823712 bytes) with CI smoke lines green; full suite 2758 tests green, PHPStan level 9 clean. (S406)
- **tests**: S404 wire-shape coverage — a new `StreamSubtitleTrackTest` hydrates the DTO from the golden playback-info subtitle rows captured from the REAL `StreamTrackShaper` at server `01340633` (same vectors `@phlix/contracts` pins), with an explicit never-emitted-keys guard (`title`/`is_forced`/`is_default` on a row must not change the parse), and a `PlaybackTrackWireShapeTest` feeds the golden `audio_tracks`/`subtitle_tracks` rows through the real `ApiClient` decode via `FakeTransport`. Suite 2758→2768 tests (9899→9947 assertions). (S404)

### Fixed

- **syncplay**: the SyncPlay response DTOs unwrapped an envelope the server
  never sends (`room_id`/`session_id`/`server_url` top-level keys exist only
  in the dead `WebSocket/SyncPlay` classes — re-measured live at server
  `01340633`), so `roomId` was always the empty string, every WS join/leave
  frame the service built carried `group_id => ''`, and password-protected
  groups listed as public. `SyncPlaySession` now unwraps the real
  `{success, group:{…}}` rail output to `group.group_id` (fails closed — the
  phantom keys must not steer it), keeps `serverUrl` as the DERIVED
  configured API base (the wire has no such field and
  `SyncPlayService::buildWebSocketUrl` consumes it verbatim — there was no
  fallback), and drops the never-consumed `sessionId`. `SyncPlayGroup`'s
  public/private view is now the inverted `has_password` of the real LIST ROW
  (tested both directions; absent ⇒ public, documented honest default; the
  never-emitted `is_public` key no longer steers it). New connection-factory
  seam on `SyncPlayService` (production path constructs the identical
  Workerman object) lets the S414 gate drive REST→DTO→onConnect→FRAME-BUILDER
  over the REAL captured envelope bytes (provenance: phlix-contracts
  `syncplay-envelope-vectors.json`, server `01340633`) — the join/leave frame
  payload and the absolute WS URL are asserted from production code, plus a
  planted-broken red on the phantom-key read. (S414)
- **player**: the subtitle picker could never open — the `PlayerScreen`
  property was declared and never assigned because `PlaybackInfo` dropped the
  server's `subtitle_tracks` rows at the boundary (audio survived). The DTO
  now parses them into the S404-honest `StreamSubtitleTrack` shape; the
  playback-info message carries both track lists (the second field defaults
  to keep every existing construction site valid) and the screen feeds
  msg→property→menu. New tests drive a fake-transport playback payload whose
  `subtitle_tracks` rows match `StreamTrackShaper` output: the menu OPENS,
  lists wire labels, the pick pins the row + flips captions (the observable,
  audio-precedent state effect; stream-level subtitle OUTPUT is named as the
  tested refusal — no player surface for it, mirroring how audio selection is
  state-only), and an empty wire list keeps the menu closed (empty-set
  defence). Planted-broken red at the boundary, then green. Suite
  2768→2779 tests (9947→9997 assertions); the tracked phar rebuilt from the
  production vendor tree (26824725→26829132 bytes): `--version` OK, `bogus`
  exits 2, stub-server selftest 4/4 OK; PHPStan level 9 clean; PSR-12 delta
  zero. (S413)


- **docs**: Fix README.md to reflect current PHP version requirement (8.3+), production-ready status, accurate key bindings list, and coherent install story (C10.3)
- **docs**: Fix stale docblocks throughout `src/` and `tests/` and triage deferral comments with either concrete issue references or completed markers (C10.5)
- **admin**: Parental-controls mirrors reconciled to `@phlix/contracts` v0.4.4 (S234 canonicalization). `profile_id` is a CHAR(36) UUID **string**; the mirrors typed it `int`, so `Coerce::int()` collapsed every real profile id to `0` and each schedules/tags/stream-limits call against a real profile 404'd. Eight `AdminClient` parental methods, the `ParentalControlsScreen` call sites (9 `(int)` casts removed) and the `AccessSchedule`/`ProfileTag` DTOs now carry `string $profileId` via `Coerce::str`; `addProfileTag()` posts the canonical `tag_type` body key (was `type`). Stale mirror citations corrected to v0.4.4. `StreamAudioTrack`/`StreamSubtitleTrack` docblocks now record a known divergence — the contracts `AudioTrack`/`SubtitleTrack` shape (`display_title`, `url?`) disagrees with the server `StreamTrackShaper` emission (`title`, `bitrate`); filed as S404, deliberately NOT mirror-fixed. Tests pinned to UUID-shaped ids so an int collapse can never pass silently again. Phar rebuilt. (S325b)
- **api**: 12 request rails the console called but phlix-server never registered were reconciled against the canonical server route manifest (S280 estate closure). Four were repointed 1:1 to their registered equivalents: the personal-rating delete to the singular `/rating`, user settings GET/PUT to `/users/me/settings`, and duplicate detection to the admin-prefixed libraries path via a new client-side constant (the shared libraries constant is untouched). (S405)
- **admin**: Eight rails had no registered equivalent and were removed along with their dead feature paths: the user quota display/edit on the admin Users screen, the webhooks enable/disable toggle (a PUT against a never-registered rail — always failed), and the Server Restart, Filesystem, Services, and Metadata Match admin screens (routes, menu entries and orphaned messages/DTOs deleted). One of the eight was a phantom the earlier audit had missed, found while classifying — an unparameterized media match-review listing that silently collided with the media-detail route (the server answered "404 media not found"). Methods for served rails that merely lost a UI caller (social-account disconnect, metadata match, poster selection) were retained. The restart/status/filesystem aggregate trio was left removed client-side at merge time; that ruling was later reopened — the server was found to register lookalike rails one segment off the trio (S405 reviewer finding) and the owner ruled repoint-and-restore for the restart and filesystem arms (S406), while the status arm stays removed forever: `/api/v1/admin/server/status` was never registered anywhere server-side, so the old poll could only ever time out. (S405)
- **admin**: The Restart and Filesystem screens return, repointed to the verified served rails `POST /api/v1/admin/restart` and `GET /api/v1/admin/fs/browse` (exact tuples in the vendored canonical route manifest). The owner ruling reopened from S405 reviewer D1 after the server was found to register lookalike rails one segment off the removed trio, and restored these two arms. The filesystem parse was rewritten against the real handler: the response is enveloped `{success,data:{path,parent,entries}}` (`ApiClient::decode` unwraps it) and `entries` are directories-only name+path rows, sorted and jailed to the server's configured browse roots — the old top-level `entries[type,size,modified]` parse described a response the server never sent. Rows map client-side to the screen's dir-only shape, and the screen's roots-view `/` sentinel never rides the wire: the jail 403s a literal `/` unless it is a configured root, so re-fetching roots uses the server's documented empty-path roots response. Poll-after-restart is dropped with cause on record — the rail it polled never existed; the server ACKS before the deferred SIGUSR2 worker cycle and the master never dies (`AdminRestartController.php:38-41`) — so the screen now confirms via the ack: no status panel, no poll. The other arms of the old removed quintet (status, services aggregate, quota, webhook PUT, media-match) stay removed. (S406)
- **api**: `StreamSubtitleTrack` retitled to the wire truth per the S404 authority ruling (`StreamTrackShaper::subtitleTracks()` at server `01340633` IS the contract): it parsed `title`, `is_forced` and `is_default` — keys the subtitle wire NEVER emits (its docblock claimed the opposite) — and none of its consumers could ever have received them. It now parses the emitted `{label, source, hearing_impaired}` trio (`displayLabel()` reads the server-derived `label`; the `[forced]` suffix, backed by a never-emitted flag, is gone), and the docblock states the full wire key set plus the deliberately-unmodelled `index`/`stream_index`/`url`. `StreamAudioTrack` keeps its honest subset (6 ⊂ 9 wire fields); its stale S325b divergence note is replaced with the resolution (contracts `0.4.5` moved to the shaper shape). The S325b note's warning held: the fix was made against the shaper, never against the old TS fiction. Consumer sweep: the only readers of the removed fields were the DTO's own `fromArray`/`displayLabel` — `PlayerScreen`'s `$subtitleTracks` property is never assigned (dead subtitle picker; feeding it is functional wiring, filed S407) and `Ui\SubtitleTrackList` only calls `displayLabel()`. The tracked phar was rebuilt from the production vendor tree (26823712→26824725 bytes): `--version` OK, `bogus` exits 2, stub-server selftest 4/4 OK. PHPStan level 9 clean. (S404)

## [1.0.0] - 2026-08-08

### Added

- **auth**: Add user sign-up (C9.8)
- **settings**: Sync user settings with the server (C9.7)
- **download**: Allow downloading video files (C9.6)
- **discovery**: Add playlists and collections (C9.5)
- **discovery**: Add external subtitle search (C9.4)
- **discovery**: Add missing episodes row to detail screen (C9.3)
- **discovery**: Add dismiss recommendation (C9.2)
- **discovery**: Add shuffle play (C9.2)
- **discovery**: Add most-watched rail (C9.1)
- **discovery**: Add a More Like This row on the detail screen (C9.1)
- **cli**: Add `--version` / `-V` / `version` command printing `phlix {version}`. Unknown commands now exit `2` with error to STDERR instead of printing help. Split `help` and `default` case branches. Help text refactored to shared `HELP_TEXT` constant. (C0.5)
- **cli**: Add `run --selftest` mode that boots the full object graph and performs config-loaded, graph-wired (including `PlayerScreen`'s `SyncPlayService` null check), http-reachable, and decode-ok checks. Exits 0 on all pass, 1 otherwise. Honours `PHLIX_SERVER_URL`. (C0.6)
- **i18n**: Add internationalization scaffolding using SugarCraft's `T` translation system. Three screens are converted: `RecommendationsScreen`, `DetailScreen`, and `FilterBar`. Locale is auto-detected from `$LANG` / `$LC_ALL` / `$LC_MESSAGES` at boot. See `docs/i18n.md` for conversion guide. **Coverage is partial** — the remaining ~40 screens still need conversion. (C8.10)
- **player**: Add `completeSession()` to report playback completion. Sends `POST /api/v1/sessions/{id}/complete` when playback reaches 95% or natural end-of-stream. Guard prevents double-fire. Rejection raises `ShowToastMsg`. (C1.3)
- **syncplay**: `PlayerScreen` now constructs `SyncPlayService` (required, not optional). All 7 callbacks registered: `onPlaybackCommand`, `onMemberJoined`, `onMemberLeft`, `onHostChanged`, `onGroupState`, `onDisconnect`, `onError`. New `SyncPlayHostChangedMsg`, `SyncPlayDisconnectedMsg`, `SyncPlayGroupStateMsg` messages. (C1.2)
- **syncplay**: All four SyncPlay HTTP calls now use `/syncplay/groups` (not `/rooms`), leave uses `POST` (not `DELETE`), and response parsing reads `groups` key. DTOs renamed `SyncPlayRoom` → `SyncPlayGroup`. (C1.1)
- **ci**: Add PHP version matrix (8.3, 8.4, 8.5) with `fail-fast: false` (C9.2)
- **ci**: Add PHPCS PSR-12 gate for `src/` and `tests/` with `composer cs` and `composer cs:fix` scripts (C9.3)
- **ci**: Add `phpunit.xml.dist` coverage floor at 66% global, 70% per-file for `PlayerScreen` (C9.1)
- **build**: Add dual publish paths: master → rolling `latest` prerelease, tag → real release. Generate `SHA256SUMS` for both. Smoke-test before publish. Tag-vs-version consistency check. (C9.7)
- **tests**: Add PHPStan level 9 analysis for `tests/` directory (C9.4)
- **tests**: Add graphics decoder tests (`SixelDecoder`, `Iterm2Decoder`, `KittyDecoder`) and `PosterRenderTest` (C9.11)
- **Dependency drift is now detected automatically.** A scheduled workflow runs every
  Monday at 06:00 UTC (and can be triggered manually), pulling the latest `dev-master`
  resolves for all SugarCraft packages, running PHPStan and PHPUnit, and — only
  when both pass — committing the updated `composer.lock` directly to `master`.

### Changed

- **ci**: Add PHP CodeSniffer and configure PSR-12 (C9.9)
- **ci**: Remove Codacy coverage upload (C9.5)

### Fixed

- **player**: `PlayerScreen::fetchSiblings()` now pages through episodes in 100-item chunks (server maximum) when locating the current episode for next/previous navigation. Previously it requested up to 500 items which exceeded the server clamp and silently failed for series beyond the first page. Shows a toast error if the episode cannot be found after exhausting all pages (up to 10,000 episodes). (C1.5)
- **api**: `{success:false}` responses now throw `ApiError` instead of silently returning an empty DTO. The `decode()` method now centralises envelope handling for all 2xx responses, unwrapping `{success:true,data:...}` responses and surfacing `{success:false}` with the `message` or `error` field as the exception message. (C1.4)
- **discovery**: Remove dead null checks in `DetailScreen::onLoaded` (C9.1)
- **discovery**: Restore branching return contract for hero/ratings/similar batch (C9.1)
- **config**: `TokenStore::exists()` checks cache not file presence (C9.7)
- **config**: Store migration data as array so `load()` can read it back (C9.7)
- **tests**: Update `AppTest` for multi-server Config API and `TokenStore` changes (C9.7)
- **tests**: Update `ConfigTest` for multi-server API after C7.1 refactor (C9.7)
- **api**: Restructure VTT promise chain in `fetchCaptionsCmd()` from `.then(success, error)` to `.then(success)->catch(error)` to satisfy PHPStan level 9 type inference. When VTT fetch fails, shows `ShowToastMsg` with error. (C0.4)
- **A stalled server can no longer freeze the TUI on a shimmer skeleton for 60 seconds.** `BrowserTransport` now enforces a 15-second request timeout (configurable via the constructor) instead of relying on PHP's `default_socket_timeout` (~60 s). GET and HEAD requests that fail with a genuine connection or timeout error are retried exactly once after a 250 ms delay, while `POST`/`PUT`/`PATCH`/`DELETE` requests are not retried because they are not idempotent.
- **Fixed ensureRange() calculating lastOffset incorrectly causing multi-page windows to under-fetch data** (MediaStore and BooksStore). The lastOffset calculation used `$windowEnd = max($start, $end - 1)` but then computed `lastOffset = intdiv($windowEnd, $limit) * $limit` — when $end was the exact boundary of a page, this truncated the final page.
- **Search results now show poster images** (relative URLs resolved via baseUrl + resolveUrl())
- **Detail page hero images and child-episode thumbnails now render** (relative poster URLs resolved via `baseUrl` + `resolveUrl()`)
- **Photo library thumbnails now render** (`PhotoAlbumScreen` album covers and `PhotosScreen` per-album thumbnails). Both now apply `baseUrl` + `resolveUrl()` **before** the scheme check.
- **Library rails (Anime/TV) now show posters instead of stills** (`topLevel=1` in API request via `forLibrary()`).
- **Test coverage for the poster-URL fixes is now genuine.** `resolveUrl()` relative→absolute behavior is exercised against a real local HTTP server.
- **Admin forms keep an invalid submit open with an inline error instead of a toast.** candy-forms now gates submit on each field's validator.
- **Removed the dead `PlaybackInfo::$qualityLadder` field.** The quality picker is driven entirely by a real transcode job's `variants[]`. Corrected the `Rendition`/`PlaybackInfo`/`PlayerScreen` docblocks' endpoint attribution.

### Added — in-player quality selection

- **Quality picker overlay** in the player — press `v` to open a menu of **Auto** plus each ABR rung the active transcode advertises. ↑/↓ navigate, Enter pins the rung, Esc/`q` dismisses. The `v` key only appears when the item is actually being transcoded with a real ABR ladder.

### Added — Phase 8 (admin parity + Cast)

- **Admin menu**, exposed via the command-palette **Admin** action only when signed in as an admin. Every section is wired: Dashboard, Users, Plugins, Logs, Backup, Server Settings, Libraries, DLNA server, Remote Access, Live TV.
- **Cast** — `C` on a media detail screen discovers Chromecast / Roku / AirPlay / DLNA devices, sends the item, and drives a transport overlay (pause / resume / stop).

### Added — Phase 7 (theming + settings + polish)

- Three built-in themes — **Nocturne** (default), **Daylight**, **Midnight**.
- A **Settings** screen (palette-reachable) for theme and photo-slideshow interval, applied live.
- A persistent cross-screen **Now-Playing bar** so music and audiobook audio survives navigation.
- A palette-toggled diagnostic **metrics HUD** overlay and a read-only **Stats** screen.
- Animated **shimmer loading skeletons** for lists.
