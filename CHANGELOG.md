# Changelog

All notable changes to **phlix-console-client** are documented here. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

**Entry convention (forward-only).** Published entries below are verbatim history and are never
rewritten. From this point, every new entry opens with a plain-language, user-facing sentence
saying what changed for someone running the client; the step id, finding ids and review detail
(`CON-Sxx [CON-yy]`, Why / What / Also) follow underneath as the engineering record. Heading
text carries the user-visible effect first; ids stay in the bullets or the heading's bracket.

## [Unreleased]

### Fixed — quitting the player while a title is still opening no longer leaves an orphaned child playing (phlix-console-client__playback::S-playback-023 [console-playback-029]) — 2026-12-27

Pressing Esc (or q) during the resolve window — after the player screen opens but before the built video child arrives — now really ends playback: a spawn that finishes after the quit is stopped on arrival instead of being adopted by the already-torn-down screen, so no ffmpeg child is left playing sound and video behind a dead frame.

- **Why:** [finding console-playback-029] `handleMsg()` had no tornDown check (the flag was read only in `teardown()`): Esc queues navigate-back while the model is still current, and the teardown ran with `inner` still null — no child to stop yet — while the screen kept receiving messages until the App drained the `NavigateBackMsg`'s Cmd. A `PlayerReadyMsg` arriving in that window was adopted by the dead screen: `onReady` auto-played it and armed its frame pump, and since teardown does not fire twice the child lived on as a live orphan. The transcode-poll and up-next-countdown async chains shared the same unguarded shape, mutating the dying model on every late tick.
- **What:** a central tornDown guard is now the first statement of `handleMsg()`: once the screen is torn down it answers every message with `[$this, null]` — state untouched — and an arriving `PlayerReadyMsg` pays the debt `teardown()` could not: its child is `stop()`ped (latching `stopped` and closing the decoder, the real ffmpeg/ffplay door) instead of adopted. Both async arms the seat names route through `handleMsg()` (`upNextTickCmd()` ticks `UpNextTickMsg`, `transcodePollCmd()` ticks `TranscodePollMsg`), so a late tick now arms nothing and advances nothing; a second Esc/q on a dead screen can no longer emit a second `NavigateBackMsg`, and a late quality re-mint lands in the same arm and is stopped. `PlayerReadyMsg` is the only Msg in the repo carrying a live `Player`, so no other handoff path needs the same debt-payment.
- **Also:** `tests/Screen/PlayerScreenTest.php` gains three discriminating cases (each proven red without the guard): ready-arrival-after-teardown asserts same instance, null Cmd, `!isReady()`, `isStopped()` and `closeCount() === 1` — stop emitted, state untouched — plus transcode-poll-after-teardown arms nothing and up-next-tick-after-teardown does not advance. The S-playback-022 seed test `testAnAdvanceMintsTheSeedFromTheLocatedWindow` had been riding the leak — its back-step leg pressed `p` onto the instance `advanceTo()` had already torn down — so that leg now drives its own ready screen, mirroring the live law that each advance opens a fresh player. Full battery green: 7320 tests / 126768 assertions → 7323 / 126783 (+3, the new cases), 0 failures; `phpstan`, `cs` and `i18n:check` green. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the up-next hunt no longer re-walks the whole season after every advance (phlix-console-client__playback::S-playback-022 [console-playback-028]) — 2026-12-27

Bingeing a long season no longer re-fetches every season page each time the player advances: the next episode's "up next" hunt resumes where the previous episode's hunt resolved, so an advance costs at most two season page requests instead of the full walk.

- **Why:** [finding console-playback-028] `fetchSiblings()` is a sequential page walk from offset 0, and `advanceTo()` tore down the one screen that knew where the current episode sits in the season paging — the incoming player's hunt re-walked every page up to the successor's slot, so on a 1,000-episode season advancing from episode 501 cost 6 page requests (measured red) and the per-advance cost grew linearly with the season.
- **What:** a located window now states its paging position (`pageOffset`/`pageIndex` on `SiblingsLoadedMsg`), and the advance carries it across the screen swap: `advanceTo()` mints a `SiblingsHuntSeed` (a new `src/Media` value object that folds the leaving episode's page + index into the successor's/predecessor's page) and hands it through `PlayNextMsg` → `App::openPlayer()` to the incoming player. The seeded hunt opens on the memo page and verifies the episode id there — the seed is a hint, never an authority: a season reordered under the memo drops it and walks from zero exactly as before. A seeded hit at page opening pays one probe of the page behind for the predecessor the walk started past (the `p` key's item), so a seeded hunt never exceeds two season requests — the acceptance ceiling. The seed rides exactly the one hunt after the advance (consumed when the hunt is built) and is rejected outright for a different `parentId`.
- **Also:** `tests/Screen/PlayerScreenSiblingHuntSeedTest.php` pins the seed maths (mid-page, page-edge, season-start clamp), the seeded one-page hit, the two-request backward-probe shape, the stale-seed fallback walk, the one-hunt consumption law and the 1,000-episode acceptance shape (open walk 6 pages measured red; advance legs 1 and 2 season pages); `PlayerScreenSiblingsTest` pins the window's new coordinate stamp. The new `error_log` line for the backward probe joins the log-only-surface allowlist in `scripts/check-i18n-hardcoded.php`, rotating the guard census pin (`PINNED_GUARD_KEEPS` 284 → 285 and both dated `docs/i18n.md` totals) in the same commit as `tests/Docs/I18nGuardScopeTest.php` demands. `phpstan`, `cs` and `i18n:check` green; `phpstan-tests.neon` still reports the 28 pre-existing errors in files this step never opened. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — watch-group time stamps now wait for a fresh synchronized clock, and a command the socket drops no longer pretends it was sent (phlix-console-client__playback::S-playback-012 [console-playback-014/015/067]) — 2026-12-27

A host pressing play, pause or seek in a watch group now learns when the command never reached the relay instead of watching the group ignore it silently, the "Synced" line only appears once this console's clock has actually been re-measured, and outgoing `server_time` stamps ride only a fresh synchronized clock.

- **Why:** [finding console-playback-014] the four outbound stampers gated `server_time` on `getSampleCount() > 0` alone — `getSampleAgeMs()` had zero consumers — so after a sleep, a frozen timer tab or a silently dead sync lane the senders kept stamping a fossil offset with full confidence, anchoring the room to a skew nobody had re-measured; a fossil stamp is the same lie as an untrained one. [finding console-playback-015] `sendPlay`/`sendPause`/`sendSeek` wrote the frame and returned `SENT` without ever reading `send()`'s bool (contrast `reportPosition`, which pinned `=== true`), so a full buffer or a closed-but-non-null socket reported success while the group never heard, and PlayerScreen discarded the outcome anyway. [finding console-playback-067] the remote-command play/seek arms stamped the status line 'Synced' unconditionally — a claim about the local clock the estimator had not earned.
- **What:** `TimeSync::isTrained()` is the one trained-clock predicate: an accepted sample exists AND the newest is younger than `TRAINED_SAMPLE_MAX_AGE_MS` (60 s — two 30.0 s TIME_SYNC heartbeats, the reference client's `UNANSWERED_PING_DEGRADE_THRESHOLD = 2` degrade policy, which SPEC §5 leaves to client policy; the bound is inclusive). All four stampers (`reportPosition` + the play/pause/seek trio) now omit `server_time` unless it answers true — absence is legal, M-SYNCPLAY-12, the server's `?? time()` arm owns a missing stamp — and `SyncPlayService::isClockTrained()` exposes the same predicate to the UI, where the remote play/seek badge arms honest down to 'Syncing…' instead of claiming 'Synced' over an untrained or fossil clock (playhead adoption is untouched). The trio honours the write: anything but `true` from `send()` (false, or null from a partial write or the null-connection `?->`) returns the new `SyncPlayControlResult::SEND_FAILED`, whose translated wording (`syncplay.send_failed`, all seven catalogs) PlayerScreen surfaces as an error toast from every broadcast call site — the local toggle/seek still happens, only the lost broadcast is announced.
- **Also:** `tests/Unit/Api/SyncPlay/SyncPlayTrainedClockStampGateTest.php` pins the predicate at the bound edge, the stale-key-ABSENT arm on all four senders, the fresh-stamp arm and both refused-write arms (mutation check: dropping the bool check reddens six of them); `tests/Unit/Screen/PlayerScreenSyncPlaySendSurfaceTest.php` pins the toast surface over a refusing socket and the badge gate untrained/trained/fossil. `phpstan`, `cs` and `i18n:check` green. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Added — quitting mid-download now cancels it cleanly instead of leaving a half-written file behind (phlix-console-client__playback::S-playback-009 [console-playback-009]) — 2026-12-27

Closing the console while a title is still downloading no longer leaves a stray fragment in the download directory: the transfer is torn down on the way out, its partial file removed, and the completed downloads you already have are untouched.

- **Why:** [finding console-playback-009] `DownloadService::download()` handed back a bare promise with no way to stop the transfer — the service had a complete fail-closed funnel for every *accident* (stalled body, short write, cap breach, dead stream, a synchronous throw out of the handler) but no door for an *intentional* stop, and `App::teardownForExit()` walked only `Teardownable` screen frames and the now-playing audio, so a quit with bytes in flight abandoned a live response stream and an open `'<name>.tmp.<hex>'` for the next boot's age-gated sweep to reclaim an hour later.
- **What:** the promise `download()` returns is now a cancel handle. A `Deferred` canceller routes `cancel()` into the same `$fail` funnel every transport failure already uses, so a mid-stream cancel closes the idle timer, `fclose`s the handle, unlinks the temp file, rejects the caller exactly once and destroys the body — and because the funnel's `$settled` guard and the data listeners' early return are already in place, bytes that arrive after the cancel write nothing. A cancel that lands *before* the response headers settle the caller in the canceller itself and leave an armed marker the late handler checks first, so the refused response is closed unread and no temp file is ever minted. After settlement `cancel()` is inert, as react's own contract promises. On the exit side the service keeps a static in-flight registry (keyed by the source promise's object id, dropped by a `finally` observer, so it never outgrows the transfers actually running) drained by the new `DownloadService::cancelInFlightDownloads()`, which `teardownForExit()` calls ahead of the exit-report drain and the `Teardownable` walk — every quit path shares that one method, so the signal arms and the cooperative exits all get the same order. Settled downloads are already out of the registry, which is what keeps a finished file safe.
- **Also:** the new `download.cancelled` refusal sentence rides the catalog in all seven locales, so the rejection a cancelled caller sees is localized like the other sixteen. `tests/Download/DownloadServiceCancelTest.php` pins the four legs the acceptance asks for: mid-stream cancel (one rejection, stream destroyed, no `.tmp`, no resumed writes), pre-headers cancel (no file minted, late response blinded), post-settlement cancel (inert, published file intact) and the exit sweep (in-flight cancelled, completed file untouched). The manual's Downloads section still says there is no *cancel key* and that navigating away does not stop the transfer — both remain true: this step adds process-exit teardown, not an in-app affordance. `phpstan` (src level 9), `cs`, `i18n:check` and the tests config report nothing new. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — an audiobook's clock now keeps up with real playback, and a voice that stops mid-book ends the session honestly (phlix-console-client__playback::S-playback-007 [console-playback-007]) — 2026-12-26

Listening to an audiobook through the console no longer leaves the displayed time behind the narration after the terminal hiccups, and when the audio process dies on its own the bar stops pretending the book is still reading.

- **Why:** [finding console-playback-007] `AudiobookSession::ticked()` advanced `positionMs` by exactly 1000 per timer tick, while its sibling `MusicSession` (:38-42, :63-76) had already been anchored to hrtime deltas — so every stall of the event loop and every coalesced timer drifted the shown position and the throttled resume POST behind the audio it claimed to track. Nothing detected the child's death mid-session either (the vendor `AudioPlayer::onExit` seam had zero subscribers in `src/`): completion was reported honestly only when the exit happened to land beside a tick, which is the dead-player hazard filed as ASYNC-006 for this session. The interface and `AudiobookTickMsg` docblocks described the anchor behaviour as the shared law while the audiobook arm implemented the nominal one.
- **What:** the MusicSession idiom is ported to the millisecond scale. The session carries a monotonic anchor (`$anchorNs` / `$anchorPositionMs`, re-captured by `reanchor()` on every position, pause and epoch change; no anchor at all while paused, so a pause gap never counts) and `ticked()` takes `max(+1000ms floor, anchor + elapsed)` — a stalled loop catches the playhead UP and a healthy 1 Hz chain still lands exactly on the floor. The clock is a constructor seam (`$positionClock`, production `hrtime(true)`), matching the music twin. For child exit, the session owns a fire-once notice cell (`$childExitSeam`, readonly so every clone of the chain shares it) exposed as `childExitSeam()` for the vendor's `$onExit` argument, and `childExitCode()` also reads the same sighting the vendor fires that notice from — a started, no-longer-playing child on a chain that is neither paused nor torn down — so the death is observed even when the player was built by a foreign factory. Once a code is recorded, `ticked()` returns the session unchanged (no advance, no throttle count: the death-point position is the last thing ever saved) and `endReached()` answers true, which is what makes the existing final-report arm honest instead of optimistic. A parent-initiated `pause()`/`stop()` is deliberately not a child exit — the vendor's own law — so the paused case stays resumable.
- **Also:** `NowPlayingSession::ticked()` and `AudiobookTickMsg`'s docblocks no longer claim the audiobook counts nominal +1000ms, and the `AudiobookSession` class docblock now states the anchor and exit laws in the same words as the music twin. `tests/Audio/AudiobookSessionTest.php` gains the scripted-clock legs (stall catch-up, healthy-chain floor, no double-billing, no backwards move, pause-gap exclusion, seek re-base exactness) and the exit legs (seam freeze, notice survives the clone chain, first code wins, honest end from the fallback sighting, -1 for a signal death, pause and teardown and never-spawned are not deaths, seam shape is vendor-callable). The default test session now injects a clock frozen at zero so the whole existing suite advances on the floor deterministically instead of inheriting wall time — the same load-flake class `PlayerScreenTest` has been recorded for. `phpstan` (src level 9), `cs` and `i18n:check` green; `phpstan-tests.neon` still reports the 24 pre-existing errors in files this step never opened. The vendor-level `$onExit` argument at the player construction site lives in `src/App.php`, which this seat holds read-only — `childExitSeam()` is ready for that one-line hand-off. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the dev docs now open with a plain-English glossary of estate jargon, and review ids left the explanatory prose (phlix-console-client__once::S-cononce-042 [console-once-057]) — 2026-12-26

A newcomer reading the developer guide no longer has to guess what a "law" convicts, what an "SSOT" owns, or which download slot a "PHAR-slot" is: the terms are defined in one place, and the guide points there.

- **Why:** [finding console-once-057] the dev docs used estate jargon ("law", "SSOT", "posture", "rail", "PHAR-slot") as load-bearing prose for readers who had never seen the estate, scattered bracketed review-step ids through explanatory sentences, and let the architecture ASCII diagram drift out of column alignment.
- **What:** new `docs/dev/GLOSSARY.md` defines the five named terms (plus pin, ledger, ratchet, estate, hand port) with each definition carried by shipped code or an existing doc; `docs/dev/client-console.md` links it up top, drops its inline `[S-shell-21]` / `[S-shell-015]` / `[phlix-console-shell-051]` / `[finding phlix-console-shell-029]` / `S-playback-11` / `finding console-admin-042` / `finding console-shell-021` citations from the Coding Standards and Debugging prose (the ids stay on the CHANGELOG ledger lines that already carry them), and rebuilds the architecture diagram with every box row exactly 67 columns and the connector notches aligned to the boxes below; `docs/dev/upstream-lifts.md` sheds its inline `(CU-047)` / `since M-CONSOLE-75` / `(review console-shell-001)` ids (the section headings' review attributions stay as ledger lines) and the directory-tree comment column is normalized to a single gutter.
- **Also:** docs-only — no `src/` or `tests/` file moved, so the `tests/Docs/` pins (boot signature, `--mode` lists, env census, diagram watch/run row and column alignment) all re-derive green against the rebuilt text. Full battery green before and after: 7262 tests / 126382 assertions, 0 failures. `phpstan`, `cs` and `i18n:check` green. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Added — library and detail cards now show how far into a title you already are (phlix-console-client__once::S-cononce-036 [console-once-049]) — 2026-12-26

Open your library or drill into a series and a title you started watching earlier carries a small progress bar under its poster, so "where did I leave off?" reads off the grid instead of needing the player.

- **Why:** [finding console-once-049] the server already ships resume state on list rows — `user_data.position_ticks` / `duration_ticks` are parsed onto `MediaItem::$resumePositionTicks` / `$resumeDurationTicks` by both `fromArray()` and `fromContinueWatching()` — and `PlayerScreen::fetchResume()` was the fields' **sole consumer**: the ratio never reached a card. `PosterCardFactory::fromMediaItem()` took an explicit `?float $progress` and nothing in the library/detail grid paths passed one (only the BrowseScreen continue-watching rail did, from its own `ContinueWatchingItem::progress()`), so a half-watched movie rendered identical to an untouched one.
- **What:** `MediaItem::resumeProgress()` turns the parsed ticks into a `[0, 1]` fraction, or **null** when there is no usable pair (absent, zero position, zero duration) — null is the "draw no row" signal, not an empty bar. `PosterCardFactory::fromMediaItem()` falls back to it when the caller passes no ratio, so every card built from a list row — `LibraryScreen::cards()`, `DetailScreen::childCards()`, `SearchScreen` — picks the bar up through the one shared adapter, and the BrowseScreen rail keeps its own authoritative number. The width cap and the `(30%)` label are the widget's (`PosterCard::render()` → `progressBar()`), unchanged.
- **Also:** `tests/Media/PosterCardFactoryTest.php` gains the with/without-resume render pair the acceptance asks for, including the no-layout-shift proof: a resume card is one line taller than a plain one, and a `PosterGrid` boxes both to the same `cellHeight()` (`posterHeight + 2`, the reserved progress row) so a mixed row still lines up. `docs/clients/console.md`'s feature list now names the bar. `phpstan` (src level 9), `cs`, `i18n:check` and `phpstan-tests.neon` report nothing new — the 24 errors the tests config prints live in `Api/ApiClientRefreshWedgeTest.php` and friends, files this step never opened. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the Stats screen asks the server for two things, not four, and the admin client keeps no rails nothing renders (phlix-console-client__once::S-cononce-022 [console-once-023, console-once-024]) — 2026-12-26

Opening **Stats** now fires two requests instead of four, and the typed admin clients carry no fetcher that no screen ever calls.

- **Why:** [findings console-once-023, console-once-024] `AdminMetricsClient::statsTopUsers()` / `statsTopMedia()` were reached only by `statsOverview()`, whose sole consumer `StatsScreen::body()` sums only `playback` and `storage` — the top-* answers were bytes fetched on every Stats load and every `r` retry and never painted, because the Dashboard's own top-users / top-media panels ride a different rail family (`AdminDashboardClient::dashboard()`). `AdminClient::traktStatus()` / `lastfmStatus()` had zero non-test callers estate-wide: no screen renders service link state, and the S-admin-21 part-2 disposition had already deleted the one-way disconnects those reads existed to preface, so the render-before-mutate pair was left rendering before nothing.
- **What:** the four unreachable fetchers are deleted with their tests. `statsOverview()` is now a two-leg fan-out (playback, storage), so `StatsScreenTest` scripts two legs per fetch instead of four; `AdminMetricsClientTest` loses the two top-* specs and `tests/Screen/AdminClientServicesStatusTest.php` is deleted whole. The root `AdminClient` sheds the `SERVICES` const and the private `serviceStatus()` fold, leaving it the server-control rails only. The admin e2e's services leg could not simply vanish — it is the one leg proving the root client survives a real socket — so it is retargeted at `browseFilesystem()`, the surviving rail, with a shaped `GET /api/v1/admin/fs/browse` payload added to `tests/stub/router.php` in place of the trakt-status one.
- **Also:** the server routes stay vendored in `tests/fixtures/server-route-manifest.json` (never hand-edited), so the manifest gate's 403 sweep still covers all four; three measured pins in `ServerRouteManifestGateTest` rotate with attribution (per-class anchors AdminClient 4→2 and AdminMetricsClient 8→6, sweep tokens AdminClient 2→1, `TOTAL_COMPARED` 216→212). README and `docs/clients/console.md` needed no wording change: neither advertised the pruned drill-downs — the README's "storage usage, top users, top media" row describes the **Dashboard**, which still renders all three. Full battery green before and after: 7266 tests / 126405 assertions → 7256 / 126369 (−10 tests, −36 assertions — all of them the deleted specs), 0 failures. `phpstan`, `cs` and `i18n:check` green. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — five success messages now speak the catalog's `<Verb>DoneMsg` action law, and the law is gated (phlix-console-client__msg::S-msg-005 [console-msg-005]) — 2026-12-26

Nothing about the shipped client changes — this is the message catalog's own grammar — but the rule "actions end `<Verb>DoneMsg`" can no longer be broken unnoticed: a new census arm in the catalog harness reddens if a Done-concept success carrier ever lands again under a foreign past participle.

- **Why:** [finding console-msg-005] the pairing arm of `MsgCatalogCrossReferenceTest` accepts a `FailedMsg` sibling only as `<Stem>LoadedMsg` or `<Stem>DoneMsg`, so five same-concept success carriers hiding under participles — `PlaylistCreatedMsg`, `FavoriteToggledMsg`, `LikeToggledMsg`, `WatchedToggledMsg`, `RecommendationDismissedMsg` — were invisible to it, pinning their five Failed siblings into `UNPAIRED_FAILED_STEMS` permanently (the header's "allowlists only ever shrink" law could never retire those entries), and unlike the nine documented `GRAMMAR_EXCEPTIONS` none carried an exception docblock note. `FavoriteRemoveDoneMsg` vs `FavoriteToggledMsg` was two shapes for one concept inside a single feature family.
- **What:** the five carriers are renamed to the Done form (`PlaylistCreateDoneMsg`, `FavoriteToggleDoneMsg`, `LikeToggleDoneMsg`, `WatchedToggleDoneMsg`, `RecommendationDismissDoneMsg`) across class, file and every emit/handle site (PlaylistsScreen, CollectionsScreen, DetailScreen, RecommendationsScreen, AppTest and the screen tests), the five stems are deleted from `UNPAIRED_FAILED_STEMS`, and a new `testDoneConceptCarriersNeverLandUnderForeignParticiples` census arm enforces the law: for any non-admin `<Stem>FailedMsg`, a `<Stem><Participle>Msg` whose participle is the -ed/-d form of the verb ending the stem is a Done-concept carrier under a foreign suffix and is convicted. Lifecycle announcements (`*StartedMsg`, `*JoinedMsg` — no Start/Join Failed sibling) and Admin* carriers stay outside the verb map, the same exclusions as the reason/message arms.
- **Also:** the harness header's (c) clause now records the Done law's history; `PlaylistCreatedMsg`'s `UNTESTED_ALLOWLIST` entry was retokened to the new name (it excuses arm (f), which the rename does not change). Mutation-proved: planting `ProbeFailedMsg` + `ProbeCreatedMsg` reddens the census arm where the pairing arm stays silent via the allowlist. The stale-entry rot guard (`testPairingAllowlistEntriesAreGenuinelyUnpaired`) now proves the five deletions — the renamed pairs pair under the Done arm. Full battery green before and after: 7265 tests / 126404 assertions → 7266 / 126407 (+1 test, the census arm), 0 failures. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the Msg catalog's "is it tested?" gate now reads code, not prose (phlix-console-client__msg::S-msg-010 [console-msg-010]) — 2026-12-26

Nothing about the shipped client changes — this is the test suite's own gate — but a message carrier can no longer look "tested" to CI just because some test file imports its class name or mentions it in a comment.

- **Why:** [finding console-msg-010] arm (b) of `MsgCatalogCrossReferenceTest` counted the bare word `X` anywhere under `tests/`, so an import line (`use ...\SessionStartedMsg;`) or a docblock sentence satisfied it — `SessionStartedMsg` and `SubtitleVttLoadedMsg` were "covered" on text alone — and there was no dispatch-site leg at all: a carrier nothing dispatches could pass the whole gate on prose. The S-msg-16 coverage guard in `AppDispatchMapTest` already proved the right pattern (`new X` / `->update(X`) for App map arms; it just never reached the catalog harness.
- **What:** `MsgScanner::mentionedMap` tightened from the bare word to code patterns — the S-msg-16 dispatch regex plus static access (`X::class`, factory calls) and `instanceof X` arms — and a new `MsgScanner::dispatchedMap` exposes the dispatch leg alone. `MsgCatalogCrossReferenceTest` gains arm (f): every carrier must be an `App::msgHandlers()` key OR have a real dispatch site under `tests/`, else sit in `UNTESTED_ALLOWLIST`; that allowlist became a designed map of carrier short name to finding token, seeded with the 88 measured carriers (the admin panels and the producer-side surfaces whose tests replay commands and assert what landed rather than hand-constructing envelopes), each entry pinned by `testUntestedAllowlistEntriesCarryFindingTokens` and a rot guard (`testUntestedAllowlistEntriesStillExcuseAnArm`) that forces an entry out the moment a carrier is both touched and dispatched — the list only shrinks.
- **Also:** mutation-proved — removing the S-msg-003 transcode tests' file (`tests/Screen/PlayerScreenTest.php`) reddens arm (f) and the tightened arm (b) naming `TranscodeStartedMsg`/`TranscodePollMsg`/`TranscodeStatusMsg`, and the two text-only carriers now measure `mentioned=false` under the code probe where the old bare-word probe said true. Full battery green before and after: 7263 tests / 126315 assertions → 7265 / 126404 (+2 tests, +89 assertions — one token pin per allowlist entry), 0 failures. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the "we can't play this directly, transcoding instead" path is now tested end to end (phlix-console-client__msg::S-msg-003 [console-msg-003]) — 2026-12-26

Nothing about the shipped client changes — this is the test suite's own coverage — but the transcode fallback a viewer sees when a title can't direct-play (start the server job, poll it, promote the finished HLS stream into the player) can no longer regress in CI unnoticed: the loop's real message traffic, its tick arm and its failure sentence are now pinned by tests.

- **Why:** [finding console-msg-003] `TranscodeStartedMsg` and `TranscodePollMsg` had zero genuine coverage — the test file's imports were their only occurrences under `tests/`, the scaffold `transcodeScreen(FakeTransport): array` (:1016 at finding time) had zero call sites, and the neighboring `testMissingStreamUrlFallsBackToTranscode` only asserted `instanceof Closure` on the returned command, so `startTranscodeCmd()`'s then-arm (:1818) never executed in any test. The fallback loop shipped untested while the repo's own "carrier is tested" gate passed on prose mentions.
- **What:** `transcodeScreen()` is finally wired, with two tests. `testTranscodeFallbackLoopStartsPollsAndPromotesTheCompletedMaster` drives the whole producer-side loop: a factory that genuinely throws on the direct-play URL lands a `PlayerPrepareFailedMsg` from `init()`; running the fallback's START command against mocked job JSON yields a real `TranscodeStartedMsg` (carrier built from the wire, not hand-rolled) whose ladder rung `rememberLadder` keeps; the incomplete job arms a real `TickRequest` whose `produce()` yields the `TranscodePollMsg` (the `testResizeRebuildLandsAfterDebounce` replay idiom), and dispatching it issues the status request whose completed job promotes the screen to the HLS master build — the scaffold's master-only factory proves the spawn reached the transcoded source. `testTranscodeStatusRejectionCarriesTheTranscodeFailedSentence` pins the poll's reject arm: a failed status request lands `PlayerPrepareFailedMsg` carrying `Lang::t('player.transcode_failed')`, and feeding it back over the latched `transcodeTried` ends the loop on the retryable prepare-failure frame.
- **Also:** all four acceptance legs (prepare-fail → Started lands; playable → player-cmd built; incomplete → `TickRequest->produce()` → Poll → dispatch → Status; reject → `transcode_failed` sentence) are covered, and both carriers now appear as real dispatch sites in the file. Full battery green before and after: 7261 tests / 126287 assertions → 7263 / 126315 (+2 tests, +28 assertions), 0 failures. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the test suite drives promises through one loud harness instead of 108 drifting copies (phlix-console-client__api::S-api-013 [console-api-014]) — 2026-12-26

Nothing about the shipped client changes — this is the test suite's own plumbing — but a future bug where a request never answers can no longer hide in CI: the shared harness fails the test naming the timeout it tripped, where the old copy-paste helper returned null and the failure surfaced somewhere far from the hang.

- **Why:** [finding console-api-014] `grep -rl 'function await' tests/` counted 108 files each carrying its own promise-driving helper, and the copies had drifted into ~20 shapes: the dominant bodies returned NULL when a promise never settled (a hung promise became a confusing type/null assertion error, or passed outright), some threw on rejection, some swallowed it, and the earlier partial cure (S-cadmin-014's `AwaitPromise`, 70 files) kept the null-on-timeout shape and quietly dropped the rejection Throwable.
- **What:** new `tests/Support/PromiseHarness.php` trait with five arms over one shared runner — `hAwait()` (tagged value-or-Throwable, the screen-command shape), `hResolve()` (value, rejection thrown), `hReject()` (rejection, failing if it resolved), `hOutcome()` (the explicit `[settled, value, error]` probe for the legs whose point IS a non-settling promise) and `hMsg()` (the AsyncCmd→Msg filter the four Screen wrappers shared) — and every driving arm fails the test with a reason on timeout (mutation-proved: a never-settling promise reddens, not nulls). All 108 copies are retired (`function await` census over tests/ is 0): 954 call sites renamed mechanically, `LogoutRevokeTest`'s by-ref `$error` legs became `hOutcome()` destructures, `BrowserTransportTlsTest`'s `awaitSettled/awaitValue` pair became `hOutcome/hResolve`, and the old `AwaitPromise` trait is deleted with its 70 users switched over. The runner cancels its safety timer on every exit path and skips the loop entirely when a promise settled synchronously — the store tests' deferred-persist law (`AuthStoreTest` "login must not block on the disk write") and the `AppPaletteUxTest` rejection leg (whose temp dir is now created in `setUp()` instead of riding a loop drain) pin both edges.
- **Also:** `AdminDeadlineTest` keeps its own `runLoop()` — a leg there deliberately asserts a promise still pending after a bounded spin, which is the harness's `hOutcome()` probe plus an explicit loop run. Full battery green before and after: 7261 tests, 0 failures (assertions 126310 → 126287; the −23 are the retired in-helper `assertTrue`/`self::fail` executions). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — sign-in, token and hub errors now speak your language instead of English (phlix-console-client__api::S-api-005 [console-api-006]) — 2026-12-26

On a German, Spanish, French, Italian, Portuguese or Japanese console, a rejected sign-in refresh, a 401 subtitle fetch, a server-switched-during-login error and the hub's off-hub refusals now show the translated sentence instead of raw English — and the CI i18n guard now watches the two core API clients, so a future hardcoded error message in them fails the build.

- **Why:** [finding console-api-006] six raw-English literals bypassed `Lang::t` on the two files' error paths — `ApiClient`'s `AuthError('No refresh token available')`, `AuthError('Unauthorized')` and the two interpolated `parseAuthBundle` sentences (`"Server changed during {$operation}"` / `"Server returned an invalid token bundle during {$operation}"`, with the `'login'`/`'registration'`/`'token refresh'` operation labels themselves raw), and `HubClient`'s five server-origin refusal `ApiError`s. They reach toasts through the ExceptionSentences path, surfacing untranslated English under every non-en locale; `scripts/check-i18n-hardcoded.{sh,php}` pinned neither file, so the gate could not catch the drift.
- **What:** every raise site now routes through `Lang::t` — the three operation labels became catalog rows (`api.operation_login`/`_registration`/`_token_refresh`) interpolated into the two new sentence keys (`api.server_changed_during`/`api.invalid_token_bundle_during` with `{operation}`), alongside `api.no_refresh_token`, `api.unauthorized`, `api.hub_invite_unreachable` and `api.hub_federation_unreachable`. All 9 keys landed in one commit across all seven catalogs (every-or-none law), placeholder tokens identical. The guard enrolls both files in a new hand-pinned `$apiCoreFiles` group (the `$coreFiles` law — the rest of `src/Api` stays with its own waves), `Accept` joined `$knownTechnical` with the other protocol constants, and the 13 remaining flagged literals in `ApiClient.php` (log-only `error_log` prefixes, previous-chain size/decode/type diagnostics, the `setLike` invariant sentence, the `createSession` wire-payload default) ride the ratchet with per-row reasons. `HubClient.php` measures zero flags after the conversion.
- **Also:** the guard's emitted pair rotated 141/271 → 143/284 in `tests/Docs/I18nGuardScopeTest.php` (`PINNED_GUARD_*`), the two dated snapshots in `docs/i18n.md` and its scope sentence, with a new core-API class row in the Guard Keeps ledger and a sixth-group pin test. The five message pins in `tests/Api/ApiClientTest.php` rotated from the measured red to `Lang::t` comparisons. Full battery green before and after: 7260 tests, 125690 assertions, 0 failures. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the terminal redraws the same screen faster: theme colors, pasted text and genre chips stop recomputing per frame (phlix-console-client__shell::S-shell-032 [console-shell-032]) — 2026-12-26

Nothing about the look changes — every frame renders byte-for-byte as it did before — but a repaint now reuses the theme's styled colors instead of rebuilding them, a paste into a text field stops splitting a whole clipboard into characters just to throw most of them away, and a library filter row with many genre chips measures its window in one pass instead of one per candidate width. The saving is per-frame work, which is what an animated console spends most of its time on.

- **Why:** [finding console-shell-032] three per-frame hot paths redid arithmetic whose answer cannot change between frames: `Theme`'s style factories (`brandStyle`/`statusStyle`/`widgetStyle`/`avatarStyle`) minted a fresh immutable `Style` graph on every call and the App's `baseView()` chrome path reaches them on each repaint; `pasteAsKeys()` ran `mb_str_split()` over the ENTIRE sanitized payload and only then `array_slice()`d it to `MAX_PASTE_REPLAY_KEYS`, so a hostile 1 MiB chunk minted a million-rune array to discard; `FilterBar::windowRange()` re-summed a chip-width slice for every viewport it tried, which is O(n²) over the facet strip.
- **What:** the four style factories now route through one memoized graph node keyed on a scope (`Style::defaultProfile()` + the colour-suppression verdict) and the node's palette bytes, so N frames build each node once and a hit hands back the identical `Style` — safe to share because `Style` is immutable. The fail-loud boundaries stay OUT of the cache: `widgetRole()`'s unknown-role throw, the negative-slot guard and the ramp lookup all still run and convict on every call, and a refused build never enters the map. The avatar graph keys on the picked HUE, not the raw slot, so a cast row of hundreds of `crc32` slots costs six graphs. The paste path slices to the cap with `mb_substr()` (encoding pinned, codepoint-exact) BEFORE splitting, so `mb_str_split` only ever sees the ≤ 4096 runes the replay can use. `windowRange()` builds a prefix-sum table over `[chip width + one joiner]` and prices a window as `prefix[last] - prefix[offset] - 1`, an O(n) walk.
- **Also:** three new pins. `tests/Unit/Ui/ThemeStyleGraphMemoTest.php` — the counter test the acceptance names (40 factory calls across 20 frames build exactly two graphs), plus object-identity on a hit, the reversed-cursor variant staying its own node, the six-hue avatar law, guards still convicting twice with nothing built, a `NO_COLOR` flip landing on a different scope so no stale look survives an environment move, and a catalogue ghost row hitting the Nocturne graph byte-for-byte. `tests/Ui/FilterBarWindowEquivalenceTest.php` — the equality fixture: the legacy slice-and-sum implementation re-spelled verbatim and demanded to answer the SAME `[from, to)` range as the prefix-sum walk across 161 legs (counts 1/2/5/12/30, every cursor position, budgets 0→500, and wide-glyph chips so the sums stay display-cells, not codepoints). A new `AppPasteTest` leg pins the cap cutting on codepoint boundaries. Every pre-existing chrome, palette and suppression pin passed unchanged, which is the golden-frames-identical half of the acceptance. Full battery green before and after: 7260 tests, 125690 assertions, 0 failures (baseline 7093/121416; +167 tests are this step's legs). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a config refused for carrying a newer schema can no longer be saved over (phlix-console-client__shell::S-shell-037 r1 [console-shell-036]) — 2026-12-26

When `config.json` is written by a newer console, this client now refuses to save over it as well as refusing to read it as its own — the user's newer settings stay byte-intact on disk instead of being replaced by defaults the first time the wizard writes a file.

- **Why:** [r1 critical, console-shell-036] the load refusal minted an instance with defaults and NO merge baseline, and `save()` had no guard: `mergeOntoDisk()` reads a null baseline as "every section changed" and published the whole default document over the newer file. One `save()` — reached trivially, since a refused boot has no server so the setup wizard's first add calls it — silently down-migrated the user's settings, the exact hazard the step exists to prevent; the read half was cured, the re-save half was not, and the shipped CHANGELOG/dev-guide lines promised the opposite.
- **What:** `save()` now throws on an instance carrying a `ConfigSchemaTooNew` load error, before any directory or file is touched, naming the refused and known versions. The `loadError` already rides every `with*` copy, so the wizard's `withServerUrl(...)->save()` path is convicted by the same guard.
- **Also:** new `ConfigTest` leg `testSchemaRefusedInstanceRefusesToSaveOverTheNewerFile` proves refused-load → `save()` → the newer file survives byte-exact, on the instance, on the wizard copy, and on an alternate path; the class docblock and the dev guide's schema paragraph now disclose the write-seam half. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Added — the config file now carries a schema/version marker (phlix-console-client__shell::S-shell-037 [console-shell-036]) — 2026-12-26

Every saved `config.json` now leads with a `schema` version number, so the file says which shape it is; a config written by a NEWER console is refused with a clear boot/doctor warning instead of being read as if it were this client's format, and it is never rewritten down.

- **Why:** [finding console-shell-036] the config document carried no version, so a future format change would have no marker to branch on and an older client would silently read (and then re-save) a newer document as its own — a silent down-migration of the user's settings.
- **What:** `Config::SCHEMA_VERSION = 1` is stamped as the leading `schema` key of `document()` and joins the pinned `SECTIONS` set (so the shell-008 merge law carries it and key-drift still refuses at the write). `load()` reads an absent or JSON-null marker as the pre-marker v1 shape and stays silent; a marker higher than `SCHEMA_VERSION` returns defaults plus a new `config.load.schema_too_new` `LoadFailure` (params path/found/known) and returns before any migration write-back, so the newer file is left untouched. A marker that is not a positive int is named on the existing `$ignored` loud-key list — a junk value is not a version claim, so the rest of the document still loads.
- **Also:** the machine sentence ships in all 7 catalogs (de/es/it informal, fr formal, per the CON-S20 register law); the manual's `config.json` row and the dev guide disclose the marker and the no-down-migration rule; `ConfigVocabularyDocsTest::PERSISTED_KEYS` grows `schema`. New legs in `ConfigTest`: the saved document stamps `schema = 1`, `document()` publishes exactly the pinned key set with the marker leading, a golden v1 fixture round-trips through save/load byte-stably with the key present, an absent marker loads as v1 silently and is stamped on the next write, a JSON-null marker is the explicit default, a higher-than-known marker fails loud with the sibling disclosure and leaves the file untouched, and a junk marker is an ignored key rather than a version claim. Full battery green before and after: 7092 tests, 121406 assertions, 0 failures (baseline 7085/121323). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the retry queue no longer keeps a live sign-in token in the config file (phlix-console-client__shell::S-shell-011 [console-shell-011]) — 2026-12-26

A pending server-token revocation no longer writes the bearer itself into `config.json` — the file backups and shares are made of — so a signed-in session's credential cannot leak through a config copy; the queue row names its bearer by a one-way fingerprint and the secret stays in the owner-only token vault.

- **Why:** [finding console-shell-011] `pending_revocations` rows embedded the live `access_token` in the main config file, outside the 0600 + rotation discipline `TokenStore` keeps its entries under, and visible to any config backup or share. The seat's law: rows store `{server_url, token_ref}`, the boot drain resolves the secret from the vault, a row whose vault entry is gone is dropped with a disclosure, and a pre-existing raw row is honoured once and rewritten.
- **What:** the row shape is now `{server_url, token_ref, added_at}` with `token_ref` the SHA-256 of the bearer. `TokenStore` gained the parked-secret side of the vault (`fingerprint`, `parkRevocation`, `revocationSecret`, `dropRevocations`, a `revocations` document section that is absent when empty and merged through the same lock-serialized read-merge-write as the session map, with per-entry rot counted into the existing `token.load.dropped_entries` machine code). `Config::load()` honours a raw fossil row exactly once — the bearer rides an instance-only map, never the rewritten file, and the rewrite rides the shell #008/#010 on-the-spot write-back law — and `document()` funnels every row through the reference shape at the write, so no save path can put a bearer in the file. `App`'s queue sites park the secret before writing the row; the boot drain resolves each row's bearer (vault first, honoured fossil second — a fossil whose revoke stays retryable is parked for the next boot), dials it, drops un-resolvable rows with a new localized warning (`boot.revocation_lost_one/_many`, all 7 catalogs), and retires the parked secret of every row that leaves the queue.
- **Also:** the manual's `config.json`/`token.json` rows disclose the new custody; the i18n guard keeps list carries the two new log-only prefixes (census rotated 268 → 271). New legs: the drain dials the vault secret behind the row and no bearer ever appears in the config bytes (the acceptance grep), a queue write leaves only the fingerprint while the vault holds the secret, an orphan row is dropped with its warning, a raw fossil is honoured once and rewritten with its retry parked, a settled row retires its parked secret, the write funnel rejects raw rows from any caller, and `TokenStoreTest` pins the section's merge/no-op/rot/silence laws. Full battery green before and after: 7085 tests, 121323 assertions, 0 failures (baseline 7067/121158). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a config save no longer erases settings another running copy just wrote (phlix-console-client__shell::S-shell-008 [console-shell-008]) — 2026-12-26

When two copies of the console are open at once, changing a setting in one no longer silently reverts a change the other one saved in between: config writes now merge with the file on disk section by section instead of overwriting the whole document.

- **Why:** [finding console-shell-008] `Config::save()` published the whole document built from the in-memory copy this instance loaded at boot, so a field another process wrote after that load was clobbered on the next save (writer A saves theme, writer B — loaded before A — saves slideshow_interval, and A's theme is gone). The revocation queue had worked around the law at the call site (`App::persistQueuedRevocation` re-loads before mutating); the seat moves the law into save() itself.
- **What:** save() now re-reads the on-disk document INSIDE `AtomicJsonPublisher::locked()` and merges per section — a section that differs from the baseline load() captured wins, an untouched section takes the disk value. load() keeps the raw honoured document as that baseline and every `with*` copy forwards it, so the mutation path keeps its changed/unchanged signal. The merge iterates only the new `Config::SECTIONS` — the pinned document() key set — so the legacy `server_url` fossil load()'s migration consumes can never be resurrected from disk, and a document() that drifts from SECTIONS refuses LOUD at the write instead of silently dropping a section from the file. An instance that never read a file (fresh defaults, a directly constructed copy) still publishes whole-document: load()'s migration write-back and every from-scratch write keep their exact old behaviour.
- **Also:** new `tests/Config/ConfigConcurrentSaveTest.php` — seven legs including the acceptance's real two-process writer (a spawned child saves the theme; the parent's stale copy then saves the interval; the final document carries both), in-process staleness, per-section last-writer-wins, the fossil non-resurrection pin, the pinned key-set pin, the revocation RMW precedent riding the new law, and an undecodable disk document being replaced rather than half-merged. The mutation proof ran: publishing the document without the merge reddens exactly the three merge-law legs. Full battery green before and after: 7067 tests, 121158 assertions, 0 failures (baseline 7060/121131). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — quitting the client now actually delivers the exit watch reports it composes (phlix-console-client__shell::S-shell-004 [console-shell-004]) — 2026-12-26

When you quit while something is playing, the final "where you stopped" report and the watch-session close are no longer built and thrown away at the door: the quit path hands them to the program's dispatcher before the loop dies, so the server sees your last position and a closed session instead of a watch left hanging open.

- **Why:** [finding console-shell-004] `App::drainExitReports()` invoked each screen's exit-report Cmd and dropped the return value. Every exit report is a `Cmd::promise()` factory: the invocation issues the request AND returns a fresh `AsyncCmd` — the handle `Program::dispatch()` arms on the loop (settle → dispatch, reject → ExceptionMsg). Discarding it threw the second half away, so on every teardown the report's async arms never reached a dispatcher (the in-session Esc path composes through `Cmd::batch` into the RUNNING loop and does deliver — the asymmetry is what the finding pinned).
- **What:** each factory result now rides a new `deliverExitReport()` — the live run delivers through the Program's public `send()` front door (its AsyncCmd arm attaches generation-guarded on the loop, or buffers pending when the loop already stopped), and a new `withExitReportDispatcher()` seam lets a unit leg RECORD the delivery instead of watching it enter a loop the test never starts. The seam is threaded through `copyDefaults()`/`COPY_KEYS` like the runtime-only `exitSignalProgram`, so the copy that answers the quit is the copy that delivers. `PlayerScreen::exitReportCmds()` keeps its shape — the seat's "or the drainer attaches the factory result" leg — since its closures already return the `AsyncCmd`s; the drainer now uses them.
- **Also:** two new legs (`testExitDrainAttachesThePlayerReportCmdsToTheDispatcher`, `testExitDrainAttachesTheAudiobookSaveCmdToTheDispatcher`) prove the reports reach the dispatcher on the quit path and await each attached promise; the mutation proof ran: dropping the attach back to a bare invoke reddens exactly those two legs (the pre-existing request-count legs stay green, which is the finding's point — issuing the request was never the missing half, delivering its handle was). Full battery green before and after: 7060 tests, 121131 assertions, 0 failures (baseline 7058/121115). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the terminal-restore tests now boot the real launcher and pin a clean exit code (phlix-console-client__shell::S-shell-002 [console-shell-002]) — 2026-12-26

The checks that prove phlix hands your terminal back after it is killed could not start the real command, so they exercised a hand-built copy of it instead; now they run `php bin/phlix run` itself under a real pseudo-terminal, and one of them additionally requires a clean exit code 0, so a launcher that fails to boot — or dies on the way out — reddens the suite instead of passing unseen.

- **Why:** [finding console-shell-002] `TerminalRestoreTest::bootScript()` assembled its own Program/App wiring because the bin's S-shell-09 colour-install line TypeErrors on a vendor enum boundary — a breakage the docbank held as "OUTSIDE this step's file scope" — so the PTY legs proved the vendor restore chain while never touching the launcher's own boot path, and no leg pinned a positive clean exit (a `assertNotSame(2, ...)` shape lets a crash at exit 1 pass). S-shell-001 (df7838a) bridged that boundary with `->toCore()`, which made the bypass stale.
- **What:** `bootScript()` now answers the real command line (`$PHPI "$PHLIXBIN" run < /dev/tty`, fed through the session environment), the scratch `pty-boot.php` fixture and the bank-breakage prose are gone, and a new `testCooperativeCtrlCQuitExitsZeroWithTheTerminalRestored` leg writes a literal Ctrl-C byte into the `script(1)` session once raw mode is proven, asserting `S13EXIT=0` (a positive pin, not a "not 2") alongside the cooked/echo/cursor-show restore checks. The TERM/INT/USR1 legs keep their laws (143 / 130 / stranded) and now carry the bin's own code.
- **Also:** the seat's other half is already true on disk and files no change: `BinPhlixTest`'s boot-gate pin asserts the CORRECTED line (`Style::setDefaultProfile(Theme::detection()->toColorProfile()->toCore());`, matching `bin/phlix:1158`, re-pinned by S-cadmin-016/589296e) and S-cadmin-001/3d9e99b added a positive rc=0 PTY boot smoke there. Full battery green before and after: 7058 tests, 121115 assertions, 0 failures. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — superseded async answers are dropped by one shared ticket law instead of three hand-rolled counters (phlix-console-client__screens::S-screens-029 [console-screens-031]) — 2026-12-26

When you page through photos or hit `r` while a fetch is still in flight, the late answer is now refused by the same rule on every screen — one small `Ticket` value object that owns "advance the epoch" and "is this tag still current?" — instead of three screens each re-spelling the arithmetic on raw integers. Nothing visible changes today; what changes is that the stale-arrival bug class has one home to be wrong in, and a guard test refuses new hand-rolled counters in `src/Screen`.

- **Why:** [finding console-screens-031] the stale-arrival epoch discipline existed in three hand-rolled dialects — PhotoViewerScreen's raw `int $gen`/`int $slideEpoch` bumped with `+ 1` and compared with `===`, StatsScreen's raw int riding inside an ArrayObject bag read through `(int)` casts, and GridSweep's private `readonly int $generation` behind its own `isCurrent()` spelling. Every re-spelling was a fresh place for an off-by-one or fail-open comparison that lets a superseded arrival paint.
- **What:** new `src/Screen/Ticket.php` — an immutable epoch counter with `start()`, `next()`, `value()` and `holds(?int)` (carrying GridSweep's untagged-is-always-current doctrine [phlix-console-screens-025] as the shared law). PhotoViewerScreen now holds two Tickets (its `gen()`/`slideEpoch()` accessors keep returning the raw tags the wire messages carry, so every existing pin holds), GridSweep's state field is a Ticket whose `isCurrent()`/`generation()` delegate to it, and StatsScreen's fetch cell stores the live Ticket instead of a raw int — attribution reads `$this->liveTicket()->holds(...)`.
- **Also:** new `tests/Screen/GenerationTicketGuardTest.php` bans raw `int` generation/epoch-named property declarations in `src/Screen` (the three unified files are absent from the map by construction, so any regression reddens it) and ratchet-pins the nine screens still hand-rolling counters outside this seat's Files list (Music/ArtistAlbums/MusicArtists/Audiobooks `$generation`, Cast/AdminLibraries `$pollEpoch`, AdminLogs `$followEpoch`, DetailScreen `$downloadEpoch`, BrowseScreen `$mostWatchedGeneration`) — debt retired deliberately, one count-shrink per cure. Scope tripwires rotated with the new file: `scripts/check-i18n-hardcoded.php` enrolls `Ticket.php` (guard 140→141 files, `docs/i18n.md` dated figures and the pin rotate together), `docs/dev/client-console.md` tree comment 96→97, and `GridSweepParityTest`'s sole-declaration pin follows the planner's new `Ticket $ticket` shape. The method-census walker re-ran clean: no `ScreenConcernSingleSourceTest` family gained, lost or re-hashed a member. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — opening Browse no longer fetches every off-screen poster at once, and a burst of poster arrivals repaints once instead of per card (phlix-console-client__screens::S-screens-016 [console-screens-017, console-screens-018]) — 2026-12-26

When the Browse home loads (or 'R' refreshes it), the console used to queue a fetch for EVERY card of EVERY rail — the shelves below the fold included — so the opening burst was the app's largest single fan-out, and each arriving poster forced its own full re-render of the screen. Now a freshly landed rail fetches only its visible window plus one row of overscan, an off-screen rail idles until you first scroll to it, and a burst of arrivals applies in one coalesced pass per tick — the same window law the grid screens already honor.

- **Why:** [findings console-screens-017 Medium, console-screens-018 Medium] `loadPostersFor()` walked the whole `Rail` on every landing (five boot legs plus each shelf page), skipping the `GridSweep` overscan law the grids obey, while the `PosterLoadedMsg` arm rebuilt (clone + rail `withCard`) the screen for every single arrival — O(arrivals) full state passes where one batched update per tick would do.
- **What:** the rail fill rides `GridSweep::fillBatch` through a transient `PosterGrid` laid out at the rail's own render geometry (`railFillGrid()`), with the `PosterFetchPolicy` predicate as the fillability rule — Browse joins the queue-time adopter family. A per-rail fetched-window pin (`railWindows`, the grids' `needsFetch` dedup law keyed per rail) makes a card-cursor move inside the window queue nothing, and walking past its edge queues the new window. A landing OUTSIDE the painted window marks the rail deferred (`railsDeferred`) and queues nothing; the set drains on the first rail move, ←/→ window slide, 'u' jump or `WindowSizeMsg` re-anchor that reveals it. Arrivals buffer (`posterQueue`) and apply in one pass on a new `BrowsePosterFlushMsg` tick (1/60 s, re-armed per arrival — the toastTicking law), with `posterFlushes` as the paint-counter seam the acceptance pins.
- **Also:** four new pins in `BrowseScreenTest`: the window+overscan fan-out (an 18-card rail queues exactly 10 fetches), idle-until-first-shown with the deferred drain, a three-arrival burst costing ONE flush on the counter, and the inside-window move dedup. Existing arrival pins (`testPosterLoadedFillsTheCard`, the continue-rail and digest-map pins, and both `PosterCardCallSiteTest` Browse pixel/marker pins) rotate to flush after buffering, and the test `runBatch` helper now unwraps NESTED batches — the shape the drain joins and the shape Program's `BatchMsg` arm dispatches recursively. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a decode failure on a quality rung the viewer picked by hand can no longer tear that rung down behind their back (phlix-console-client__playback::S-playback-053 r1 [console-playback-069]) — 2026-12-26

Picking 720p (or any rung) and then hitting a mid-playback decode failure used to be misread as the item's own expired direct-play link: the rescue ladder would silently rebuild on the fresh full-stream URL while the status row still said "720p". Now the rescue recognises it is playing a hand-picked rung and stays out of the way — the normal error path answers, exactly as before the rescue existed.

- **Why:** [S-playback-053 r1 major] the ladder's direct-play gate was `!transcodeTried`, premised on "a rung switch only ever happens while the fallback latch is set" — refuted by this repo's own S-playback-029 law: `applyQualitySelection()` deliberately clears that latch, so "not-yet-tried while on a rung URL" is reachable (fallback arms → viewer switches → decode failure).
- **What:** new `playedUrl` records the URL the live inner was built from whenever it is not the item's own `streamUrl()` — set at the three build-dispatch sites that mutate surviving clones (both transcode master builds, the quality switch) and cleared by `retryPrepare()` back to the direct-play state; `remintAfterDecodeFailure()` now gates on `playedUrl === null` instead of `!transcodeTried`, and its docblock carries the corrected law.
- **Also:** [r1 minor] the never-loops pin now answers the re-mint leg with an already-past `exp` (`SPENT_STREAM`), so the suspect check passes under either reading of "the errored URL" and the spent `decodeRemintUsed` latch stands as the sole decliner — the proof no longer rests on two indistinguishable causes. [r1 info, resize path] rebutted with citations: the vendor's `WindowSizeMsg` arm only stashes geometry and arms the debounce; the rebuild runs on `ResizeRebuildMsg`, which `PlayerScreen` forwards through the same `forwardToInner()` detector (`src/Screen/PlayerScreen.php:975-981`) — the decode-failure cure already covers the resize path. New pin `testADecodeFailureOnAHandPickedRungNeverFiresTheRemintLadder` fails against the old gate and passes against the new one. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a stream whose signed link expired mid-playback now quietly gets a fresh one and keeps playing where you were, instead of dying on an error (phlix-console-client__playback::S-playback-053 [console-playback-069]) — 2026-12-26

Long pauses and slow links can let the signed stream URL lapse while the video is open; when ffmpeg then dies on the dead link, the player used to fall straight onto the error row. Now the console notices the failure carries an already-expired signature, asks the server for a fresh URL once, re-opens the stream and seeks back to where you were — usually before you notice anything but a brief "Preparing…". Exactly one rescue is attempted per playback run: if the fresh link fails too, the normal error path takes over, so a genuinely broken stream can never loop the rescue.

- **Why:** [finding console-playback-069] the typed `FfmpegDecodeFailure` is converted vendor-side into an ended player carrying the sanitized sentence, and `PlayerScreen` adopted that failed inner verbatim — the server re-mints `stream_url` on every media-item read (`MediaItemController::show`), so an expiry lapse was failing the decode with a cure one GET away. The mobile client's rung (S-mnative-034) established the one-shot re-mint law device-side; this lands it on the console.
- **What:** `forwardToInner()` detects the fresh `failure === null → non-null` transition and offers it to `remintAfterDecodeFailure()`, which fires only on a direct-play of the item's own signed URL whose `exp` (unix seconds) has passed against a new `signedUrlNow` clock seam — non-suspect failures keep today's behavior verbatim. On acceptance the crashed child is stopped (no leaked ffmpeg), the last position is re-seeded through the existing `pendingSeek` rebuild seam, and one `GET /api/v1/media/{id}` re-resolve rebuilds on the minted URL via the existing `PlayerReadyMsg`/`PlayerPrepareFailedMsg` pair — no new message carrier. An echo/empty mint (same dead signature, refused host, or a failed fetch) falls through to the prepare-failure path, so the transcode fallback and the error frame stay the terminal law; the `decodeRemintUsed` latch never loops and is re-armed only by the viewer's explicit `retryPrepare()`.
- **Also:** `tests/Support/ArmingFailDecoder.php` is a new `FakeDecoder` double that dies like a crashed ffmpeg when a test arms it (explicit arming, because seek paths walk the frames too); `tests/Screen/PlayerScreenTest.php` gains four pins — single re-mint + recovery at the last position, second failure reaching the error frame with no third mint, a future-`exp` failure never re-minting, and the suspect check reading the clock seam. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — an old trickplay cache file is now refreshed instead of served forever, and the cache's hand-rolled parts are recorded as a settled decision (phlix-console-client__playback::S-playback-040 [console-playback-048, console-playback-060]) — 2026-12-26

Sprite-preview data cached on disk before the current format can no longer live in the cache indefinitely: the first read after an upgrade deletes the old file and fetches a fresh one, the same sweep an expired entry already got. Nothing visible changes on a current cache — entries written today carry their version and timestamp and serve normally.

- **Why:** [console-playback-060 Low] `diskEntryFresh()` validated the tv/ts envelope only when present, so a pre-envelope legacy blob (absent keys) loaded unchecked and, having no ts, was never TTL-governed — stale or corrupt legacy entries persisted forever. [console-playback-048 Medium] the inFlight coalescing, the tv/ts envelope and the 0700 dir-mode heal mirror upstream primitives (sugar-async AsyncCache, versioned-disk TTL, the estate cache-dir idiom) and needed a recorded posture.
- **What:** key-absent is now stale — a blob missing `tv` or `ts` is deleted and refetched like an expired one. The class header records the deliberate no-dep decision on the three primitives: AsyncCache models one live in-memory store aged by a running clock, while this cache ages a disk tier whose mtime is unusable, must resolve warm reads outside the fetch semaphore, and folds persisted blobs through the R-CONSOLE-09 host clamp — none of which the upstream shape carries; the shared-TTL-helper dedupe stays open on the board (S-playback-061).
- **Also:** `tests/Media/TrickplayCacheTest.php`'s legacy-blob pin rotates from "still serves" to "unlinked and refetched" (the acceptance the cure requires), and `TrickplayHostTrustTest::testTamperedDiskBlobReentersThroughTheSameClamp` now writes an enveloped blob so it still reaches the clamp arm — the clamp pin moves with the gate, it does not weaken. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a manual quality switch can no longer dead-end the player, and switching in the first seconds keeps your place (phlix-console-client__playback::S-playback-029 [console-playback-035, console-playback-077]) — 2026-12-26

Two rough edges on the quality picker are gone. After the player had to fall back to a server transcode once, picking a different quality by hand left the fallback's one-shot latch set: the rebuilt player's first hiccup then landed the terminal error frame even though a working stream existed seconds before — now an explicit switch re-arms the fallback, so the pick is recoverable. And switching quality a few seconds into a resumed title restarted the item from zero while the resume hint and watch-group anchors still believed the old position — now a switch anywhere the playhead has actually moved re-seeks the fresh player to where you were.

- **Why:** [findings console-playback-035 Medium, console-playback-077 Low] `applyQualitySelection()` stopped the working child and re-resolved, but `transcodeTried` was set once by the automatic fallback and never cleared on the manual path, so any later rung switch re-triggered the transcode guard and failed straight to the error frame. [console-playback-077] the rebuild's `pendingSeek` applied only above `RESUME_FLOOR` (5s) while `resumeApplied` was already true, so a 2–4s switch re-spawned at zero.
- **What:** `PlayerScreen::applyQualitySelection()` now clears `transcodeTried` on every explicit user switch (the automatic `onPrepareFailed` ladder stays sticky — only the viewer's own pick re-arms the fallback), and seeds `pendingSeek` for the rebuild when the pre-switch position is above zero AND either above `RESUME_FLOOR` or the resume has already been applied, so a switch inside the floor window keeps the position the overlay believes. The no-target close-menu-only path is untouched.
- **Also:** `tests/Screen/PlayerScreenTest.php` gains `testManualQualitySwitchAfterTheAutoFallbackReArmsTheFallback` (drive the auto fallback to a ready transcode stream, switch rungs, fail the rebuild's prepare — the fallback re-arms instead of landing the error) and `testQualitySwitchInsideResumeFloorKeepsTheResumedPosition` (resume to 60s, seek back to 3s, switch rungs — the fresh player lands at 3s, not 0, and the session dup-guard holds). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the up-next countdown now says how long, one back key is spelled one way everywhere, and three jargon rows speak plain language (phlix-console-client__playback::S-playback-017 [console-playback-022, console-playback-057]) — 2026-12-26

When an episode ends and the next one is about to start, the banner now counts down in seconds it can read — "starting in 7 seconds…", "starting in 1 second…" — instead of the bare "in 7…", in every language. The same `q/Esc back` hint now appears wherever the screen really accepts both keys (it used to advertise one key on some frames and both on others), a stalled download says "1 second" rather than "1 seconds", and the watch-group status, mark-as-watched and cast-discovery messages drop their clipped article and their engineering jargon.

- **Why:** [findings console-playback-022 Medium, console-playback-057 Low] the up-next banner interpolated `UP_NEXT_COUNTDOWN` into `'starting in {seconds}…'`, so six of seven locales rendered ambiguous digits on the auto-advance promise (only `ja` carried a unit), while `download.stalled` baked a fixed plural into `'for {seconds} seconds'`. [console-playback-057] three user-facing back hints spelled one affordance three ways — `player.hint_back` '  q back', `player.esc_back` 'Esc  back', `cast.hint_back`/`recommendations.hint` 'q/Esc back' — although `PlayerScreen`, `CastScreen` and `RecommendationsScreen` all bind Esc AND q/Q, so a lone-key row under-publishes what the screen accepts; `syncplay.status_not_in_group` dropped its article, `player.mark_watched_failed`/`player.transcode_failed` read as terse fragments, and `cast.discovery_failed` blamed a 'cast backend' — transport vocabulary on a failure line a viewer with no devices sees.
- **What:** one copy pass across all seven catalogs. The countdown rows split into `player.up_next_banner_one`/`_many` and `download.stalled_one`/`_many`, the house `_one`/`_many` plural mechanism (`Lang::t` picks by the count at the render site, literal key names, no CLDR rules — the accepted TODO in `docs/i18n.md`); `ja` keeps its one inflectionless pair, matching the existing `library.items_one`/`_many` precedent. The back hint is unified on the `q/Esc  <word>` chord plus each locale's own back word, so `player.esc_back`, `player.error_hint`, `player.hint_back`, `player.up_next_banner_*` and `cast.hint_back` all carry it (`es` had also drifted between 'atrás' and 'volver' for the same affordance — now 'atrás' throughout). `syncplay.status_not_in_group` gains its article ('Not in the watch group'), `cast.discovery_failed` names 'no device on the network' where it named a backend, and the two terse rows become full sentences ('Could not mark the title as watched.', 'The transcoding failed.'). `PlayerScreen::upNextLine()` and `DownloadService`'s idle-timeout arm pass the count to the inflected key; the `player.esc_back` retry-honesty gate in `renderBase()` is untouched, so a denial frame still advertises no `r`.
- **Also:** `LocaleCatalogsTest` gains `testTheBackHintChordIsSpelledOneWayAcrossThePlaybackCluster` — the chord plus one back word per locale across nine rows, so a future lone-key or drifted-word row reddens the guard rather than drifting back. Copy pins rotate with the values they name: the byte-identical up-next golden (`ScreensPart4LocaleRenderTest`, plus a new singular arm), the `{seconds}` interpolation guard key (`TranslatorTest`), the mark-watched toast sentence (`PlayerScreenTest`) and the two cast-discovery failure lines (`CastScreenTest`). `src/Download/DownloadService.php` is outside the seat's declared Files list but is the stalled row's only render site — the plural mechanism cannot reach `{seconds}` without it. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a server that answers with a redirect can no longer send playback or audio to a machine it does not own (phlix-console-client__playback::S-playback-005 [console-playback-005]) — 2026-12-26

Playing a movie, a track or an audiobook now behaves the same against a misconfigured or hostile server: the media child process is forbidden from following HTTP redirects, so a signed URL the client checked against the server's own host can no longer bounce ffmpeg/ffplay off to a link-local or private address. Nothing changes on a normal server that answers directly — the same streams play the same way.

- **Why:** [finding console-playback-005, High] `resolveMediaUrl()` pins the media-authority law on the URL *string* — its scheme and host must be the configured server or a subdomain beneath it — but the string is only the first hop. Both construction sites handed the vendor a default transport, and ffmpeg/ffplay/mpv follow redirects by default, so a server inside the allowlist answering `302 → http://169.254.169.254/…` rode playback straight out of the gate that exists to stop it. sugar-video already carries the cure (`$hostRestricted`, which pins `-max_redirects 0` on every network child, probe included — the same law `Reel`'s bound-host path drives); the console simply never passed it.
- **What:** `PlayerScreen::productionFactory()` and `MusicSession::productionAudioFactory()` (the App's music AND audiobook arms both build through it) now derive the pin from the source scheme — `preg_match('#^https?://#i', $url)` — and pass `hostRestricted: true` to `Player::open()` / `new AudioPlayer`. Matching the vendor's own `FfmpegCommandBuilder::isNetworkSource()` predicate is deliberate: the flag is set on exactly the inputs ffmpeg treats as network, so a local dev/selftest clip (the scheme-less arm `resolveMediaUrl()` confines to a local media root) keeps the vendor default and never gets `-max_redirects` on a file input. The two docblocks state the first-hop reasoning at the construction sites.
- **Also:** `tests/Screen/PlayerScreenTest.php` and `tests/Audio/MusicSessionTest.php` each gain a pin test reading the vendor's private `hostRestricted` by reflection at both construction sites — https and http arms asserted true, the local-path arm asserted false — so dropping either argument reddens the suite. `src/Audio/AudiobookSession.php` needed no change: it receives the already-constructed player from `App::playAudiobook()` through the shared audio factory, so the pin covers it from the music side. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the frame's own box borders now degrade to ASCII too, and a media title's `½` is no longer rewritten on a plain terminal (phlix-console-client__once::S-cononce-017 [console-once-017 r1]) — 2026-12-26

On a legacy `LANG=C` terminal the whole screen now degrades cleanly: the outer frame and every modal box draw in `+---+` instead of mojibake, and a media title that happens to contain `½`, `×` or `–` keeps those characters instead of being silently respelled. Nothing changes on a UTF-8 terminal — every frame stays byte-identical.

- **Why:** [review console-once-017 r1, major] the first round routed the app's OWN box literals but left the frame `Chrome::frame()` draws unmapped — sugar-panels defaults a bordered node to ROUNDED corners (`╭╮╰╯`, U+256D..2570) that the table keyed nowhere, so one `frame()` render leaked 370 non-ASCII codepoints and the routed inner widgets degraded to `+---+` while the frame around them mojibaked. [minor] The palette's zero-non-ASCII guarantee held only for an empty filter: the vendor emits the caret and its overflow sibling `⋯` (U+22EF) as one unit, and the position-marker `↕` (U+2195) was keyed nowhere. [minor] Routing the composed header/box swept server-provided CONTENT through a widget-vocabulary table, so a title's `½` read `h` — the opposite of the sink law four lines above the change.
- **What:** new `Theme::frameBorder()` hands the border seam the arm's border set — the app's rounded default on Unicode (byte-ident to sugar-panels' own fallback), `Border::ascii()` on a plain terminal — so a frame never emits a box-drawing byte the terminal cannot print and the body inside stays server bytes; `Chrome::frame()` routes its content leaf and root panel through it, as do the seven vendor-bordered `src/Ui` modals (`UserRatingPicker`, `SyncPlayModal`, `SleepTimerMenu`, `AudioTrackList`, `SubtitleTrackList`, `ChapterList`, `QualityMenu`) and the App's insecure-banner splice (which now reads the arm's own corner instead of a hard-coded `╭`). New `Theme::chromeText()` maps only the border/palette subset (a `CHROME_GLYPHS` list), so `CommandPalette`'s post-composition sweep keeps its frame clean without rewriting command labels; `Chrome::headerLabel()` now maps its OWN joins (brand separator, breadcrumb separator, vendor truncator, elision marker) at composition and hands the vendor an ASCII border, leaving title/trail bytes untouched. `Theme::GLYPH_FALLBACKS` gains six one-cell entries: the rounded corner quartet (as a post-composition backstop), the overflow dots `⋯`, and the position marker `↕`.
- **Also:** `tests/Ui/ThemeGlyphFallbackTest.php` rotates its count pin 26→32 and its one-cell-width pin, and gains an r1 section — the frame's own borders land ASCII-clean (and stay rounded on Unicode), modal box borders fall back, the palette at the filter cap emits zero non-ASCII, server content bytes (`½ × –`) survive both the header and the palette, `chromeText()` maps only border/palette vocabulary, and `frameBorder()` is the arm-aware shared set. The `╭` pins in `tests/AppTest.php` and `tests/Ui/SleepTimerMenuTest.php` now read the arm's own corner. The four sibling CONTENT sites the r1 disclosure named (UserRatingPicker's `★/☆/✕/—` rating row, RecommendationCard's `★`, CellBar's `█/░`, SyncPlayModal's `█` cursor) are outside this step's Files list — the Files list names `RatingBadge.php` for the stars specifically — so they stay on the owner queue next to the sibling-cursor rows already banked there, not swept here. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — on a plain LANG/C terminal the stars, breadcrumbs and box borders now degrade to ASCII instead of mojibake (phlix-console-client__once::S-cononce-017 [console-once-017]) — 2026-12-26

Nothing changes for someone on a normal UTF-8 terminal — every frame is byte-identical. On a legacy `LANG=C` terminal (or with `PHX_GLYPHS=ascii`), the rating badge now reads `***h-` where it used to print broken star bytes, the header breadcrumb joins with `>` instead of a garbled `›`, and the metrics/SyncPlay boxes draw in `+`, `-`, `|` instead of replacement characters — the same uniform ASCII degradation the hint bars already had.

- **Why:** [finding console-once-017] the S-screens-20 fallback table covered the hint sweep, but the rating badge's `★☆½`, the breadcrumb/palette `›`, the `▶` palette cursor and the box-drawing borders the overlays and scrubber draw were emitted outside `Theme::glyphText()` — on a non-Unicode charset they rendered as mojibake while the hint bar degraded cleanly, so the same terminal saw two different failure styles on one screen.
- **What:** `Theme::GLYPH_FALLBACKS` gains twelve one-cell-wide entries (★→`*`, ☆→`-`, ½→`h`, ›→`>`, the light box-drawing sextet `┌┐└┘─│`→`+ + + + - |`, the fill block █→`#`, and the palette filter caret ▏→`|`), and the surfaces that own those glyphs now route their composed strings through the one choke point: `RatingBadge::buildStarString()`, `Chrome::frame()`'s header line (brand + separator + breadcrumb label, so the vendor's `…` elision falls back too), `CommandPalette` (prompt and cursor at construction, the composed box at render — which also sweeps the vendor's own `─` separator), the `MetricsOverlay`/`SyncPlayOverlay` border rows, and `Scrubber::renderBar()`. Because every widget substitute is exactly one display cell wide, the map can run after the vendor's width math without re-flowing a frame — uniform ASCII degradation, documented in the table's docblock.
- **Also:** `tests/Ui/ThemeGlyphFallbackTest.php` rotates its count pin 14→26 under the measure-from-red law and gains a widget-consumption section: per-surface ASCII/Unicode pairs (badge string, breadcrumb header, collapsed elision, palette frame byte-scan, both overlay boxes, the scrubber bar) plus a one-cell-width pin over every new substitute. The screen-level `› ` cursor markers (AdminLogs/AdminFilesystem) and the `◉` room marker are outside this step's Files list and stay on the hint-era surface. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — opening a playlist, collection or library can no longer route to the wrong screen by a stray string (phlix-console-client__msg::S-msg-007 [console-msg-007]) — 2026-12-26

Nothing changes for someone running the client on a well-behaved server: the same keys open the same screens. What changed is that the two open commands now carry their routing word as an enum instead of a free-form string, so a playlist or collection id can no longer slip past the router into the media-detail fetch, and a library type the client does not recognize is now named in the error log instead of silently opening the poster grid.

- **Why:** [finding console-msg-007] `OpenDetailMsg::$kind` and `OpenLibraryMsg::$type` were strings, and the App's router leaned on them with a silent `default`: any kind other than the exact words `'playlist'`/`'collection'` fell through to the media-detail fetch, and any library type string other than the four hard-coded `if` arms fell through to the poster grid unlogged. A misspelled or future wire value was indistinguishable from `media`/`movie`.
- **What:** new `src/Msg/DetailEntityKind.php` and `src/Msg/LibraryKind.php` — string-backed enums mirroring `ShufflePlayMode`, `LibraryKind` covering the server's seven-member `libraries.type` ENUM (migrations 001 + 035) plus an explicit `Unknown` case with a traced `fromWire()` boundary parse. Both carriers now type the discriminator as the enum and the library word converges on `$kind`; `App.php`'s detail arm is a match naming all three `DetailEntityKind` cases with no default, and `openLibrary()` became a total match over all eight `LibraryKind` cases whose `Unknown` arm logs the surprise before opening the generic grid. Producers (`PlaylistsScreen`, `CollectionsScreen`, `BrowseScreen`, the palette) emit cases directly or parse the wire through `fromWire()`.
- **Also:** the harness pin `tests/Unit/Msg/OpenDiscriminatorsEnumTest.php` proves both discriminators are enum-backed, the matches name every case and carry no `default`, and the `fromWire` fallback traces once naming the value. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — transport timing proofs settle on a fake clock, never a port bind or the wall clock (phlix-console-client__api::S-api-036 [console-api-040, console-api-041, console-api-042]) — 2026-12-26

Nothing changes for someone running the client. What changed is how its deadline and retry laws are proven: the timing tests no longer start a real HTTP server on a loopback port and race the wall clock, so a loaded CI box can no longer make them flaky — and they can no longer silently SKIP themselves away when an ephemeral bind fails.

- **Why:** [findings console-api-040/041/042] `BrowserTransportDeadlineTest` and the transport-honour arms of `RetryAfterTest` proved deadline trips with elapsed-time bands (`0.2 <= t < 5.0`) around live `SocketServer` binds, and `RetryAfterTest::driveUntilArmed()` busy-polled the global React loop in 0.01 s bursts against a 5 s wall-clock budget. The bind path carried a `markTestSkipped` escape hatch, so the ghost-retry and deadline laws could vanish from the summary line unnoticed.
- **What:** new `tests/Api/ScriptedBrowser.php` — a socket-free `React\Http\Browser` double that answers every request from a scripted handler and records the traffic (its `with*()` seam methods are inert no-ops, so the transport's constructor chain never touches it). `tests/Api/FakeClockLoop.php` gains `fireAllPendingOneShots()`, the drive-to-exhaustion ghost probe: a queued retry would find its timer there. Both timing files now settle purely through the injected fake clock and held `Deferred` answers: the deadline trip is a timer the test fires, the ghost-retry guard is fake-clock bookkeeping, and the giant-hint arm's deadline race became structural (the deadline timer is simply never fired). A run-level guard test (`testTransportTimingHarnessCarriesNoSocketOrSkipSurface`) greps both files' source for the banned surface — bind, global-loop drive, wall-clock reads, skip paths — so a regression fails loudly instead of quietly returning.
- **Also:** the ghost-retry law from S-api-002 is now testable without sockets, exactly as its acceptance asked; the S-api-019 loop-equality pin keeps its `RecordingEventLoop` shape and sheds its bind. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — a rate-limit hint is read off the response, not off the production HTTP transport (phlix-console-client__api::S-api-015 [console-api-016]) — 2026-12-26

Nothing changes for someone running the client: a `Retry-After` from the server still reaches the screen that wants to back off, with the same number. What changed is who is allowed to read it — the API client no longer has to know which HTTP transport carried the answer, so the hint works the same on every rail and can be tested without the real browser.

- **Why:** [finding console-api-016] `ApiClient::decode()`'s 429 arm called `BrowserTransport::retryAfterSeconds()` statically, hard-coupling the client kernel to the one production transport behind its `Transport` seam. Any other transport — a scripted `FakeTransport`, a hub-side adapter — had its hint read by a class the caller never wired, so retry-aware client behaviour was only testable against the real browser: precisely what the `RetryAfter` suite kept fighting.
- **What:** the RFC 9110 §10.2.3 parse law moves to a neutral home, `src/Api/RetryAfterHint.php` (`secondsFrom()`), following this repo's static-law-home precedent (`Store/RangeWindow`): a `final` class, one public static, a private constructor that keeps it uninstantiable. `decode()` now calls `RetryAfterHint::secondsFrom($response)`, so the client names nothing behind its own seam, and `Transport.php` states the law on the interface. `BrowserTransport` keeps its public `retryAfterSeconds()` as a one-line delegator — it is the transport's own reading of the hint and the shape `tests/Api/RetryAfterTest.php` pins — and its internal 429 arm calls the law home directly. The class docblock records what the transport still decides there: the clamping to `MAX_RETRY_AFTER_SECONDS`, which belongs to a wait it is about to arm a timer with and not to the parse.
- **Also:** the parse body moved verbatim — no behaviour change rides this refactor, and the hint's raw value is untouched, so `S-api-002`'s clamping law stays where the transport applies it. `tests/Api/FakeTransport.php` records the seam law in its docblock; its scripted-429 arms (`tests/Api/RetryAfterTest.php::testClientSurfacesRateLimitHintOnApiError`, `testRateLimitedTokenRefreshStaysBackoffPressure`, `tests/Api/FakeTransportTest.php:74`) already pass the hint through the fake and now do so by design rather than by the fake borrowing the browser's parser. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the client no longer follows a redirect that drops HTTPS down to cleartext HTTP (phlix-console-client__api::S-api-023 [console-api-027]) — 2026-12-26

A server can answer an HTTPS request with a 302 pointing at an `http://` URL; the console used to obey and re-fetch the resource over cleartext. It now refuses that hop outright, so nothing is ever requested in the clear behind an encrypted base — a redirect to the same scheme, or up from HTTP to HTTPS, still works exactly as before.

- **Why:** [finding console-api-027] `BrowserTransport::followRedirects()` strips the bearer per hop when the origin changes and `resolveLocation()` rejects non-http(s) targets, but nothing judged the SCHEME DIRECTION: an https→http 302 was followed. The bearer strip is not downgrade protection — a token-in-query, cookies the rail may attach and any replayed body still ride the cleartext hop unencrypted and observable.
- **What:** after a `Location` resolves, a hop whose base URL is `https` and whose target is `http` throws `RuntimeException('Refusing an https-to-http scheme-downgrade redirect')` before the next request is dialled. Same-scheme hops, cross-origin same-scheme hops and http→https upgrades are untouched; the refusal compares `parse_url()` schemes case-insensitively. The class docblock records the refusal beside the TLS floor law.
- **Also:** `tests/Api/BrowserTransportRedirectTest.php` gains the downgrade arm the acceptance names plus its two still-follow mirrors (https→https, http→https) on a scripted `React\Http\Browser` seam that records every requested URL — the downgrade test is red at the parent, where the cleartext hop was dialled and its 200 handed back. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a request that runs out its deadline now says which operation timed out (phlix-console-client__api::S-api-039 [console-api-046]) — 2026-12-26

Nothing new breaks when the server is slow: a stalled request still ends on the same aggregate deadline and the same network sentence on screen. What changed is that the timeout the client rejects with is now self-identifying — it carries the name of the operation it bounded as data, so a caller holding several wrapped waits can tell the browser request's deadline from any other without reading a stack trace.

- **Why:** [finding console-api-046] `BrowserTransport::send()` bounded the whole redirect/retry chain with the raw `\React\Promise\Timer\timeout()` call. That combinator rejects with a message-only `TimeoutException`: the identity of the wrapped work was recoverable only from prose or archaeology through the trace, and the repo already depends on sugar-async, whose `Timeouts::withDeadline()` is the same work-side contract (cancel the inner on expiry) plus a structured `label()`.
- **What:** the seam now calls `\SugarCraft\Async\Timeouts::withDeadline($guarded, $this->deadlineSeconds, $this->loop, null, self::DEADLINE_LABEL)`. The loop argument is still threaded (the S-api-016 law), `null` keeps the abort hook unused, and the new public constant `BrowserTransport::DEADLINE_LABEL = 'browser request'` is the label — quoted by the tests rather than restated. Because the rejection class changed, `ApiClient::send()`'s mapper now recognises both timeout classes so a transport deadline trip keeps minting the curated `NetworkError` instead of leaking as an unexpected error. The class docblock records the labelled rejection beside the deadline law.
- **Also:** `tests/Api/BrowserTransportDeadlineTest.php`'s three rejection-reason pins now assert the sugar-async class, `$error->label()` against the constant, and the labelled message (`Operation "browser request" exceeded its 0.5-second deadline`) — red at the parent, where the rejection was react's unlabelled class. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the client now refuses to negotiate legacy TLS 1.0/1.1 (phlix-console-client__api::S-api-024 [console-api-028]) — 2026-12-26

Every HTTPS request the console makes now insists on TLS 1.2 or newer: a server that will only speak TLS 1.0 or 1.1 fails at the handshake instead of the client silently downgrading to a deprecated protocol.

- **Why:** [finding console-api-028] the pinned ssl context `BrowserTransport::tlsContext()` set the verification trio (and optional CA anchor) but left `crypto_method` unset, so react/socket's `StreamEncryption` fell back to PHP's `STREAM_CRYPTO_METHOD_TLS_CLIENT` default — on a modern OpenSSL that already excludes SSLv3 but still admits TLS 1.0/1.1, the versions RFC 8996 deprecated.
- **What:** the context now carries `'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT`. react/socket's `Connector` hands the array to `SecureConnector`, which copies every key onto the live stream as an `ssl` context option, and `StreamEncryption` reads `ssl.crypto_method` at the handshake — so the mask is the floor this client will ever agree to, on the transport's own built context. TLS 1.3 still wins whenever both ends speak it: a floor, not a cap. The class docblock records the floor beside the verification law.
- **Also:** `tests/Api/BrowserTransportTlsTest.php` gains the pin the acceptance names — `testBuiltStreamContextAssertsTlsFloor` walks the BUILT default transport by reflection (Browser → Transaction → Sender → HttpClient → ClientConnectionManager → Connector → TimeoutConnector → SecureConnector) and asserts the live context array carries exactly the 1.2|1.3 mask plus the verification trio; red at the parent, where the key was absent. Feed-forward noted for S-api-041's shared TLS builder. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a request's deadline now fires on the loop its caller drives (phlix-console-client__api::S-api-016 [console-api-019]) — 2026-12-26

Nothing changes for the client booted the normal way; what changed is that an aggregate request deadline can no longer go unheard. A caller that runs its own event loop — the seam the transport's constructor exists for — used to have its retry timers armed on that loop while the whole-request deadline sat on React's shared global loop instead, so a stalled request could wait past the deadline it was promised.

- **Why:** [finding console-api-019] `BrowserTransport::send()` passed the injected `$this->loop` to `Timer\sleep()` for retry delays but called `Timer\timeout()` with only two arguments, so the deadline timer fell back to `Loop::get()`. The scheduler seam was therefore half-honoured: a caller driving only its own loop never ran the loop the deadline lived on, and the aggregate-deadline law the class header advertises bound nothing.
- **What:** the one production change is that `Timer\timeout()` now receives `$this->loop` as its third argument, so the deadline arms on the same scheduler the retry sleeps already use. `null` keeps production behaviour identical — `promise-timer` resolves `null` to the shared React loop itself. The class docblock now says the deadline rides the injected loop too, instead of naming only the retry timer.
- **Also:** `tests/Api/BrowserTransportDeadlineTest.php` gains the loop-equality pin the acceptance names: a send built with a `RecordingEventLoop` and a 0.5 s aggregate deadline asserts the 0.5 s timer was armed ON that loop (red at the parent, where the recording loop held no timer at all), then settles the promise by firing only that loop's timer — with the global loop never run — and requires the typed `TimeoutException`. `tests/Api/RetryAfterTest.php` is re-pinned for the honest consequence of the fix: the deadline now lands on the injected fake loop too, so its arming-history assertions lead with the 15 s deadline timer, `driveUntilArmed()` waits for the retry BEHIND it, and a `fireRetryTimer()` helper fires the retry rather than the deadline that now precedes it in the queue. Those files sit outside the seat's declared Files list, as does `CHANGELOG.md`, following this repo's landing practice.

### Fixed — the detail hero now embeds its poster on graphics terminals (phlix-console-client__msg::S-msg-002 [console-msg-002]) — 2026-12-26

On a sixel/kitty/iTerm2 terminal the movie- and episode-detail hero poster now composites the real image placement instead of only keeping its release bookkeeping; half-block and text terminals render exactly as before.

- **Why:** [finding console-msg-002] `DetailPosterLoadedMsg::$imageId` was a dead field — the hero arm in `DetailScreen` stored only the marker text and digest, so the inline/overlay branch every other poster surface runs (`.claude/rules/poster-placement-modes.md`, `PosterAccept`, `PhotoViewerScreen::withImage`) never happened for the hero. The sibling carrier `BookDetailPosterLoadedMsg` and its consumer had meanwhile gained the marker/imageId/digest trio and dropped the digest recompute (S-screens-013 / S-msg-001 landings), which this step's Files list confirms already true at HEAD.
- **What:** the hero arm now consumes `$imageId`: `DetailScreen` gained a `heroImageId` field (public accessor `heroImageId()`), and `withHero()` branches like `PosterAccept` — an overlay landing whose placement is still live embeds `ImageOverlay::markerBlock($imageId, HERO_WIDTH, HERO_HEIGHT)` sized to the hero slot (robust against a resize between load and delivery, the same law PhotoViewer follows), an evicted id or inline mode paints the marker text as before, and the digest keep-set/release bookkeeping is unchanged either way. `DetailPosterLoadedMsg`'s docblock now records that all three fields are consumed.
- **Also:** `tests/Screen/DetailScreenTest.php` gains four pins — overlay embed (marker in the view, raw marker text absent), evicted-id degrade, inline byte-identity, and the hero digest surviving a container keep-set release pass (red at the parent for the embed legs: the arm dropped the id). `ScreenConcernSingleSourceTest`'s `withHero:ced471cbb73c` x2 cohort re-pinned by deletion from the measured red — DetailScreen's copy grew the branch and is now a singleton. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a rate-limit hint can no longer outlive its caller: no ghost retries after the deadline, and `Retry-After` is clamped (phlix-console-client__api::S-api-002 [console-api-002]) — 2026-12-26

For someone running the client, healthy servers behave exactly as before; what changed is what a hostile or misbehaving one can do. A server answering a request with `Retry-After: 999999999` used to pin the client's shared event loop for about 31 years while the screen that asked had long since given up, and retries queued behind a deadline kept firing after the caller had been answered. Now the hint is honoured only up to a documented ceiling and only while the request's budget still fits, and a caller settled at its deadline earns no ghost request.

- **Why:** [finding console-api-002] both retry arms in `BrowserTransport` slept and re-issued without consulting settled state — reproduced deterministically against the vendored react stack (caller rejected at 0.5 s, the queued retry still fired at 3.0 s; cancelling a pending request likewise fed the retry arm). The parsed `Retry-After` hint was uncapped (the RFC 9110 §10.2.3 delay-seconds form accepts up to 999999999) and the promise-timer sleep arm outran the caller, so one header from a trusted-tier server was a liveness attack; and when the deadline lost the race to a hinted wait, the caller saw only a generic `TimeoutException` — the typed 429/Retry-After signal was laundered away.
- **What:** `send()` now rides an explicit settled-state marker (`\ArrayObject`) through the whole redirect/retry chain: the aggregate deadline tripping or a caller cancelling marks the chain settled at that moment, and the 429 arm, the transport-failure arm and the post-sleep callback all re-check it before issuing anything — a settled caller short-circuits, never a ghost request. The hint is clamped to the new documented `MAX_RETRY_AFTER_SECONDS` (60 s) ceiling and to the remaining budget: a clamped wait that can no longer finish before the deadline surfaces the 429 immediately as the new typed `RetryAfterError` (an `ApiError` carrying status 429 and the clamped hint under the same reserved `retry_after_seconds` body key the `ApiClient` mapping uses), so the rate-limit taxonomy survives the race instead of degrading to a timeout. The transport-failure arm likewise refuses to arm a retry whose flat default delay cannot fit the remaining budget.
- **Also:** `tests/Api/BrowserTransportDeadlineTest.php` gains the loop-repro the acceptance names — an always-429 server whose 1 s hint lands outside the 0.5 s budget but inside a post-settle drive window (red at the parent: the ghost retry fired and the caller got a `TimeoutException`), and a cancel-mid-wait leg proving the queued retry never issues (red at the parent: hits 2). `tests/Api/RetryAfterTest.php` gains the hostile-hint leg: `Retry-After: 999999999` clamps to the ceiling, rides the typed error, and arms no retry. `src/Api/RetryAfterError.php` is new and `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a server that answers with a colossal body can no longer OOM the client mid-fetch (phlix-console-client__api::S-api-001 [console-api-001]) — 2026-12-26

Nothing changes on screen for a healthy server: browsing, subtitles and sign-in behave exactly as before. What changed is that a misbehaving or hostile server streaming an oversized answer now produces one ordinary "could not reach the server" failure where before the terminal client could be OOM-killed with no error at all.

- **Why:** [finding console-api-001] no response body anywhere on the JSON rails had a size bound. The react/http Browser buffered up to its own undocumented 16 MiB default and `ApiClient::decode()`/`vttExchange()` cast the whole body with `(string) $response->getBody()` before any parser objected — a huge 200 materialised in one string and the TUI died; a captive-portal HTML page landed as a parse misfire. The finding named the cure: reject over-cap `Content-Length` at the headers, bound the streamed accumulation, and fail with a typed `NetworkError` behind documented caps (10 MB JSON rails, smaller for VTT).
- **What:** `BrowserTransport` now configures every Browser it hands out — built internally OR injected through the test seam, because the cap is the transport's law and not a caller's option — with `withResponseBuffer(self::MAX_RESPONSE_BYTES)` (10 MiB, new documented public constant). react/http checks the declared size at the headers before accumulating a byte and the running buffer per chunk, so both arms the acceptance names are covered by that one call; the raw `\OverflowException` it rejects with is minted into the curated `NetworkError` family (statusCode 0, the size diagnostic riding `previous` to the log) in `send()`, and the retry arm short-circuits it — re-dialling would re-fetch the same oversized answer, so a header refusal costs exactly one connect. `ApiClient` documents the bound in its class header and enforces the smaller rail-specific ceiling its payloads justify (`MAX_VTT_BYTES`, 2 MiB) on the `text/vtt` body before the caption renderer sees it, measured on the cast bytes so a lying Content-Length cannot smuggle past. Media downloads stay outside this seam — `DownloadService` streams to disk under its own guards.
- **Also:** `tests/Api/BrowserTransportTest.php` gains the two acceptance legs over a real loopback server: an 11 MiB declared `Content-Length` refused at the headers (settles in well under the deadline, one dial, one connect — red at the parent, where the stalled body sat until the harness gave up) and an 11 MiB chunked stream rejected mid-stream (red at the parent, where it simply RESOLVED whole in memory). `tests/Api/ApiClientTest.php` gains the VTT ceiling legs (over-cap rejected typed, body at exactly the cap accepted) — that file sits outside the seat's declared Files list and is disclosed here, following this repo's landing practice, as does `CHANGELOG.md` itself. `docs/` is unchanged: no advertised behaviour moved.

### Added — CI now proves the terminal-protocol precedence instead of restating it, and the credential-mode legs stop skipping on a root-capable box (phlix-console-client__shell::S-shell-027 [console-shell-027]) — 2026-12-26

Nothing changes on screen: `phlix doctor` prints the same capability survey and signing in still writes the same owner-only token file. What changed is what CI believes — reordering the image-protocol precedence, or letting the token store mint a world-readable file, now reddens a test where before it slipped through green.

- **Why:** [finding console-shell-027] two brittle test sites. `tests/CapabilitiesTest.php`'s per-key agreement leg re-implemented `Capabilities::detectFromEnv()`'s own masking chain (`$iterm2 = !$kitty && …`) inside the test, so it compared a mirror against its original: any reordering of the Kitty → iTerm2 → Sixel precedence kept it green while the doctor started naming the wrong renderer. And the security legs excused themselves exactly where CI runs — `tests/Config/TokenStoreTest.php` skipped whole tests under root (the unreadable-file and lock-refusal arms cannot be *staged* for root), and `tests/Config/ConfigTest.php` skipped the poster-cache leg wherever `chmod()` is a silent no-op, so the 0600/0700 custody law went unexercised rather than partially exercised.
- **What:** the per-key leg now states the *shape* the snapshot must have and never the ordering that produces it — flags mutually exclusive, the single protocol label naming the one flag that was set, a table claim never dropped to the fallback — plus one ordering fact that is provable per key: the lead claim (Kitty) is never masked. Which claim wins is pinned by a new leg that calls production and compares against a literal, over the environments where an ordering can actually bite (mintty and rio, whose one row claims iTerm2 + Sixel; a Kitty terminal inside a tmux ≥ 3.4 pane, whose chain unions Kitty with native Sixel; and a `TERM=xterm-kitty` under `TERM_PROGRAM=iTerm.app`, whose two co-matching TERM rows union Kitty with iTerm2); the leg first asserts the staged chain really carries more than one claim, so a row that stops biting goes loud instead of quietly vacuous. The three venue-gated bodies keep their non-root arms and gain a root/no-op arm that asserts the mode the class itself minted — 0600 on the token document and its sidecar lock, 0700 on the store directory, 0700 on a freshly created poster cache — because root cannot dodge a mode its own `chmod()`/umask mask sets: the leg convicts the class, not the uid.
- **Also:** mutation-proved, both directions. Inverting production precedence to Sixel → iTerm2 → Kitty left the old per-key mirror green (the drift the finding named) and reddens exactly the four new pin rows, on top of the two hand-derived `envTableProvider` cases; with the tree unmutated the full battery is green — 6979 tests, 120389 assertions, 0 failures, the same 4 skips as the baseline (all four are the unrelated PHAR/extension gates; none of the bodies touched here skips on this host). Every pairwise arm of the Kitty → iTerm2 → Sixel precedence is pinned: the Kitty↔iTerm2 arm bites across rows rather than within one — no single vendor row claims both, but `detectOfType()` unions the claims of every matching row of a type, so two TERM rows can co-match on one environment and stage the arm. (Round-2 cure: the r1 landing had recorded that arm as having "no stageable environment" and left it held only by the lead-claim leg; that claim was false and the fourth pin row closes the gap it described.) `docs/` is unchanged (no advertised behaviour moved) and `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the paged-window merge no longer re-sorts rows that already arrive in order, and CI now pins that it stays that way (phlix-console-client__api::S-api-030 [console-api-034]) — 2026-12-26

Nothing changes on screen: scrolling a large library looks exactly as before — the client simply no longer sorts each fetched window after building it, because the window was already in order.

- **Why:** [finding console-api-034] every `ensureRange()` in the seven paged stores (`MediaStore`, `PhotosStore`, `BooksStore`, `AudiobooksStore`, `MusicStore`, `ArtistAlbumsStore`, `MusicArtistsStore`) ended its merge with `ksort()`, but once prereq S-api-006 landed `RangeWindow::offsets()` the sort is provably a no-op: `offsets()` hands out strictly ascending page-aligned offsets, and `react/promise`'s `all()` keys its result by input order (it pre-seeds `$values[$i]` in the input-order loop before any settle writes), so the `foreach ($pages as $offset => $page)` merge appends absolute indices strictly ascending regardless of which page settles first. The sort re-ordered the whole window on every scroll for nothing.
- **What:** the `ksort()` call is dropped from all seven merges, each replaced by a comment recording the invariant that makes it unnecessary. The acceptance is proven two ways: the grep shows `ksort` count over `src/Store/` is 0, and `tests/Store/EnsureRangeBoundaryTest.php` gains `testReverseSettleOrderStillYieldsAnOrderedWindow` — every store kind driven through `DeferredTransport` with its three-page window settled LAST page first, asserting the resolved keys stay `range(3, $end)`. A future merge that ever becomes arrival-order dependent reddens that pin instead of shipping silently.
- **Also:** four `src/Screen/` comments (`AudiobooksScreen.php:179`, `MusicArtistsScreen.php:64,219`, `MusicScreen.php:66,332`, `ArtistAlbumsScreen.php:58,201`) still describe the window as arriving "ksort-ed" — the behavior they document is unchanged, but the prose cites the removed mechanism; they carry `[screens-061]` tags and sit outside this seat's Files list, so per the r1 verdict the reword belongs to a screens-lane follow-up row, not a drive-by edit here. `CHANGELOG.md` itself sits outside the seat's declared Files list, following this repo's landing practice — this entry is the r1 major cure for the landing that omitted it.

### Fixed — scrolling a huge library can no longer fire an unlimited burst of requests, and a bad page size can no longer wedge a fetch (phlix-console-client__api::S-api-006 [console-api-007, console-api-024]) — 2026-12-26

Browsing a very large library is now bounded: instead of the client possibly dialing the server for every page it thinks exists at once, one scroll asks for at most 16 pages and shows you the top of the window it can reach. Nothing about a normal scroll looks different — a screenful plus its overscan has always needed a handful of pages.

- **Why:** [finding console-api-024] the seven paged stores (`MediaStore`, `PhotosStore`, `BooksStore`, `AudiobooksStore`, `MusicStore`, `ArtistAlbumsStore`, `MusicArtistsStore`) each inlined the same page-window arithmetic, and only three of them clamped the page size (`MediaStore.php:265`, `BooksStore.php:170`, `AudiobooksStore.php:150`). The other four fed `$limit` straight into `intdiv()` — a zero limit threw `DivisionByZeroError` from inside the promise chain, a negative one made `$offset += $limit` walk the window backwards forever. [finding console-api-007] none of the seven capped the fan-out: the loop `all()`-promised every page covering `[$start, $end]`, and since the end of that window can be driven by a server-reported total (untrusted input), an inflated total turned a single `ensureRange()` into hundreds of simultaneous dials.
- **What:** one shared helper, `src/Store/RangeWindow.php` (new, `CachePolicy`-style final class with a private constructor), now owns the law: `clampLimit()` is `max(1, (int) $limit)` and `offsets()` returns the page-aligned covering offsets for the inclusive window, sliced to `RangeWindow::MAX_RANGE_PAGES` (16). All seven `ensureRange()` bodies route their limit through `clampLimit()` and build their promise map by iterating `offsets()`, so the clamp and the cap are the only shape the window math can take — a new store cannot forget either. The inclusive-`$end` boundary law [S-api-07] moved into the helper's docblock rather than being restated seven times. Slicing rather than refusing is deliberate: the caller gets the head of its window as a truncated range instead of an error, which is what a grid mid-scroll can actually render.
- **Also:** `tests/Store/RangeWindowTest.php` (new) carries the acceptance legs — the helper's own clamp/offset/slice cases, plus every store driven through a 100000-row window with **exactly** `MAX_RANGE_PAGES` envelopes queued and `FakeTransport::requestCount()` **asserted** equal to the cap (the fake fails loud on over-drain, so a 17th dial rejects the promise and reddens the leg rather than being silently served), and every store driven through limit 0 and limit −5 to prove it resolves instead of throwing or spinning. Two files outside the seat's Files list are touched and disclosed here: `CHANGELOG.md`, per this repo's landing practice, and `tests/` — which the acceptance criterion itself requires. The flake that stopped round 0 is cured in the same landing: `tests/BinPhlixTest.php` and `tests/SpikeTest.php` pinned the zero-frame decode to one of the two verdict wordings, but `vendor/sugarcraft/sugar-video`'s `refuseAbnormalExit()` throws its typed `FfmpegDecodeFailure` only if ffmpeg has already been reaped at the first pull, so which arm answers is a race — the pins now accept either arm while still requiring exit 1 and a message that names ffmpeg's exit code, which is the CON-37 law they exist to hold. `docs/` is unchanged: no advertised behaviour moved.

### Added — every admin rail's HTTP conversation now runs end-to-end in CI, and every admin route proves it refuses a non-admin (phlix-console-client__admin::S-cadmin-048 [console-admin-021, console-admin-037]) — 2026-12-26

Nothing changes on screen: what changed is that a broken admin request — a mis-assembled URL, a lost bearer, an envelope read from the wrong arm — can no longer ship with every old gate green, because the admin surface is now exercised over a real socket on every push.

- **Why:** [finding console-admin-021] the per-rail unit suites dial through the in-memory `FakeTransport`, the route-manifest gate is textual (md5-pinned tuples), and the CI smoke leg ran the `bin --selftest` wiring ladder against a stub that served exactly one path (`tests/stub/router.php` had zero `v1/admin` routes) — no admin request ever traversed the real client stack. [finding console-admin-037] repo-wide there were only ~14 `json(403)` fixture sites and 4 touched admin routes, so the authorization matrix was asserted almost nowhere.
- **What:** `tests/stub/router.php` now serves the FULL admin route table — all 166 `[method, pathTemplate]` tuples read live from the vendored `tests/fixtures/server-route-manifest.json` at request time (the manifest stays byte-for-byte vendored; the stub derives, so it cannot drift from what the textual gate pins), with segment-exact `{param}` matching and a bearer policy: `admin-token` is served, `user-token` gets 403 on every admin tuple, anything else gets 401; the parental rail's `/api/v1/profiles/...` twins are served for any valid bearer. `tests/Api/Admin/AdminE2eTest.php` (new) spawns that stub on an ephemeral `php -S` port once per class and drives the real stack — `ApiClient` over a real `BrowserTransport` over a real socket: one representative round-trip per admin rail family (18 legs, one per client class in `src/Api/Admin`, DTO fields asserted against the controllers' wire shapes) plus the 403 non-admin leg on every admin tuple (166 legs) and a 401 bearer-less leg.
- **Also:** the CI smoke step is deliberately untouched — the e2e legs live inside the phpunit suite the `test` job already runs across PHP 8.3/8.4/8.5, and the selftest rung still dials its one unauthenticated `GET /api/v1/libraries` (the stub now answers it with real rows the libraries rail maps). The stub router sits under `phpstan-tests.neon`'s `tests/stub` exclusion and is dispatch-closure-only to stay PSR-1 clean under the phpcs tests/ gate.

### Fixed — the command palette scrolls with PageUp/PageDown/Home/End, a failed library fetch says so, and reduced motion can be saved in the config file (phlix-console-client__shell::S-shell-029 [console-shell-029]) — 2026-12-26

Four palette/overlay annoyances are gone at once: while the command palette is open, `PgUp`/`PgDn` now scroll its action list a page and `Home`/`End` jump to the first/last action (they used to do nothing at all); when the palette cannot fetch your libraries, the reason is written to the log and one toast tells you, instead of the failure vanishing silently; `"no_motion": true` in `config.json` now freezes the loading-skeleton shimmer the way `NO_MOTION` does in the environment, so the preference survives a reboot; and while a SyncPlay room box sits in the player's top-right corner, a toast anchors below it instead of painting over the room name and member count.

- **Why:** [finding console-shell-029] the palette's modal key arms handled `↑`/`↓` and swallowed everything else, so the paging keys every grid screen honours were dead inside the overlay; `fetchPaletteLibraries()`' rejection arm resolved to `null`, so a libraries outage looked identical to a library-less account (and the seat's “best-effort” comment was the whole disclosure); `Motion` read only the two environment variables, leaving no way to persist the opt-out; and the toast host is anchored `TopRight` while `SyncPlayOverlay` splices its room box into the same corner, so the two fight for the same cells.
- **What:** `src/Ui/CommandPalette.php` gains `pageUp()`/`pageDown()` (one painted page = `winHeight − 2` rows, the same row-count law `dims()` uses) and `first()`/`last()`, all delegating to the vendor `QuickPick` cursor steps; `src/App.php` arms `KeyType::PageUp`/`PageDown`/`Home`/`End` in `handlePaletteKey()` ahead of the swallow arm, turns the fetch rejection arm into an `error_log` line plus one `ShowToastMsg::error` riding the new catalog key `palette.libraries_failed` (all 7 locales), passes the persisted `Config::$noMotion` into the shimmer gate, and swaps the render-time toast host to `Position::MiddleRight` while the top screen is a `PlayerScreen` in a room. `src/Config/Config.php` persists/parses the device-local `no_motion` boolean (a non-bool is named on the existing `$ignored` loud list, never swallowed) and forwards it through every `with*` copy; `src/Ui/Motion.php::enabled()` takes the knob and refuses motion when it is true, ahead of the env pair.
- **Also:** docs move with the behavior — `docs/clients/console.md` (config.json row, the `NO_MOTION` env row now naming its file twin instead of claiming “no `config.json` counterpart”, the accessibility paragraph, a palette paging keybinding row, and the Command palette screen row) and `docs/dev/client-console.md` (the same retraction in the env-vars note). Test legs: `tests/AppPaletteUxTest.php` (new — the four App-level arms, including the frame test pinning the toast row below the room-box row and the stock anchor intact with no room), paging/filter legs in `tests/Ui/CommandPaletteTest.php`, config-knob legs in `tests/Ui/MotionTest.php`. The i18n guard enrolls the new log-only prefix as a disclosed keep, rotating the pinned snapshot to 140 files / 268 keeps (with both dated `docs/i18n.md` figures and the App-shell class count), and `tests/Docs/ConfigVocabularyDocsTest.php` gains `no_motion` in the derived persisted-keys census. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Added — the sleep-timer picker and the playback clock now have their own unit tests (phlix-console-client__shell::S-shell-018 [console-shell-018]) — 2026-12-26

Nothing changes on screen: the sleep-timer picker (`Z` in the player) and the elapsed/remaining clock look exactly as before. What changed is that both are now covered by tests, so a future edit that breaks a preset, mis-formats a time past an hour, or unbinds the `Z` key reddens CI instead of shipping.

- **Why:** [console-shell-018] `SleepTimerMenu` and `Clock` were the two public `src/Ui/` widgets with no direct test file — `Clock` is the single formatter behind seven call sites and `SleepTimerMenu` drives the player's sleep-timer picker; the `Z`-key route into it was only exercised indirectly.
- **What:** `tests/Ui/ClockTest.php` (new) — seven caller-shape legs (each reproducing the call site's own rounding: round for the two float playheads, floor for chapter starts, intdiv for the two millisecond clocks, pass-through for the whole-second clocks) plus thirteen boundary legs including the `HH:MM:SS` overflow at 3600 and the negative clamp. `tests/Ui/SleepTimerMenuTest.php` (new) — the full preset table walked 0→6 with the Cancel edge, clamps at both ends, immutability of navigation, and render legs pinning the six duration labels in order, the single highlighted cursor row, and the resize refit. `tests/Screen/PlayerScreenTest.php` — the `Z`-arm dispatch pin: `z`/`Z` on a ready player opens the picker (no Cmd), and before ready it opens nothing.
- **Also:** mutation re-proof: striking the `45 minutes` preset reddens exactly one leg (`testRenderDrawsTheSixPresetsInTableOrder`). The picker opens on the timer's current selection, which for a fresh timer is the `-1` "no preset yet" sentinel — pinned as observed, not smoothed over. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the `?` overlay's binding cross-check can no longer be satisfied by a key that must NOT be Ctrl (phlix-console-client__screens::S-screens-026 r1 cure [console-screens-028]) — 2026-12-26

Nothing changes on screen: pressing `?` shows the same shortcut list. What changed is what CI believes — delete the real Ctrl-C or Ctrl-K handler and the cross-check now reddens, where the first round's evidence rule let the drift through green.

- **Why:** r1 minor — the Ctrl-C / Ctrl-K arms of `testEveryRenderedKeyExistsInTheBindingSource` proved the chord with `preg_match("/rune === '$rune'[^\n]*\\\$msg->ctrl/", $src)`, and the unanchored `[^\n]*` gap happily swallowed a `!`: `src/Screen/SearchScreen.php:398` (`$msg->rune === 'c' && !$msg->ctrl && !$msg->alt` — a guard that requires the key NOT be ctrl) counted as binding evidence. Mutation-proven by the review: striking the real choke at `src/App.php:4140` left the test green while the overlay kept advertising a chord nothing handles — exactly the -064 drift class this step exists to catch. The Ctrl-K hole was latent (only `src/App.php:1823` carries the chord today).
- **What:** the ctrl clause is anchored — `&&\s*\$msg->ctrl` — so a negated guard no longer counts as evidence, with a comment naming the negated-site trap. The four info findings are observations the review itself ruled met or out-of-scope (per-screen granularity satisfies the seat wording; comment-masking is clean at HEAD; the CHANGELOG Files-list note is repo landing practice; the SpikeTest anomaly is a pre-existing load-dependent flake), so no change is due on them; each is answered in the fix report.
- **Also:** mutation re-proof at the cure commit: with `App.php:4140` struck the arm fails on `Ctrl-C`, with `App.php:1823` struck it fails on `Ctrl-K`, and both are green on the unmutated tree. The full battery also surfaced one pre-existing load-dependent flake outside this seat (`PlayerScreenTest::testSecondsScaleStampAdoptsAnchorNotFiftyFiveYearsOut`, a sub-second timing band, green in isolation) — reported for the record, untouched. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Added — the `?` key-help overlay now proves it draws the key table, and that every key it names is really bound (phlix-console-client__screens::S-screens-026 [console-screens-028]) — 2026-12-26

Pressing `?` shows the same shortcut list as before; what changed is that a stale row can no longer ship. A shortcut the overlay advertises but no screen actually handles now reddens CI, instead of quietly teaching you a keypress that does nothing.

- **Why:** [console-screens-028] `KeyHelpScreen` — the screen whose entire job is rendering the key reference — had zero direct tests: only an `AppTest` instanceof and `tests/Ui/KeyReferenceTest`, a data test of the table, not of the screen. Nothing proved the screen draws its table, and nothing proved the table matches the code — the hand-written rune gates the -064 finding catalogues could drop a binding while the overlay kept advertising it, and no gate would notice.
- **What:** `tests/Screen/KeyHelpScreenTest.php` (new), four arms. **Golden:** the full-table render must carry every category section title in `KeyReference`'s order (a rename or reorder is a visible contract change and lands here on purpose), and every line of `KeyReference::lines()` must appear inside the framed body — the screen cannot stop drawing its own table. **Cross-check:** every key column the overlay PAINTS (parsed off the render, not re-read from the data source) is split into chords — `a / b`, `a or b`, arrow runs — and each must have binding evidence: a `KeyType::` gate or a `rune === 'x'` arm under `src/`, with the runtime-owned chords spelled out explicitly (Ctrl-C and Ctrl-K's ctrl arms in `App.php`, Ctrl-Z's SIGTSTP arm in sugar-core's `Program.php`, the A–Z rail's `ctype_alpha` jump, the 0–9 percent seek's `forwardToInner` hand-off to the inner player). A chord no rule can verify fails the run rather than passing unchecked. **Paging:** a 24-row window shows `Navigation` without `Device sessions`, reaches the last section by PageDown, and clamps there — no blank pane past the end.
- **Also:** the evidence map IS the contract S-screens-062 re-points if the estate adopts the vendored `KeyBindings` registry (phase-4 ordering note, stated in the class docblock). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the subtitle, playlist and add pickers no longer tear their own cursor row or hide long lists (phlix-console-client__screens::S-screens-024 [console-screens-026]) — 2026-12-26

When you press `u` (subtitles), `a` (add to playlist) on the detail screen, or `a` (add title) on a playlist's page, a long name in the picker now stays on one line beside its ▶ cursor instead of spilling its tail onto a second row, and a list longer than the screen scrolls with the cursor so every choice is reachable.

- **Why:** [console-screens-026] The three picker frames cut their labels to `cols-4` (DetailScreen's two) or `cols-6` (PlaylistDetailScreen's add picker), but each row ALSO composes a two-space body indent and the 2-cell `'▶ '/'  '` cursor outside the cut, against the cols-4 Chrome content interior — the exact drift S-screens-006 cured on the bare list screens, missed on the pickers. At cols=60 a long candidate word-wrapped the bordered leaf on precisely the row the user navigates. And every picker rendered ALL its candidates: past the panel bottom the cursor walked into invisible rows and the tail of the list was unreachable (the CU-047 law, never applied here).
- **What:** all three frames now bill the composed prefixes — the label gets `cols-8` — and window the candidate run around the picker cursor with the shared `ListWindow::offset` idiom, the viewport being `Chrome::bodyHeight(rows)` less the picker's 4-row lead (blank lead + title + blank). `DetailScreen::subtitlePickerFrame()`, `DetailScreen::playlistPickerFrame()` and `PlaylistDetailScreen::addPickerBody()`; the playlist screen imports `ListWindow` (its members list already rides the `WindowedList` trait).
- **Also:** `tests/Screen/PickerFrameBudgetTest.php` (new) — seven arms: a border-integrity golden per picker at cols=60 demanding the cursor and the full kept label ride ONE physical line with no frame line over 60 cells, a 40-candidate cursor-following windowing sweep per picker demanding the rendered slice is exactly what `ListWindow::offset` prescribes, and a wiring law pinning both files' window calls to the shared helper so a re-forked formula reddens here. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the Collections, Playlists, playlist-detail, Favorites and history screens now ask the session-expired question through the choke point like every other screen (phlix-console-client__screens::S-screens-023 [console-screens-025]) — 2026-12-26

Nothing changes on screen: a 401 on these five screens still lands you back at the login prompt, and any other failure still shows its own toast. What changed is how the code decides — the fifteen hand-written "is this an expired session?" branches on these screens were folded into the one shared helper, so a future fix to session handling reaches them automatically.

- **Why:** [console-screens-025] S-screens-021 made `TranslatesAuthErrors::expiredOr()` the screen layer's only spelling of the auth-reject arm, and 46 screens call it — but Collections, Playlists, PlaylistDetail, Favorites and WatchHistory still hand-wrote `self::isSessionExpired($e) ? self::sessionExpired() : new …FailedMsg(…)` in their reject closures. The shape was behaviorally identical, yet it re-exposed both halves the choke point exists to hide — the predicate and the escalation — so an arm edited there could forget one, and the census guards could only count call sites, not prove the bespoke form was gone.
- **What:** all 15 inline ternaries (4 Playlists, 4 Collections, 2 PlaylistDetail, 3 WatchHistory, 2 Favorites) became `static fn (\Throwable $e): Msg => self::expiredOr($e, <same fallback>)`, matching the arms the sweep already converted verbatim, including the wrapped multi-argument form `BrowseScreen` uses for the long `ExceptionSentences::composed(...)` and two-argument `PlaylistCreateFailedMsg` fallbacks. The five files' now-unused `SessionExpiredMsg` imports went with them; the fallback messages, stages and sentences are byte-identical, so every existing per-screen 401 pin passes untouched.
- **Also:** `tests/AppSessionTranslationTest.php` — a new census guard `testNoScreenHandRollsTheExpiredTernary()` counts the `self::isSessionExpired($e) ?` shape across all of `src/` and demands zero outside the choke point's own body, so the acceptance ("grep -c … == 0") is pinned rather than grepped once. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — opening a large photo album no longer builds every card before the first frame (phlix-console-client__screens::S-screens-019 [console-screens-021]) — 2026-12-26

Entering an album now paints at the same speed whether it holds 30 photos or 3,000. The thumbnails of the cells you can see arrive as before; the rest of the album's cards are constructed as you scroll into them instead of all up front.

- **Why:** [console-screens-021] `PhotoAlbumScreen::__construct()` ran `PhotoCardFactory::fromPhoto()` over every photo in the album and spliced the whole card map into the grid. The album's photos are already in memory (no fetch), so the loop looked harmless — but it made first paint cost O(album length): a 3,000-photo album paid 3,000 object constructions before frame one, and the virtualized grid's sparse map was defeated by the wholesale pre-splice it exists to serve.
- **What:** the constructor now builds cards only for the initial window — the same `[0, GridSweep::windowEnd()]` the paged screens fetch by — and seeds the sweep's requested window to it (`withFreshWindow`). `afterGridChange()` applies the planner's own dedup to the local build: a cursor move inside the built window constructs nothing, a move outside it builds the covering overscan window via `withItems()` before the keep-set release and the thumbnail fill run, so the -051 churn memo and the generation-tagged poster dispatch law are untouched. Nothing is fetched: the "range" here is a synchronous slice of the in-memory photo list (`buildCards()`).
- **Also:** `tests/Screen/PhotoAlbumScreenTest.php` — four arms pin the acceptance law: the constructor builds exactly the initial window (every overscan-window cell present, the cell beyond it a skeleton, `loadedCount()` equal to the window and never the length); first paint is length-independent (300-photo and 3,000-photo albums build the same card count); scrolling builds more (a move inside the window re-builds nothing, `End` covers its window and the cursor's cell is built so Enter still opens); and the built cells queue their thumbnails on paint and on scroll. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the movie/episode detail page no longer re-types its whole metadata panel on every frame (phlix-console-client__screens::S-screens-017 [console-screens-019]) — 2026-12-26

Sitting on a detail screen — reading a synopsis, waiting on a download, letting the heartbeat tick — no longer pays for the title block, the cast avatars, the More-Like-This rail and the synopsis window to be recomposed from scratch every single frame. The panel is built once and reused until something it actually shows changes; a watch/like/rating/favorite update, a scroll, a rail cursor move, a resize or a theme switch recomposes it exactly once, and every other frame is free.

- **Why:** [console-screens-019] `metadataColumn()` ran the full leaf composition — header lines, per-cast avatar chips, the similar-rail window, the markdown synopsis — inside `view()`, and `view()` runs every frame. The item is static between mutation messages, so the steady state on the app's heaviest screen was constant per-frame CPU and allocation for pixels that had not moved. The table screens had already solved this with the `RowMemoized` trait ([S-screens-34]); the detail screen's one big row had simply never been given the same treatment.
- **What:** `DetailScreen` now `use`s `RowMemoized` and wraps the column in `memoRowLine()` — the old composition moved verbatim into `composeMetadataColumn()` behind the memo. Following the trait's key law, the memo key enumerates every input the builder reads: the data version plus the geometry (`columnWidth()`, `bodyHeight()`) and the theme id, which the builder reads directly. The data version rides the trait's `rowsVersion`, advanced at every write to the column's row-source data — the item load, ratings landing or reverting, the favorite/watched/like optimistic flips and their server echoes and failure reverts, the similar list and its ▶ cursor (which paints INSIDE the column, unlike a table's cursor), the synopsis scroll, the play notice and every download-state change including the ~4 Hz byte-sample tick. The trait's pass-eviction keeps the single-entry memo bounded at no cost.
- **Also:** `tests/Screen/DetailScreenMemoTest.php` — the built-once counter pin (first leaf frame builds 1, the next ten build 0) plus one invalidation arm per mutating message family (watched, liked, rated, favorite, scroll, rail cursor, play notice, download tick, resize, re-theme), each asserting the change recomposes exactly once and the re-frame after it builds nothing; a container-screen arm pins the grid path never enters the memo. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a Japanese or Chinese failure toast no longer gets a stray Latin period glued onto its own full stop (phlix-console-client__screens::S-screens-008 [console-screens-009]) — 2026-12-26

A translated error line that already ends in its own sentence mark — the ideographic full stop `。` every terminated Japanese catalog line closes with, or the full-width `．`/`｡` a Chinese line can carry — now renders exactly as the catalog wrote it. Before this, the sentence-terminating step only recognized the Latin `.!?…`, so a correctly terminated CJK toast was closed a second time and the seam painted on screen: `満員です。.`.

- **Why:** [console-screens-009] `ExceptionSentences::terminate()` tested "already a sentence?" with `/[.!?…]$/u`, a Latin-only class, while the shipped ja catalog closes 364 lines with `。` (U+3002) and carries full-width `！`/`？` too. Every localized arm of the ladder runs its line through `terminate()`, so a native reader saw machine glue — a mismatched Latin dot after their own full stop — on a line the translators had already ended.
- **What:** the recognition set is now a named constant, `FINAL_MARKS = '.!?…。．｡！？'`: the Latin three, the ellipsis, the ideographic full stop, its full-width and half-width stop twins (`．` U+FF0E, `｡` U+FF61, the zh shapes), and the full-width exclamation and question marks. Widening is **recognition only** — what gets appended to a line that chose no final mark at all stays the Latin `.`, because which stop glyph an unterminated sentence earns is catalog copy, not something the display boundary invents; the Japanese context clauses screens hand in (which end on a bare verb, `…できませんでした`) are exactly the lines that rule still applies to. The set is measured, not guessed: a sweep over every shipped catalog found `。`/`！`/`？` as the only additional sentence-final marks, and the label/colon/bracket/quote/pictograph tails were classified as non-stops and left alone.
- **Also:** `tests/I18n/ExceptionSentencesTest.php` — a data-provider dataset pins both families byte-for-byte (`。` and `．`/`｡`, plus the full-width `！`/`？` and the Latin marks that must stay recognized), an arm pins that an unterminated CJK line still earns the Latin dot and not a stop, and a catalog sweep test reads `FINAL_MARKS` off the class via reflection and walks every `Locale::SUPPORTED` catalog: any line ending on a sentence mark outside the set fails naming its codepoint, and a planted mark outside it reddens the test rather than sitting quietly beyond the law. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a failure toast with a machine code on the wire now speaks your language instead of the server's (phlix-console-client__screens::S-screens-007 [console-screens-007, console-screens-008]) — 2026-12-26

A server refusal that arrives with its stable error code — "watch group is full", "stream limit reached", "sign-ins are disabled here" — now renders the client's own translated sentence for that code, so a German, Spanish or Japanese user reads one language end to end instead of an English server string dropped into the middle of their toast. A refusal that carries prose with no code still shows that prose, but it now ends as a sentence rather than mid-word.

- **Why:** [console-screens-007] `ExceptionSentences::wireReason()` returned `clamp($e->getMessage())` — the server's English envelope text, flattened and cell-capped but neither translated nor looked up by code — and `composed()` spliced it after a localized context clause (`'Failed to join room: ' . $wire`), so every mutation-failure toast on Detail / Collections / Playlists / Browse mixed two languages in non-`en` locales. The class docblock ratified the pass-through as a scope decision and `ApiError` has carried the server's stable `errorCode` since S-cononce-031, but nothing consumed it: the estate error-code doctrine (@phlix/contracts `src/errors.ts` — servers speak codes, clients speak languages) and this client's own websocket twin (`SyncPlayErrors::localize()`, S-playback-41) both make the code the renderable half. [console-screens-008] the same wire arm returned verbatim while every localized arm passed through `terminate()`, so a server message with no trailing mark rendered a toast ending mid-sentence.
- **What:** the wire arm is now a three-arm ladder (`ExceptionSentences::reason()`). A code with a row in the new `CODE_KEYS` table renders that catalog line and the server's prose goes to the log; a code with no row yet renders nothing displayable and falls to the caller's curated fallback or the house generic — the `SyncPlayErrors::localize()` unknown-code arm, so an unmapped future code cannot re-open the leak; only a codeless reason reaches the screen as text, and then flattened, re-sanitized at the display boundary (`Sanitize::untrustedForDisplay`, so the class no longer trusts that every `ApiError` was minted in `ApiClient::decode()`), cell-capped and `terminate()`d. The table deliberately carries rows only for codes this client already has localized lines for — no new prose minted, so all seven shipped catalogs resolve every entry — and `stream.limit` maps as the registry twin of `stream.limit_exceeded` to one line, the way `SyncPlayErrors` maps a SCREAMING carrier and its dotted twin. A known code now also logs (previously the wire arm logged nothing), and `log()` names the code beside the class+message so the diagnostic says which row selected, or failed to select, what rendered. An empty codeless reason renders no reason at all rather than a one-dot toast.
- **Also:** `tests/I18n/ExceptionSentencesTest.php` — five new arms: a coded `ApiError` renders the table entry and not the server prose; a composed coded toast keeps one localized voice; the same code renders its own catalog line in `en`/`de`/`es`/`ja`; the registry twins render byte-identically; an unmapped code renders the caller's curated fallback, the house generic, or the terminated context clause, never server English; the code+prose pair rides the log surface. The old "wire prose passes through byte-identical" pin becomes "codeless wire prose renders as a terminated sentence" (its console-screens-008 tooth), joined by arms pinning the display-boundary sanitize and the empty-reason leg. `tests/AppTest.php`'s login-headline pin rotates to the terminated form for its codeless 401 envelope. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a long name on the selected Collections/Playlists/playlist/For-You row no longer wraps under its cursor (phlix-console-client__screens::S-screens-006 [console-screens-006]) — 2026-12-26

Navigating a list whose names are longer than the window no longer splits the highlighted row in two: the ▶ cursor and its name ride one physical line again, and the name keeps its tail instead of being word-wrapped out of sight by the panel border.

- **Why:** [console-screens-006] the four ▶-cursor lists (`CollectionsScreen::renderItem()`, `PlaylistsScreen::renderItem()`, `PlaylistDetailScreen::renderItem()`, `RecommendationsScreen::body()`'s card title) cut the title to the panel INTERIOR (cols-4) while composing the 2-cell `▶ ` prefix outside that cut, so the selected row wrote cols-2 cells into a cols-4 leaf; the bordered content panel word-wraps the overflow, stealing a body row and dropping the tail — of exactly the row the user is on (probed at cols=60: the frame rendered a line holding only `▶` and a second line holding the name). The budget law is the LoginScreen.php:55-66 docblock's: an in-panel line pays its prefix out of the cols-4 interior.
- **What:** the three `renderItem()` cuts move cols-4 → cols-6 (max(1, …) floor keeps a degenerate width from inverting), and the recommendation card's title budget moves cols-4 → cols-8 under its existing min(50) cap, because that row composes TWO 2-cell prefixes (`▶ ` from the list, `★ ` from the card). The cuts stay on the vendor `Width` scorer — panel rows clip with the same scorer (the S-screens-058 / LabelBudgetWideGlyphTest law), so the finding's alternate "slice by DisplayCells after composition" arm is the forbidden one and the "budget at cols-6" arm is the one taken.
- **Also:** `tests/Screen/CursorRowBudgetTest.php` — per-screen budget pins (the exact bytes the vendor cut produces at cols=60) plus narrow-width frame goldens that demand the composed `▶ `+name ride ONE physical line and no frame line exceed the terminal; the Recommendations golden runs at both cols=60 and the cols=40 width where the old budget actually wrapped. `tests/Screen/LabelBudgetWideGlyphTest.php` re-pins the Collections/Playlists budget numbers cols-4 → cols-6 (its scorer law is untouched). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the signed stream URL's argv exposure is stated at the player's construction site, with the reason it stays there (phlix-console-client__playback::S-playback-060 [console-playback-085]) — 2026-12-26

Nothing changes about what plays or how. What changes is that the reason the signed stream URL sits in the media child's command line is now written down where the child is built, and locked there by a test, so the exposure is a recorded decision rather than something the next reader has to rediscover.

- **Why:** [console-playback-085] the class docblock said the signed `stream_url` is "fed verbatim" to ffmpeg and left it there. The URL is a bearer credential (`?exp=&sig=`), and the vendor sugar-video channel hands it to every media child as `proc_open()` argv, so a same-uid local observer running `ps` can read it for the play duration. The seat's acceptance allowed either a stdin/file channel (the mpv IPC idiom) or the tradeoff documented at the construction site with the reason. The first arm is forbidden by the vendor, not merely unwired here: `FfmpegDecoder::buildCommand()` places the source verbatim after `-i` and ends the argv with a bare `-` — the OUTPUT pipe, since decoded frames ride stdout — the decoder closes the child's stdin immediately after spawning, and `open()` refuses the exotic input protocols (`pipe:`, `fd:`) that could smuggle a URL in. A temp-file input would carry the same bearer string in a world-readable path and add a cleanup surface; redacting argv in place needs a shell wrapper, which the vendor's no-shell array form exists to forbid.
- **What:** `productionFactory()` — the construction site — now states the chosen path, the four vendor reasons no non-argv channel exists, what the vendor's `SECRET_QUERY_KEY_PATTERN` posture does and does not cover (log/error redaction, a different channel than a live process listing), and the bounded exposure accepted in exchange for not forking the vendor's decoder boundary. The class docblock's "fed verbatim" keeps its honesty by naming that note and pointing at it.
- **Also:** `tests/Docs/SignedUrlArgvDocsTest.php`, a two-sided pin in the `PlayerKeyDocsTest` derive-don't-restate idiom. One side requires the construction-site prose to keep stating the tradeoff and its pointer to this test; the other re-reads the VENDOR sources and requires the `-i $source` placement, the trailing output-pipe `-`, the closed stdin, the non-file protocol refusal and `Player::open(string $videoPath, …)` to still be the shapes that made the tradeoff necessary — so if sugar-video ever grows an input channel, this test reddens and says to take the new channel rather than let the note go stale. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the player's key-case law is stated once, accurately, and every arm is pinned to it (phlix-console-client__playback::S-playback-056 [console-playback-074]) — 2026-12-26

Nothing moves on screen and no key changes what it does. What changed is the guarantee: the sentence the player code used to quote ("shift-runes open pickers, plain-runes act") described only two of the sixteen handled letters, and the real law it was trying to describe is now stated in the handler and enforced by tests, so the docs and the code can no longer drift apart silently.

- **Why:** [console-playback-074] the comment asserted 'shift-runes open pickers, plain-runes act', yet arms like `'o'||'O'` accepted both cases while `'s'` stayed plain-only and `'S'` was deliberately eaten by the subtitle picker — the quoted law was true only for the genuinely split letters `S`/`s` and `C`/`c`, and no test pinned any arm's shape, so drift could not redden.
- **What:** the `handleKey` docblock now states the law the arms actually follow — a letter whose two cases drive different things is split (shift rune opens the picker, plain rune acts: `S`/`s`, `C`/`c`), every other letter answers both of its cases alike — and the two inline arm comments point at it instead of quoting the stale sentence.
- **Also:** four arm-shape pins in `tests/Docs/PlayerKeyDocsTest.php`, derived from the token stream like the existing census: every unsplit letter must answer both cases in one arm (a plain-only or shift-only arm for any other letter reddens, naming the arm), each split letter must keep its picker-only and act-only arms with the picker arm FIRST (a both-case arm swallowing a split letter's shift rune, a vanished arm, or a flipped order all redden), and the docblock must keep stating the law. The chain walker behind the census was factored into `extractRuneChains()` so census and shape pins read the same parse. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the test suite can no longer bleed environment state or kill a sibling lane's player (phlix-console-client__playback::S-playback-051 [console-playback-064, console-playback-065, console-playback-066]) — 2026-12-26

Nothing moves on screen. Three hygiene holes in the test suite itself are closed, so a green run means the same thing regardless of which order the tests executed in.

- **Why:** [console-playback-064] `SyncPlayTlsDialRoundTripTest`'s two env-override tests restored `PHLIX_SYNCPLAY_WS_SCHEME` with `putenv(KEY.'=')`, which leaves the variable DEFINED-EMPTY rather than unset; any later env-read path that distinguishes `''` from unset (and `getenv()` does — false vs. empty string) would then behave differently depending on whether these tests had run first — order-dependent cross-test bleed. [console-playback-065] `Framing::decode()`'s non-object arm (`JsonException('Message must be a JSON object')`, the guard that keeps bare scalars like `'"x"'` from becoming frames) had zero test references — grep of `tests/` found no hit on the message. [console-playback-066] the live-playback test's watchdog ran `pkill -9 -f phlix-player`, a pattern matching ANY process whose command line contains that string — sibling lanes' fixtures, other terminals — while the same test's own clip name was already `getmypid()`-suffixed.
- **What:** both TLS tests now capture the prior `getenv()` value and restore it exactly — `putenv(KEY)` (unset) when it was unset, `putenv(KEY.'='.$prior)` when it was set. The new `tests/Unit/Api/SyncPlay/FramingTest.php` pins the guard with `expectException`/`expectExceptionMessage` arms on `decode('"x"')` and `decode('5')`, plus an object round-trip twin proving the refusal is the non-object arm and not `decode()` rejecting everything. The watchdog pattern is now built from the pid-suffixed clip basename, so it can only ever match this test's own ffmpeg.
- **Also:** `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a cast can no longer be pointed at a local file path or a hostile poster by a bad server (phlix-console-client__playback::S-playback-049 [console-playback-062, console-playback-083]) — 2026-12-26

Two holes in the cast/playback URL gate are closed: the poster image forwarded to a TV now passes the same authority check the stream does (a refused poster simply shows no art — the cast is unaffected), and a media path with no scheme is honoured only when it sits inside the local media roots the client actually uses, so a server value like `/etc/passwd` lands on the ordinary "no playable source" refusal instead of reaching ffmpeg or a renderer device.

- **Why:** [console-playback-062] `CastScreen::castPromise()` joined the item's `posterUrl` with the bare `resolveUrl()` while the stream beside it rode the gated `resolveMediaUrl()` — the cast bridge makes the LIVING-ROOM DEVICE fetch that thumbnail, the same trust boundary as `media_url`, so a hostile server could point the TV at `file://` or any foreign host through the art slot. [console-playback-083] `ResolvesUrls::resolveMediaUrl()`'s scheme-less arm returned any resolved value unchecked (the dev/selftest local-clip pass-through the docblock sanctioned), and nothing pinned it to that use: a server-supplied absolute path (`/etc/passwd`), a bare relative path or a `../` escape walked straight through toward downloads, chrome and renderer devices.
- **What:** the poster now goes through `CastScreen::castPosterUrl()`, which runs the same gated arm as the stream and degrades a refusal to "no poster" (the arm an empty `posterUrl` already took). The trait's local arm is confined to an explicit allowlist — `ResolvesUrls::localMediaRoots()` — checked on the literal resolved path (absolute, traversal-free, at or beneath a root, no realpath widening); the root set is the system temp directory, where the sanctioned dev/selftest fixture clip lives.
- **Also:** `tests/Unit/Screen/ResolvesUrlsLocalMediaRootTest.php` (the confinement: sanctioned clip passes, hostile absolute paths / bare relatives / dot-dot escapes refuse, the http arms unchanged) and two behaviour pins in `tests/Screen/CastScreenTest.php` (a server-hosted relative poster is made absolute through the gate on the Roku `send` body; a foreign-host or `file://` poster ships `thumbnail: ''` while the stream still casts). `MediaAuthorityWiringTest` flips its structural law: the ungated-join artwork pin becomes a FORBIDDEN pattern for the device-forwarded poster, the CastScreen gated-resolver count moves 1 → 2, and the display-only `PosterFetchPolicy` carve-out keeps its documentation arm. The App-side twin `resolveMediaUrl()` (noted out-of-group in the seat) is left as-is — flagged for the shell lane. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — a cast command is now proven replayable: building it touches the network zero times and running it posts exactly once (phlix-console-client__playback::S-playback-057 [console-playback-076]) — 2026-12-26

Nothing moves on screen. What changed is the guarantee behind the Cast screen: the law that a cast command hits the wire only when the command RUNS — never while the key press is being handled — is now pinned by a test that dispatches the same command twice, so the next edit that reaches for the old eager build reddens CI instead of quietly re-firing a POST /cast per pass.

- **Why:** [console-playback-076] `castCmd()` performed its network POST eagerly inside `update()`, deferring only the await: the command was not replayable and double-fired if the builder ever ran twice, while `discoverCmd()`/`statusFetchCmd()` already deferred the call inside the closure. The deferral itself landed with the prereq's shared wrap (`guardedCmd()`, S-playback-044 / console-playback-053), which dispatches the client call inside the `Cmd::promise` closure body — but no test counted BOTH halves of the acceptance, so the law had no pin of its own.
- **What:** `CastScreen::castCmd()`'s deferral comment now names the replayability law beside the sync-throw law, and the screen keeps its one shared wrap: every builder on the file defers the client call into the command.
- **Also:** `testCastCommandFiresOnePostPerExecutionAndNeverAtBuildTime` in `tests/Screen/CastScreenTest.php` — the Enter pass that only BUILDS the command must leave the request count at the four discovery legs (zero wire hits per update pass), the first execution must add exactly one POST /cast, and a SECOND execution of the same closure must add one fresh POST (once per execution, matched to the discoverCmd idiom). Reverting the builder to an eager build reddens the zero-hit arm; re-introducing a build-time side effect reddens the replay arm. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a dead cast transport can no longer crash the cast screen, and a total discovery outage now says which failure families killed it (phlix-console-client__playback::S-playback-044 [console-playback-053, console-playback-080]) — 2026-12-26

Every cast command — device discovery, the cast send, pause/resume/seek, the `x` stop and the status poll — now routes the client call through one shared guard, so an HTTP stack that dies before it can hand back a promise lands as the screen's own failure message instead of escaping as a raw throw; and when every cast backend is down, the error row cites the exception CLASSES the dead legs failed with (e.g. "Cast discovery failed — no cast backend answered. (Phlix\Console\Api\NetworkError)"), so the outage names its failure families without ever quoting a server message.

- **Why:** [console-playback-053] `discoverCmd()` alone wrapped its client call in try/catch→rejected-promise; `castCmd()`, `stopThenCastCmd()`, `actionCmd()` and `statusFetchCmd()` called `ApiClient`/`CastClient` verbatim inside their closures — safe today only because `send()` never sync-throws, and the asymmetry was a loaded footgun for the next edit. [console-playback-080] `CastClient::discoverBackend()`'s rejection arm mapped the Throwable to `[[], true]` and the Throwable evaporated: the total-failure rejection carried only a bare log-only sentence, and the docblock promised the reason must not leak verbatim while keeping no sanitized detail at all.
- **What:** `CastScreen::guardedCmd()` (with its promise-level twin `guardedCall()`) is the one sync-throw wrap: the client call is built INSIDE the command, a synchronous throw is normalized into a rejection, and every settle arm is mandatory so no rejection passes a null handler. All five promise builders route through it, and `castPromise()` sits behind `guardedCall()` so the chained stop-then-cast leg is guarded at promise level too. `CastClient` gains a per-fan-out detail channel: each failed leg's exception CLASS (never its message) joins `lastDiscoveryFailureClasses()`, reset by every new `discover()`, and the screen's discovery error row composes the curated sentence plus the de-duplicated class list.
- **Also:** pins in `tests/Api/Cast/CastClientTest.php` (the total-failure channel reads the honest `NetworkError`/`ApiError` taxonomy the API boundary mints, de-duplication, the partial-outage trace, the per-discovery reset) and in `tests/Screen/CastScreenTest.php` (the error row cites the classes with no message prose, and five sync-throw tests — cast send, `x` stop, transport action, status poll, stop-then-cast chain — each driven on a transport that answers discovery and then throws before returning a promise; reverting any builder to a verbatim call reddens its test with the raw throw escaping `runCmd`). Two pre-existing in-flight-lock tests re-pin to the deferred-dispatch law (the POST hits the wire when the command runs, not at key-press). The `DeferredMutationGuardTest` CastScreen eager-`actionCmd()` debt pin retires 2 → 0 in the same commit, as the ratchet law requires. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the hub-relay voice-command lane stops typing when the hub token cannot be minted (phlix-console-client__playback::S-playback-043 [console-playback-051, console-playback-058, console-playback-078]) — 2026-12-26

Three hardenings on the socket that carries "Alexa, play X" to this client. A hub frame stamped in the far future is now refused instead of replayed: previously any future `issued_at` sailed through the freshness check and kept re-arming the duplicate-suppression window for a full minute. A late WebSocket error carrying its close code as text (which is how a WebSocket close code arrives) no longer crashes the relay lane. And when the hub refuses to hand out a relay token, the reason now reaches the app log, so a connection that gives up after five tries says something about auth instead of going quiet.

- **Why:** [console-playback-078] `connect()`'s token-provider catch mapped any throwable to a null token with no log line, so the reconnect ladder ticked invisibly and the terminal `exhausted` status carried no hint that the failure was an auth failure. [console-playback-058] `parsePendingCommandFrame()` checked `is_int($issuedAt)` and the ingestion guard tested only the past side of `STALE_COMMAND_HORIZON_SECONDS`, so a far-future stamp passed both and `wasAnsweredWithinDedupeWindow()` churned re-answers for 60s. [console-playback-051] `onError` declared `int $code` against the vendor callback shape `SyncPlayService`'s own arm documents may deliver as a string, and this file runs under `declare(strict_types=1)` — one late echo would TypeError inside the pump.
- **What:** a `FUTURE_ISSUED_AT_GRACE_SECONDS` ceiling (30) beside the existing horizon, enforced in `handleFrame()` after the stale guard and before the dedupe check so a refused triple never enters the idempotence map; the skew promise the horizon docblock already made is kept, since a stamp inside the grace still dispatches. `onError` takes `int|string` (nothing is read off the code today, so the widened signature is the contract). The token catch error_logs one line, class only, through `Sanitize::untrustedForDisplay()` and cut to 96 chars — the same off-tty shape the reconnect arm standardised (console-playback-084, landed via S-playback-059) — because the provider's message can carry token material.
- **Also:** three red-first pins in `tests/Unit/Api/SyncPlay/HubRelayConsumerTest.php`, each mutation-killed: the string close code (reverting the parameter to `int` reddens it with the vendor TypeError), the far-future refusal with its dedupe-map emptiness asserted by reflection plus its inside-the-grace twin (widening the ceiling back to `PHP_INT_MAX` reddens it), and the auth-hint log (deleting the `error_log` call reddens it) driven on a `FakeClockLoop` through a real `WorkermanEventBridge` so the rung is proven still armed — the failure stays reconnectable, only the silence left. The pre-existing skew case at `now + 10` stays green throughout: it is inside the grace. The new log prefix was enrolled as a disclosed keep in `scripts/check-i18n-hardcoded.php` (log-only `error_log` prefix, same class as the three HubRelay keeps already there), rotating the `I18nGuardScopeTest` keep pin 266 → 267 and both dated `docs/i18n.md` totals with it, as the guard-count pin demands. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — reconnects and session-create retries now wait instead of hammering a failing server (phlix-console-client__playback::S-playback-039 [console-playback-047, console-playback-052]) — 2026-12-26

When the hub or the server goes briefly unreachable, the client backs off on a proper doubling ladder everywhere it retries: the SyncPlay socket and the hub-relay socket keep their 1s, 2s, 4s, 8s, 16s reconnect schedule, and opening a watch session — which used to re-POST back-to-back the moment a create failed — now waits the same ladder (1s after the first failure, 2s after the second) before its bounded retries. A server that is already failing stops receiving three immediate POSTs for one title open.

- **Why:** [console-playback-047] the `base * 2 ** n` reconnect formula was hand-rolled twice in-group — `HubRelayConsumer::scheduleReconnect()` and `SyncPlayService::attemptReconnect()` — while the vendor sugar-async `Backoff` (present in `vendor/sugarcraft/sugar-async`) already owns that primitive with jitter and tests; two copies of one law are free to drift. [console-playback-052] `PlayerScreen::createSessionAttempt()` recursed with no delay at all, so a transient create failure re-POSTed immediately up to `MAX_SESSION_CREATE_ATTEMPTS`, contrasting the syncplay ladder's own law.
- **What:** all three seats now compute their rung from `Backoff::new(baseMs)->secondsForAttempt(n)` (1-based, ceiling schedule `base * 2^(n-1)`, no jitter — the rung COUNTS stay each class's own budget constants). `PlayerScreen` gains a `sessionRetryDelay` constructor seam defaulting to `React\Promise\Timer\sleep` on the process loop, mirroring `BrowserTransport`'s existing delayed-retry posture (whose sleep stays noted for the api group, not counted here).
- **Also:** timing pins from scripted clocks — `tests/Unit/Api/SyncPlay/ReconnectBackoffLawTest.php` drives both transports on `FakeClockLoop` (the hub seat through a real `WorkermanEventBridge`, proving the static Timer facade routing, not just the arithmetic) and asserts the two ladders arm one identical `[1,2,4,8,16]` schedule; `tests/Screen/PlayerScreenTest.php` gains the session-create rung pins ([1.0, 2.0] waits between the three POSTs, and the recovery rung of 1.0s) with the rest of the suite settling the injected sleeper at once so no test spends wall clock. Mutation-proven: reverting the PlayerScreen retry to the immediate recurse reddens the rung pins while the count pins stay green. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — casting and stopping now show you what the client is waiting on (phlix-console-client__playback::S-playback-034 [console-playback-041, console-playback-054]) — 2026-12-26

Press Enter to cast and the device list immediately says "Casting to Living Room TV · Chromecast…" instead of sitting motionless for seconds; press `x` to stop and the transport header wears a " · stopping…" badge, and the list only takes the device back from you once the stop really succeeded — if the stop POST fails, you stay on the transport with the live session intact instead of being shown a released device that is still streaming.

- **Why:** [console-playback-041] the cast round-trip lock (`castInFlight`) guarded repeat Enter but was never surfaced — `isCastInFlight()` had zero callers outside the class and the picker rendered no progress line, so a slow cast looked like a dead key. [console-playback-054] `stop()` returned `toPicker(sessionStopped: true)` beside the still-pending stop command, so the badge and the mode flipped BEFORE the POST settled: a failed stop showed the device as released while it kept playing (the docblock had carried that as an accepted residual; the finding kept it Low and asked for a real 'stopping…' state with settle-only demotion).
- **What:** the picker's head line swaps to `cast.in_flight` ("Casting to {device}…", naming the target stamped when the lock is taken) while the send is unresolved, on the same line so the table window never shifts. The `x` stop gains a `stopping` stamp rendered as the `cast.badge_stopping` badge on the transport header (appended before the CU-054 cell billing), and its round-trip now maps to the new `CastStopDoneMsg`/`CastStopFailedMsg` pair: only the success arm demotes to the picker and retires the live badge; the failure arm keeps Transport, keeps the live session and its re-entry affordance, and toasts the reason. A 401 on the stop still surfaces the session expiry through the screen's auth-error translation. Both keys join all seven catalogs.
- **Also:** `tests/Screen/CastScreenTest.php` gains the in-flight pins (locked picker names the target, the launch prompt is swapped in place, the failed settle restores it) and the stop-settle pins (intent shows the badge without demoting, the success arm retires the badge, the failure arm keeps the transport affordance); the two pre-existing `x` tests re-pin to the settle-only law. Mutation-proven: reverting `stop()` to the eager `toPicker(sessionStopped: true)` reddens the stopping-badge and failed-stop pins. `tests/Screen/DeferredMutationGuardTest.php` shrinks the CastScreen eager-`actionCmd()` debt pin 3 → 2 in the same commit, as the ratchet law requires: the stop site was the third and the settle-only rewrite dispatches through a deferred `Cmd::promise` arm instead. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — scrubbing on a plain text terminal no longer pays for sprite previews it can never show (phlix-console-client__playback::S-playback-033 [console-playback-040]) — 2026-12-26

You run the client on a terminal that renders posters as half-block ANSI text and you press left or right to scrub: the client used to fetch the trickplay sprite sheet and timeline over the network, then have nothing to draw them with. It now asks for them only when the terminal renders pixel graphics (sixel / kitty / iTerm2), so a text-only session spends zero requests on previews it cannot compose.

- **Why:** [console-playback-040] the lazy first-scrub fetch in `PlayerScreen::seekBy()` was gated only by the one-shot `$trickplayFetchAttempted` latch, never by whether this terminal has a consumer for the tiles. The accepted smallest change is the fetch gate (the seat's alternative — a scrubber render seam composing tiles and surfacing `TrickplayFailedMsg` — was not taken; the decision is recorded here either way). The gate rides the app's single terminal-capability answer, the same verdict `App::openPlayer()` already uses to open the video in the poster mosaic's render mode; the config-pinned/shared-probe consolidation of that answer into one named decision belongs to S-playback-041, which this step consumes rather than re-derives.
- **What:** `PlayerScreen` gains a `graphicsCapable` constructor flag (fail-closed default `false`, so no other construction site starts spending requests by accident) and `seekBy()` dispatches the fetch behind it; `App::openPlayer()` passes `!$this->posters->isInline()` — the poster mosaic's own inline-cell answer, the identical verdict the `productionFactory()` line beside it already opens the video in. The two README trickplay claims are qualified in the same commit, because the docs census re-reads the shipped surface.
- **Also:** `tests/Screen/PlayerScreenTrickplayTest.php` gains the acceptance pin — three scrubs on a non-capable screen return a null command each and dial the cache transport zero times — plus its honesty twin proving a capable screen still spends exactly one request, so the gate is not a blanket suppression. The pre-existing fetch pins opt into the capable terminal explicitly rather than inheriting a different default. Mutation-proven: dropping the `graphicsCapable` term from the `seekBy()` guard reddens the new non-capable pin and nothing else. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a CJK title in the frame under the SyncPlay overlay no longer freezes the client (phlix-console-client__playback::S-playback-027 r1 cure) — 2026-12-26

When the video you are watch-partying has a title the terminal draws two cells wide (a CJK or emoji glyph) sitting exactly at the column where the SyncPlay status box starts, the overlay used to hang the whole client — the screen stopped painting entirely. It now draws the box with at most one cell of overhang, the same pre-existing straddle behaviour as before the cell-billing work, instead of spinning forever.

- **Why:** the r1 review caught that the round's `takeCells()` reservation loop (`src/Ui/SyncPlayOverlay.php`) shrinks the budget by the surviving reserved-glyph count while `DisplayCells::string()` still exceeds it — but `Width::takeAnsi`, unlike `truncateAnsi`, INCLUDES a straddling wide cluster whole, so a leg ending on a non-reserved 2-cell glyph comes back at vendor width `cells + 1` with `extra === 0`, the re-take budget equals `cells`, and `takeAnsi` returns the identical string: a fixed point, and the loop never terminates. The same dead stop exists in the mixed case (a reserved ⏸/▶ plus a straddling CJK tail): the budget moves to `cells - extra` yet the take is still a fixed point, so a break keyed on `extra === 0` alone would not have cured it. `$under` is a live player-frame line carrying server-controlled text, so a render-path hang is a client freeze.
- **What:** the loop now breaks on no-progress — when the re-take returns the identical string it accepts the unpaid remainder, which is exactly the pre-existing one-cell straddle overhang the single vendor take produced before this step. ASCII and reserved-glyph-only paths are untouched: they shrink strictly and still pay the reservation in full.
- **Also:** two regression tests in `tests/Ui/SyncPlayOverlayWideGlyphTest.php` — a pure CJK base row at an odd `boxStartX` and the mixed reserved-glyph-plus-straddle row — pin the render returning with each frame row at most `cols + 1`. Mutation-proven: against the pre-cure loop both new tests hang (killed at 30 s); the full 12-test file is green at HEAD.

### Fixed — a room name or cast title carrying a wide emoji no longer shifts the SyncPlay overlay border or spills the cast panel (phlix-console-client__playback::S-playback-027 [console-playback-033, console-playback-075]) — 2026-12-26

When your SyncPlay room is named with an emoji the terminal draws two cells wide (the pause ⏸ and play ▶ glyphs), the status overlay's box used to size itself for one cell, so the right border painted a column late and on a short screen the whole frame scrolled up a line. The cast transport screen had the same fault: a title built from those glyphs overflowed the panel beside it and shoved its border. Both now bill the rows with the client's conservative cell measure, so what the terminal paints is what the layout reserved.

- **Why:** [console-playback-033] `SyncPlayOverlay` measured the box (`Width::string` at :100), the cell cut (:108) and the preserved left leg of the spliced frame row (:150) with the vendor scorer, while the repo's own CU-054 law (`src/Ui/DisplayCells.php`) says a line spliced into cols-exact frame rows must be billed with the conservative measure — the vendor scores U+23F8/U+25B6 as 1 cell and an emoji-aware terminal renders 2, so every reserved glyph pushed the physical line one cell past the column. [console-playback-075] `CastScreen::transportBody()` interpolated the ⏸/▶ glyph, a server-controlled item name and a catalog-length-dependent translated state word into fixed rows of the `cols - 4` content panel with no measure at all.
- **What:** the overlay's three cited sites now run through the conservative cell bill — the box width via `DisplayCells::string()`, and two private helpers (`fitCells()`, `takeCells()`) that keep the vendor ANSI-aware cut/splice as the first pass and shrink the budget by the surviving reserved-glyph count until the reservation is paid, so the cut still terminates and an ordinary line comes back byte-identical. The two transport rows are billed against the panel's `cols - 4` cells with the header truncated to fit and the name slot truncated to the remainder before the fixed glyph/separator/state run is composed.
- **Also:** two golden-frame tests pin the acceptance. `tests/Ui/SyncPlayOverlayWideGlyphTest.php` renders room-name, chat-leg and underlying-frame reserved-glyph runs at 40 columns and asserts every physical row is ≤ 40 conservative cells (the box rows exactly 40), plus a byte-exact ASCII frame proving the reservation costs ordinary names nothing. `tests/Screen/CastScreenTransportWidthTest.php` drives the real transport body through `CastStartedMsg` and pins the same law for ⏸/▶/CJK name runs at tight terminals, with the ASCII frame pinned byte-for-byte. Mutation-proven: against the pre-fix sources 7 of the 10 new tests redden. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the music playhead's pause/resume arithmetic is pinned at the session itself, so a future re-base regression fails CI (phlix-console-client__playback::S-playback-025 [console-playback-031]) — 2026-12-25

Nothing changes in the running client. What changes is that the two rules you feel when you pause a track and come back later — the pause gap never counts towards the position, and the resume re-marks the clock from the exact instant of the resume — are now asserted directly against `MusicSession` with a scripted clock, so a future edit that breaks either one reddens `composer test` instead of shipping a playhead that jumps.

- **Why:** [console-playback-031] the real-time playhead (console__playback 070) already exposes the `positionClock` seam, but the only test that drove it lived in `AppTest` and exercised the tick chain end-to-end; nothing pinned the pause→resume arithmetic at the session itself, so the re-base in `withPaused()`/`reanchor()` could regress (a resume that inherits the pre-pause anchor, or that drops the anchor entirely) with no direct guard.
- **What:** two tests in `tests/Audio/MusicSessionTest.php` drive a hand-set nanosecond clock. `testAPauseGapIsExcludedFromTheResumedPosition` parks a session at 0:30, pauses it, moves the clock ten minutes, and asserts the paused chain still advances by the +1 floor alone — then that a resume after those ten minutes ticks to 0:35, counting only the five seconds lived after the resume. `testTheResumeReBaseIsExactToTheInstantTheResumeHappenedAt` resumes at t=500 s and asserts the boundary arithmetic exactly: one nanosecond short of a full second stays on the floor, the exact second counts one, and 30 s later the position is 42+30 with no drift from the pre-pause anchor.
- **Also:** mutation-proven, not just green — dropping the `reanchor()` call from `withPaused()` (the "deliberately broken re-base" the acceptance asks for) reddens both new tests and nothing else; the source change was reverted after the proof. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — download refusals now speak in sizes and stop leaking raw transport prose (phlix-console-client__playback::S-playback-018 [console-playback-023, console-playback-024]) — 2026-12-25

A download that was too big, or that ended off its promised length, used to tell you so in raw byte counts — "declared 3221225472 bytes, above the 2147483648 byte limit" — and a stream or request failure pasted the server's own English transport sentence ("reset by peer", "connection refused") straight into an otherwise localized toast. Now a size reads the way the rest of the client prints it ("3.0 GiB"), and a transport failure keeps its detail on the log while the screen shows the house sentence for that family.

- **Why:** [console-playback-023] `declared_too_large` / `past_limit` / `incomplete` interpolated the byte integers verbatim where the estate already has a binary byte formatter, and the en `declared_too_large` row hard-coded the word "bytes" beside values that are not bytes once formatted. [console-playback-024] `stream_error` / `request_failed` passed `$error->getMessage()` into `{message}`, breaking the `ExceptionSentences` doctrine (src/I18n/ExceptionSentences.php:26-33) that raw transport prose rides the `previous` chain to the log and never into the UI.
- **What:** the three size rows now feed `{declared}` / `{limit}` / `{received}` / `{total}` through the house `Bytes::human` formatter (the one-out-of-int-range declaration keeps its raw spelling — there is no int to format), and both error rows route the `Throwable` through `ExceptionSentences::composed()` — a curated network sentence for the transport family, at most sanitized wire prose beside the localized context for a server `ApiError`. The five rows were re-worded once across all seven locales (the trailing unit word dropped so a formatted "3.0 GiB" reads correctly, `{message}` removed). The request-failure arm also learned to pass a refusal this service minted itself (the per-hop redirect law) through unchanged rather than re-wrapping it — nesting two sentence prefixes is what the doctrine forbids, and the specific refusal outranks the generic line.
- **Also:** `tests/Download/DownloadServiceCopyTest.php` pins the acceptance shape against the real service and catalogs — a GiB-class declaration refused with formatted sizes and no raw integer leaking through, an incomplete body reporting formatted totals, a streamed breach naming its limit as a size, and the transport legs proven to hide raw prose while a server `ApiError`'s wire prose still rides beside the context. The existing fail-closed and hardening suites' byte-count assertions were re-anchored to the formatted output. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — a watch group whose members did not change no longer rebuilds its roster on every server re-broadcast (phlix-console-client__playback::S-playback-021 [console-playback-027]) — 2026-12-25

While a group is playing, the server re-sends the whole room state every time any member reports a position — same members, frame after frame. The client used to throw away and rebuild its copy of the roster on every one of those frames, allocating a fresh member object per person plus a fresh room mirror, hundreds of times a minute for nothing. Now an identical membership list short-circuits the rebuild and the client keeps the objects it already holds; the moment the roster actually changes, the rebuild runs exactly as before.

- **Why:** [console-playback-027] `handleGroupState()`'s member block unconditionally ran two `array_map` passes over the id list, a `SyncPlayUser::fromArray()` allocation per wire entry, and a `new SyncPlayGroup(...)` reallocation of the room mirror — on every GROUP_STATE. The server's own re-broadcast cadence (one per position report, every 5 s per member) makes the steady state a repeated identical roster, so all of that churn was garbage with no observable effect.
- **What:** the rebuild is guarded by an id-list equality probe: the incoming entries' ids are parsed with `rosterEntryId()` — the same key precedence (`id` over `session_id`) and the same `Coerce::str` display sanitization `SyncPlayUser::fromArray()` computes — under the same `MAX_ROSTER_MEMBERS` cap the rebuild itself applies, so an equal list is equality of what the rebuild would produce, and the held roster objects and room mirror survive. The repaint callback (`onGroupState`) and the typing/roster wash still run on every frame: the wash prunes ids, and ghost typing legs can arrive between two identical rosters. The accepted, documented cost is that a rename leg riding on an unchanged id list is not adopted by group_state — renames ride INFO in place under the roster-authority law S-playback-014 grew, and the next membership change adopts every leg the frame carries.
- **Also:** `tests/Unit/Api/SyncPlay/SyncPlayRosterEarlyExitTest.php` pins both halves. Identity: a repeated identical group_state holds the SAME `SyncPlayGroup` object and the SAME `SyncPlayUser` instances (an always-rebuild mutation reddens these pins). Liveness: a changed roster still reallocates the group and still fires the departure diff, the roster-unknown typing wash runs on the early-exit arm, and the repaint fires on every frame, skipped rebuild or not (a blanket-skip mutation reddens those). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — auto-advancing to the next episode no longer lets the previous episode's still-in-flight trickplay or sibling fetches restyle the new player (phlix-console-client__msg::S-msg-009 [console-msg-009]) — 2026-12-25

Scrub near the end of an episode so its sprite-preview fetch fires, then let the player advance: the old episode's answer used to land on whichever player was on top, so the new episode's scrubber could wear the old one's sprites and its up-next row could be replaced by the old one's season window. The three player carriers now carry the item they were fetched for, and each player arm drops a carrier stamped for something else — the same law the detail hero posters already follow.

- **Why:** [console-msg-009] `App` routes every resolved message to the TOP screen, and the `TrickplayLoadedMsg`, `TrickplayFailedMsg` and `SiblingsLoadedMsg` arms in `PlayerScreen::handleItemMsg()` had no id to compare: the loaded pair carried only the `Trickplay` DTO, the failed carrier was a bare empty class, and the sibling window carried only `siblings`/`currentIndex`. A fetch in flight when `advanceTo()` swaps in the next episode's player therefore painted the NEW player with the OLD item's state.
- **What:** all three carriers gain a required leading `public string $mediaId` — required, not optional, per the fail-open stamping law — and `TrickplayFailedMsg` now names the failed item instead of being a bare marker. `fetchTrickplay()` captures `$this->item->id` at the request boundary and stamps both settled arms; `siblingWindow()` stamps the window with the current episode's id and the exhausted-season `-1` resolution carries the hunted episode's id. Each of the three arms returns `[$this, null]` on a mismatched id, identical to the hero-poster guard [S-msg-001] and the `SubtitleDownloadedMsg` arm already in this screen.
- **Also:** seven tests pin both halves. Producer: `testTheTrickplayFetchStampsTheRequestedIdOnBothArms` and `testTheSiblingHuntStampsTheWindowWithTheEpisodeItWalkedFor` drive the real fetches; guard: `testATrickplayPairForAnotherItemIsDropped`, `testASiblingWindowForAnotherEpisodeIsDropped` and the acceptance shape `testTrickplayResolvingAfterAnAdvanceLeavesTheNewPlayerUntouched` / `testASiblingWindowResolvingAfterAnAdvanceLeavesTheNewPlayerUntouched` plant a late carrier and assert the new player comes back unchanged — same object, null cmd, scrubber/season row untouched — then prove the guard is not a blanket drop. The S-msg-18 catalog harness gains `PLAYER_ASYNC_STAMPED` with `testPlayerAsyncCarriersStampMediaId`, the rot guard that reddens if any of the three ever loses its stamp, and the `ERROR_WORD_MESSAGE_COHORT` note records that `TrickplayFailedMsg` is no longer bare — it carries the id, not prose. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — opening a second detail screen over a first can no longer paint the first item's poster onto the second (phlix-console-client__msg::S-msg-001 [console-msg-001]) — 2026-12-25

Stack two detail screens (open a movie, then jump to a similar one) while a hero poster is still downloading: the late poster used to land on whichever screen was on top, so the second item could wear the first item's cover. The hero result now carries the item it was fetched for, and a screen drops any hero stamped for something else — the same law the detail payload and ratings already follow. Book covers get the same stamp and the same guard.

- **Why:** [console-msg-001] `App` routes every resolved message to the TOP screen, and `DetailScreen::handleItemMsg()` guards the `DetailLoadedMsg` arm (`$msg->item->id !== $this->id`) and the `RatingsLoadedMsg` arm (`$msg->ratings->itemId !== $this->id`) against exactly that — but the `DetailPosterLoadedMsg` arm had no id to compare: the carrier held only `marker`/`imageId`/`digest`, so a hero that resolved for a buried screen painted over the screen on top. `BookDetailScreen`'s cover arm had the same hole with the same shape.
- **What:** both hero carriers (`DetailPosterLoadedMsg`, `BookDetailPosterLoadedMsg`) gain a required leading `public string $mediaId` — required, not optional, per the fail-open stamping law: an optional tag is a tag that quietly stops being stamped. `DetailScreen::fetchHero()` and `BookDetailScreen::fetchHero()` capture `$this->id` at the request boundary and stamp it onto the resolved carrier, mirroring `fetchRatings()`/`fetchSimilar()`; each hero arm now returns `[$this, null]` on a mismatched id, identical to the `DetailLoadedMsg` guard. The `S-msg-18` catalog harness's poster-family arm is split: the four cell/grid carriers stay `mediaId`-free, while the two hero carriers move to a new `HERO_POSTER_LOADED_FAMILY` whose rot guard reddens if either ever loses its stamp — the adjudicated exception the property-name rule doc already carves for identifiers.
- **Also:** six tests pin both halves. The producer side asserts the stamped id reaches the carrier through the real fetch (`testHeroPosterCarrierIsStampedWithTheRequestedId`, `testCoverCarrierIsStampedWithTheRequestedBookId`); the guard side plants a hero for item A while the screen shows B and asserts the receiver comes back unchanged — same object, null cmd, placeholder intact — then proves the guard is not a blanket drop by painting the matching hero and re-dropping the stray over it (`testHeroPosterForADifferentItemIsDropped`, `testCoverForADifferentBookIsDropped`), and `testHeroCarriersStampMediaId` keeps the harness honest. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — a media page is now walked once instead of three times before it reaches the screen (phlix-console-client__api::S-api-033 [console-api-037]) — 2026-12-25

Loading a library page, a search, your favourites, next-up, a playlist or a detail item used to copy the whole payload twice before the client read it. Those copies are gone: the per-user watched flag and resume position now come straight out of the server's own nested block as the item is parsed, so a big page costs one walk instead of three and nothing on screen changes.

- **Why:** [console-api-037] `ApiClient::hoistUserData()` ran a pre-pass over every shaped-media envelope (the `item` leg plus every `items[]` row through `hoistRowUserData()`) that copied `watched`/`position_ticks`/`duration_ticks` out of the server's nested `user_data` onto the flat row, purely because `MediaItem::fromArray()` read the tick fields flat. That is two full traversals of the payload plus a per-row array copy on top of the parse pass that was already about to look at each row — and `watched` was hoisted for nobody, since the DTO already read that flag from the nested map. The pre-pass also split one wire shape across two files: the nesting was known at the call site and the flat keys in the DTO.
- **What:** `hoistUserData()` and `hoistRowUserData()` are deleted and all eight shaped-media parse sites (`media()`, `mediaSearch()`, `mediaItem()`, `similar()`, `mostWatched()`, `nextUp()`, `favorites()`, `getPlaylist()`) hand the envelope to the DTO directly. `MediaItem::fromArray()` now reads the resume ticks from the nested `user_data` map — the single source of truth the flags already used — with the flat top-level tick keys kept as a fallback for pre-nesting payloads, ordered nested-first so a live block always outranks a stale flat key. Behaviour is identical on every shape the server emits: a row with no block lands on its defaults exactly as the old empty-map early return did, and the detail envelope (flags, no ticks) still yields null resume fields.
- **Also:** the wire-shape goldens are held — `PlayerScreenTest`'s real-wire pins (nested list row reaches flags plus ticks, detail envelope reaches flags without ticks, block-less row carries nothing) pass unchanged through the deleted pre-pass, so only their stale 'hoist' comments were reworded. `MediaItemTest::testFromArrayParsesNestedUserDataListBlock()` drops the flat keys the hoist used to synthesise and reads the server's verbatim nested row instead, with a new sibling test pinning the nested-over-flat precedence. The acceptance's single-scan count pin is `ApiClientTest::testShapedMediaPageIsScannedOnceAtParse()`: two-sided, asserting both pre-pass methods no longer exist on `ApiClient` (so the walk cannot return) while driving the real `media()` route over a nested row to prove the ticks still land. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the sign-in, registration and server-wizard forms no longer shout 'Value is required' at a field you are still editing (phlix-console-client__screens::S-screens-038 [console-screens-040]) — 2026-12-25

Delete the last character you typed and the red complaint used to appear the instant the box went empty — while the caret was still in it. Now that verdict waits until you leave the field (Tab) or try to submit, which is when it is actually true; the first frame of all three forms shows no error rows at all, and an empty submit still surfaces one row per required field.

- **Why:** [console-screens-040] `LoginScreen`, `RegisterScreen` and `ServerScreen` attached `->required()` with the vendored sugar-forms default timing (`ValidateOn::None`), which runs the validator chain on every keystroke — so a mid-edit empty buffer painted the `! Value is required` row at the caret. The same default also left the mirror-image gap: blurring a never-touched empty field posted nothing, because the chain only ran when a keystroke happened to arrive.
- **What:** the three field definitions adopt the vendored timing capability — `->validateOn(ValidateOn::Blur)` ordered BEFORE `->required()`, per the library's documented attach-time read — so the chain runs on `blur()` and on the submit gate's `revalidate()` (the gate is timing-unconditional), never per keystroke. First paint is clean by construction: attaching a validator under Blur/Submit defers the initial evaluation. ServerScreen is a one-field form where Tab cannot move anywhere, so its empty-Enter refusal stays the screen's own `server.invalid_url` belt, which the change does not touch.
- **Also:** `tests/Screen/RequiredErrorsTimingTest.php` pins all three acceptance clauses across the screens — zero required rows on first paint (including the failed-sign-in prefill arm), a cleared field staying quiet while focused and posting its row on blur, and submit-with-empty surfacing every required row. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — refreshing the home screen twice fast no longer lets the older answer repaint the Most Watched rail, and a reload keeps the card you had focused (phlix-console-client__screens::S-screens-012 [console-screens-013]) — 2026-12-25

Press `R` twice in quick succession (or page the Most Watched rail just before refreshing): the rail used to flicker to the wrong items and jump the selection back to the first card, because whichever answer happened to arrive last won. Now each refresh carries a generation stamp, the stale answer is dropped whole, and a reloaded rail keeps its focused card — only the first load starts at the top.

- **Why:** [console-screens-013] `BrowseMostWatchedLoadedMsg` carried only `items` — no generation, no identity — and `BrowseScreen::onMostWatched()` rebuilt the rail blindly, so two fetches in flight raced last-writer-wins: the slower straggler of press #1 painted over press #2's fresher answer (transient wrong items), and the rebuild reset the rail's cursor/scroll to 0 on every arrival (the cursor jump mid-scroll).
- **What:** the carrier gains a required, non-nullable `int $generation` (the [phlix-console-msg-008] fail-open law: an optional tag is a tag that quietly stops being stamped); `fetchMostWatched()` bumps the screen's `$mostWatchedGeneration` at ISSUE time — the boot fetch, each `'R'` refresh, each `'['`/`']'` page — and stamps the captured value onto both the loaded carrier; the handler refuses any arrival whose tag is not the live generation, resolving to the receiver itself with no rail rebuild, no poster batch, and no touch of the `LoadState` pair (the LibraryScreen supersession parity the acceptance names). The rebuild now restores the live rail's `cursorIndex()`/`scrollIndex()` when one is present, so a reload keeps the viewport the user moved; the first load (no rail yet) still starts at the top, and `'R'` clears the rail, so a refresh's own first arrival re-zeroes it honestly.
- **Also:** four tests in `BrowseScreenTest` pin the halves — the producer stamps the refresh generation onto the carrier, two rapid `'R'` presses drop the stale arrival and land only the fresh item, a superseded arrival is inert under the LoadState law (same object, null cmd, wait not ended, no error), and a fresh arrival keeps a moved rail viewport. The five existing direct-construction tests rotate to the now-required tag. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a hostile frame can no longer write control characters onto the terminal through the client's own diagnostic log (phlix-console-client__playback::S-playback-059 [console-playback-084]) — 2026-12-25

When a server or the hub sends the console a SyncPlay frame it cannot use — an unknown type, an off-vocabulary action, text that will not decode — the client logs one diagnostic line about it. If that log was pointed at the terminal, the frame's own bytes travelled with the line: a colour code, a cursor return, a screen clear, or a field hundreds of characters long. Those logged fields now pass through the same sanitizer every other wire string gets, and are cut to 96 characters.

- **Why:** [console-playback-084] six `error_log` arms in the SyncPlay transport stack interpolated raw wire text — the dispatcher's no-handler type and the decode exception's message in `SyncPlayService`, the playback mapper's unknown action type, the relay's per-connection WS callback error in `HubRelayConsumer`, and the bridge's watchdog dump and `safeCall` fallback in `WorkermanEventBridge`. Off-tty `error_log` is the sanctioned diagnostic channel, but the sink inherits stderr wherever boot has not redirected it, so an untrusted frame field reaching it unsanitized printed straight onto the user's terminal (ESC/BEL/NUL/DEL, unbounded length).
- **What:** every cited arm now runs the raw leg through `Sanitize::untrustedForDisplay()`, and the four arms that interpolate a wire FIELD additionally bound it with `substr(..., 0, 96)` — the shape S-playback-004 introduced for the relay reconnect ladder two weeks earlier, applied across the group. The bridge's two full-dump arms sanitize WITHOUT the bound: class, message, `file:line` and stack are exactly the diagnostics that watchdog exists to record, and `WorkermanEventBridgeTest` pins them whole, so cutting them would trade a crash dump for a shorter line.
- **Also:** `tests/Unit/Api/SyncPlay/ErrorLogSinkSanitizeProbeTest.php` is the executed probe the acceptance calls for — six tests driving the real paths (live `handleMessage` dispatch, the reflection-invoked mapper arm, the installed per-connection `errorHandler`, the `installOnce`-armed watchdog, the bare-bridge fallback) with a payload carrying SGR, BEL, NUL, DEL and 200 characters of overlength, asserting byte-level inertness of what `error_log` actually wrote to a file sink plus the exact 96-character residue. Non-vacuity measured against the pre-fix shape: the old interpolation delivers the control bytes and a 213-byte field, the new arm delivers neither. No new string literal entered a scanned file, so the i18n ratchet census is unchanged (252 disclosed keeps). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a failed webhook edit now names one webhook, and the seek keys in the docs read ± like the screen already shows them (phlix-console-client__once::S-cononce-039 [console-once-053, console-once-054, console-once-058]) — 2026-12-25

When a create or delete of a single webhook fails, the console used to say "Could not update the webhooks." — plural, for one row's operation; it now says "Could not update the webhook." in every language that marks the difference. The Cast seek keys, described in the README and the console manual as stepping "∓10 s", now read "±10 s" (±60 s with `Shift`), matching the ± the transport hint on screen already prints.

- **Why:** [console-once-053] `README.md` (both Cast passages) and `docs/clients/console.md`'s transport-keys row wrote `∓` (minus-or-plus, a paired-negation sign) where the symmetric seek step means `±`; every other surface — `CastScreen`'s own hint and its test pins — uses `±`. [console-once-054] `admin.webhooks.update_failed` is rendered by both single-row mutation rails in `AdminWebhooksScreen` (create-then-refetch and delete-then-refetch), so its plural noun contradicted what the user just did. [console-once-058] the finding cited the top Unreleased entry as opening with a technical mega-heading against the file's own :4-10 convention; that heading has since been buried under later entries, and the convention's forward-only rule forbids rewriting it — see Also.
- **What:** three `∓` → `±` corrections across the two docs files (the only `∓` left in the tree is inside a published CHANGELOG entry, which is verbatim history); `update_failed` re-worded singular in `en/de/es/fr/it/pt-br` (`ja` marks no plural, so it stands as-is), matching each file's existing singular `confirm_delete` style; the one test pin of the old sentence, `tests/Screen/AdminWebhooksScreenTest.php`'s create-failure test, rotated to the new wording in the same commit. `load_failed` stays plural — it describes loading the whole list, where the plural is true.
- **Also:** console-once-058's re-head leg verifies already-true: the entry at the head of `[Unreleased]` (S-cononce-009) opens with a plain user-facing sentence and carries its ids underneath, per the convention declared at :4-10, and the mega-heading the finding pointed at (the 2026-12-11 S-admin-20 byte-ladder entry) is published history below newer entries — forward-only, so it is left exactly as written. This entry itself follows the convention. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — the console's pinned list of server addresses is the server's current one again; nothing on screen moves (phlix-console-client__once::S-cononce-009 [console-once-009]) — 2026-12-25

Nothing changes for anyone running the client: the route gate keeps rejecting any URL the console invents, it just checks against a list that is four months fresher.

- **Why:** [console-once-009] `tests/fixtures/server-route-manifest.json` was still the 2026-11-11 fold — the byte-for-byte copy of `@phlix/contracts` `dist/server-route-manifest.json` at `6335d81`, itself generated at phlix-server `413765b6`, 418 tuples. Contracts has regenerated since (regen #42 took the snapshot to 436 tuples at server `90b1dd4b`, regen #43 re-stamped it at `7c78e57a`), so the gate was pinning a stale server surface: a console rail for any of the 18 routes the server has gained since would be convicted as "unserved" while being correct against the real server.
- **What:** the fixture replaced with a byte-for-byte copy of the contracts artifact at `fccfc759` (untagged master; `provenance.serverSha` `7c78e57a`, 436 tuples), and its four provenance pins rotated in the same commit in `tests/Unit/Api/ServerRouteManifestGateTest.php`: `EXPECTED_MD5` `c2111cd3…` → `a03f7dfdf87cfa76df8a147ae8274d07`, `EXPECTED_SERVER_SHA` `413765b6…` → `7c78e57a4ffe3ac459ad3568df9fd718a20b2aab`, the tuple total (the integrity assert, the route-count assert and the uniqueness assert) `418` → `436`, and the drift-message citation `contracts@6335d818` → `contracts@fccfc759`. The class docblock's era line carries the same new coordinates.
- **Also:** the delta is purely additive — a set-diff of old against new measured 18 tuples added, zero removed: the member LiveTV rails (`channels`, `channels/{id}`, `guide`, `guide/programs/{id}`, `recordings`, `recordings/{id}`, `recordings/{id}/play`, `series-rules`, `series-rules/{id}`), `people` and `people/{id}/items`, `music/{id}/lyrics`, `admin/plugins/jobs/{id}`, `auth/me/password`, `auth/reset-password`, `playlists/import`, `playlists/{id}/export` and the unprefixed `/readiness`. None of them is issued from this tree, and the measurement backs that rather than asserting it: every client-side pin held at its old number untouched (per-class anchors, sweep token counts, `TOTAL_COMPARED` 216, the literal-on-param partition, the hub negatives, the SyncPlay WebSocket pin), so the gate went green at 12 tests / 312 assertions on the provenance rotation alone. The console's `reset-password` hit in `src/` is the admin leg `POST /api/v1/admin/users/{id}/reset-password` (`AdminUsersClient.php:132`), and the four LiveTV mentions are `/api/v1/admin/livetv/…` docblocks — neither is one of the new member tuples. The sibling contracts fixture `tests/fixtures/contracts-error-codes.json` stays frozen at its `5d1783a7…` pin; this step rotates the route manifest only. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a server plugin theme in the picker now says it cannot be used here, instead of silently painting Nocturne (phlix-console-client__shell::S-shell-020 [console-shell-020]) — 2026-12-24

When the connected server advertises ui-theme plugins, the Settings theme picker used to offer them as ordinary rows; choosing one changed nothing on screen and said nothing about why. Those rows are now visibly marked as disabled plugin themes, and selecting one brings up the plugin-only disclosure the boot path already had for unknown stored themes.

- **Why:** [console-shell-020] `Theme::all()` merged every `GET /api/v1/themes` entry as `new self($name, $id, null, null)` — a null palette is exactly the Nocturne identity look, so a selected ghost row rendered Nocturne while `byName()` matched it and stayed silent (the S-shell-10 recorder arms only on a MISS). The picker lied twice: the row looked selectable, the result looked like a choice that did nothing.
- **What:** merged rows carry a new `Theme::$isCatalogRow` marker. `Theme::pickerLabel()` renders built-ins with their unchanged display name and marks a ghost row with the localized `theme.picker_disabled` suffix (one new key, all seven catalogs). `Theme::byName()` now records a ghost-row HIT as a fallback, so `fallbackDisclosure()` — already printed by both apply seams in `App` (boot and settings-save) — fires when one is selected; the returned theme and the render verdict are unchanged. `SettingsScreen` threads the label through all four picker sites (seed, options, catalog-arrival re-seed, submit match), and the untouched-submit fallback resolves a suffixed label back through the merged list (`labelToId()`) so the never-clobber law keeps its exact wire value.
- **Also:** `tests/Ui/ThemeTest.php` pins both arms (a recognized ghost row now DISCLOSES — the old no-disclosure pin convicted the ghost; built-ins never mark, never disclose; labels are bare for built-ins, suffixed for ghosts) and `tests/Screen/SettingsScreenTest.php` gains picker-level pins (disabled rendering, deliberate selection keeps the slug, untouched ghost seed round-trips). The id-dedup law and the `[phlix-console-once-026]` comment stay intact; `docs/clients/console.md`'s theme bullet now describes the disabled row. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Changed — every loading skeleton measures its height in one place now, and the hand-rolled offsets are gone (phlix-console-client__admin::S-cadmin-021 [console-admin-033, console-admin-054]) — 2026-12-24

Twenty-nine screens each wrote out the same arithmetic for how tall their shimmering "loading" bars may be, and the numbers had quietly drifted apart. They now ask the app shell for that budget, so a change to the frame's chrome is made once instead of twenty-nine times. Nothing on screen changes: every skeleton draws exactly the lines it drew before.

- **Why:** [console-admin-054] each site hand-rolled `max(1, Chrome::bodyHeight($rows) − N)` with N spread across −1..−8 (−4 nine times, −5 six, −3 four, the rest singles), so the same loading preamble was budgeted differently on sibling screens and any future chrome change has to be re-derived per file. [console-admin-033] the vendored `SugarCraft\Core\Util\Clamp` sat at zero imports while the repo re-typed its `max/min` idiom by hand, the skeleton floors included.
- **What:** `Chrome::skeletonHeight(int $rows, int $lead = self::SKELETON_LEAD_STANDARD): int` is the one budget — body height minus the screen's lead lines, floored at 1 — and the three lead tiers the surface actually uses are named constants (`SKELETON_LEAD_STANDARD` = 4, the group norm; `SKELETON_LEAD_SPACED` = 3, a caption with one leading blank; `SKELETON_LEAD_CAPTION` = 2, a body opening on the caption line). All 29 `Skeleton::bars()` sites in `src/Screen/` now call it, each keeping the reserve its old literal carried, so no screen's rendering moved — `AdminUsersScreen` and `MusicScreen`, whose preambles really are three lines, keep 3 on the named SPACED tier rather than being silently re-budgeted to the norm. `Chrome::bodyHeight()`'s own floor now rides `Clamp::nonNeg()`, the repo's first `Clamp` import.
- **Also:** `tests/Unit/Ui/SkeletonHeightSingleSourceTest.php` is the new structural guard: a token-level scan that refuses any `Skeleton::bars()` height not drawn from `skeletonHeight()`, refuses a bare-integer lead, and pins the per-file tier census (red on the parent, where all 29 sites carried magic offsets). `tests/Ui/ChromeTest.php` gains two behavior pins for the tiers and the floor. `src/Ui/ActionSpinner.php`, the finding's dead class, was already deleted before this lane (absent from HEAD and from every tree in the repo's history — verified with a `git log -S` sweep), so that leg lands as nothing-to-do; the named follow-up debt is the MusicArtists/Audiobooks/ArtistAlbums trio, which carries a leading blank but kept its legacy −2 and so overruns its panel by one line at tall terminals — normalizing it is a rendering change, not part of centralizing the math. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a dying session no longer aborts the admin fan-outs mid-flight, and both status screens' per-leg error mapping is pinned (phlix-console-client__admin::S-cadmin-012 [console-admin-020, console-admin-043]) — 2026-12-24

The remote-access screen and the admin dashboard fetch their sub-areas concurrently. When the server session expired mid-load, the fan-out used to reject the moment the first 401 came back while sibling requests were still running and their results were thrown away; the remote-access client also carried the same error-handling arm written out four times verbatim, once per leg, with no test for any single leg's fallback. Both clients now share one shape: every leg settles, then the join classifies. The operator-visible behavior is unchanged (an expired session still routes to the login screen, one dead sub-area still renders as its tolerant default while the rest of the screen loads) — what changed is that the aggregation is complete before it is judged, and the fallback of every leg is now pinned by exactly one test.

- **Why:** [console-admin-020] `remoteStatus()` re-implemented its four `instanceof AuthError` catch arms byte-identically where `AdminDashboardClient` had solved the same fan-out with one `$guarded` closure, and no leg-level test existed for the error mapping. [console-admin-043] the dashboard `$guarded` closure re-threw AuthError on the first expiry, aborting aggregation while already-dispatched sibling legs kept running for nothing.
- **What:** `remoteStatus()` now builds its four legs through a single `$guarded` closure (the dashboard idiom, with the same by-reference `$errors` note); the per-leg arm collects every rejection — AuthError included — and the `all()` join classifies after every leg has settled, re-surfacing the first AuthError untouched so the screen's session-expiry translation still fires, then the total-wipeout path, then the tolerant assembly. `AdminDashboardClient::dashboard()` moves its AuthError test from the per-leg arm to the same post-settle join. The `console-admin-044` per-leg tolerance law is unchanged in both.
- **Also:** `tests/Api/Admin/AdminRemoteAccessClientTest.php` gains four pins (hub / subdomain / port-forward leg-failure fallbacks — the relay leg was already pinned by the 044 cure — and the auth-error-after-every-leg-settles contract with its dispatch-count assertion) and `tests/Api/Admin/AdminDashboardClientTest.php` gains five (nowPlaying / topUsers / topMedia / activity leg failures — storage was already pinned — plus the same auth pin). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — the full-window boot path now has a smoke gate, and the entrypoint joins the static-analysis scope (phlix-console-client__admin::S-cadmin-001 [console-admin-001]) — 2026-12-24

The fatal that once made every screen unreachable — the colour-profile TypeError at the boot install point — was bridged by S-shell-001, but nothing in CI ever ran the real boot path. It now has two standing gates: a PTY boot smoke test that drives `phlix run` on a real terminal through the install point and quits it cleanly, and `bin/phlix` under PHPStan level 9 alongside `src/`.

- **Why:** [console-admin-001] the finding's QA lens executed the repro and every gate stayed green: PHPStan covered only `src/`, `run --selftest` short-circuits before the install point, every piped run dies at the TTY guard behind it, and the 6,000-test suite never executes `bin/phlix` past those guards. S-shell-001 (df7838a) fixed the collision at the call site with the `->toCore()` projection but left the blind spot exactly as it was — the same class of boot fatal could return with no gate to catch it.
- **What:** `phpstan.neon` gains `bin/phlix` in `paths` (named as a file: PHPStan's `fileExtensions` filter skips extensionless scripts when scanning a directory, so `bin` alone would analyse nothing). Level 9 surfaced 24 findings in the entrypoint, all fixed at the source — no `ignoreErrors`, no baseline, the doctrine `phpstan-tests.neon` already states: the impossible `App::boot()`/`productionFactory()` null arms dropped per the m37 precedent the file itself records, `curl_exec` returns narrowed with `is_string()`, the `is_string($arg)` guards on the now-typed argv walks removed, `Worker::$globalEvent?->stop()` made null-safe, the provably-dead empty-hub-token belt in the relay token provider dropped (the carrier guard above already refused that state), and the unused `$received` capture in the status callback released.
- **Also:** `tests/BinPhlixTest.php` gains `testBootSmokeOnAPtyPassesTheColourInstallPointAndQuitsCleanly` — stdin and stdout on a real pty with a capable TERM, first paint as the readiness signal, then Ctrl-C; it asserts exit 0, no `TypeError`/`ColorProfile`/`Error:` in the output and a painted frame. Red at the parent of df7838a (verified on disk: exit 1, the `Error: …ColorProfile…` fatal on STDERR, nothing painted), green at the tip; it skips honestly where the PHP build cannot allocate a pty. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Added — the console's error log is private from its first byte and can no longer grow without bound (phlix-console-client__shell::S-shell-021 [console-shell-021]) — 2026-12-24

The diagnostics file the client writes under its log dir (`<config>/logs/phlix-error.log`) could be readable by every user on the machine and could grow forever. It is now created owner-only (0600) at every boot, and each boot caps it at `PHLIX_ERROR_LOG_MAX_BYTES` (default 1 MiB), keeping its newest complete lines under a rotation banner.

- **Why:** [console-shell-021] `redirectErrorLogOffTty()` tightened the log DIRECTORY to 0700 but never touched the FILE — PHP's first `error_log()` append mints it 0666 & ~umask, world-readable under the stock 022, and the diagnostics it carries (exception text, request fragments, home paths) are not everyone's to read. And `error_log()` only ever appends: a chatty session (the SyncPlay/relay/bridge diagnostics ride that sink) could fill the disk unasked.
- **What:** boot now claims the file itself — created 0600 AT BIRTH under a `umask(0o177)` window (no group/world-readable instant between open and chmod; chmod-by-path still heals a leftover from an earlier release, since this estate's PHP has no fchmod) — and rotates before the sink moves: a log past the cap keeps its newest complete lines under a `phlix-console: error log rotated on boot` banner, the result never exceeds the cap (even a cap below the banner length), and a knob value that is not a positive integer falls back to the disclosed 1 MiB default rather than disabling the bound. Silent-success custody is kept: every refused create/chmod/rotate reports itself through the sink and none of it blocks boot.
- **Also:** `tests/ErrorLogCustodyTest.php` (11 pins) convicts all of it under a scratch XDG vault at `umask(0o000)` — fresh-boot 0600 with no group/world bits, a pre-poisoned 0666 log healed with its bytes intact, a pre-poisoned oversized log capped at the knob with the newest marker kept and the oldest fragment dropped, the default cap holding with the knob unset and with five junk values, the sub-banner cap, and silence under the cap. The knob is disclosed in `docs/clients/console.md` and the `docs/dev/client-console.md` Debugging section, the `ScreenGuideDocsTest` env census gains `PHLIX_ERROR_LOG_MAX_BYTES`, and the four new log-only lines join the i18n ratchet keeps (guard pair rotated 249→253 with `docs/i18n.md` and `PINNED_GUARD_KEEPS` together). Two shape guards moved with the belt: `ExceptionProseDisplayGuardTest`'s App.php sink pin re-expressed against the named constant (still three assertions — filename, Config::dir() root, file sink), and the `mint it` retired-jargon row of `UserSentenceSingleSourceTest` is honoured by rewording the docblock that had stepped on it. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — `phlix run --selftest` no longer calls a broken config file "no server configured" (phlix-console-client__shell::S-shell-005 r1 cure [console-shell-005]) — 2026-12-24

A `config.json` that exists but cannot be honoured — corrupt JSON, zero bytes, unreadable — made the headless selftest print `SKIP config-loaded no server configured` and exit 0, blaming a missing server for a file that is present and broken. The ladder now FAILs that rung with the same machine code `phlix doctor` leads with (`config.load.invalid_json` / `.empty` / `.unreadable`) and exits 1, exactly as it did before the S-shell-005 cure; only a genuinely absent config keeps the fresh-install SKIP.

- **Why:** r1 major — the S-shell-005 SKIP arm keyed on an empty resolved URL and never consulted `Config::$loadError`, so the cure replaced the old conflation ("no config" vs "broken wiring") with a new one ("broken file" vs "no server") and moved the error across the green line. `src/Config/Config.php:297-300` is the law the arm crossed: "Absence is silence (fresh install); a file that exists but cannot be honoured is LOUD."
- **What:** `runSelftest()` gains an `elseif ($config->loadError !== null)` arm between OK and SKIP — the FAIL names `$config->loadError->machineCode()` and clears `$allPassed`, so rc=1 is preserved. The configured ladder is untouched (the OK arm still wins whenever a URL resolves, even over a broken file — the env-var case prints the byte-stable `OK config-loaded`), and the pristine-HOME SKIP ladder still exits 0.
- **Also:** `tests/BinPhlixTest.php` gains `testRunSelftestFailsNotSkipsOnABrokenConfigFile`, pinning all three load-failure states (invalid JSON, empty, unreadable) at rc=1 with the correct machine code and without the false reason — red on the r1 landing, green on this cure; the roster-with-null-`active_server_id` state stays a legitimate SKIP (no `$loadError`: the file was honoured, it just names no active server). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — `phlix run --selftest` now passes on a fresh machine: no server configured is a SKIP, not a failure (phlix-console-client__shell::S-shell-005 [console-shell-005]) — 2026-12-24

A first-time user (or a CI runner on a pristine HOME) who ran `phlix run --selftest` got `FAIL config-loaded serverUrl is empty` and exit 1 — the headless check was unpassable on a machine nothing was ever wrong with. The ladder now prints a distinct `SKIP … no server configured` line for each of the three server-dependent rungs and exits 0, while a genuine wiring failure still fails with exit 1 exactly as before.

- **Why:** [console-shell-005] the config-loaded rung conflated "no server configured" with "broken wiring": its FAIL arm cleared `$allPassed`, which short-circuited the graph-wired rung too — so on a fresh install the selftest neither passed (rc=1) nor actually checked the wiring the help promises it checks ("`--selftest` runs the wiring ladder headless"). CI never noticed because both smoke jobs supply `PHLIX_SERVER_URL` against a stub server.
- **What:** `runSelftest()` in `bin/phlix` keys the ladder on a `$configured` predicate instead of letting the missing URL poison the run. Configured: byte-stable — `OK config-loaded`, `OK graph-wired`, `OK http-reachable`, `OK decode-ok` and every FAIL arm verbatim. Unconfigured: the three server-dependent rungs print `SKIP config-loaded no server configured`, `SKIP http-reachable no server configured` and `SKIP decode-ok no server configured`, while the wiring rung genuinely runs — container build, `App::boot()`, the `PlayerScreen` factory and the C1.2 non-nullable pin — so the ladder keeps its word. rc=1 is reserved for real failures: a throwing boot, null services, curl/HTTP/decode problems on the configured path, and a fail-closed credential vault (a group/world-writable config dir still exits 1).
- **Also:** `tests/BinPhlixTest.php` gains three pins — the pristine-HOME SKIP ladder at exit 0, a structural byte-stability pin of the configured OK/FAIL rung strings (the venue curl law forbids executing curl in-suite; the CI stub-server smoke job covers the configured path end to end), and the fail-closed vault leg at exit 1 — and the scratch-HOME artifact belt grows `posters`, because the wiring rung now genuinely builds the container on a pristine boot. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Added — the detail screen's ♥/✓/👍 meta line is pinned to fit its column at narrow widths (phlix-console-client__screens::S-screens-065 [console-screens-068]) — 2026-12-24

The review claimed the favorite, watched and like markers on the detail screen's meta line were billed one cell each, so a row carrying the thumbs-up could overrun its column. Checked on disk, the overrun cannot happen: the fleet's single width authority already charges two cells for 👍/👎 and one for ♥/✓, and the row is cut against exactly that scorer. What was missing was a pin proving it — this landing adds the narrow-width goldens.

- **Why:** [console-screens-068] the finding assumed the emoji-class markers all billed A=1. The vendored `Width` scorer — the ONLY width authority, as `src/Ui/DisplayCells.php` states — charges U+1F44D/U+1F44E two cells (Emoji_Presentation=Yes) while U+2665/U+2713 are text-default and score the 1 cell they render; `metaLine()` cuts to `columnWidth()` with that scorer, and the line is panel-interior, where the panel clips with the same vendor scorer (the `DisplayCells:43-46` exemption law the S-screens-058 r1 cure restored). The premise is false on disk; the seat's acceptance is met by the first branch — DisplayCells goldens at a narrow width, the policy stated once in the file that owns widths — so no source change and no 👍 swap.
- **What:** `tests/Screen/MetaLineGlyphWidthTest.php`, three goldens on a favorited, watched and liked item: at cols=40 (columnWidth 36) the full line `Movie · 1999 · ♥ · ✓ · 👍` measures 33 vendor cells and fits the column under the conservative emoji-aware measure too; at cols=27 (budget 23) the 24-cell line loses exactly the 2-cell 👍 to the cut — had the pair billed 1 as the finding assumed the line would have measured 23 and survived, so this pin convicts a 1-cell charge; at cols=30 (budget 26) the 33-cell line cuts byte-exact to `Movie · 1999 · ♥ · ✓` with no half-cluster and no overrun.
- **Also:** the seat's second branch (swap 👍 for a BMP-safe mark) was rejected: the glyph is billed correctly, and swapping it would churn the pending-toggle goldens in `DetailScreenTest` for a defect that does not exist. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice.

### Fixed — a long parental-control tag or CJK schedule name is refused or accepted exactly as the server does (phlix-console-client__screens::S-screens-058 r1 cure [console-screens-060]) — 2026-12-24

The entry directly below was convicted by its own review round: standardising "one unit for the label family" over-reached, and this cure restores the two `ParentalControlsScreen` gates to the server contract each one mirrors and the six list-screen label cuts to the scorer the panel actually clips with. Users see the difference where the over-reach bit: accented tags that used to fail as a raw API error are refused inline again, a CJK schedule name saves as it did before, and names carrying ⏸/▶ keep one glyph they had been losing.

- **Why:** r1 convicted three majors. (1) The tag gate now billed display cells, but the server it POSTs to still enforces UTF-8 *bytes* (`ProfileTagController::createForProfile`, phlix-server `src/Server/Http/Controllers/ProfileTagController.php:151`): a 60-rune 'é' tag (120 bytes / 60 cells) cleared the client gate and was 400-refused server-side — the inline `parental.err_tag_length` error became a raw API failure. (2) The schedule-name gate is a storage mirror (`access_schedules.name VARCHAR(100)` under utf8mb4 = 100 characters; `AccessScheduleController` enforces no length), so billing cells refused a 60-glyph CJK name (60 codepoints / 120 cells) the server accepts and the column stores — with no test covering that direction. (3) The six windowing/picker conversions landed on the two sites `DisplayCells`' own docblock (`src/Ui/DisplayCells.php:43-46`) exempts: table cells and a cursor-prefixed line inside a bordered panel. The panel clips with the *same* vendor `Width` the app budgeted with (sugar-panels `SugarPanels::strWidth`, `:2118-2121`; placement test `:1342-1345`), so the claimed overrun cannot occur — the reservation only over-trimmed a cell early on names carrying ⏸/▶, and the comments written into five files asserted a mechanism the vendor refutes.
- **What:** the two gates revert to their server units — `strlen($tag) > 100` and `mb_strlen($name) > 100` — each carrying a comment that names the contract it mirrors, and the six panel-interior sites revert to `Width::truncate`; the full-width disposition and the two typed-confirm VOs (already on cells via S-screens-048) are untouched, so the CU-054 register and the `DisplayCells` docblock now agree with the code again. The r1 landing's three source-file reverts (the five `[review console-screens-060]` mechanism comments) and its `ScreenConcernSingleSourceTest` hash re-pin (`70a43ade6bc3` → `545f60b6ecd6`) go with it.
- **Also:** the guard was rewritten to the three lawful units and where each applies: `LabelBudgetUnitGuardTest` now convicts a re-conversion of panel rows to `DisplayCells` and any *silent* unit change at the two mirror gates (it pins `strlen($tag) > 100` / `mb_strlen($name) > 100` present and the file free of `DisplayCells`), while `LabelBudgetWideGlyphTest` re-pins all six sites byte-exact on the vendor scorer (red if the reservation re-enters a panel row) — its picker extraction also shed an off-by-one: `▶ ` is 4 bytes and the r1 test cut at +2, stranding a partial glyph its threshold assertions never noticed. `ParentalControlsScreenTest`'s two cell-budget pins are replaced by three contract pins: the 120-byte 'é' tag is refused inline with no POST, the exactly-100-byte tag POSTs, and a 60-codepoint / 120-cell CJK schedule name POSTs. r1 minor: the guard docblock and this record no longer claim every excluded site "carries its own seat" — the profile-name length in `AdminUserProfilesScreen` has no finding or seat claiming its unit (grep of `reviews/findings/` returns only cancel-test coverage notes), so it is named as an out-of-scope adjacent concern. The server-side byte check on tags being stricter than its own `VARCHAR(100)` schema is a phlix-server row outside this seat's Files list, as r1 recorded.

### Fixed — a label with wide glyphs no longer gets measured against the wrong budget (phlix-console-client__screens::S-screens-058 [console-screens-060]) — 2026-12-24

Every screen that asks "does this label fit?" now measures the same thing: the terminal columns the label actually occupies. Before, the same rule was counted in bytes on one gate, characters on its neighbour and display cells on the rest, so a title or tag carrying an emoji could be rejected by one screen and clipped by another.

- **Why:** [console-screens-060] the label-budget family measured one rule in three units: `CollectionPendingAction` had billed codepoints (`mb_strlen`) and `PlaylistPendingAction` display cells, `ParentalControlsScreen` billed UTF-8 *bytes* on its tag gate (`strlen`) while two methods below it billed codepoints on the schedule-name gate (`mb_strlen`), and the Favorites/Collections/Playlists/WatchHistory windowing call sites cut labels with the vendor `Width` — which scores ⏸/▶ one cell while an emoji-aware terminal charges two (the CU-054 reservation). A 60-rune 'é' tag is 120 bytes but 60 columns, so the byte math rejected a tag the field can show; a name padded with ⏸ billed twice what `Width` counted and overran the panel's clip.
- **What:** the family is standardised on `DisplayCells`. The two `ParentalControlsScreen` gates compare `DisplayCells::string(…) > 100` (retiring both the byte math and the codepoint math), and the four windowing call sites plus the two create-flow picker lines truncate through `DisplayCells::truncate` — the pending-action VOs already billed cells, converted by the S-screens-048 landing. Narrow labels (ASCII, CJK) are byte-identical under the new unit: the reservation moves only for the two Emoji_Presentation=No glyphs, so nothing that already fit re-flows.
- **Also:** `tests/Unit/Screen/LabelBudgetUnitGuardTest.php` is the census guard — a token-level scan convicts any free `strlen`/`mb_strlen` call in the seven family files, with a planted-literal non-vacuity control and a pin that every family member still carries the lawful `DisplayCells` unit; `tests/Screen/LabelBudgetWideGlyphTest.php` pins each windowing/picker site's ⏸ budget (red-on-parent: the vendor cut kept 18 cells for a 10-cell budget) and the narrow-label byte parity; two `ParentalControlsScreenTest` pins drive the tag gate both directions (60 'é' = 120 bytes / 60 cells POSTs; 60 花 = 60 codepoints / 120 cells is refused). The remaining `strlen` sites under `src/Screen` are different concerns carrying their own seats (revoke-gate word budgets — S-cadmin-021; password and profile-name minimum lengths; a numeric digit compare; a locale-code prefix compare) and are named out in the guard's docblock. `ScreenConcernSingleSourceTest`'s duplicate baseline re-pins the Collections/Playlists `createOverlay` twin pair's body hash (545f60b6ecd6 → 70a43ade6bc3) — the pair was already a known x2 duplicate and the picker-line conversion rotated its hash without adding a copy. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-screens-053 landing likewise carried its entry).

### Fixed — a table you scroll for hours no longer remembers every row it ever drew (phlix-console-client__screens::S-screens-053 [console-screens-055]) — 2026-12-24

The console's row-render cache grew without bound: scrolling a long hosts, peers or watch list for a long session kept the built view of every row the window had ever passed, and a data re-read left its superseded copies behind until each row id happened to be rebuilt. The cache now holds only what the screen can still show — the visible window plus a small overscan — so a long scroll no longer leaks memory it will never reuse.

- **Why:** [console-screens-055] `RowMemoized` stored one entry per row id and never removed any: the five consumer tables (the HubListWindow screens plus the album/audiobook/chapter cell tables) memoize every row they paint, so dead rows accumulated across the whole scroll history, and entries keyed under an old `rowsVersion` lingered after a re-read until the same id was requested again.
- **What:** the trait counts frame passes — a table body repaints its whole visible window every frame, so the first row seen a second time inside one pass is the frame looping back to the top — and on each pass boundary drops every entry it has not touched for more than two passes, which is exactly the rows the window has scrolled away for good; the two-pass grace keeps a short scroll back from rebuilding rows it only just left. A `rowsVersion` bump now clears the memo outright on the next lookup, since the version rides every consumer's key and can never return. Neither mechanism can change a rendered row: an evicted entry is an ordinary miss that rebuilds byte-identical output, and the consumers' zero-rebuild pins (identical re-frames, gate subsets, one-row slides) all still hold.
- **Also:** `rowMemoCount()` joins `rowBuildCount()` as a public pin seam; `tests/Screen/RowMemoizedTest.php` counts the bound across a 1000-row scroll (memo holds window+grace, never the history), pins the grace against a one-row scroll-back, proves eviction renders byte-identical rows, and pins the version-bump drop on both the line and the cells path. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-screens-048 landing likewise carried its entry).

### Changed — the typed delete/clear confirmations speak the user's language and one voice (phlix-console-client__screens::S-screens-048 [console-screens-050]) — 2026-12-24

The "type the word to confirm" prompts on the playlist, collection and watch-history screens used to describe the same gate three different ways — and their instruction half was fixed English baked into the PHP, so a German or Japanese user still read `Type 'delete' to confirm:` while deleting a playlist. All three gates now mint that instruction from one catalog template, and English renders byte-identically to what it replaced.

- **Why:** [console-screens-050] the same 'type DELETE' gate had three phrasings: `history.clear_prompt` embedded "Type 'clear' to confirm: " in its value, `keys.row.delete_list` said "(type delete to confirm)" and `keys.row.history_clear` said "(type the word clear to confirm)"; the live prompts themselves were hardcoded PHP scaffolds in `PlaylistPendingAction`/`CollectionPendingAction` (disclosed ratchet keeps), so the wording the user saw and the bytes the gate compared were maintained separately in three dialects.
- **What:** the two fixed confirm tokens joined the catalogs as `confirm.word.delete` / `confirm.word.clear`, mirrored byte-for-byte in all eight locales (the word a user types is Latin key text on any locale — the `confirm.yn_suffix` law); `PlaylistPendingAction`, `CollectionPendingAction` and `HistoryClearPendingAction` resolve their word from that key, compare `isConfirmed()` byte-exactly against the resolved string (with the non-empty belt), and bill the typed budget against the resolved word's display cells; the prompt's consequence half moved to catalog keys (`pending.playlist_delete` / `pending.collection_delete` + generic fallbacks, `history.clear_prompt` reduced to the consequence sentence) so each locale keeps its own quote convention, and `keys.row.history_clear` collapsed onto the `delete_list` parenthetical voice. The six retired scaffolds shrink the guard ratchet 255 → 249 disclosed keeps (pin and the two dated docs/i18n.md snapshots rotated in the same commit).
- **Also:** `PendingActionTest::testTheTypedGatesShareTheOneConfirmInstructionTemplate` pins each gate's accept against the resolved `Lang::t` output and the three English prompts byte-exact to the frames they replaced; `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-screens-040 landing likewise carried its entry).

### Fixed — a library page that fails late no longer blanks or clears the page you are now waiting on (phlix-console-client__screens::S-screens-040 [console-screens-042]) — 2026-12-24

Scrolling or resizing while the library grid is still loading can no longer be interrupted by the failure of a page you had already moved past: that stale error used to replace the grid with an error frame (or drop the spinner) even though the page you actually asked for was still on its way.

- **Why:** [console-screens-042] `LibraryScreen` stamped its success leg (`MediaRangeLoadedMsg` carries `generation`, and the `isCurrent()` gates guard the range, poster and facets arms) but not its failure leg: `fetchRange()`'s reject closure built `new LibraryFailedMsg(Lang::t('errors.load_failed_library'))` bare, so both nullable fields the message already declares — `$generation` and `$window`, added for exactly this by [review console__screens-019] — stayed null, and the `update()` arm read neither. `SearchScreen` had converged both halves of that contract (tagged producer, `isCurrent()` gate plus a `requestedRange()` window check in `onFailed()`); LibraryScreen was the last grid screen carrying the untagged half.
- **What:** the reject closure now passes the `$generation` captured at dispatch and the `[$start, $end]` window it requested, and the handler checks the generation with `$this->sweep->isCurrent()` before anything else, then — while the first load is still outstanding — that the message names the window in `$this->sweep->requestedRange()` before it may clear the wait. Untagged producers keep their existing trust (`isCurrent(null)` is true, a null `$window` is not a mismatch), so the `SessionExpiredMsg` escalation, the loaded-grid toast path and the untagged test corpus are unchanged.
- **Also:** three pins carry the acceptance text. The producer stamp is asserted from a real failing `FakeTransport` fetch; the late arrival is planted — a same-generation `LibraryFailedMsg` naming a foreign window is fed to a screen still waiting on its first window, which must keep its loading body, hold its spinner and dispatch nothing — followed by the current window's own real failure landing normally, so the guard is proven a stamp check and not a mute (both guards mutation-checked); a third pins the generation gate on the loaded grid, where a superseded failure cannot even toast. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-screens-021 landing likewise carried its entry).

### Fixed — a mid-action sign-out on the detail screen takes you to the login screen instead of toasting a failure (phlix-console-client__screens::S-screens-021 [console-screens-023]) — 2026-12-24

Marking a title watched, thumbs-upping it, saving a star rating or shuffle-playing it while the session has expired now bounces the client to the login screen like every other auth failure does — previously those four actions just toasted "…failed" over a dead session and left the optimistic heart/checkmark/stars stuck on screen with no way to re-authenticate.

- **Why:** [console-screens-023] `DetailScreen` composes `TranslatesAuthErrors` and the screen's load arms all route their reject closures through `self::expiredOr()`, but the four toggle arms built their failure message unconditionally — `FavoriteToggleFailedMsg` / `WatchedToggleFailedMsg` / `LikeToggleFailedMsg` / `RatingSetFailedMsg` wrapped the exception sentence with no session check, so a 401 landed on the ordinary failure path: a revert plus a toast, and the user stayed in an app that could no longer reach the server. (The finding's cited shuffle site was already on the choke point at this tip; the seat's acceptance names it, so it joins the pin family.)
- **What:** the favorite, watched, like and rating reject closures now build their fallback inside `self::expiredOr($e, …)`, matching the shuffle arm's shape verbatim — an `AuthError` escalates to the single-source `SessionExpiredMsg` and anything else keeps the same failure VO and sentence as before, so the revert-and-toast law the sibling tests pin is untouched for non-auth failures.
- **Also:** five new pins carry the acceptance text — a `#[DataProvider]` test walks the favorite (`POST …/favorite`), watched (`POST …/watched`), like (`PUT …/like`) and shuffle (`POST /api/v1/shuffle`) rails on a queued 401 and asserts the emitted message is `SessionExpiredMsg` with exactly one request issued, and a rating test drives the real picker flow (`r`, arrow, Enter) over a 401 on `POST …/ratings`. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-screens-020 landing likewise carried its entry).

### Changed — the photo viewer no longer fetches EXIF for slides whose panel you never open (phlix-console-client__screens::S-screens-020 [console-screens-022]) — 2026-12-24

Opening a photo in the terminal viewer and paging or running a slideshow no longer spends a server round-trip on metadata you never asked to see: the EXIF detail is fetched the first time the `i` panel is opened, and every later look at that photo comes from a per-photo cache.

- **Why:** [console-screens-022] `PhotoViewerScreen::loadCmdList()` appended the `store->photo()` EXIF promise unconditionally, so `init()`, every manual settle and every slideshow tick paid a `/photo/photos/{id}` round-trip for a panel that was closed — and often never opened. A slideshow over a 42-photo album spent 42 detail fetches per loop, and each resize re-armed the whole pair on top of them.
- **What:** the EXIF cmd is now gated on the panel being open and this photo's detail being uncached (`showExif && !array_key_exists($photo->id, $this->exifCache)`), so a closed panel arms nothing, the first open fetches once, and the result — including a null, meaning no EXIF block or a degraded fetch — lands in a per-photo `exifCache` that `seedExif()` replays on a toggle or a paging revisit, which then paints with no fetch at all. The generation-checked `PhotoExifLoadedMsg` arm is untouched, and because a lazy fetch is armed on an open panel with an unloaded detail, a resize while one is in flight re-arms it instead of orphaning it on a stale-generation drop.
- **Also:** the suite rotates to the new law rather than pinning the old one — `testInitLoadsTheImageAndExif` becomes the init-fetches-no-EXIF pin, and the malformed/absent `full_url`, navigation, arrow-burst and EXIF-error tests now demand the detail through a panel open. Four new tests put the acceptance text on a `FakeTransport` request spy: zero round-trips across manual paging plus two slideshow advances, exactly one on first open, none on reopen or on paging back to a visited photo, and the resize re-arm. `AppTest`'s viewer-push comment rotated with the law. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-screens-015 landing likewise carried its entry).

### Changed — the Photos cover-load-on-navigation test runs every CI pass instead of skipping itself away (phlix-console-client__screens::S-screens-015 [console-screens-016]) — 2026-12-24

Nothing changes on screen: the Photos grid already loaded covers as you paged. What changes is that a regression in that path now reddens CI — the one test guarding it no longer excuses itself out of every run.

- **Why:** [console-screens-016] `testNavigationLoadsNewlyVisibleCovers` was a bare `markTestSkipped('PosterLoader requires live cover server …')` — a vacuous pin under the repo's no-vacuous-tests law. The skip's premise was stale: the same file already runs an in-process cover server (`startCoverServer()`, used by the direct-cover and broken-cover siblings), so the "needs integration infrastructure" escape was never true of this test bed.
- **What:** the fixture deterministically forces a cover-load demand on navigation — a pending transport (the page is fed directly, so only the key press can demand covers), 30 thumbnail-bearing `albumDto` cards against the two-row 120x40 viewport, the first window's covers landed and asserted present, then `End` pages to the bottom. The test executes every run and asserts the grid-move schedules a cover Cmd, it resolves to `GridPosterLoadedMsg`s whose indices all sit past the pre-page window, and the cursor cell ends up with its poster. Mutation-checked: stubbing the fill in `afterGridChange` reddens the navigation assertion; stubbing `loadVisibleCovers` wholesale reddens the premise pin.
- **Also:** `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-screens-014 landing likewise carried its entry).

### Changed — the "For You" screen asks the client for recommendations instead of spelling the route, and a census guard keeps every screen from spelling one (phlix-console-client__screens::S-screens-014 [console-screens-015]) — 2026-12-24

Nothing changes on screen: "For You" loads the same suggestions. What changes is where the wire contract lives — the route now exists in one file that the server route manifest gate checks, instead of in a screen that it never looked at.

- **Why:** [console-screens-015] `RecommendationsScreen::init()` rode `$api->send('GET', '/api/v1/me/recommendations', ['limit' => 20])` — the last hand-typed route literal in `src/Screen/`, and the only screen that owned a wire contract directly. A server rename of that rail breaks the same way every other rail breaks, but invisibly: `tests/Unit/Api/ServerRouteManifestGateTest.php` scans request sites and had to carve out the screen as an anchor file (`PER_CLASS_ANCHORS`/`SWEEP_TOKEN_COUNTS` each carried a `'src/Screen/RecommendationsScreen.php' => 1` entry) precisely because the literal sat outside the client. The row-coercion loop in the load arm duplicated what `Coerce::map()` already does at every other parse-side boundary.
- **What:** `ApiClient::recommendations(int $limit = 20)` is the typed seam — it rides `send()` (so the client deadline budget and the refresh-and-retry ladder apply, not the bare `authed()` path), and returns `PromiseInterface<list<array<string,mixed>>>` of raw rows, keeping row-to-card coercion screen-side per docs/dev/client-console.md Step 2. The screen's load arm collapses to `recommendations()` → `RecommendationsLoadedMsg`, its reject arm untouched, so the `TranslatesAuthErrors` 401 behaviour and the `RetriesFailedLoad` 'r' arm are unchanged. The route literal moved files rather than entering the estate: `TOTAL_COMPARED` holds at 223, `ApiClient` anchors 71 → 72 and its sweep tokens 72 → 73, and both screen entries left. Measured red, rotated.
- **Also:** `tests/Unit/Screen/ScreensNeverCarryRouteLiteralsTest.php` is the guard the seat's acceptance asked for, in its stronger form — a token-level census (comments exempt, so the screen's docblock may still name the rail it fetches) asserting zero `/api/v1` string literals anywhere in `src/Screen/*.php`, with a planted-literal non-vacuity control and a 90-file census floor so a broken glob cannot pass on an empty scan. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-screens-010 landing likewise carried its entry).

### Fixed — browse rail load-failure copy no longer strands an article ("Could not load the continue watching.") (phlix-console-client__screens::S-screens-010 [console-screens-011]) — 2026-12-24

When a browse rail fails to load, the toast now reads like the section it names — "Could not load Continue Watching.", "Could not load Up Next." — instead of the ungrammatical "Could not load the continue watching." family, in every shipped locale.

- **Why:** [console-screens-011] `en.php` baked a definite article into three per-rail keys (`browse.load_failed_continue_watching` / `_most_watched` / `_up_next`) whose tails are rail titles, not nouns — "the continue watching" is stranded English, and the mirrors inherited the awkwardness in their own ways (de/fr/it wrapped the rail name in a "Die Liste / la liste / la lista" frame with quotes, es/pt-br picked per-rail paraphrases, ja dropped the article entirely).
- **What:** the three keys collapse into one template `browse.load_failed` = "Could not load {section}." in en.php + all 7 mirrors; the `BrowseScreen` reject arms interpolate the rail's own displayed title (`browse.rail_continue_watching` / `browse.rail_most_watched` / `browse.rail_up_next`), so the sentence names exactly what the user sees and each locale reuses its existing rail label — de renders "{section} konnte nicht geladen werden." with no list-frame needed, ja needs no patch at all. Call sites supply article-free section names per the seat's acceptance.
- **Also:** `browse.load_failed_libraries` and `browse.load_failed_library_contents` stay as-is — their nouns ("the libraries", "the library contents") already take the article grammatically; the seat scopes the cure to the three stranded keys. Test pins rotated to the rendered sentences (`BrowseScreenTest`, `BrowseScreenNextUpTest`). `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (sibling screens landings likewise carried it).

### Fixed — the i18n guide's guard census is current again (120 files / 255 keeps) and a test reddens when it goes stale (phlix-console-client__playback::S-playback-046 [console-playback-056]) — 2026-12-24

Someone reading the i18n guide's converted-files section or its guard-keeps ledger now gets the totals the guard itself emits at this tip, and CI fails if the guard's emitted file/keep pair ever moves without the document rotating with it — the class of staleness that let the guide advertise "240 keeps / 118-file scope" against a live 120/247 is now mechanically impossible.

- **Why:** [S-cononce-013] rotated the prose to the then-live scanner run (120 files / 251 disclosed keeps) and stated the regeneration law, but nothing enforced it: the very next playback wave ([S-playback-045]) enrolled four new ratchet keeps and the document sat at 251 while the guard emitted 255. The finding asked for the figures to be *pinned*, not just re-copied.
- **What:** both dated spots in docs/i18n.md — the *Converted Files* scope sentence and the *Guard Keeps* ledger row under *Remaining Screens* — rotate to the fresh `php scripts/check-i18n-hardcoded.php` emit on this tip (guard run 2026-12-24: 120 files / 255 disclosed keeps), and the "Regenerate after scope changes" note becomes forward-only in the enforced sense: the two prose spots and the new `PINNED_GUARD_FILES`/`PINNED_GUARD_KEEPS` constants must name the same run, so a partial rotation reddens CI instead of drifting.
- **Also:** `tests/Docs/I18nGuardScopeTest.php::testGuardEmittedCountsMatchThePinnedSnapshotAndDocs` executes the guard, parses its printed "(N files, M disclosed ratchet keeps)" summary, asserts the pair equals the pin, and asserts both docs phrases carry the pinned pair verbatim — a guard-output change and a stale-doc change each redden it. `CHANGELOG.md` sits outside the seat's declared Files list, following this repo's landing practice (the S-cononce-013 rotation likewise landed docs + CHANGELOG).

### Fixed — a download whose response handler throws now fails with a message instead of hanging forever (phlix-console-client__playback::S-playback-010 [console-playback-010]) — 2026-12-24

A download that dies while its response is being handled — a malformed header block, a temp name that cannot be minted, an event loop that refuses to arm its idle timer — now ends as a `Download aborted: …` rejection and leaves no `.tmp.<hex>` fragment behind. Before this it simply never finished: the progress line hung and the partial file stayed in the download directory.

- **Why:** `download()` hands the caller the Deferred's promise and discards the promise derived from its top-level `->then()` (src/Download/DownloadService.php:312-313), so a synchronous throw inside the response handler landed in an unheld rejection — nothing settled the Deferred, the caller waited forever, and the tmp file the handler had already minted was orphaned until the boot sweep. Every throw-capable site in that handler sat outside the region's only try/catch, which wraps `$onProgress` for the OPPOSITE concern (a broken observer must not abort a healthy transfer).
- **What:** the handler body now runs inside `try { … } catch (Throwable)` routing every escape through the existing fail-closed `$fail` funnel — the repo's own `TrickplayCache` CON-S38 shape (src/Media/TrickplayCache.php:166-178) — so the download settles exactly once, rejected, releasing whatever it managed to mint. Because `$fail` was defined mid-body it could not catch a throw above itself, so the settle state and the funnel moved ABOVE the body and each resource they release became null-tolerant (`$body`, `$loop`, `$handle`, `$finalTmpFilepath` may not exist yet when the throw fires). The rejection carries a new localized `download.aborted` sentence and chains the throwable as `previous`.
- **Also:** two red-first pins in `tests/Download/DownloadServiceFailClosedTest.php` convict both halves of the stranding — a response whose `getHeaderLine()` throws while nothing exists yet, and a loop whose `addTimer()` throws after the tmp was minted (its `ThrowingTimerLoop` double also proves the body's own `close` listener cannot settle a second time). Both failed against the unguarded body (unhandled rejection + a pending promise) and pass now. `resources/lang/*` and `CHANGELOG.md` sit outside the seat's declared Files list: the seven-catalog edit is forced by the seat's own `composer i18n:check` gate (every key en.php carries must exist in each locale with matching placeholders), and the entry follows this repo's landing practice — the parent S-playback-004 landing likewise carried a CHANGELOG entry plus a docs and a guard file beyond its single declared file.

### Fixed — a hub-relay reconnect that fails at dial time now ends the watch's relay lane, not the whole client (phlix-console-client__playback::S-playback-004 [console-playback-004]) — 2026-12-24

Running `bin/phlix watch` against a hub whose relay URL cannot be built no longer takes the terminal client down with it: the reconnect attempt reports `exhausted` and logs one line, and the rest of the TUI keeps running.

- **Why:** the reconnect ladder's `Timer` callback called `connect()` bare. Two of `connect()`'s steps sit OUTSIDE its only try block — `buildRelayUrl()` throws on a hostless hub base (src/Api/SyncPlay/HubRelayConsumer.php:394) and the injected connection seam can throw while constructing the socket (:438) — so a synchronous throw from a timer callback escaped into Workerman's timer dispatch, where the vendor error funnel reaches `Worker::stopAll()` and the pump the whole interface runs on stops. The socket's `errorHandler` pin (:451) covers throwing user CALLBACKS only; nothing guarded the dial itself.
- **What:** the callback now wraps `connect()` in `try { … } catch (Throwable)` mirroring the syncplay ladder (`SyncPlayService::attemptReconnect()`, src/Api/SyncPlay/SyncPlayService.php:1465-1478), and on the throw path sets status `exhausted` and writes exactly one `error_log` line. The rung is terminal rather than retried on purpose: the socket was never constructed, so climbing the ladder would spend the remaining budget on the same deterministic failure — and `open()` restarting the ladder with a fresh budget is already the documented meaning of `exhausted` (:504-506).
- **Also:** the logged line carries the throwable's CLASS only, never its message — a `buildRelayUrl()` message embeds the hub base URL, and this is an inherited-stderr sink — and the class passes through `Sanitize::untrustedForDisplay()` length-bounded to 96 chars, the console-playback-084 shape. Behavioural pinning waits on S-playback-024's connection seam as the seat states; `php -l` and the full suite are green.

### Changed — the manual and the in-app key reference now state the j/k split instead of leaving it a silent inconsistency (phlix-console-client__once::S-cononce-035 [console-once-047]) — 2026-12-24

A reader of the keybindings chapter (or the `?` overlay) now learns that `j`/`k` navigate rows on the list screens but are letters — not navigation — on the library grid and the search query box, and why.

- **Why:** the finding measured the split — the list screens (favorites, playlists, recommendations, watch history, device sessions, …) accept `j`/`k` as the `↑`/`↓` alias while LibraryScreen and SearchScreen bind neither — but nothing said whether that was deliberate. It is: binding the alias on a library grid would eat the J and K buckets of the A–Z rail, and on search it would drop two letters from every query ("jaws", "kite"). The seat's smaller-correct-change branch applies — document the split rather than bind it.
- **What:** one Navigation-table row in docs/clients/console.md spelling out the alias's reach, the two poster-grid exceptions, the detail-screen `j` thumbs-down collision, and the hint-line precedence rule; mirrored into the `?` overlay's Navigation section (src/Ui/KeyReference.php) so the bidirectional drift guard stays honest — the row reuses the existing `j / k` chord and `keys.row.select_row` label, so no catalog keys moved.
- **Also:** two key-dispatch tests pin the documented behaviour where the finding landed: LibraryScreenTest asserts `j`/`k` jump their rail buckets (new `loadedWithJkIndex()` fixture) while arrows step the grid, and SearchScreenTest asserts `j`/`k` type into the query without moving the cursor while Down still does. A future bind must move the docs in lockstep or redden these pins.

### Changed — the distributed PHAR now carries dependency and project license texts (phlix-console-client__once::S-cononce-029 [console-once-032]) — 2026-12-24

Someone who receives a built `phlix.phar` can now read the licenses it redistributes: the artifact ships the LICENSE/COPYING/NOTICE texts of every bundled dependency plus (on the CI build) the project's own root LICENSE.

- **Why:** the box.json finders matched `*.php` only across vendor/src/resources, so the distributed artifact carried exactly one license file — box's own `vendor/composer/LICENSE` (measured at finding time: 2050 entries). Open-source redistribution should ship its attributions.
- **What:** two finders added to box.json — a second vendor arm matching `LICENSE*`, `COPYING*`, `NOTICE*`, and a `depth: "== 0"` project-root arm matching `LICENSE*` so it cannot recurse into vendor (duplicating the tier) or sweep build artifacts. Re-measured census on this tip: 2491 entries / 48 license texts from the staged `--no-dev` tree (49 with the root LICENSE present, as CI's repo-root `box compile` has it); the artifact boots (`php build/phlix.phar --version` exits 0, reproducible double-build sha256 equal). Runtime data files stay deliberately unshipped — the once-056 purity trade-off is unchanged.
- **Also:** the `BuildPharScriptGuardTest` vendor-finder pin is rotated in the same commit, as its own rotation ritual demands: the test now asserts the derived two-arm vendor shape, the exact license glob set, the single depth-0 root arm, and the renamed header note. `scripts/build-phar.sh` gained a comment-only header rotation (zero executable lines touched, so every ladder/purity/staging pin holds); the seat's "build-phar.sh unchanged" predates the pin's own same-commit doc clause. The root arm matches nothing in the script's staging tree (LICENSE is not a staged compile input) — box tolerates the empty finder, proven by the green build above — so the root LICENSE rides the CI-built phar.

### Fixed — both docs now state the quality selector's real condition, in the same words (phlix-console-client__once::S-cononce-026 [console-once-028]) — 2026-12-24

Someone reading the README's player-keys line or the console manual's keybindings table now gets one identical, code-true account of when `v` opens the quality picker and what happens when it cannot.

- **Why:** the README said the picker was "only shown when the active transcode advertises an ABR ladder — direct-play and legacy items skip it" while the manual said "only shown during transcoded playback" — two different predicates for one UI gate, and neither matched the code: `PlayerScreen::openQualityMenu()` (src/Screen/PlayerScreen.php:2264-2274) accepts the press whenever the player is ready, opens the picker only when the active transcode exposed ABR rungs, and otherwise answers with the localized "Nothing available for this item." toast rather than vanishing silently (the [S-playback-42] behavior).
- **What:** both passages rewritten to the same sentence stating the code's actual predicate — the picker opens when the active transcode advertises an ABR ladder; without one (direct-play and legacy items) the press answers with the "Nothing available for this item." toast.
- **Also:** no code changed, and no test pins either passage's prose. The README's later "Also working today" mention ("`v` selects the playback **quality** of a transcoded item") states no gate condition, so it stays — it is consistent with the aligned copy.

### Fixed — docs/i18n.md's guard totals now state the live scanner run (120 files / 250 keeps) and say how to keep them true (phlix-console-client__once::S-cononce-013 [console-once-013]) — 2026-12-24

Someone reading the i18n guide's converted-files section and guard-keeps ledger now gets the same file/keep totals the guard itself emits today, and a note telling the next wave to re-run the scanner and rotate both figures together whenever guard scope changes.

- **Why:** the scope sentence still said "105-file" and the ledger row still said "240 disclosed keeps over the 118-file scope" — figures copied from older tips that drifted after the playback and admin enrollment waves widened the scan. The two spots also disagreed with each other, so the document no longer named a single scanner run.
- **What:** both figures rotated to the fresh `php scripts/check-i18n-hardcoded.php` emit on this tip — 120 files / 250 disclosed keeps — each spot stamped with the same run date (2026-12-24) and the ledger row cross-references the *Converted Files* citation so the two can be checked against one another. A blockquote note after the scope sentence states the regeneration law: totals are a snapshot, and any wave that enrolls a file or retires a keep must re-run the guard and rotate the figures and the run date in both spots.
- **Also:** the seat's acceptance predicted 247 keeps from the scanner at seat-generation time; the live guard on this tip emits 250, so the document cites the measured truth. No enforcement code changed — `tests/Docs/I18nGuardScopeTest.php` pins the lists, not the prose totals.

### Fixed — the README and build script no longer claim box is a composer dev dependency (phlix-console-client__once::S-cononce-004 [console-once-004, console-once-030]) — 2026-12-24

Someone following the README's build-your-own-PHAR instructions no longer reads that `humbug/box` ships as a declared dev dependency auto-detected at `vendor/bin/box` — both docs now describe what the build actually does: resolve `box` from `PATH`, else download the version-tagged 4.7.1 release and refuse to run it unless it hashes to the pinned `BOX_PHAR_SHA256`.

- **Why:** `composer.json` declares no `humbug/box` in either `require` or `require-dev` — the entry was retired in the 2026-12-08 CI sweep because box 4.7.x unconditionally replaces symfony/polyfill-php80, the same virtual the root polyfill dedupe claim replaces, and two replacers of one virtual cannot coexist in a locked graph. README.md:200-202 still told the pre-retirement story, and `scripts/build-phar.sh`'s VENDOR PURITY note justified the dev-ful staging tree with "box is a dev dependency" in the present tense. `docs/clients/console.md:147-151` already carried the true copy; the two stale passages contradicted it and the `BuildPharScriptGuardTest::testBoxIsRetiredFromTheComposerGraph` pin's own reasoning.
- **What:** README's from-source parenthetical rewritten to the PATH-probe + pinned `BOX_PHAR_URL` 4.7.1 + SHA256 ladder, naming box's retirement and its cause; the VENDOR PURITY note re-tensed to "humbug/box was THEN a declared require-dev dependency", keeping the finding's actual point intact — the dev tooling (phpunit/phpstan/squizlabs) still rides in beside a plain `composer install`, which is why the compile runs in the staged `--no-dev` tree.
- **Also:** `grep -i box` over README.md and build-phar.sh comment prose is now consistent with `composer.json`: every remaining mention is either the `box.json` build config, box's baked platform check, or an explicitly-marked historical retirement. No executable line changed, so every `BuildPharScriptGuardTest` shape pin (ladder arms, digest gate ordering, staging tree, purity gate position) holds untouched.

### Changed — a playback denial now carries only the classification; the player renders its own sentence (phlix-console-client__msg::S-msg-020 [console-msg-021]) — 2026-12-24

Nothing visible changes for someone running the client: an access-schedule or stream-limit denial still shows the same message on the player. What changed is that the message is no longer frozen into the event that announces the denial — the player screen says the sentence when it renders the error, so rewording it is a one-place edit again.

- **Why:** `AccessScheduleDeniedMsg` and `StreamLimitExceededMsg` had `reason` as their ONLY field, and `PlayerScreen` emitted them with a fixed `Lang::t` sentence it then read straight back at its own render arm — the carrier named wording the renderer already owned. The family's docblocks contradicted each other on the same point: two Done carriers said "app-supplied sentence, never raw server prose", the third said "carrying the toast-ready server sentence".
- **What:** adjudicated one posture for toast prose on `*DoneMsg` carriers — the word is `reason` (the one text word the non-admin family speaks for error and success prose; the `ShowToastMsg` `message` exception is about the toast envelope, not a second word), and a carrier keeps the field only where the sentence genuinely varies. `ParentalActionDoneMsg` (server message + per-action fallback) and the two action-token carriers keep it; their three contradicting docblocks now state the same ruling. `AccessScheduleDeniedMsg`/`StreamLimitExceededMsg` are the constant-sentence case, so the field is dropped: the emit sites construct them bare and `onAccessScheduleDenied()`/`onStreamLimitExceeded()` build the `Lang::t` sentences. No new Lang keys — `player.access_schedule_denied` and `player.stream_limit_denied` moved location only.
- **Also:** `.claude/rules/msg-property-names.md` carries the same adjudication in the rule text, which previously listed these families under the reason-word rule without resolving the success-carrier case. The drop applies to denial/marker carriers whose classification is the whole payload; `TranscodingActionDoneMsg` stays a Done carrier on the chosen word — its sentence is constant today, but the finding's freeze defect is the pass-through shape the two player carriers had.

### Changed — scrolling a multi-page library window serializes the cache key once, not once per page (phlix-console-client__api::S-api-032 [console-api-036]) — 2026-12-24

Paging through the library grid no longer re-encodes the same filter string for every covering page: one window pays the 13-field `http_build_query` a single time, so a ten-page scroll does ten times less key work.

- **Why:** `MediaQuery::cacheKey()` is paging-independent, but `MediaStore::ensureRange()` built each page via `withOffset()` clones and `page()` re-serialized the key per lookup — the identical serialization ran once per covering page, pure repeated cost on every scroll tick. Memoizing the string on the query was off the table: `MediaQuery` is a readonly value object and a cache write on read would mutate it.
- **What:** `ensureRange()` hoists `$query->cacheKey()` above the page loop and hands it to `page()`, which gained an optional third parameter (a precomputed filter key) forwarded to `pageKey()`; `pageKey()` falls back to serializing when no key is passed, so every other caller (screens, `BrowseScreen`) is byte-for-byte unchanged.
- **Also:** `MediaQuery::keySerializationCount()` is the counter seam [S-api-032] — `cacheKey()` bumps a function-local static (a readonly class cannot hold a mutable static property); `MediaStoreTest::testEnsureRangeSerializesCacheKeyOncePerWindow()` pins the delta at exactly 1 for a three-page window (red-on-parent: 3) and at 1 for the direct `page()` fallback leg.

### Changed — CI's test job runs sharded by testsuite with a wall-clock ceiling, and a count-conservation gate proves the shards still cover the whole suite (phlix-console-client__api::S-api-037 [console-api-044]) — 2026-12-24

The CI test job now finishes in bounded time and says which half of the suite it was running: six named legs (`Test (PHP 8.3, Unit)`, `Test (PHP 8.5, Integration)`, …) each capped at 20 minutes, instead of one unbounded 3-version job that could hang for six hours before GitHub killed it.

- **Why:** the `test` job declared no `timeout-minutes`, so a deadlock or a test that blocks on a socket held its runner to GitHub's 360-minute default — a hung leg and a slow leg were indistinguishable in the run list. It also ran all 6087 tests in one invocation per PHP version, so a single flaky integration spec cost the whole matrix's time and one red suite hid whether the unit half had passed at all.
- **What:** the matrix gained a `testsuite: [Unit, Integration]` axis and the run became `vendor/bin/phpunit --testsuite "${{ matrix.testsuite }}"`, using the two suites `phpunit.xml.dist` already declares disjoint-by-construction (Integration = `tests/` minus `tests/Unit`), and the job gained `timeout-minutes: 20`. Each leg then runs `Assert shard count conservation`: the executed count read from the leg's own JUnit log must equal that testsuite's `--list-tests` enumeration, and `Unit + Integration` must equal the bare full-suite enumeration — so a test that lists but never runs, a new testsuite left out of the matrix, or an `<exclude>` that stops matching reddens the CI leg rather than quietly shrinking the gate.
- **Also:** `docs/steps/ci-baseline-C9.md` moved with the workflow in the same commit (every ci.yml coordinate shifted by the 32 lines the job gained, plus prose for the sharding, the ceiling and the conservation gate) — `tests/Docs/CiBaselineClaimsDocsTest.php` re-derives each coordinate from disk and fails a stale citation. `build.yml` carries no suite leg, so it is untouched.

### Fixed — paging a filtered media query can no longer silently drop a filter field (phlix-console-client__api::S-api-028 [console-api-032]) — 2026-12-24

Browsing with `withOffset()` / `withLimit()` now carries every query field through a single shared copy kernel, so a filter added to `MediaQuery` in the future cannot be forgotten by one of the paging withers and silently reset mid-browse.

- **Why:** both withers hand-spelled the whole 15-argument `new self(...)` rebuild. Adding a constructor field meant editing every wither by hand, and any one missed copy resets that field to its default on the next page step — invisible until someone notices the results changed shape between pages.
- **What:** `MediaQuery` gained a private `copyWith(array $overrides)` kernel (plus the `copyDefaults()` forward map and a pinned `COPY_KEYS` list, the same shape as `App::copyWith()` from CU-042); `withOffset()`/`withLimit()` are now one-line delegations, and an unknown override key throws instead of being silently dropped into the spread.
- **Also:** `MediaQueryTest::testKernelSurfaceEqualsConstructorSurface()` reflection-pins that the constructor's parameter list, `COPY_KEYS` and `copyDefaults()`'s keys are the same names in the same order — a new field that skips the kernel fails the suite.

### Fixed — subtitles that are not actually WebVTT are refused instead of rendered as garbage (phlix-console-client__api::S-api-027 [console-api-031]) — 2026-12-24

Selecting a caption track in the player can no longer show a captive-portal or proxy HTML page as "subtitles": the console now asks the server for `text/vtt` and checks the body it gets back really opens with the `WEBVTT` token, refusing anything else with a clear error.

- **Why:** `vttExchange()` sent `Accept: application/octet-stream` — it asked for opaque bytes, not for the media type the endpoint documents — and then returned any 2xx body verbatim. A network middlebox (captive portal, filtering proxy) that answers with an HTTP 200 HTML page therefore flowed straight into `WebVtt::parse()` and the caption renderer as garbled subtitles instead of failing.
- **What:** the request header is now `Accept: text/vtt`, and the 2xx arm magic-sniffs the body: it must begin with `WEBVTT` (an optional leading UTF-8 BOM, which the spec allows, is skipped before the check). A non-matching body throws the typed `ApiError` carrying the curated `errors.invalid_response` sentence — the same fail-closed posture as the JSON envelope's invalid-data arm [review console-api-012] — so `PlayerScreen`'s existing rejection path toasts the load failure rather than painting markup on screen.
- **Also:** the vtt arm of `ApiClientTest` pins the acceptance criteria: the sent `Accept` header is asserted `text/vtt`, an HTML-error-page 2xx body rejects with the typed `ApiError` (status 200, not a `NetworkError`), and a BOM-prefixed `WEBVTT` body still passes through unchanged.

### Fixed — a backwards clock adjustment can no longer keep stale library data alive (phlix-console-client__api::S-api-017 [console-api-020]) — 2026-12-24

The console's library caches now expire on a monotonic clock, so an NTP correction or a manual change that sets the system clock backwards can never extend how long a cached page, detail or facet set is trusted — stale data refetches instead of squatting in the cache past its TTL.

- **Why:** every store's TTL freshness test was `now - at < ttl`, and the default clock was `microtime(true)` — the wall clock. A step backwards leaves an entry stamped after the step with a NEGATIVE age, which is below any TTL, so the entry stayed fresh for its remaining TTL *plus* the size of the step. The same math sat in the shared `CachePolicy::freshEntry()` read path and in four inline store sites.
- **What:** `CachePolicy` gained the house default clock — `monotonicClock()`, seconds from `hrtime(true)`, which cannot run backwards — and a single shared freshness predicate `isFresh($now, $at, $ttl)` whose `now >= $at` term refuses a negative age outright. All ten stores with a clock seam (`MediaStore`, `LibrariesStore`, `FacetsStore`, `FavoritesStore`, `BooksStore`, `PhotosStore`, `MusicStore`, `AudiobooksStore`, `MusicArtistsStore`, `ArtistAlbumsStore`) now default to the monotonic clock, and `freshEntry()` plus the four inline sites (`LibrariesStore::all()`, `FacetsStore::facets()`, `FavoritesStore`, `MediaStore::continueWatching()`) route through `isFresh()`. The injectable `$clock` seam is unchanged, so tests still script time.
- **Also:** `CachePolicyTest` pins the law three ways — a unit pin (a future-stamped entry is refused and evicted on the touch), the acceptance proof through a real store (an injected clock that steps 30 s back forces a refetch instead of serving the entry), and a source-scan pin that no store clock default returns to `microtime` (same machine-grep style as the existing capacity-constant pin).

### Fixed — a plaintext hub URL and an http:// catalog source are sendable again: the belt warns instead of blocking them (phlix-console-client__admin::S-cadmin-011 fix round [console-admin-010, console-admin-050]) — 2026-12-24

Pairing this console to a locally hosted hub over its documented default `http://localhost:<port>` works again, an `http://` catalog source listed by the server can be removed from the console, and a refused hub URL now stays on screen for correction instead of vanishing — the belt still trims every operator URL and still refuses a scheme that could never succeed.

- **Why:** the first round extended the plugin-install rail's https-only refusal to hub pairing and catalog remove, but those two sites' SERVER policy is transport-only — the pair endpoint runs `HubUrlPolicy::isHttpScheme` (http OR https) and the catalog service's `requireHttpUrl()` accepts cleartext — so the local refusal blocked the estate's default local hub URL outright and turned every `http://` catalog row (addable via the SPA/API) into one that could never be deleted from this client.
- **What:** `AdminHubClient::hubPair()` and `AdminPluginsClient::removeCatalogSource()` take the validator's transport arm: a non-web scheme is refused locally with `INVALID_URL_WARNING`, while `http://` rides the wire and the server judges it. The pairing wizard warns (`PLAINTEXT_URL_WARNING`) and sends on `http://`, and a schemeless URL is refused while the wizard STAYS open on its prompt with the typed buffer intact — the plugins/webhook recovery shape, not the discarded-input close it did before. `AdminPluginCatalogScreen`'s remove confirm gained the same screen-level belt as the install rail (warn-and-send / refuse-with-toast), and the `AdminRailHelpers` docblocks now state each rail's policy against its own server instead of claiming one https-only rule for every refusing site.
- **Also:** tests re-pinned to the cured policy — `hubPair` and `removeCatalogSource` assert a plaintext URL ships and a schemeless one is refused with the transport sentence; the wizard suite gained a warn-and-pair pin for `http://localhost:8800` and its schemeless pin now asserts the wizard stays open with its buffer; the catalog screen gained warn-and-delete and local-refusal pins. Install and catalog-add keep their pre-existing https-only arm — that matches the server's install policy and was outside the finding.

### Fixed — every operator-typed URL now passes one belt: trimmed, scheme-checked, warned identically (phlix-console-client__admin::S-cadmin-011 [console-admin-010, console-admin-050]) — 2026-12-24

A plaintext `http://` hub-pairing target or catalog-remove URL is now refused locally with the same warning the plugin-install rail already gave (nothing leaves the client), a webhook `http://` endpoint is warned about and still sent (the server delivers cleartext targets by design), and every operator URL is trimmed before it rides the wire — no more scheme drift between rails that refuse and rails that accept.

- **Why:** the plugins rail enforced `isSecureSourceUrl` with an `INSECURE_URL_WARNING` while `AdminWebhooksScreen` POSTed the webhook URL verbatim after a trim, the pairing wizard sent the raw typed buffer with no submit-time trim or scheme check, and `removeCatalogSource` shipped its URL with neither — so a plaintext `http://` hub/webhook target was accepted silently while a plaintext catalog URL was refused [console-admin-010], and whitespace drift on remove could never match the server's stored value [console-admin-050].
- **What:** the belt gained one home in `AdminRailHelpers` — `INSECURE_URL_WARNING` (the plugins const moved onto the trait) plus `isSecureOperatorUrl()` (trim + https-only), and for the webhook rail's transport-only policy `isTransportOperatorUrl()` with `PLAINTEXT_URL_WARNING` (warn and send) and `INVALID_URL_WARNING` (refuse a non-web scheme). `AdminPluginsClient::isSecureSourceUrl()` delegates to the shared validator; install/add/remove trim before sending and remove now refuses non-https locally; `AdminHubClient::hubPair()` refuses non-https locally with the shared warning; `AdminWebhooksClient::createWebhook()` trims at the boundary. At the screens: the webhooks submit path refuses a schemeless URL (toast + fresh form, the plugins shape) and warns-then-sends on `http://`; the pairing wizard trims its buffer on Enter and closes with the refusal toast on a plaintext target.
- **Also:** tests per site — client belt/trim pins for `hubPair`, `removeCatalogSource`, `addCatalogSource` and `installPlugin`; screen pins for the webhook warn-and-send batch, the webhook local refusal, and the wizard's two refusals plus its trim; the remote-access wizard suite rotates its typed draft to `https://hub.example` (the belt now refuses the schemeless form) and the server-422 webhook pin moves to an `https://` draft since the local belt owns the `http://` verdict.

### Fixed — severing a tunnel, resetting a password, and touching a role or account now make you confirm (phlix-console-client__admin::S-cadmin-008 [console-admin-015, console-admin-016, console-admin-036]) — 2026-12-24

On the Admin · Remote Access screen, `d` on the Relay or Port-forward panel no longer kills the connection the moment it is pressed — it asks first (`y` performs, `n`/Esc cancels); on Admin · Users, `p` (reset password) likewise asks, and the two security-state mutations — `x` delete user and `m` toggle admin — climbed from the reflex `y` to typing the word `delete` / `admin`, so a slip of a finger can no longer sever remote access, lock a member out, or hand someone the keys to every admin screen.

- **Why:** the tunnel-severing rails were the only in-group mutations that fired on the bare keypress while their siblings (`u` unenroll, `x` release, the auth-provider disable) already armed a gate [console-admin-015]; `p` dispatched `reset-password` immediately even though it invalidates the user's live credentials server-side [console-admin-016]; and the estate's severity ladder puts account deletion and admin grant/removal — the two actions that change who holds power — on the weakest (y/n) tier the users screen offered, while data-severing siblings elsewhere (delete-all, restore, merge) already demand a typed word [console-admin-036].
- **What:** `AdminRemoteAccessScreen::relayAction()`/`portForwardAction()` route `d` through the existing `armConfirm()` (labels `relay-disable` / `portforward-disable`, the screen's `cancelOnStray` posture); `fire()` and `armConfirm()` grew from ternaries to exhaustive `match`es so an unknown gate label fails loud instead of silently releasing the subdomain. `AdminUsersScreen` routes `p` through `arm()` with a new `admin.users.confirm_reset_password` consequence sentence, and `arm()` now picks the tier: `ConfirmGate::typedAutoFire` with the fixed app words `delete` / `admin` for the two escalation/deletion rails, `yesNo` for disable/reject/reset; its `onTyped` closure became a real buffer-growth path (the old `throw` arm retired with it). The three new sentences joined all seven catalogs.
- **Also:** the users suite rotated to the new posture — the delete rail is pinned red-on-parent (bare `y` must only fill the buffer, a wrong word never fires, ctrl chords type nothing, Esc cancels without a request, and the full word performs), reset is pinned arm-then-`y`, and the remote-access suite pins both disable rails arm-then-`y` against their exact endpoints plus the stray-key disarm. `docs/clients/console.md`'s Users and Remote Access rows state the tiers; the i18n ratchet retired the deleted `never types` keep and disclosed the two new fail-loud throw arms (admin group 84 → 85). `AdminDlnaScreen`'s start/stop stay immediate by design — the finding itself grades them a defensible state-transition toggle, listed only for symmetry.

### Fixed — the "terminal too small" size line reads clean on a plain ASCII terminal (phlix-console-client__shell::S-shell-036 [console-shell-035]) — 2026-12-24

Resize the window below the floor on a terminal that cannot render Unicode and the size warning now prints `12x4<20x9` in plain letters instead of garbling the `×` between the numbers — the one line a shrunken terminal is guaranteed to read no longer breaks there.

- **Why:** the glyph-fallback table [screens-054] covered the hint-bar vocabulary only; Chrome's `tooSmallNotice()` spells the geometry with U+00D7 in both of its arms (the collapsed short form and the catalog sentence's interpolation) and never passed the string through `Theme::glyphText()`, so the size warning itself garbled on an ANSI-16/no-Unicode terminal (XPLAT-001/005). The same finding's second half: `PanelRender`'s home-strip matched the literal `\x1b[H` prefix only, so a parameterised CSI-H (`ESC[<row>;<col>H`, the same move to origin) would slip the strip and corrupt the line splice (XPLAT-006).
- **What:** `Theme::GLYPH_FALLBACKS` gains `U+00D7 => 'x'` (the census rotates 13 → 14, measure-from-red pin updated with its dated reason); `tooSmallNotice()` routes `$size` through `glyphText()` at the single choke point after interpolation, so both arms fall back and a Unicode terminal stays byte-identical. `PanelRender::plain()` swaps the literal `str_starts_with` strip for the anchored pattern `/^\x1b\[[0-9;]*H/` with a limit of 1 — the internal bare-`ESC[H` producer's removal stays byte-exact, and the belt now catches `ESC[1;1H`/`ESC[4;20H`/`ESC[;H` while leaving a non-leading home and every other CSI sequence (`ESC[2J`, SGR) untouched.
- **Also:** new `tests/Unit/Ui/PanelRenderTest.php` pins the strip law from both sides; `ThemeGlyphFallbackTest` gains the degrade-mode frame pin (`12x4<20x9` under `PHX_GLYPHS=ascii`, `12×4<20×9` under `unicode`, plus the sentence arm) and the × key in the vocabulary census. `docs/clients/console.md`'s glyph paragraph names the size notice and the fourteen-entry count.

### Changed — the `phlix doctor` closing sentences now speak your language (phlix-console-client__shell::S-shell-015 [console-shell-015]) — 2026-12-24

Running `phlix doctor` in a German, Spanish, French, Italian, Brazilian-Portuguese or Japanese locale now prints the two explanatory sentences under the capability table in that language; an English run is byte-identical to before.

- **Why:** the diagnostic-surface exemption [S-shell-21] covers the doctor report's *labels* (they name protocol values bug reports quote byte-for-byte), but its own escape clause says a line that "grows prose a member reads by default" leaves the exemption — and the two closing blocks (`Capability survey only — …` and `Pass --probe to run the live terminal query …`) are exactly that default-read prose. The 'Protocol source' label sub-claim was NOT actioned: docs:600-604 already exempt it by name.
- **What:** the six hand-set literal lines in `Capabilities::report()` collapse to two `Lang::t()` calls — `doctor.survey_only` and `doctor.probe_hint`, added to all seven catalogs as whole sentences (the translation unit is the sentence, not the hand-broken line). `report()` re-wraps each value with `Width::wrap(…, 64)` and a two-space continuation indent, which reproduces the old English block byte-for-byte (pinned by `testClosingSentencesRenderTheHandsetEnglishLayout`), and a locale-rotation test derives every expectation from the catalog files themselves and convicts baked-in English. `bin/phlix`'s doctor arm now installs the same env locale chain interactive boot does (`T::setLocale(Locale::current())`) — without it the routing could never fire on the report's only caller.
- **Also:** the exemption block in `docs/dev/client-console.md` gains the dated amendment naming the two keys that left it. No snapshot test pinned the old closing lines, so the "doctor snapshot tests rotate from red" acceptance clause was already satisfied on disk — the existing English-asserting pins hold untouched through the byte-identical en wrap.

### Changed — the manual's key and command tables now list every flag and key the client ships (S-cononce-038 [console-once-051, console-once-052]) — 2026-12-24

A reader of `phlix help`-style docs now sees the real flag set for `run` and `watch`, the Books grid's paging keys, and the Logs screen's follow key — nothing the client accepts is missing from the tables.

- **Why:** four inventory rows had drifted behind the shipped code. The **Command inventory** row for `run` listed `[--mode=NAME] [--selftest]` but not `--force-color`, which `bin/phlix` parses at line 814 (presence-only, with a fail-loud `--force-color=` value form at :816) and which is the documented escape hatch from the basic-TERM refusal; the `watch` row listed `[--hub URL] [--server-id ID] [--once] [--timeout SECS]` but not `--hub-token-stdin` / `--relay-token-stdin`, the *only* surviving flag carriers for a secret after the argv forms were removed for CWE-214 — so the table taught every flag except the two that matter. In the **Navigation** key table, the `PgUp`/`PgDn` row enumerated "library, search, photos, albums, detail rails, admin logs" and omitted Books, though `src/Screen/BooksScreen.php` matches `KeyType::PageUp`/`PageDown`; and the **Administration keys** Logs row stopped at `r refresh`, omitting `f` follow (`AdminLogsScreen.php:226`) together with its modal-escape rule — the first `Esc` while following disarms follow instead of leaving the screen (`:215`).
- **What:** docs-only, four rows of `docs/clients/console.md`. The `run` inventory cell gains `[--force-color]` with its no-value rule and a link to the existing [Accessibility and basic terminals](docs/clients/console.md#accessibility-and-basic-terminals) section that already explains the refusal; the `watch` cell gains both `--*-token-stdin` flags with what each reads, the removed-argv note, and the at-most-one-of-them rule from `bin/phlix:484`. The `PgUp`/`PgDn` enumeration gains `books`, and the Logs row gains `f` follow with the pin-to-newest behaviour, the modal `Esc`, and the `q`/`Esc` back alias its footer hint advertises (`AdminLogsScreen.php:78`).
- **Also:** each row was re-verified against its handler rather than the seat's line numbers, which had drifted (the screens live under `src/Screen/`, not `src/Screens/`). `tests/Docs/GridPagerKeysDocsTest` derives its seven-screen pager census from the `KeyType` arms in `src/Screen/` and pins only that the four tokens appear in the Keybindings section — both hold untouched. No source, test or fixture changed.

### Fixed — the PHAR install snippet now verifies the download before it installs, and the setup docs say who becomes the first admin (S-cononce-034 [console-once-045, console-once-046]) — 2026-12-24

Anyone following the install steps literally now verifies the checksum while the file is still where it was downloaded — and a fresh server's very first sign-up is documented as the one that becomes admin.

- **Why:** the README's install block ran `chmod +x` and `sudo mv phlix.phar /usr/local/bin/phlix` first and put "**Verify the download** (recommended)" *after* them, so a reader who followed it in order ran `sha256sum -c SHA256SUMS` against a file that had already moved out of the download directory — it fails with "No such file", and the unverified PHAR was already on PATH. Separately, the server's first-admin election (`AuthManager::claimFirstAdminElection()`, phlix-server `src/Auth/AuthManager.php:644`) decides the console's first sign-in experience — the first registered account becomes an active admin regardless of signup mode, and every later self-service sign-up waits for approval — yet no grep of README.md or docs/clients/console.md returned a single mention of it.
- **What:** in README.md and docs/clients/console.md the `SHA256SUMS` fetch and `sha256sum -c` now sit inside the single install snippet, between the two `curl` lines and `chmod`, with a "Only once that passes" gate on the install moves and a sentence naming why the order is load-bearing (the check reads the current directory). The setup prose in both files gains one first-admin-election paragraph pointing at step 2 of the server quickstart.
- **Also:** the README's new pointer is the third site carrying the canonical `https://github.com/detain/phlix-server` URL, so `tests/Docs/WhatIsPhlixDocsTest::testTheServerUrlIsCarriedAtExactlyTheTwoPinnedSites` was rotated to three (renamed `...ThreePinnedSites`, message updated to name the new site) — the census's own instruction to "add new sites deliberately and rotate". `tests/Docs/ManualLinkingDocsTest.php` (which resolves every relative link and heading anchor in both pages) stays green untouched; the new links are absolute `https://` GitHub URLs, outside that test's relative-link scope. No source, fixture or lock file touched.

### Changed — the README's extension claims now say what composer actually enforces, and the PHAR boot story is corrected (S-cononce-020 [console-once-021]) — 2026-12-24

Anyone reading the install docs now gets the true story: five extensions are hard-required by this package itself, `ext-ffi` is enforced transitively through sugar-pty, and a PHAR on a PHP without `ext-ffi` boots and keeps running on `stty`-backed terminal control — it does not "die at boot".

- **Why:** the README's Requirements said "Composer enforces all six at install" while the root `composer.json` require block names only gd/intl/json/mbstring/pcntl (ffi rides in only via sugar-pty), and the same bullet contradicted the pcntl bullet two lines down: one said the PHAR "dies at boot" without ffi, the other said raw mode is plain `stty`, no extension needed. sugar-pty's `TermiosFactory` is the shipped tie-breaker — `PosixTermios` (FFI) first, `SttyTermios` fallback on any Throwable — and the Step-0 install paragraph carried a third, different list (the five minus `ext-pcntl`, ffi counted as root-enforced).
- **What:** README.md "## Requirements" now states the five root-enforced extensions plus `ext-ffi`'s transitive enforcement, with a dedicated bullet reconciling the boot narrative to the FFI→stty ladder; the Install "Step 0" paragraph names the identical extension set. Docs-only: no composer.json, lock or code change — the enforcement graph was already correct.
- **Also:** `tests/Docs/RuntimeRequirementsDocsTest.php` (the census pin over both README lists) stays green untouched. The composer.json `suggest` ext-ffi reason still repeats the retired "dies at boot" phrasing — outside this step's Files list, reported not rewritten.

### Changed — the artist card stops carrying fields nobody reads, and library options are neutralised the moment they arrive (S-api-022 [console-api-026]) — 2026-12-24

Nothing visible changes for anyone running the client: the artist image and truncation flag were never shown by any screen, and library options are not yet displayed anywhere — but the client now holds less unsanitized server text in memory than before.

- **Why:** the grep census behind console-api-026 found zero readers for `MusicArtist::$imageUrl` / `$albumsTruncated` in src/, bin/ or tests/, while `Library::$options` was carried raw through `Coerce::map` (an is_array gate, not a sanitizer) and read only by tests — a dead server-sourced field is dead attack surface, and a live-but-unread map should still obey the C22 neutralize-at-ingest law.
- **What:** deleted the dead MusicArtist pair (constructor params, `fromArray()` parse arms, docblock now names the modelled subset with a re-add-with-a-reader note); `Library::fromArray()` routes options through `Coerce::sanitizedMap(Coerce::map(...))` — the `RecentlyWatchedItem` / `ApiClient::servers` precedent — and `ServerTextControlInjectionTest::testLibraryOptionsAreInertAtTheParseBoundary` pins the sanitized state.
- **Also:** the one positional `new MusicArtist(...)` in `MusicArtistsScreenTest` was re-shaped to the four-field constructor; the r2-issue-4 albums pin is untouched — `albums` stays modeled and `Coerce::stringList`-routed.

### Fixed — the manifest-era record is corrected: all three added tuples ARE client-issued, the DELETE leg is per-session `{id}`, and contracts `6335d81` has since been released as v0.5.8 (S-api-034 r1 cure [console-api-038]) — 2026-12-23

Nothing changes for anyone running the client — this is a record-only correction of the entry directly below, whose own review round convicted three statements about the code on disk; the fixture, gate and pins it describes are untouched and still green.

- **Why:** the r1 verdict on S-api-034 found the new entry (1 major, 2 minor) asserting "`none issued from this tree`" for the 415 → 418 tuple delta — false at fold time for the logout leg and false today for all three — writing the DELETE tuple without its `{id}` template, and calling contracts `6335d81` "untagged" when it had been tagged six weeks before the entry was dated. The "none issued" clause was copied verbatim from the fold commit message `f7a7e1f`, but the entry stated it in its own voice, not as a quotation [review S-api-034 r1].
- **What:** the corrected facts. All three added tuples are issued from this tree: `POST /api/v1/auth/logout` is the JSON-twin revoke fallback since `eab11354` (2026-11-09 — already an ancestor of the fold `f7a7e1f`, so the clause was false the day it described), today at `src/Api/ApiClient.php:341`; `GET /api/v1/auth/sessions` and `DELETE /api/v1/auth/sessions/{id}` have been issued since `4507ac3f` (2026-12-04, the sign-in devices screen), today at `src/Api/ApiClient.php:1547` and `:1581`, consumed by `src/Screen/DeviceSessionsScreen.php`. The fold diff's added tuples are `["GET","/api/v1/auth/sessions"]` and `["DELETE","/api/v1/auth/sessions/{id}"]` — the DELETE leg revokes one session by id, not the collection path. Contracts `6335d81` was untagged at fold time and has since been released: `git -C phlix-contracts tag --contains 6335d81` returns `v0.5.8` (tagged 2026-11-12) and `v0.5.9` (2026-11-24).
- **Also:** forward-only discipline — the entry below stands verbatim; this is the dated correction, not a rewrite. Docs-only diff: no code, fixture, gate pin or lock file touched here.

### Changed — the vendored route-manifest era on disk finally carries its changelog record: contracts@6335d81 / md5 c2111cd3, 418 tuples (S-api-034 [console-api-038]) — 2026-12-23

Nothing changes for anyone running the client — this is a record-only entry: the fixture pin it describes shipped on 2026-11-11 and its gate is green; the CHANGELOG simply lacked the dated entry the repo's own forward-only discipline requires when the vendored contracts manifest rotates.

- **Why:** the fold commit `f7a7e1f` (2026-11-11, the 5-client BANK lag cure at owner order) rotated the manifest and its gate pins but landed no CHANGELOG entry — a record gap only; the reviewer verified the pins are correct and consistent with the fixture and tests.
- **What:** the era this entry records: `tests/fixtures/server-route-manifest.json` is the byte-for-byte copy of `@phlix/contracts` `dist/server-route-manifest.json` at untagged master `6335d81`, regenerated at phlix-server `413765b6` — 418 tuples (415 → 418: `+POST /api/v1/auth/logout`, `+GET`/`+DELETE /api/v1/auth/sessions`, none issued from this tree). `ServerRouteManifestGateTest` pins it by integrity md5 `c2111cd37f2d1f3148c7ff741e214570` plus the server sha, the pins having been rotated from the measured red at fold time (the md5 integrity assert convicted first; 12 tests / 285 assertions green after). The sibling trio (error-codes `5d1783a7`, mcp-scopes `8c92c070`) stayed frozen.
- **Also:** docs-only diff — no code, fixture, gate pin or lock file is touched here; the history below is untouched, this entry is a top-append.

### Changed — every byte count in the console now follows the same ladder: negatives keep their sign, thousands separators are gone, and 1,048,575 bytes reads "1.0 MiB" (S-admin-20 [PLATE row 11]) — 2026-12-11

The console's private byte-formatting copies (four admin screens plus the local `Bytes::human` ladder) collapsed onto one source: sugar-core's `Format::iecBytes`, the estate's published iec ladder law.

- **Why:** the plan step found five hand-rolled byte ladders drifting apart — `Ui\Bytes` clamped negatives to `0 B`, `AdminFilesystemScreen` stopped at TiB and printed thousands commas, and the message layer promoted 1,048,575 to `1,024.0 KiB` instead of `1.0 MiB`. The old premise that the vendor `sugar-core` "lacks iecBytes" was a stale-vendor-mirror artifact: the helper is real at `src/Util/Format.php:90` on the split repo's master since 2026-11-17.
- **What:** the lock rolls `sugarcraft/sugar-core` `49d118ef → 743716bf`, and the roll-forward forced two sibling refreshes because dev-master packages are mutually pinned by their era: `sugar-ansi-parser` (the new core's Renderer constructs `AnsiTokenizer`) and `sugar-colorprofile` (CP-22 makes the colorprofile the fleet colour SSOT behind a `class_exists` guard, and the CP-10 ladder floor lives there). `Bytes::human()` now delegates to `Format::iecBytes`; the four private copies are deleted. The suite rotations are measured-from-red: `DownloadCompleteMsgSizeTest` pins the new law (`-7` prints `-7 B`; the straddle promotes; `2^60` prints `1024.0 PiB`), the ratchet's `humanBytes:c7e662758ab8` x3 family re-pins from the measured walker red as its consolidation law commands, and new `tests/Ui/BytesTest.php` (identity against the vendor, byte-for-byte) plus `tests/Screen/AdminByteFormatterParityTest.php` (cross-screen rendering parity + extinction arms) replace the retired per-screen pins.
- **Also:** colour behaviour on uninformative terminals moved WITH the vendor ladder (disclosed, deliberate): CP-10 floors unset/empty/unknown/unfamiliar TERM names to the colorless rung (`fallback:default`), retiring both the pre-043 console suppression AND the S-shell-09 "ANSI fallback keeps colour" degrade; `Theme::colorSuppressed()` lost its `TERM=unknown` add-on (subsumed by the chain), the machine reason is the chain's own source, and the run-gate law is untouched (only named `dumb`/`unknown` refuse `phlix run`). Consumer-era pins in `ThemeColorSuppressionTest` rotated to the shipped vendor law; `PosterGraphicsStreamTest` takes CP-49's `NearestColor::forMetric()` factory door (the constructor is private upstream). One register finding: `AdminFilesystemScreen`'s byte path is wire-dead since S405 (`AdminClient::browseFilesystem()` hardcodes `type=>'dir'`, size 0 — the server's FsBrowseController sends directories-only rows), so its formatting leg is now covered by static extinction only; the fifth plan-era copy (`DownloadProgressMsg::formatBytes`) had already consolidated away — that file is now a pure counter. The three pre-existing `league/commonmark` advisories in `composer audit` are untouched by this diff.

### Changed — API envelope classification is now the shared kernel's single verdict (S-api-18 [PLATE row 11]) — 2026-12-11

Nothing changes for anyone running the client — the console's response triage computes exactly what it computed before, by calling the estate kernel instead of a local copy.

- **Why:** the plan premise ("console has no phlix-shared pin") was false at the tree: `composer.json` already pinned `detain/phlix-shared ^0.59.0` and `ApiClient::decode()` carried a byte-shape twin of the shared `Envelope::classify` kernel. The plate ruling funded the delegation.
- **What:** the constraint moves to `^0.60.0` — the lock delta is exactly the content-hash plus the shared node (`v0.59.0 → v0.60.0`, ref `c61cdd1d`), nothing else; `decode()` now triages through `Envelope::classify()` with the switch arms preserved, consumer arms (sanitisation, Lang fallbacks, 401 `AuthError`, the 429 `retry_after_seconds` hint) staying console-side per the kernel's own docblock law. Zero new wire codes, zero envelope drift.
- **Also:** red-first discipline — the new `tests/Api/ApiClientEnvelopeClassificationGoldenTest.php` (9 legs over the private `decode()` via reflection) was measured GREEN at the parent before the delegation, and stayed byte-identical after it; mutation proof: swapping the kernel's `['message','error']` precedence reddened exactly the one golden leg it should.

### Fixed — a theme the console cannot paint now says so: the plugin-theme fallback is disclosed at boot and on save (S-shell-10) — 2026-12-10

When the saved theme is a server plugin slug — or any name the console's built-in list cannot render — the client now shows a one-line warning toast naming it; previously the fallback happened silently and the disclosure sentence was computed and thrown away.

- **Why:** `Theme::fallbackDisclosure()` / `Theme::lastFallbackId()` have recorded the fallback since the fallback law landed, but no surface consumed them — `App::saveSettings`'s docblock openly confessed that "no surface shows it". The `theme.plugin_only` sentence already ships in all seven locale catalogs (de, en, es, fr, it, ja, pt-br), so no catalog rotation was needed; the render verdict itself is unchanged (the fallback to Nocturne stays law).
- **What:** `App::boot()` reads the disclosure right where it resolves the persisted theme and dispatches it as a warning toast on both arms — the wizard arm joins it into the single load-warning toast, the restore arm sends it alongside the boot commands. `App::saveSettings()` batches it with the server-sync PUT (and joins it into the save-failure toast); the new private `App::appendedToast()` helper merges same-frame sentences one per line, because two warnings dispatched in one frame would clobber each other's slot [review console__shell #047] (the toast host breaks paragraphs on newlines). The confessing docblock became truth prose.
- **Also:** five pinning legs in `tests/AppTest.php` — wizard disclosure, disclosure alongside restore, the single-toast join, built-in-id silence, and the unknown-slug save gaining exactly one naming toast — measured red-first against the unwired tree (4 exact convictions). The `saveSettings` failure-arm join shares the helper the wizard join pins (no cheap App-level seam forces `Config::save()` failure).

### Changed — the recommendations screen spells its messages by short names like every other screen (S-msg-07) — 2026-12-10

Nothing changes for anyone running the client — the recommendations screen's inline fully-qualified class names collapsed to the file's own imports.

- **What:** the dismiss-failure callback return type `: \Phlix\Console\Msg\RecommendationDismissFailedMsg` (the convicted leg) and the load-failure construction `new \Phlix\Console\Msg\RecommendationsFailedMsg(...)` in the same file now use the imported short names. Zero behavior.
- **Also:** the estate's remaining inline-FQCN leg lives in `PlayerScreen.php` and belongs to a different plan step — deliberately untouched here.

### Fixed — the dev-inclusive `composer install` works again: humbug/box retires from the graph, and the PHAR build gets Box without it (CI-sweep-1208; phlix-console-once-054 / phlix-console-once-050 reconciliation) — 2026-12-08

Every CI leg on master was red for one root cause: `composer.json` claimed the `symfony/polyfill-php80` virtuals (the root dedupe) while `humbug/box` 4.7.1 in `require-dev` replaced the same virtuals, so any `composer install` that included dev died with "Only one of these can be installed" — and no gate ever ran.

- **Why:** no box version escapes (all 4.7.x replace the php80/81/82 polyfills; clean-room reproduction measured at the F-console fold commit `9ecb1921`). Dropping the root claim instead re-classified box's whole closure dev→prod (measured prod 103 / dev 26 — breaking the phlix-console-once-050 vendor purity), and a real polyfill require would still double-claim against box.
- **What:** `humbug/box` leaves `require-dev`; `composer update humbug/box --no-install` yields a pure-removal lock — exactly 51 packages leave, 0 version churn, 0 additions, the production half byte-identical at 50 packages. The box binary is now PATH-or-pinned-digest-download in `scripts/build-phar.sh`, plus setup-php `tools:` in build.yml (which never installed the vendor box anyway).
- **Also:** the audit corpus floor rotates 100 → 70 with this commit — the 78-package lock (50+28) is the new measured baseline, dev floor 24 untouched — and the old floor docblock's mislabelled "101 require + 28 require-dev" split is corrected in place (truth: 50 + 79). Guard pins rotated in the same commit: `BuildPharScriptGuardTest`, `ComposerHygieneTest`, `SecurityAuditCheckTest` (30/133 green) and the build section of `docs/clients/console.md`.

### Changed — the PSR-12 backlog in `src/` and `tests/` clears: layout and test-name moves only, no string or logic touched (CI-sweep-1208) — 2026-12-08

The code-standards gates never complained during the red era because the broken `composer install` killed the run before the CI phpcs legs executed (the red era cured in the commit above) — silently accumulating 52 errors under `phpcs.xml` on `src/` and 116 under `phpcs-tests.xml` on `tests/`.

- **What:** `phpcbf` applied with `--sniffs` scoped to exactly the offending sniffs (FunctionCallSignature, ControlStructureSpacing, ScopeClosingBrace, ControlSignature, ClassDeclaration, MultiLineFunctionDeclaration, OperatorSpacing, FileHeader, AnonClassDeclaration, ScopeIndent, SuperfluousWhitespace) — pure whitespace/line-break moves, diff-audited; plus 41 mechanical `test_a_b` → `testAB` camelCase renames across six screen test files (PSR-1 names cannot be autofixed; a grep census proves zero string references to any old name — no DataProvider attributes, no docs, no cross-file pins).
- **Also:** the CI-faithful commands now exit clean: `phpcs --standard=phpcs.xml src/` RC=0 and `phpcs --standard=phpcs-tests.xml tests/` RC=0 (warnings: unchanged policy, LineLength exit-exempt per each ruleset's description). `php -l` green on every touched file; the six renamed classes run 41/43 green — the 2 remainders are pre-existing copy-mismatch reds already on the battery cure list, unaffected by the renames.

### Fixed — the `src/` type unsafety the composer-masking era left unchecked closes: 31 real phpstan errors, zero new suppressions (CI-sweep-1208) — 2026-12-08

`phpstan.neon` never once executed on CI because the install was broken repo-wide; when the gate finally ran it found 31 real errors. All are fixed honestly — zero new `@phpstan-ignore` comments.

- **What:** a `sanitizedMap` wire-boundary wrapper in `Coerce` with HubClient/CastClient/dashboard/revocation typing; `Config::$pendingRevocations` takes the list shape that cures all four `App.php` call sites; dead null-coalesces dropped where producers guarantee the keys (`SyncPlayService` roomId, `DetailScreen` playlist/choice rows); `Theme::setServerCatalog` loosened to the mixed-row shape its own tests plant (`Coerce::str` per house doctrine); a `navigateUp` null-path guard; the webhook events `list<string>` annotation; and six provably dead private `idle()` methods removed (call-site grep clean; live users keep theirs).
- **Also:** the `tests/` corpus clears under `phpstan-tests.neon` — `RetryAfterTest`'s `canned()` transport moves its queue into a constructor-populated private array (object-shape properties are read-only in phpstan), `AdminUsersScreenTest` gains the house `assertInstanceOf` narrowing before `->message`, and `PhotoViewerScreenTest`'s stranded `@template` docblock re-anchors to its true `firstOf` method.
- **And:** `ScreenConcernSingleSourceTest` re-pins from measured red via a byte-faithful walker clone (idle family 6 → 2, the ledger paragraph records the rotation); the rider re-pin covers the two remaining dead-idle removals correctly (`idle:ad3349890c3a` drops with its second carrier, `idle:bb3eb9d21a13` narrows 6 → 2) — the path left out of the original staging set is corrected forward, never amended. Guard green: 3 tests, 204 assertions.

### Fixed — locale copy that violated the catalog vocabulary pins rotates: the Japanese sign-in term and three German register leaks (CON-S20 one-signin-term law [CI-sweep-1208]) — 2026-12-08

Two shipped locales carried copy the catalog vocabulary law forbids: the users-table "Last login" column spoke the banned Japanese login family, and three scaffold-era German strings used formal Sie where the catalog register is informal Du.

- **What:** `ja` `admin.users.col_last_login` becomes 最終サインイン; `de` `syncplay.you`, `device_sessions.empty_notice` and `boot.connecting_body` rotate to the Du register.
- **Also:** the placeholder/parity check stays green — 1220 keys, 6 catalogs in sync.

### Fixed — the shipped guards learn their documented scopes: the i18n file list catches up and the error-log doctrine enforces at the scanner (CI-sweep-1208) — 2026-12-08

- **What:** `scripts/check-i18n-hardcoded.php`'s derived non-admin screen census had drifted — `DeviceSessionsScreen` and `TracksActionBusy` were never in the guard file list (the composer-masking era never ran the leg). Both added; DeviceSessionsScreen's seven scaffold strings carry `[screens-032]`-shaped per-file exemptions exactly like the FederationShares/InviteLinks precedents. Guard green: 120 files, 247 disclosed ratchet keeps.
- **Also:** `ExceptionProseDisplayGuardTest`'s scanner now skips lines that literally hand the raw message to `error_log()` — the header doctrine always excluded error-log sinks from the render-surface law, but the scanner only excluded sinks outside `src/Screen`. The convicted site (ParentalControlsScreen's delete-after-create) sends diagnostics to the log sink while the user path returns the catalog sentence; behavior unchanged, scope now enforced line-side.

### Fixed — the contracts gate learns the three shipped SyncPlay error-key families: registry, dotted, and client-generated (phlix-console-playback-017 [S-playback-41 reversal] [CI-sweep-1208]) — 2026-12-08

- **What:** `reconnect_exhausted` is a CLIENT-GENERATED terminal code (`SyncPlayService::attemptReconnect`; the contracts registry deliberately never gained it) — yet the old two-family classifier convicted it as a non-registry SCREAMING carrier. `ContractsErrorCodesGateTest` gains the `CLIENT_GENERATED` bucket, a regex-true carrier test, and a partition test pinning the unclassified set exactly — a lowercase key that is neither dotted nor declared can no longer slip through.
- **Also:** the planted-unknown-code leg asserted passthrough of server debug prose; that law was reversed by S-playback-41/phlix-console-playback-012 (generic localized line, code + prose to `error_log`) — the test contradicted its own law 4. It re-aims at the generic line with the error_log sink captured via `tempnam`: the unknown code never renders and never invents a dotted contract key.

### Changed — the copy pins, census claims and clock assumptions the unrun era never validated rotate to measured truth (CI-sweep-1208) — 2026-12-08

One era of gates that never executed left a family of tests and docs asserting drift instead of truth. Every rotation below re-anchors a documentation/behavior equality claim to the shipped tree.

- **What (docs census):** the palette and Device Sessions appear in the README intro and `AppTest` (4507ac3); the Config manual gains `pending_revocations` — the retry queue `Config::save` persists (phlix-console-shell-038); the guide file count 94 → 96 (the S-admin-17 splits); `PHLIX_TLS_CA_BUNDLE` is named in the env guide and added to the two-way `ScreenGuideDocsTest` census (f66d58d's BrowserTransport TLS pin); the ci-baseline coordinate composer.json:47 → 46 shifts with the box-line retirement (this lane); the `bin/phlix` doctor literal carries the `[token.load.invalid_json]` machine code shipped since bf5e16f [S-shell-04]; and the `--selftest` HOME exact-set gains the `.config.json.lock` flock sidecar named by AtomicJsonPublisher's own rule — teeth preserved, the `assertFileDoesNotExist` guards still convict real config writes.
- **What (pin teeth):** `PlaylistDetailScreenAddTest` was the liar — it expected "Could not load titles to add." where the catalog line (`playlist.add_load_failed`) says "…the titles…"; `LibraryScreenTest`'s `'asc'` contains-check becomes the order-condition regex (`asc|a to z|a–z`), still convicting copy that names only "name"; `NumericCopyGuardTest` gains the three catalog-carried template rows the screens-031-era donors moved into Lang (`admin.backup.err_positive_int`, `admin.plugin_detail.err_int`, `admin.backup.schedule_intro`) — byte-equal to the en values, proven consumed via `Lang::t`; `PlayerScreenTest`'s inbound-seek pin widens from `assertSame(30.0)` to the established [30.0, 30.1) sub-frame drift band its play/pause siblings already use — the wall-clock race predates this lane (it was NOT in the battery-1 roster; disclosed).
- **What (timing):** the advisory-trust probe in `SpecConformanceTest` froze its aligned millisecond at data-collection time; inside a full battery the collection→dispatch gap passes TimeSync's 1000 ms rtt admission ceiling, so the estimator correctly denied the stale advisory and the attested leg went red only in the big run (reproduced with two different seeds). The NOW/ALIGNED sentinels now resolve against the clock the dispatch itself reads, keeping rtt ≈ 0 like any live frame; the off-band numeric legs (shape gates) never ride the clock and keep their literal teeth.

### Changed — the test suite runs deprecation-free on PHP 8.5: all 99 `setAccessible(true)` boilerplate sites drop (CI-sweep-1208) — 2026-12-08

PHP 8.5 deprecates `ReflectionMethod::setAccessible()`, and the four SyncPlayErrorWireTest legs that capture diagnostics into an array — their spec being "a short sync frame must never surface warnings" — were convicted by the harness's own reflection boilerplate, not by wire bytes. The CI 8.5 test leg's first-ever execution (the era of masking) surfaced exactly that.

- **What:** `composer.json` requires `php ^8.3`, where private reflection access works without the call (no-op since 8.1), so all 99 single-statement sites across 28 test files were removed rather than papered over. PHP 8.5 now runs deprecation-free from first-party code; behavior on 8.3/8.4 is identical (verified by the affected classes green locally).

### Added — a ComposerHygiene pin holds the SyncPlay SSOT `detain/phlix-shared` to the production require set and lock closure (S-playback-14 [phlix-console-playback-011] [CI-sweep-1208]) — 2026-12-08

- **What:** `tests/Unit/ComposerHygieneTest.php` gains the pin that the vendored SyncPlay SSOT (`detain/phlix-shared`) stays in the production require set and its closure stays in the lock — the hygiene law the S-playback-14 dialect adoption owed.
- **Also:** this entry rides the CI-sweep-1208 merge `67b55a0`, which welded the preserved-and-committed local WIP (8317157) onto the 12-commit origin-side sweep era above (all dated 2026-12-08); the merge itself carries no content beyond the two sides it joined.

### Added

- New tests/Screen/AdminPluginUpdateScreenTest.php pins: coexistence view
  (error above trakt list + retry line), refetch-clears-error, r-refetch
  (three-way load), failed-load shows error without skeleton, busy gates u/a
  across the refetch window, Working note, skeleton glyphs on both screens'
  loading bodies, hint advertises refresh.

- Added `DeferredMutationGuardTest`, a src/Screen tripwire that fails loud on any `actionCmd()` call site whose argument is a started promise (`$this->admin->...`, a `deletePromise()`/`createPromise()` helper call, or a bare `$promise` variable) and on any deferred screen re-declaring a promise-typed `actionCmd`; the known remaining debt in CastScreen and ParentalControlsScreen is pinned by exact count so it is retired deliberately, never silently (phlix-console-admin-012)

- Added follow mode to the log viewer: `f` arms a repeating 2-second refresh of the active selection that pins the viewport to the tail end and survives transient poll failures (epoch-guarded chain, no viewport flicker while following); the first `Esc` while following stops following instead of leaving the screen (phlix-console-admin-051)

- Added a position readout to the viewer ("lines 1-20 / 60", with a "following" marker while live), rendered through new `adminlogs.lines_position` / `adminlogs.following` keys shipped in all seven locale catalogs (phlix-console-admin-051)

- New `AdminWebhooksScreenTest` pins the full boundary story: verbatim `{success,data:{subscriptions,total}}` envelope decoding, a write-only secret that can never be painted, raw CSI/OSC bytes in server values neutralised before the frame is composed (webhooks drift arm), `is_active` Yes/No/fail-closed rendering, three-event slicing with the honest ` …` tail, empty/error/auth states, and the `r` re-fetch.

- AudiobooksScreen now pages its library lazily: opening a library issues ONE
  page request (the visible window plus overscan via `AudiobooksStore::ensureRange()`)
  instead of draining the 100-capped `/audiobooks` endpoint through up to 50
  serial pages, and pressing Down pinned at the bottom of the loaded window
  fetches the next one. A window that arrives short of its requested end marks
  the list exhausted (the endpoint carries no total; the screen bounds the
  cursor by loaded items and accepts an optional known item count).

- `AudiobooksRangeLoadedMsg` — a resolved audiobook window keyed by absolute
  index, carrying the fetch generation and requested end.

- Added the **Device Sessions** screen: `GET /api/v1/auth/sessions` lists the devices holding an active sign-in session on the account (name, type, server-marked `current` session shown as "(this device)", last-used/signed-in stamps); `r` arms a typed-`revoke` confirm gate and the confirmation `DELETE`s `/api/v1/auth/sessions/{id}` then re-reads — honest error surface (the server's 404 "Session not found" sentence rides the failure line, the curated network sentence covers transport failures).

- New `ApiClient::authSessions()` (boundary-parses the wire rows to a fixed display shape, id-less rows dropped) and `ApiClient::revokeAuthSession()` (path-segment `rawurlencode`). Both rails are tuple-exact against the vendored server-route manifest (anchor/sweep/comparison pins rotated).

- Watch history screen: `d` removes the selected entry and `D` clears the whole
  list (type the word `clear` to confirm; `Esc` cancels) — wired to the server's
  per-active-profile `DELETE /api/v1/users/me/history/{mediaItemId}` and
  `DELETE /api/v1/users/me/history`.

- Favorites screen: `f`/`F` unfavorites the selected item from the list
  (`DELETE /api/v1/media/{id}/favorite`); the favorites cache is invalidated so
  the next visit re-reads.

- Both bindings registered in the `?` key overlay (`src/Ui/KeyReference.php`
  favorites + watch_history sections) and `docs/clients/console.md`; screen
  hints are localized — 14 new strings across all 7 locale catalogs.

- `SearchScreen` composes the shared `FilterBar` (search/sort/order/genre) plus two
  screen-level chips (TYPE, MATCH) cycled with Tab; the browse request carries
  sort/order/genres/types/match [phlix-console-once-029].

- `MediaQuery` gains a `types` field (serializes into `types[]`, survives the withers,
  rides the cache key) and the long-dead `MediaQuery::$match` gains its first UI
  producer via the MATCH chip [phlix-console-once-059].

- `ApiClient::mediaSearch()` calls `GET /api/v1/media/search` (q + limit only — the
  server's fulltext relevance endpoint); the search screen's first page rides it when
  no facet is set, while any facet (or a deeper page) switches to `GET /api/v1/media`
  with the full `MediaQuery` — the endpoints' vocabularies are respected, not mixed.

- Eight catalog keys for the chip labels across all 7 locales
  (`filter.type_*`, `filter.match_*`).

- Added the `books.read_hint` action label to all seven locale catalogs (en, de, es, fr, it, ja, pt-br)

- Added `detail.rating_save_unconfirmed` across all seven locale catalogs (en, de, es, fr, it, ja, pt-br).

- Added tests/Unit/Api/SyncPlay/SyncPlayHostGateRefusalTest.php (9 tests): red-first pins for the
  typed refusals (wire stays quiet), the SENT frame carrying the adopted member_id, and
  elected_id sanitize symmetry; zero new catalog keys (reuses syncplay.not_host / syncplay.not_in_group
  in all 7 locales, literal keys at Lang::t call sites).

- Added the join-side estimator reset: `createRoom`/`joinRoom` success arms now call `TimeSync::reset()` so a direct rejoin that never crossed a socket-generation boundary starts from an untrained clock instead of carrying the previous room's offset/drift into the new round (SPEC §10.1; phlix-console-playback-013)

- Added `syncplay_ws_scheme` config.json knob and `PHLIX_SYNCPLAY_WS_SCHEME` environment escape hatch forcing the SyncPlay WebSocket scheme (`ws`/`wss`) independently of the API base URL inference; malformed values fail loudly at construction/config load (the env var takes precedence per the documented PHLIX_* doctrine).

- Added the missing position readout to the cast transport screen: a plain clock line (`0:50 / 2:16`, resume seed before the first status poll, clamped at the item end, total omitted when the item carries no runtime) now renders under the now-playing header and follows the polled `positionMs` (phlix-console-playback-031)

- Added the `download.*` catalog family: `DownloadService`'s seventeen refusal/failure sentences are localized at their throw sites with English values byte-identical to the retired literals, and the numeric frames became named tokens (`{dir}`, `{file}`, `{declared}`/`{limit}`, `{seconds}`, `{received}`/`{total}`, `{message}`) (phlix-console-playback-075)

- New catalog key `detail.download_busy` added at the same position in all seven locale catalogs (en/de/es/fr/it/ja/pt-BR)

- Image-layer release on the six accumulating screens [S-screens-15]: the
  Photos, PhotoAlbum, Books, Detail, BookDetail and PhotoViewer screens now
  release the shared overlay-layer placements they no longer display. The grid
  screens collect their landed covers' window digests and call
  `PosterLoader::releaseAllExcept()` on every window change (mirroring the
  Library/Search/Browse donor law); the single-image screens
  (PhotoViewer, BookDetail hero) and Detail's leave path issue targeted
  `release()` calls so no placement survives the screen that loaded it.
  Previously these screens accumulated placements for the whole app lifetime,
  and once the 6398-slot layer ceiling was exhausted every poster on every
  screen — Library included — rendered blank.

- `DetailPosterLoadedMsg` carries the hero's window digest (third field,
  optional), matching the 4-field grid-poster messages from S-screens-14.

- New reusable seams on `Phlix\Console\Ui\DisplayCells`: `graphemes()` and
  `backspace()` — the shared editing helper FilterBar/SyncPlayModal siblings
  adopt (shell group's own legs stay in their lane).

- New `tests/AppSessionTranslationTest.php` (10 tests): census guards (the
  single type-test in `src/Screen/`, the single `SessionExpiredMsg`
  construction in `src/`, zero `SESSION_EXPIRED_KEY` identifiers, the key
  literal spelled once in the screen layer), wiring guards (every caller of
  the choke point composes the trait), and behavioral pins through a
  trait-probe class (AuthError escalates to a translated `SessionExpiredMsg`;
  every other failure keeps the screen's own fallback message by identity).
  `SessionExpiredCopyTest`'s inline-`Lang::t` guard keeps its teeth on the
  trait's construction site.

- Added screen-level behavior tests for FavoritesScreen movement/Enter (arrows + vim keys clamp at both ends, Enter carries the current cursor, empty-list Enter inert, back keys) and RegisterScreen submit/freeze/abort arms (submit emits SubmitRegisterMsg with the typed values and arms the in-flight freeze, frozen input cannot double-submit or abort, Esc routes to OpenLoginMsg, resize passes the frozen form through untouched) [S-screens-36].

- Added screen-level behavior tests for the Music → Artists → Albums navigation leg: `MusicArtistsScreenTest` and `ArtistAlbumsScreenTest` now drive both table screens through their full command surfaces — the viewport-clipped initial window fetch, selection movement with top/bottom clamps, no-refetch inside the requested window, refetch on scroll past it (including a store page-boundary crossing that proves the second request goes out with `offset=100` and splices at absolute indices), the [screens-061] merged loaded-window bounds (union across arrivals, first-arrival bounds from the page not the sentinel), superseded-generation drops, selection clamping on a smaller reload, the Enter/Esc/q arms, the empty states, and both error arms (transport failure to the "Could not load more…" line, 401 to `SessionExpiredMsg`) — closing the zero-coverage finding (phlix-console-screens-010).

- Added message-consumption coverage for the previously untested ParentalStreamLimitsLoadedMsg and ParentalActionDoneMsg arms (limits render, success/Done toast + section refetch), plus regression tests pinning the edit call order, the failed-edit-keeps-schedule guarantee, the delete-failure disclosure, unknown-day reporting, time-range rejection, and the character-count name limit (phlix-console-screens-046)

- Added `src/Screen/LoadState.php`, a single canonical load-state concern owning the `$loading`/`$error` pair and the `withError()`/`isLoading()`/`error()` trio: the six public list screens (Collections, Playlists, Favorites, PlaylistDetail, WatchHistory, Recommendations) dropped their six byte-identical copies of that state machine for the trait, and the trait codifies the error-precedence law — a screen showing a load error is never also reported loading, so the spinner shimmer can no longer overdraw a failure. `isLoading()` refines to `loading && error === null`; with the error set the whole family now agrees (phlix-console-screens-039)

- New `tests/TerminalRestoreTest.php` proves the terminal contract end-to-end under a real PTY (`script -qec`): a SIGTERM'd app boots to raw+cursor-hidden and exits with cooked mode, echo and cursor-show restored (hide byte strictly precedes the final show byte), a default-killed (unarmed) session demonstrably strands raw — the harness's teeth — and an in-process leg pins that a throwing teardown still kills the loop, continues the walk (sibling screen released exactly once) and lands the collected failure in the error log (console-shell-045).

- Server-add success toast: the saved-roster answer now echoes the stored
  (normalized) URL through a new `servers.added` catalog key ("Server added:
  {url}", 7 locales), mirroring the `servers.removed` precedent. Echo-only;
  the reachability-probe leg is deferred — the add path never re-points the
  API client at the new origin, so no async seam exists without racing the
  active-server switch. [S-shell-22 / phlix-console-shell-049]

- Registration failures now route on the structured wire code instead of
  English prose sniffing: the approval-mode 202 {status:'pending'} envelope
  renders the localized pending sentence (previously it fell to the generic
  ExceptionSentences arm and leaked server copy), 403 {code:'auth.account_pending'}
  maps to pending, and 403 {code:'auth.signups_disabled'|'auth.account_disabled'}
  to the disabled sentence — codes per the contracts registry (auth.signups_disabled,
  auth.account_pending, auth.account_disabled). The legacy 403 'approval'
  prose-sniff is kept as the codeless-envelope fallback. [S-shell-22 / phlix-console-shell-050]

- New `docs/dev/upstream-lifts.md`: the four widget-lift proposals — Scrubber, Skeleton, Motion and ListWindow into the shared SugarCraft widget layer — kept as thin-console-adapter proposals with an explicit "no behavior rewrite during the lift" law (the lift itself is cross-repo vendor work), plus the shell-027 routing-adoption follow-up record (review console-shell-028).

### Changed


- Rewrote the restart success and pre-action copy in operator-outcome terms ("The restart was accepted; the service is briefly unavailable as it reloads; this console stays connected.") instead of implementation narration ("workers cycling", "the master itself never stopped", "re-forks the workers") (phlix-console-admin-055)

- Brought the admin client's envelope documentation current: removed the doubled metricsHistory docblock and the stray duplicates() duplicate, and rewrote the stale `$body['data']` prose on backups/backupSchedule/updateBackupSchedule/serverSettings plus the metrics/webhooks/auth-provider/watch-history rail headers to the real post-strip contract [S-admin-02] (admin-038 Low)

- **Admin auth providers screen: 'Configured' column was a permanent lie.** The server's provider rows carry `{name, enabled, supports_authentication, live}` and no `configured` key, so the column rendered `No` for every provider forever. The table now shows a `Live` column that reads `live`, falling back to the legacy `supports_authentication` key so pre-`live` server rows still render honestly; the API client docblock and return shape are corrected to the raw, unvalidated passthrough they always were, with the bare `{providers: [...]}` wire shape pinned in `AdminClientTest`.

- **Admin auth providers screen: guarded provider-row reads.** A provider row missing its `name` (or carrying a non-scalar one) no longer hard-casts in the table and toggle paths — both now go through `Coerce::str`, and a row whose name resolves to the empty string cannot issue an enable/disable command it could never address. Covered by the new `AdminAuthProvidersScreenTest` (live-cell rendering incl. the legacy fallback, name-missing row render + toggle no-op, enable/disable URL pins, loading/error/session-expiry/refresh/nav paths).

- **Duplicate-merge confirm gate is now sound.** The typed-confirmation prompt previously capped its buffer at the primary item's display width and compared the buffer against that name — an empty or absent name yielded a prompt reading `Type '' to confirm` that the first printable keypress self-confirmed, firing the destructive merge on a reflex keystroke. The gate now demands the fixed word `merge` (capped at its five display cells), the prompt states the deletion ("The duplicates will be deleted."), and an empty typed buffer can never confirm. Arming is refused outright for a degenerate group (empty primary id or no duplicates), so a server row with a missing name can no longer produce a self-confirming gate (phlix-console-admin-004 High, -050 Low).

- **Backspace edits the armed confirm buffer.** One mistype used to freeze the buffer at the cap with Esc-cancel as the only recovery; modifier-free Backspace now deletes the last codepoint (encoding pinned, UTF-8), matching the shell group's text-box law. A wrong word still never reaches the merge rail (phlix-console-admin-050).

- **The merge action no longer fabricates a Library value object** just to satisfy `DuplicatePendingAction::$library`; the pending action carries only the primary id, primary name and duplicate ids it actually uses (phlix-console-admin-046).

- **A successful merge refetches the groups.** The completion path used to only toast, leaving deleted item ids on screen and the just-merged group re-armable against a gone primary; the success message now maps to a new `AdminMergeDoneMsg` and the screen batches the moved/deleted toast with a fresh `GET .../duplicates`, so the stale group disappears (verified through a real Program: the last request after a confirmed merge is the refetch) (phlix-console-admin-047).

- **The group sub-view lists duplicates as plain rows.** It rendered through `Table` with `selected=-1`, which the table clamps to row zero — a false reverse-video highlight on a row that cannot be selected. The sub-view is nothing-selectable by design, so the duplicate names now render as plain indented rows; no phantom cursor (phlix-console-admin-049).

- Backup restore now demands a typed-word confirmation instead of a bare y/n: `BackupPendingAction` gains a `RESTORE_WORD`/`typed` buffer (isolated like `LibraryPendingAction`'s delete-all idiom, capped at seven codepoints so CJK input counts runes not bytes), and the armed prompt reads `Restore '...' ? This OVERWRITES current data. Type 'restore' to confirm:` — a reflex `y`, a wrong word, or a modifier chord can no longer execute the overwrite; `Esc` still cancels (review console__admin #009).

- `AdminBackupScreen::handleConfirmKey` routes non-modifier character keys into the restore buffer before the y/n branch (delete and upload-to-S3 keeps its simple confirm), firing only once the buffer equals `restore`; tests cover the typed-word success path, bare-`y` refusal, wrong-word refusal, chord isolation, codepoint capping, and the failure toast through the new flow.

- AdminPluginUpdateScreen: a failed apply/load now renders its error ABOVE the
  loaded list instead of hiding the list forever, carries the sibling
  "Press r to retry" affordance, and a successful refetch (withUpdates) clears
  the stale error. New `r  refresh` binding refetches from any non-modal state
  (reloading(): busy=true, error=null).

- AdminPluginUpdateScreen: real busy state (working()/idle() pair). u/a/c are
  ignored while a fetch or action is in flight, so a re-arm plus a second Enter
  cannot re-dispatch applyPluginUpdates and no auto-update/channel PUT can fire
  mid-apply; the apply stays busy across the post-action refetch, and a
  "Working…" note renders while in flight. The previously dead `idle()`
  (returned $this) is now a real clone-mutate.

- AdminPluginUpdateScreen + AdminSettingsScreen: the static "Loading…" lines
  became the standard shimmering skeleton (Skeleton::bars, Loadable +
  Shimmering) matching the sibling admin screens; the settings screen's
  "Loading settings" phrase is preserved.

- src/Screen/PluginUpdatePendingAction.php deleted: dead VO (never constructed
  by any screen) whose docblock misdescribed a status-line role and whose
  prompt sentence never rendered. Its only reference, the S-screens-19-era
  typed-confirm budget hunk in tests/Screen/PendingActionTest.php, is removed
  with it; the screen's own live inline confirm (codepoint cap,
  ModifierTypingGuardTest-pinned bail) is untouched.

- No new Lang::t keys; resources/lang untouched; LocaleCatalogsTest +
  scripts/check-i18n-catalogs.php green. Targeted gate: AdminPluginUpdate |
  AdminSettings | PendingAction | LocaleCatalogs = 145 tests / 10145
  assertions OK; phpcs 0 errors (remaining LineLength warnings are legacy
  lines untouched by this step).

- AdminAuthProvidersScreen toggle hardening: the enable/disable request is now deferred into the command closure (no HTTP starts during key handling), a successful toggle re-issues the list GET so the provider rows update in place instead of blanking the table on an empty payload, `e` is busy-gated (double-press sends one request), and disabling arms an inline (y/n) confirm first — a wrong disable is lockout-adjacent.

- test: each of the ten `Admin*ScreenTest` files gains `testRefreshDuringInFlightActionKeepsActionBusy` (FakeTransport two-request sequencing proving the Working note still renders, the second arm issues no request, and the screen accepts new work once the action settles); `ScreenConcernSingleSourceTest` duplicate-family baseline rotated to the measured state — Settings + PluginDetail `handleKey` converge byte-identically (`9693ec7d2de4` x2) and the pre-existing rails-split/ADMIN-31 drift present at pristine `dced27de` is adopted per the S-screens-17 stale-map precedent and disclosed in the class docblock.

- Filesystem browser: serialize navigation fetches with a busy flag, supersede stale browse responses by request path, keep loaded=false on fetch failure (honest error branch), and clone-then-mutate navigateUp [phlix-console-admin-015]

- Admin tables: Duplicates, Auth Providers, Watch History and Webhooks now subtract the body's blank lead line, the table header/rule (and the auth-providers status note) from their data window, matching the sibling admin screens, so the selection cursor can never scroll below the frame (phlix-console-admin-016).

- Admin list screens: the main list hint/header lines of the windowed admin tables carry the `· i/N` position tail already used by Users and Watch History — Settings, Backup, Plugins, Catalog, Plugin Detail, Duplicates, Libraries, User Profiles, Live TV (per-section), Transcoding, Webhooks, Auth Providers, Menu, Filesystem and the Remote Access candidates table (phlix-console-admin-017).

- Tests: new tests/Screen/AdminTableViewportTest.php pins the 200-row windowed renders (selected row + status prompt visible inside a 100x24 frame) and the position tail; the concern single-source ratchet pins the new repo-canonical `viewportRows()` -3 cohort from the measured red (CastScreen + the three admin screens).

- Windowed the admin log viewer's file-list pane around the active selection with a position tail ("22-39/42"): long file lists are no longer clipped to the first screenful, and every entry is now reachable with the arrows (phlix-console-admin-018)

- Flattened tail entries to physical rows before paging: entries carrying embedded line breaks (stack traces) now count, scroll and window as the rows they render as, so PgUp/PgDn/Home/End offsets can no longer desync from the drawn viewport; continuations are hang-indented (phlix-console-admin-037)

- 2026-12-04 fix1 (r1 review, MAJOR cured): re-aimed the DTO belt pin at the belt itself — LogTailTest now convicts every scrub() byte-class one byte at a time via reflection (no wire payload can reach scrub() with a belt-class byte alive: Coerce sanitises first, so the fromArray-formerly-"belt" test only pinned the composite path). Proven red under the review's own mutation (\x00-\x08 narrowed to \x00-\x06 lets BEL through: "belt strips 0x07" FAILS), green after restore, src untouched. Honest note (r1 INFO, NO src change here): the belt is byte-level, so a UTF-8-encoded C1 (e.g. U+009B as \xC2\x9B) built via the public constructor still reaches the frame — widen-or-soften decision on the class-header prose is queued for S-admin-13b (screen file).

- 2026-12-05 S-admin-13b (r1 INFO decision row executed): widened both display belts — LogTail::scrub (entry belt) and AdminLogsScreen::scrubDisplay (frame belt) — over the C1 class: UTF-8-encoded C1 codepoints (\xC2\x80-\xC2\x9F, e.g. CSI \xc2\x9b, the cursor-move introducer a terminal in UTF-8 mode honors) and raw stray 0x80-0x9F bytes are now stripped, closing the public-constructor hole where an encoded pair could still reach a frame. The pattern is deliberately byte-level (no /u: /u refuses an invalid subject outright) and shelters every well-formed 2-, 3- or 4-byte sequence with (*SKIP)(*FAIL), so legitimate multibyte text — continuation bytes legally inside the 0x80-0x9F window included (€ = E2 82 AC, 𝄞 = F0 9D 84 9E) — passes byte-identical. Each belt is pinned at its own site (DTO: reflection convicts all 32 pairs, a raw byte, and a seven-glyph + mixed-script preservation matrix; screen: the viewport render carries the same convictions end-to-end), mutation-proven at both sites — narrowing the pair branch, deleting the shelter verbs, or dropping the raw class reddens exactly the DTO pin, and narrowing the screen belt's pair branch reddens exactly the viewport test — so the two belts cannot drift silently (phlix-console-admin-019)

- 2026-12-06 fix1 (r1 review, MAJOR cured): tightened both belt shelters from shape-loose to exact Unicode well-formedness (Table 3-7 second-byte restrictions: E0→A0-BF, ED→80-9F, F0→90-BF, F4→80-8F). The carrier sheltered b"\xe0\x82\x9b"/b"\xe0\x80\x9f"/b"\xf0\x80\x82\x9b" (overlong CSI/APC encodings) BYTE-IDENTICAL through both belts, so the raw cursor-move byte still reached the frame via the public LogTail constructor. Under the exact ranges, overlong, surrogate and out-of-range forms are never shelterable (they are never well-formed) and their 80-9F bytes fall to the raw class, leaving inert lead residue; the canonical-pair branch keeps first position in the ordered alternation and every well-formed boundary glyph (U+07FF, U+0800, U+D7FF, U+E000, U+FFFF, U+10000, U+10FFFF) still passes byte-identical. The two constants remain md5-identical (17382a76…). New convictions at both pin sites carry the r1 mutation-tooth law: reverting either shelter to its shape-loose form reddens exactly one test — that site's new pin alone (belt independence proven both directions). Prose pass folded r1 INFO-1 in: the "Every rendered byte" header claim and the raw-class "nothing renderable" comment are now true for the overlong class (phlix-console-admin-019)

- Erratum: commit d4b071664048d4e4ed2aa026a650fdbafdfa4cb4 carries a subject-only message — it lacks the §3d body and `Co-Authored-By: Claude Haiku 5.5 <noreply@anthropic.com>` trailer required by AGENT-RULES.md §3d; the commit is pushed to origin and immutable, so the deviation is recorded here per verbatim-history law rather than amended (future commits must carry the body and trailer).

- Admin rails coverage fill (S-admin-15, phlix-console-admin-021): +36 AdminClientTest cases exercising the previously untested mutating/unwrap rails end-to-end — library delete + prune/clear-metadata/clear-artwork enqueue legs, delete-all items (confirm flag on the query), webhook create/delete, auth-provider enable/disable control, LDAP connection test, Last.fm disconnect, hub pair/poll tuples with friendly-remap and session-expiry propagation, duplicate merge moved/deleted, and restartServer 401/403 legs; verb/URL/body pins alongside the route manifest. +19 AdminDestructiveGateTest cases pinning the one law across the four gate-shaped admin screens: the HTTP mutation fires only from the accepted gesture (y / completed typed word / Enter on the matching word) — arming, partial words, rejects, and Esc all dispatch zero requests, and every accept is exactly one rail call plus its authoritative re-read.

- Admin session-expiry arm coverage (S-admin-15b, phlix-console-admin-021 part 2/3): +13 AdminAuthErrorArmTest cases pinning the AuthError → SessionExpiredMsg rejection arm on the seven admin screens that carried the arm without conviction — metrics, watch-history, filesystem, transcoding (two-rail fan-out), plugin-update (three-rail fan-out), duplicates, and the server-restart gate. Load arms drive init() with a no-refresh token so a 401 rejects without a retry; the accepted-gate arms (merge word, restart word, plugin apply word) plus the ungated auto-update toggle run their real keystroke choreography; 500/403 contrast pins keep the friendly failure paths unmoved. No production change; FakeTransport extension not required.

- Pin the admin plugin-update channel picker's session-expiry arm: a 401 on the channel switch (the rail the earlier coverage split left without a SessionExpired conviction) now proves it routes to the re-authenticate message instead of a retry-the-action toast (tests only).

- Defense in depth on the admin surfaces [phlix-console-admin-022]: every App-level message handler that mounts an admin screen now re-checks the `is_admin` flag the palette gates those actions on — `openAdmin()`, `openAdminSection()`, `openStats()`, and the deep-link handlers `openPluginDetail()`, `openUserProfiles()`, `openParentalControls()` and `openPluginCatalog()`. A forced `OpenAdminMsg`/`OpenAdminSectionMsg`/`OpenStatsMsg`/`OpenAdminPluginDetailMsg`/`OpenAdminUserProfilesMsg`/`OpenAdminParentalControlsMsg`/`OpenAdminPluginCatalogMsg` from a member or logged-out session now mounts nothing and refuses with an honest warning toast (null-safe, so a missing session refuses instead of crashing); refusal pins cover all seven messages. Docblock truth followed: StatsScreen's stale "handler stays ungated" note now states the re-check, and `OpenAdminSectionMsg`'s note matches the shipped gate.

- 2026-12-04 [S-admin-18] `Ui/ConfirmGate` lands as the single confirm state machine and value object: `src/Ui/ConfirmGate.php` (immutable VO — mode, label, question, payload, word, typed buffer, budget + `handleKey()` dispatch) absorbs the hand-rolled y/n and typed-confirm dialects. `AdminBackupScreen` migrates as the reference adopter (delete/upload-s3 y/n, restore typed-auto-fire with the 7-codepoint budget, ctrl/alt chord guards, stray-key semantics byte-identical); `src/Screen/BackupPendingAction.php` retires. Prompt bytes held (`Type 'restore' to confirm: <echo>` + bold token grammar); zero new wire codes; language catalogs untouched.

- 2026-12-04 [S-admin-18] Part 1 of 3 (DD-split): remaining card-list screens (LiveTv, Plugins, PluginUpdate, RemoteAccess, ServerRestart, UserProfiles, Users, Duplicates + AuthProviders/ParentalControls/Libraries for the zero-`handleConfirmKey` census) and VOs (PendingAction, DuplicatePendingAction, LibraryPendingAction) continue in parts 18b/18c in card order. Whole-repo acceptance `grep -c 'function handleConfirmKey' src/Screen/*.php` -> 0 completes at program close, not at this commit.

- 2026-12-04 [S-admin-18] Verification: acceptance battery `vendor/bin/phpunit --no-coverage --filter 'ConfirmGate|AdminTypedConfirmInput|Admin(Backup|LiveTv|Plugins|PluginUpdate|RemoteAccess|ServerRestart|UserProfiles|Users|Duplicates)Screen|PendingAction|AdminTruncationWidth'` green (408 tests, 2110 assertions, 1 pre-existing skip, rc=0) with all changes applied; `scripts/check-i18n-catalogs.php` and the hardcoded-prose scan rc=0. Disclosed foreign baseline at the landing parent (origin/master 980edfb22, [S-screens-25]): the full suite carries 21 foreign failures (docs-census/i18n-carrier/manifest-gate/BinPhlix families, incl. a time()-seeded SyncPlay data-set flake) — reproduced identically at the pristine tip in a probe worktree; my tree's suite delta is exactly +21 own tests and zero new reds. Not inherited, not chased.

- **All remaining admin confirm screens now arm `Ui/ConfirmGate` instead of hand-rolled key state machines** [review phlix-console-admin-024]. Migrated in this pass: `AdminLiveTvScreen` (delete + guide R/S create arms collapsed three fields into one gate), `AdminPluginsScreen` (uninstall), `AdminPluginUpdateScreen` (type `update` + Enter), `AdminRemoteAccessScreen` (unenroll/release, stray-key-cancel preserved via `cancelOnStray`), `AdminServerRestartScreen` (type `restart` + Enter, 10-codepoint cap held [M-CONSOLE-67]), `AdminUserProfilesScreen` (delete/clear-pin), `AdminUsersScreen` (delete/reject/disable/set-admin), `AdminDuplicatesScreen` (type `merge` auto-fire with backspace), `AdminAuthProvidersScreen` (provider disable), `ParentalControlsScreen` (schedule/tag delete; the (y/n) suffix stays owned by the `parental.*` catalogs and the gate renders the stored question verbatim). Every prompt string is byte-identical to the retired dialects.

- **Retired `Screen/PendingAction` and `Screen/DuplicatePendingAction`**; their arm-time sentence lore (including the display-cell cap law and the fail-loud unknown-verb law) now lives with the screens' `arm*()` docblocks and is pinned by `PendingActionTest` rows rebuilt on gates. `LiveTvPendingCreate` remains as the create-gate payload carrier; its `prompt()` retired with its sentence moved to `armCreate()`.

- `ModifierTypingGuardTest` source census re-pinned: the three migrated hand-typed needles (merge/restart/update) replaced by two `Ui/ConfirmGate.php` census rows (char-guard shape + codepoint-budget floor); un-migrated Playlists/Collections/AdminLibraries rows untouched.

- Split `AdminClient` (part 1): `metrics*`/`stats*` rails moved to new `AdminMetricsClient`, webhook rails to `AdminWebhooksClient`, auth-provider rails to `AdminAuthProvidersClient`, `watchHistory()` to `AdminWatchHistoryClient`, backup rails to `AdminBackupsClient`; shared rail helpers (`mapList`, `messageOr`, `reThrowFriendly`, `maskKey` + `SECRET_MASK`) moved to new `AdminRailHelpers` trait. Wire URLs, envelopes, and returned DTOs are unchanged; the 2400-line god-client now carries only the remaining domains until later parts land (S-admin-21).

- `AdminWebhooksScreen` gained `n`-add / `x`-delete wiring (url+events form, y/n delete gate). A successful mutation refreshes the list in place (no toast — the auth-providers screen precedent); a failed one replaces the table with the failure line so `r` can start again.

- `ServerRouteManifestGateTest` anchor/token pins re-derived from measured red for the five new client files (AdminClient 120->94 anchors, pluginUpdateInfo -1 offset by the pre-existing unrotated `0b18512` +1 in `ApiClient`, disclosed in-pin comment; totals held at 226/30-sweep partition).

- `src/Api/Admin/AdminDashboardClient.php` (new): the five-panel dashboard
  fan-out plus the log list / tail / merged-tail rails (consts DASHBOARD, LOGS).
  Screens AdminDashboardScreen + AdminLogsScreen now take it.

- `src/Api/Admin/AdminServerSettingsClient.php` (new): server-settings read +
  per-key PUT (const SETTINGS). AdminSettingsScreen takes it. The maintenance
  keys stay unbound (web-portal surface, unchanged law).

- `src/Api/Admin/AdminPluginsClient.php` (new): plugin list/install/enable/
  disable/uninstall, detail + settings, catalog sources/channel/auto-update and
  the update apply batch (const PLUGINS); the https-source gate
  `isSecureSourceUrl()` + `INSECURE_URL_WARNING` travel with the two rails that
  enforce them. Screens AdminPluginsScreen / AdminPluginDetailScreen /
  AdminPluginCatalogScreen / AdminPluginUpdateScreen take it.

- `src/Api/Admin/AdminLiveTvClient.php` (new): tuners/channels/guide/
  recordings/series-rules rails incl. the rename pair and the `ruleOptionals`
  helper (const LIVETV). AdminLiveTvScreen takes it.

- `src/Api/Admin/AdminClient.php`: −963 lines → 1262 (2215 at part-1 close).
  UNWIRED-METHOD DISPOSITION executed: `matchMetadata`, `alternatePosters`,
  `setPoster`, `setAlternatePoster`, `disconnectTrakt`, `disconnectLastfm` and
  the poster shaping helpers DELETED (zero callers estate-wide; plan default);
  the two GET service-status rails (trakt/lastfm) STAY (S-console-once-51
  render-before-mutate reads) with a disposition pin; `hubPair`/`hubPoll`
  verified WIRED (AdminRemoteAccessScreen pairing flow) and stay on AdminClient
  until the RemoteAccess domain split. Const MEDIA deleted with its rails.

- App.php admin dispatch builds the four sub-clients for the moved arms; the
  aggregate client still serves users/profiles/parental, libraries, DLNA,
  remote/hub, transcoding, server-control and duplicates arms (parts 3-4).

- Tests: `AdminClientTest` 3376→1363 lines (125 tests kept); new
  `AdminDashboardClientTest` (14 + the dashboardTransport harness),
  `AdminServerSettingsClientTest` (11), `AdminPluginsClientTest` (34),
  `AdminLiveTvClientTest` (40); R-011 success-prose law pin re-aimed onto the
  `createWebhook` messageOr rail (AdminWebhooksClientTest) after its
  disconnectTrakt carrier was deleted. Screen tests retyped per domain;
  multi-screen suites got per-domain client helpers.

- `ServerRouteManifestGateTest` pins rotated from the measured red:
  AdminClient 94→45 anchors, new classes 8/18/16/2; sweep literals
  24→18 + 2/1/1/1; TOTAL_COMPARED 226→221 (five deleted compared rails:
  match/apply, posters GET, poster PUT, the two disconnect POSTs).
  Manifest fixture untouched; expansions (dlnaAction/enqueue/remoteAction)
  unchanged — all three helpers stayed in AdminClient.

- The admin Metrics screen now stamps its history rows with the minute the
  server recorded, and long values clamp to the frame instead of shattering
  it on narrow terminals. (S-admin-22)
  Why: `bucket` arrives as a server-clock datetime string, but the panel
  parsed it as a host-local epoch: the `is_numeric` gate failed on every
  real bucket, coercing it to epoch 0, so history rows rendered the
  terminal's local midnight instead of the minute the server recorded.
  Cure: `MetricBucket::clockLabel()` echoes the authored
  minute verbatim (no rebase), renders legacy epochs on the UTC basis the
  server clocks at, and falls back to the sanitized bucket otherwise.
  What: six typed admin DTOs (`MetricsSnapshot`, `MetricBucket`,
  `ConnectionStat`, `RouteStat`, `WebhookSubscription`,
  `AuthProviderState`) under `src/Api/Dto/Admin/` parse every admin
  metrics response at the `Coerce` boundary — terminal control bytes are
  neutralized before any value can reach the frame — the four admin
  metrics rails return the DTOs, `AdminMetricsLoadedMsg` carries them,
  and `AdminMetricsScreen` consumes typed fields (no more per-key
  `is_numeric`/`is_string` archaeology) with every composed line clamped
  to the Chrome content budget. The four hand-rolled secret masks
  (`maskSecret`/`maskOidcSecret`/`maskLdapSecret`/`maskGithubSecret`)
  consolidate into one `maskKey($row, ...$keys)` + `SECRET_MASK` const —
  byte-identical behavior for webhooks and the OIDC/LDAP/GitHub config
  rails (their typed-rail swap lands with S-admin-22b/22c).
  Also: `AdminMetricsLoadedMsg` leaves the untested allowlist of
  `MsgCatalogCrossReferenceTest` (it has a screen test now); the metrics
  pins in `AdminClientTest` rotate to the typed shape; a new
  `AdminMetricsScreenTest` pins server-minute rendering, the control-byte
  drift arm, the clamp budget and the honest empty-list placeholders.

- The admin webhooks rail (`AdminClient::webhooks()`) now parses every subscription row into a typed `WebhookSubscription` DTO: rows cross the Coerce terminal-sanitize boundary, the rail's `maskKey` belt replaces any secret with the fixed `********` placeholder before the DTO is built, and the wire's real `is_active` flag resolves into `active` (an absent flag fails closed); non-array rows are dropped.

- The admin auth-providers rail (`AdminClient::listAuthProviders()`) now parses rows into `AuthProviderState`, and the legacy `live` fallback to `supports_authentication` moved from the screen into that DTO boundary (exact same precedence semantics: explicit `live` wins, pre-`live` server rows keep falling back).

- `AdminWebhooksScreen` and `AdminAuthProvidersScreen` consume the parsed DTO lists with typed property access — the per-key `is_string`/`!empty` guards and the raw `['enabled']` probe are gone; the webhooks Enabled column finally reads the real wire flag (the old code looked for a non-existent `enabled` key and could only ever render No).

- The duplicates rail (`AdminClient::duplicates()`) now sanitizes each group at ingest via `Coerce::sanitizedTree` (control bytes in nested primary/duplicate server values never reach the render surface) and drops non-array rows; the doubled `list<array{...}>` shape annotation collapsed to one canonical `@return`.

- Both loaded-message carriers (`AdminWebhooksLoadedMsg`, `AdminAuthProvidersLoadedMsg`) now document their payload as parsed DTO lists; `AdminWebhooksFailedMsg` left the MsgCatalog untested-allowlist as its screen-level test now mentions it.

- Rail, DTO and screen pins rotated/extended across `AdminClientTest` (DTO instances, mask belt, non-array-row drop, legacy live-fallback, duplicates nested sanitization), `WebhookSubscriptionTest` + `AuthProviderStateTest` (active resolution, legacy fallback precedence), `AdminAuthProvidersScreenTest`, `AdminTruncationWidthTest` and `AdminTableViewportTest` (typed-row fixtures).

- The admin duplicates rail (`AdminClient::duplicates()`) now parses each group into a typed `DuplicateGroup` DTO (with nested `DuplicateItem` rows for `primary` and every duplicate): every scalar crosses the Coerce terminal-sanitize boundary at parse, a missing/non-array `primary` degrades to the empty item, a non-array `duplicates` value degrades to the empty list, and hostile non-array group rows are dropped whole — superseding part-b's interim `Coerce::sanitizedTree` ingest with the family's full typed-consumption swap.

- `AdminDuplicatesScreen` consumes the parsed DTO lists with typed property access: the per-key `Coerce::str`/`Coerce::stringList` archaeology in the merge arm, the table row builder and the group body (plus the `array_column` fatal hazard on a missing/non-array `duplicates` value) are gone; the `'(unknown)'`/`—` fallbacks stay screen-side as presentation law, while the name-falls-back-to-id rule moved to the DTO boundary.

- `AdminDuplicatesLoadedMsg` documents its payload as `list<DuplicateGroup>`.

- Finding 008 is now pinned end-to-end on the masked provider-config rails: `getOidcConfig`/`getLdapConfig`/`getGithubConfig` tests assert a present `client_secret`/`bind_pw` is replaced by the literal `********` (blank/absent values pass through), and the `save*Config` tests assert the POST body is forwarded verbatim — the client never substitutes the display mask into a write, honoring the server's "a blank client_secret keeps the stored one" merge.

- `DuplicateItemTest` + `DuplicateGroupTest` pin the boundary (id-fallback precedence, control-byte neutralization on every field, hostile-shape degradation, wire-order `duplicateIds()`); `AdminClientTest`, `AdminTruncationWidthTest` and `AdminTableViewportTest` duplicate arms converted to typed fixtures.

- Admin result toasts now carry substance instead of a bare "Done". `AdminUsersScreen::actionCmd` composes the resolved server message with a per-action verb+object sentence (`User approved` / `User disabled` / `User deleted` / `User rejected` / `Admin privileges updated` via a new `ACTION_SENTENCES` map) used ONLY when the server answers silently, mirroring the mutation rail's existing idiom; the `onActionDone` `?: 'Done'` fallback is gone, so the toast shows exactly what happened for approve/disable/delete/reject/set-admin (phlix-console-admin-030).

- `AdminLiveTvScreen::actionCmd` no longer discards the resolved promise value: a non-empty server message rides to the toast, and the curated sentence is the empty-message fallback (estate pass-through doctrine). The blanket "Deleted" confirm label became section-aware — `Tuner deleted` / `Recording deleted` / `Series rule deleted` — so a delete toast names its object (phlix-console-admin-030).

- `AdminPluginUpdateScreen` gave its three shared `ExceptionSentences::composed('Failed', ...)` arms per-action contexts — `Plugin updates apply failed`, `Auto-update toggle failed`, `Update channel set failed` — matching the estate's verb+object failure voice, and its three done closures now prefer the server's message when one is present, curating only on silence (phlix-console-admin-030).

- The empty users list reads `No users.` (unscoped) or `No pending users.` etc. instead of the ungrammatical `No all users.` (phlix-console-admin-031).

- Guide-import toasts are count-aware: `Imported 1 program` for a single row, `Imported N programs` otherwise (0 included), through a single `programsImportedLine()` source (phlix-console-admin-032).

- `AdminClient` centralized the R-011 transport law: new `messageOr()` seam resolves every curated-success-prose site server-message-first (createWebhook, LDAP/OIDC/GitHub settings saves, the LDAP connection test, Trakt/Last.fm disconnects) with the curated sentence demoted to the empty-message fallback, and `subdomainClaim` now prefers a server message before deriving `Claimed <fqdn>`; docblocks mark the seam that the S-admin-21 sub-client split will replace with structured status+data (phlix-console-admin-034).

- Tests: 11 new pins (users silent-fallback per-action sentences + server pass-through, scoped empty-list placeholders, LiveTv delete labels, guide singular/zero counts, plugin per-action failure contexts + surviving server message, AdminClient messageOr/subdomainClaim preference law); the bug-encoding `No all users` golden flipped to the corrected copy.

- Behavioural twin to the error-log sink pair-pin: `ExceptionProseDisplayGuardTest` now drives a real boot in an isolated PTY (`script -qec`, scratch HOME), forces the QA failure chain (`NetworkError <- RuntimeException`, ECONNREFUSED) through `ExceptionSentences::composed()`, and asserts the painted frame carries only the curated sentence while the transport-chain internals land in the `Config::dir()/logs` file sink — mutation-convicted: stripping the boot `ini_set('error_log', ...)` reddens exactly this test [admin-036]

- Admin settings display belt (phlix-console-admin-053): keys whose names contain secret/token/password now render masked in the Value column even when the server sends the value unflagged; the true value appears only through the explicit edit pre-fill, and revealing a secret-named key logs one sanitized trace line.

- Admin accelerator, tone-mapping and transcoding-accelerators DTOs now route server ingest through the shared Coerce boundary: server-supplied strings are sanitized for terminal control sequences at parse time and bool flags decode tinyint/string shapes, and the unread `auto_detected` wire flag was dropped from TranscodingAccelerators (phlix-console-admin-059/060).

- Shared `Ui\Panel::titled()` renderer; `AdminDashboardScreen` and `AdminMetricsScreen` fold their byte-identical private `panel()` twins onto it (empty line list renders nothing, the stricter twin's law; every call site passes a placeholder row, so screen output is unchanged) [S-admin-29, phlix-console-admin-061]

- Admin plugin installs and catalog-source adds now parse the URL scheme at the
  client boundary: a non-https:// URL is refused locally with an explicit
  warning (`AdminClient::INSECURE_URL_WARNING`) and no request is ever sent,
  while the server stays the authority for everything that is actually sent
  (400/422 errors still surface unchanged). The admin plugins screen toasts the
  warning with the install input still open, before any install action runs.
  New static `AdminClient::isSecureSourceUrl()` guards `installPlugin()` and
  `addCatalogSource()`. (phlix-console-admin-064)

- The `admin.<surface>.<slot>` catalog family was born and the first two admin screens joined the localized fleet [S-admin-31] (phlix-console-admin-005, -033, -056). Twenty new keys land in all seven catalogs in one commit (en/de/es/fr/it/ja/pt-br, 707 keys, placeholder sync proven): the `admin.chrome.*` shared words (the 'Admin' chrome root, the Yes/No column pair, the `Press r to retry.` chord), the `admin.menu.*` table furniture (Section/Status headers, the Available status word), the `admin.auth_providers.*` surface set (chrome title, load-failed/loading/empty lines, Provider/Enabled/Live headers, the toggling status, the typed `Disable '{name}'?` confirm sentence with a `{name}` slot) and the `admin.users.empty*` noun-slot family. `AdminMenuScreen` and `AdminAuthProvidersScreen` now route every user-facing literal through `Lang::t` — chrome title, table headers, status words, loading/empty/error frames, the toggle status, the confirm prompt and the crumb (reusing `adminmenu.auth_providers`); `AdminUsersScreen`'s composed `No{$scope} users.` interpolation [admin-031] became full-sentence catalog keys instead of an adjective-slot composition, keeping the 'All' filter's no-adjective law as key selection, not grammar surgery. English renders are byte-identical before and after (every existing test pin holds); under `LANG=de` the admin chrome now renders `Administration`/`Verfügbar` where English renders `Admin`/`Available`. Why: the finding measured 742 admin-screen display literals outside the guard with the docs claiming the opposite; this is the first funded wave of the pull-in chain.

- The hardcoded-string guard gained a paired admin group [S-admin-31]: `scripts/check-i18n-hardcoded.php` now scans a separate `$adminFiles` list alongside the non-admin census (scope: 75 files, 100 disclosed keeps), and `tests/Docs/I18nGuardScopeTest.php` re-derived both denominators from disk — the drifted non-admin census (`BusyRotationStates.php` + `LoadState.php` joined the list, curing the standing scope-test red) and a new law that admin screens enter the guard path ONLY through `$adminFiles` with every entry inside the derived `src/Screen/Admin*.php` census, so the chain must pull each converted screen in and can never leave one scanned-but-unrouted. The admin group's four residual literals are disclosed keeps with reasons (two glyph hint bars of the house-wide docs-parsing class, two `LogicException` invariant sentences that are developer-facing throw-arm prose, never UI copy), mirrored in the docs/i18n.md Guard Keeps ledger. [admin-056] is answered as a family rule recorded beside the keys: the tables' missing-label token is `(unknown)` family-wide, server-owned ids stay display-the-id on the status/log surfaces, and any new slot mints with its first call site.

- docs/i18n.md corrected in both directions [S-admin-31]: the stale "Admin screens — every Admin*Screen.php" checkbox was an overclaim and flips to an honest in-progress row naming exactly what this wave converted and the 726 instances measured across the 21 still-unrouted screens (re-derived from the guard's scan, not recalled); the "[S-screens-45c] the admin load-state sweep" label was a misnomer annotation carried from the queue — its content is the non-admin collections/playlists/invitelinks tail, now honestly titled with the S-admin-31 chain named as the real admin conversion; the file-count prose (70/68) and the admin fleet figure (742) moved to the measured tip values.

- **AdminServerRestartScreen**, **AdminPluginUpdateScreen**, **AdminMetricsScreen** and
  **AdminFilesystemScreen** fully catalog-routed: their 74 flagged literals (13 + 28 + 26 + 7,
  measured at guard enrollment) → 51 new `admin.restart.*`, `admin.plugin_update.*`,
  `admin.metrics.*` and `admin.filesystem.*` keys (titles, load-failure/loading lines, empty
  states, typed `{key}` confirm sentences with `{word}` mismatch refusals, success/failure toasts,
  the `{key}` restart chord, panel headers with empty rows, the eight width-padded wire-stat
  labels, the auto-update/channel status pair and the `{stable}`/`{dev}`/`{channel}` channel
  picker) + shared `admin.chrome.retry_hint`/`admin.chrome.working` reuse + crumbLabels onto the
  kept `adminmenu.restart`/`adminmenu.metrics`/`adminmenu.filesystem`/`adminmenu.plugin_updates`
  keys + 4 glyph hint-bar disclosed keeps. The restart chord's bold accent span narrowed from
  `Press r` to `r` (the rendered word stays bold; the instruction prose moved into the catalog).

- 51 new keys × 7 catalogs (en/de/es/fr/it/ja/pt-br), same order everywhere; catalog total
  783 → 834. de keeps the informal address register (4 Sie-leaks cured at measured red), de
  `Momentaufnahme` and it `Admin · File system` cure the EN-identity leftovers; English renders
  byte-identical before/after.

- Test pins rotated with the migration: `AdminTypedConfirmInputTest`'s const-era source pins
  became catalog-era single-source asserts (Lang::t wiring + en.php value equality + inline
  concat anti-regression), and `ToastSentencePunctuationTest`'s restart-sentence file pin moved
  onto the `resources/lang/en.php` row that now carries the terminated sentence.

- docs/i18n.md rotated from the guard's same-run emit [S-admin-31b r1]: scope 103 files / 169
  disclosed keeps, admin group keeps 9 → 13 over the eight converted screens, remaining-admin
  population 19 files / 677 flags → 15 files / 589 flags (re-measured with the same widened
  detectors), waves-landed paragraph extended with this wave's four screens.

- `AdminLiveTvScreen` and `AdminUsersScreen` now build every display string through `Lang::t` (97 new keys: 56 `admin.livetv.*`, 41 `admin.users.*`), inserted as one wave block across all seven locale catalogs — 834 → 931 keys, order-sensitive parity held.

- Flagged literals fall 88 → 11 and 77 → 5; the residue is sixteen disclosed ratchet keeps (nine glyph hint bars incl. the five per-section action-key bars, seven `LogicException` invariant arms, the two interpolated ones carried as their literal head fragments).

- Shared chrome vocabulary reused (`admin.chrome.retry_hint/working/yes/no`); crumbs ride `adminmenu.live_tv` / `adminmenu.users`; count-aware pairs follow the `=== 1 ? one : many` house idiom (`Imported {count} programs`, `{count} users`).

- Test rotations (measured red → re-anchored): `LocaleCatalogsTest` EN-identity whitelist gains the fr/de/it/pt-br loanwords; `ToastSentencePunctuation` named-fallback pins re-anchor to the catalog rows; `NumericCopyGuard` template liveness accepts the three catalog-carried templates with same-strength value pins.

- `docs/i18n.md` rotated from the same-run measured emit: remaining admin screens 15 (589 flagged) → 13 (424), heaviest re-derived (next: `AdminRemoteAccessScreen` 60), admin-group disclosed keeps 13 → 29, ledger 169/103 → 185/105.

- feat(i18n): `AdminRemoteAccessScreen`, `AdminLibrariesScreen`, `AdminUserProfilesScreen` and `AdminBackupScreen` now route their display copy through `Lang::t` — 209 guard-flagged instances measured at 06a23cac resolved to 178 localized + 31 disclosed glyph-hint/invariant keeps; the guard group grows 10→14 admin screens (scope 109 files, 216 disclosed ratchet keeps) and the catalogs gain 138 `admin.*` keys across all seven locales (931→1069, order-sensitive parity held; EN renders byte-identical).

- docs: `docs/i18n.md` ledger rotated to the same-run emits (admin removal narrative gains the [S-admin-31c] 60+57+50+42 clause; remaining admin backlog re-measured at 9 files / 215 instances for chain part S-admin-31cb); `LocaleCatalogsTest` EN-identity whitelist gains 17 loanword keys and `ToastSentencePunctuationTest`'s named-fallback pins re-anchor to the catalog values.

- feat(i18n): `AdminDuplicatesScreen`, `AdminLogsScreen`, `AdminPluginCatalogScreen`, `AdminPluginDetailScreen`, `AdminPluginsScreen`, `AdminSettingsScreen`, `AdminTranscodingScreen`, `AdminWatchHistoryScreen` and `AdminWebhooksScreen` now route their display copy through `Lang::t` — the 215 guard-flagged instances measured at 5ae3b1cc resolved to 191 localized + 24 disclosed keeps (16 glyph-hint bars, 7 `LogicException` invariant sentences, 1 settings secret-reveal `error_log` log-only notice); the guard group grows 14→23 admin screens (scope 109→118 files, 216→240 disclosed ratchet keeps) and the catalogs gain 150 `admin.*` keys across all seven locales (1069→1219, order-sensitive parity held; EN renders byte-identical), completing the S-admin-31 family: every `Admin*Screen.php` is catalog-routed and guard-scoped.

- docs: `docs/i18n.md` ledger rotated to the same-run emits (waves checkbox flipped, [S-admin-31cb] removal clause for the final 215, admin roster at 23 screens / 84 keeps, guard line to 240 over 118); `LocaleCatalogsTest` EN-identity whitelist and `JA_GLYPH_ONLY_KEYS` rotated from the measured reds; fr tone-mapping values kept in the formal address register.

- **AdminDashboardScreen** fully catalog-routed: 30 flagged literals → 20 `admin.dashboard.*` keys
  (title/load_failed/loading, 5 Panel titles + 4 empty states, 6 padded storage labels kept at byte
  width, plays_one/plays_many `{count}` pair) + shared `admin.chrome.retry_hint` + crumbLabel onto
  the kept `adminmenu.dashboard` key + 1 glyph hint-bar disclosed keep.

- **AdminDlnaScreen** fully catalog-routed: 19 flagged literals → 13 `admin.dlna.*` keys
  (title/load_failed/loading, 8 padded status labels width-17, status_running/status_stopped
  chord-embedded sentences) + new shared `admin.chrome.working` ('Working…' busy line, family-wide
  under admin.chrome.* per the 056 rule) + crumbLabel onto `adminmenu.dlna` + 4 glyph hint-bar keeps.
  The 'yes'/'no'/'—' value tokens are technical-exempt and stay byte-identical by law.

- 34 new keys × 7 catalogs (en/de/es/fr/it/ja/pt-br), same order everywhere; catalog total 749 → 783.
  de informal register, fr space-colon labels, ja full-width colons per house style; English renders
  byte-identical before/after.

- LocaleCatalogsTest en-identity whitelist rotations: es +2 (Series/Total), fr +2 (Photos/Total),
  de +1 (dlna label_port loanword), pt-br +1 (Total).

- docs/i18n.md rotated: remaining-admin population 21 files / 726 flags → 19 files / 677 flags
  (measured via pre-route guard enrollment), admin group keeps 4 → 9, scope figures 97/160 → 99/165.

- Auth token application is now guarded everywhere it happens: a login/registration whose response settles after the connection switched servers is discarded instead of persisting the old server's bundle under the new identity, and a 2xx response without a usable access token (e.g. `{"success":true,"data":{}}`) rejects with an `AuthError` that leaves the stored session untouched [review console-api-003/004].

- A throwing `onTokenChanged` persistence hook (read-only fs, disk full) can no longer wedge authentication: `refresh()`'s shared promise settles before the hook runs and hook failures are logged loudly instead of stranding every later refresh [review console-api-014].

- Calling `refresh()` with no stored token rejects cleanly without emitting a PHP warning into the TUI's output stream [review console-api-022].

- decode(): fail closed on non-array envelope data with a typed ApiError carrying the curated invalid-response message, reject scalar valid-JSON 2xx bodies as the curated NetworkError family (only empty/whitespace folds to the empty payload), display-sanitize every string leaf of ApiError/AuthError bodies (and host-supplied messages) at throw time, and confine the full-body trim copy to the json_decode failure path [reviews console-api-012/013/017/044]

- lang: added errors.invalid_response to all 7 locale catalogs

- refactor(api): authed() collapses onto the retryOnAuthError closure kernel (the two were near-verbatim twins); one ladder now serves both authed() and subtitleVtt() [console-api-032]

- FacetsStore: cache is now keyed by library id (a cached facet set for one library can no longer be served to another) and the App holds one shared store whose invalidate() runs on the server-switch path [phlix-console-api-042]

- refactor(api): the six `*Page` DTOs (Book, Audiobook, Media, Album, PhotoAlbum,
  MusicArtist) now share one `PageEnvelope` VO for the `limit`/`offset`/`total`
  parse and the paging rule. Behavior change (disclosed, phlix-console-api-030):
  a server payload missing `limit` now reads as the returned page length in
  BookPage/AudiobookPage too — previously 0, which could divide-by-limit —
  matching the default the other four page DTOs already used.

- Declare `sugarcraft/sugar-async` in `composer.json` (it was already locked transitively via sugar-forms) and adopt its `AsyncCache` flight ledger across the nine paged stores (Facets, Music, MusicArtists, ArtistAlbums, Books, Photos, Audiobooks, Media, Favorites) plus `ApiClient::refresh()` coalescing, removing every hand-rolled per-category `Deferred`/in-flight map (findings phlix-console-api 019/020, [S-api-17]). Zero behavior change: cache/TTL/force semantics, epoch invalidation law, and all reflection-pinned fields are preserved; `composer.lock` content-hash recomputed from the declared root requires (heals pre-existing drift).

- Docs truth pass (S-console-once-01): the removed `--hub-token` / `--relay-token` literal-argv carriers are now documented as rejected with a usage error (exit 2) naming the env and STDIN replacements — the manual's stale "kept for script compatibility / print a warning" paragraph and the `parseWatchArgs` / `runWatch` docblock wording now match the `argvSecretRefusal` hard-fail shipped in bin/phlix (CWE-214, CON-69).

- The `?` key-reference overlay now renders the FULL browse/play keybinding
  table: twelve sections (Navigation, Search and commands, Player, Media
  detail, Watching & ratings, Lists and playlists, Photos viewer, Cast,
  Music & audiobooks, Servers, Settings screen, Recommendations) mirroring the
  manual's Keybindings chapter row-for-row, in the manual's order [phlix-console-once-003].
  Section order/rows now walk docs/clients/console.md top-to-bottom, so a new
  binding is mechanical: add the row here and in its manual table.

- tests/Ui/KeyReferenceTest is a BOTH-DIRECTIONS drift guard: every chord the
  reference carries appears in the manual (arrow runs like `↑↓←→` and `←→`
  expand per-arrow), and every chord the manual's tables name — single keys,
  word keys, ranges, and the `⏎` glyph (alias of Enter) — appears in the
  reference; prose cells (endpoint verbs, `delete`, `fg`) are excluded
  mechanically. The window stops at Administration keys by documented design:
  admin screens advertise their own keys in their hint lines, and the manual's
  `?` row states the scope.

- README.md: the command palette's action list now lives exactly ONCE (the
  feature intro); the two duplicate enumerations in Run-it and the Status
  narrative are cross-references to it [phlix-console-once-006].

- docs/clients/console.md: the `?` row's drift claim rewritten to the scoped
  truth the bidirectional test now enforces.

- All 7 language catalogs gained the new section titles and row labels
  (keys.section.media_detail/watching_ratings/photos/cast/music_audio/servers/
  settings_screen/recommendations + 44 keys.row.* — 322 keys total, parity
  verified by scripts/check-i18n-catalogs.php and LocaleCatalogsTest).

- The user manual now documents the reduced-motion opt-out it already ships: `NO_MOTION` / `PHLIX_NO_ANIMATION` appear in the environment-variable table and the accessibility section (the stale "there is no static-skeleton opt-out yet" claim is gone), and the screen-reader claim is softened to what is true — plain text tiers carry the same labels and layout, colours and attributes are visual-only cues assistive tech never receives, and the graphics poster modes are stated as visual-only. (phlix-console-once-004, phlix-console-once-016)

- i18n: sign-in/sign-out vocabulary sweep (repo rule conformance) — en catalog values now read "Signed in as {name}" and "L  sign out …" in the settings screen, the internal key auth.logout_revoke_failed is renamed auth.signout_revoke_failed across all 7 locale catalogs and its App.php call sites (translated values unchanged), and docs/upgrade/v1.md prose uses sign-out/signing out.

- Standardized the manual on SyncPlay "watch group" terminology: README.md
  and docs/clients/console.md intro, player-keys line, Status blockquote,
  overview bullets and key tables now use watch group; the public/private
  capability claim was dropped (the create modal collects no password — the
  toggle is a view label, not a wire field) and the console.md ws_port row
  was cured from the stale `/syncplay/{room}` dial path to the shipped
  `/api/v1/syncplay/ws` truth (group addressed inside join frames). Docs
  pins in ReadmeFeatureIntroDocsTest/PlayerKeyDocsTest rotated in the same
  change; rider: the leave-group key `l` (shipped by 751ac11 without its
  mandated docs rotation) is now documented and added to the key census.

- SyncPlay group create and join now speak the server's real access vocabulary: the client no longer sends the phantom `is_public` wire field, and it carries the room `password` and the member display name on both the REST call and the socket join frame, so private groups created outside the console can be joined from it; a joined room's key is replayed on every reconnect rejoin, cleared when the room is left, and restored to the live room's value when a create/join attempt is rejected. (S-console-once-07 [phlix-console-once-024])

- Strip internal review/decision markers from shipped artifacts: the `[m5]` tags are gone from DownloadService private-file-mode and size-guard comments, `[m61]` is gone from the dev guide's docblock-standards bullet, and the token-carrier provenance citation (COOKIE-DESIGN §2.1/§4.6, owner ruling D6c) moved out of the user manual into docs/dev/client-console.md, which now carries the full provenance note.

- `watch` docs truth (README, console.md): corrected the command's
  description from "dispatches every delivered play_media command to the
  player" to "prints the play request the TUI would open" — headless
  `watch` has no player-dispatch path (it fwrite's "Now playing: ..." to
  STDOUT); the `--once` and exit-code prose moved with it. (phlix-console-once-010)

- `phlix poster` usage error now names the four accepted aliases the mode
  list omits (half/quarter/ansi + chafa), so the 9-name help line no longer
  understates the 13 modes `$POSTER_MODES` accepts. (phlix-console-once-018)

- Install docs re-ordered and prerequisites front-loaded: the README and manual
  quickstarts now lead with the PHAR route and open with an explicit step 0
  ("You need PHP 8.3+ with ext-gd, ext-mbstring, ext-intl, ext-json and
  ext-ffi"); the composer route sits under the developer heading. The "no
  server yet" journey links from the intro and Requirements to the phlix-docs
  install guides, and the manual's Troubleshooting gains rows for
  `php: command not found` and a PHAR boot refusal over missing extensions
  (with a dated TODO noting the boot check still hard-exits on ext-pcntl
  pending S-console-once-42). [S-console-once-10]

- A–Z quick-rail precondition fixed in copy: the letter-jump notice now names
  BOTH conditions the guard checks (name sort AND ascending order) and points
  at the order field, so a name+descending user is no longer sent cycling the
  sort field forever; the toast moved onto the catalog
  (`library.letter_needs_name_ascending`, all 7 locales) and the manual's A–Z
  keybinding row says "in ascending order".

- Docs: server-entry `id` documented as an opaque 32-hex id, not a UUID (`ServerEntry` docblock, console.md server-entries table) — matching `Config::generateOpaqueId()`.

- Docs: upgrade guide dates the pre-1.0 boundary to the first rolling release builds (2026-08-08); the 1.0.0 version stamp has existed since the 2026-06-22 scaffold.

- Docs: `listSyncPlayGroups()` and the `SyncPlayGroup` header now say "groups visible to you" — the server list is member-or-admin filtered and rows may be password-protected.

- The Collections/Playlists lists no longer answer `a`/`r` with the
  "membership happens on the web portal" notice: `Enter` on a row now opens a
  playlist membership screen (`PlaylistDetailScreen`, fed by
  `GET /api/v1/collections/{id}`) listing the playlist's titles, and `OpenDetailMsg`
  gained a `kind` field so `playlist`/`collection` rows route there while media
  rows keep the media detail unchanged.

- On the membership screen `r` fires the real
  `DELETE /api/v1/collections/{id}/items/{media_id}` and re-reads the member list;
  failures keep the list and surface a retry hint (`[CON-44]` posture).

- Media detail gained the `a` add-to-playlist picker: it lists the server's
  playlists (`GET /api/v1/collections`) and `Enter` fires the real
  `POST /api/v1/collections/{id}/items/{media_id}` with a success/failure toast.

- `detail.hint` gained the `a` segment and six new `detail.*` keys landed in all
  seven language catalogs (parity-checked); docs Screens/keys rows and the
  CollectionsClaims guard pins rotated with the shipped flow.

- Part-1 note: `createPlaylist` still has no console caller — playlist creation
  belongs to parts 2-4 of this split.

- console: playlist creation ships — `n` on the Playlists/Collections screens arms a library picker (GET /api/v1/libraries), a typed-name prompt, and the real POST /api/v1/playlists; success toasts and re-reads the list from the server, every failure arm keeps the list intact, and the no-playlists notice now points at the flow [S-console-once-14b]

- console: the playlist membership screen's add half ships — `a` arms a title picker fed by GET /api/v1/media scoped to the playlist's own library (read back off the list row), `Enter` fires the real POST /api/v1/collections/{id}/items/{media_id} and re-reads the members from the server, `Esc` dismisses silently; a missing library or failed title fetch toasts the curated sentence, a failed add lands the composed error the retry hint arms, and an empty library shows an honest notice [S-console-once-14c]

- console: the playlist series closes inside the app — the `?` key reference gains a "Lists and playlists" section covering the four chords the S-console-once-14 flow really binds (n creates a playlist, d deletes a list behind the typed `delete` confirmation, a adds a title, r removes one), labels riding keys.section.lists_playlists plus four keys.row.* entries carried verbatim in all seven catalogs; the existing docs cross-check test sweeps every section, so the new rows pass without touching the manual [S-console-once-14d]

- `u` on the detail screen now opens a subtitle candidate picker (same inline
  picker family as the add-to-playlist flow): ↑/↓ (j/k) move the highlight, `Esc`
  dismisses, `Enter` downloads. An empty result set answers with an honest
  "no candidates" notice instead of the retired "Found {count} subtitle
  candidate(s)" count-only toast.

- `Enter` fires the real `POST /api/v1/media/{id}/subtitles/download`
  (`ApiClient::downloadSubtitle`, body `provider`/`downloadId`/`language`
  [`format` when declared]) and on success dispatches `SubtitleDownloadedMsg`;
  failures surface a retry-friendly error toast (`detail.subtitle_download_failed`).

- `SubtitleDownloadedMsg` re-introduced — exactly the class `1e7f8b0` deleted
  under its "a future feature landing can re-introduce these messages honestly"
  note — and now genuinely produced and consumed: the detail screen acks the
  download, and `PlayerScreen` invalidates its cached caption list
  (`captionsFetched`/`captions` reset) for the matching item so the next `c`
  press re-queries the now-larger track list.

- Five new `detail.*` keys (`subtitle_picker_title`, `subtitle_picker_hint`,
  `no_subtitles_notice`, `subtitle_downloaded`, `subtitle_download_failed`) landed
  in all seven language catalogs (parity-checked); the two ratchet-disclosed
  hardcoded fragments backing the retired count toast were removed from
  `scripts/check-i18n-hardcoded.php` and the docs ledger updated with them.

- MsgCatalog UNTESTED allowlist rotated −2 (`SubtitleSearchLoadedMsg`/
  `SubtitleSearchFailedMsg` now named by the new picker tests).

- Subtitle download wire contract (S-console-once-15b, deferred `tests/Unit/Api/` leg of the S-console-once-15 family): `ApiClient::downloadSubtitle()` now extracts the attached track id from the server's real success envelope (`{"track":{"id":...}}`, shaped by StreamTrackShaper) — the previous read looked only for a `stream_id` key this endpoint never emits, yielding an empty serve path; the legacy `stream_id` arms stay as explicit tolerance. Adds the wire spec: POST route + required provider/downloadId/language vocabulary, `format` sent only when non-null, `track.id` extraction, legacy-fallback pins, URL-encoding, and the picker→download→SubtitleDownloadedMsg wiring pin. (In-app behavior unchanged: the picker discards the returned path.)

- Downloads now report live progress. The `DownloadService::download()` progress
  parameter, previously a documented-but-inert seam, is invoked after every
  successful write with `(receivedBytes, declaredTotalBytes|null)`, and
  `DetailScreen` pairs the transfer chain with a ~4 Hz render-loop heartbeat
  that samples a shared live counter into the detail footer
  (`Downloading X / Y (P%)`, or `Downloaded X so far…` when the server
  declares no Content-Length). New catalogs keys `detail.download_progress`
  and `detail.download_progress_open` across all 7 locales.

- Failure honesty kept and pinned: every failed transfer leg still unlinks its
  `.part`-style temporary file (new red-first tests in
  `tests/Download/DownloadServiceProgressTest.php` pin observer sequence +
  mid-stream cleanup).

- Pin flip disclosure: `DownloadServiceHardeningTest`'s
  `testTransferCompletesWithoutAnyObserverAndNeverFiresTheProgressSeam`
  asserted the seam NEVER fires; renamed to
  `testTransferCompletesUnwatchedAndFiresTheProgressSeamAlongTheWay` — the
  fire-and-forget durability half (a terminal still lands with no screen
  watching) is unchanged.

- Stale-comment cure: "would require DownloadService callbacks wired into the
  React event loop, which this client does not do" removed from the `d` arm;
  `Never invoked` removed from the service docblock. `grep 'React event loop' src/Download/DownloadService.php`
  now zero (file-scoped per plan acceptance; pre-existing accurate SyncPlay mentions untouched).

- Documented the console's Live TV scope as admin-manage-only, not a watch
  surface: the manual's administration-keys section now states that listing
  recordings is not playing them and that live watching and recording/timeshift
  playback are deferred to the server's web portal; `AdminLiveTvScreen` carries
  the scope note in its header docblock and on `recordingAction` (delete/view-
  flip only, no play arm); the developer guide adds a backlog row for a
  user-side Live TV screen built on the server's `/livetv/recording/{id}/stream`
  and timeshift routes, which the vendored route manifest already advertises
  (finding phlix-console-once-023).

- Reachable from the command palette (`Device Sessions`) and from Settings via the new `d`/`D` shortcut; `settings.footer` gained the devices segment in all seven catalogs.

- Key reference gained the device-sessions section and the Settings `d` row; `docs/clients/console.md` screens/palette/keybindings tables carry the screen. New keys: `palette.device_sessions`, `device_sessions.{empty_notice,revoked,revoke_cancelled,current_mark,last_used,signed_in}`, `keys.section.device_sessions`, `keys.row.{settings_devices,devices_revoke}` (7-locale catalogs).

- The Settings theme picker now merges the server theme catalogue: opening
  Settings fetches `GET /api/v1/themes` and the picker lists built-in presets
  plus the server's plugin themes (degrading honestly to built-ins when the
  fetch fails). An unknown server theme slug survives a settings save
  verbatim — local config and the server PUT both carry it untouched —
  instead of being silently overwritten with a built-in id, and recognized
  catalogue themes render on the Nocturne widget palette rather than
  crashing. [phlix-console-once-026]

- fix1: sealed the name-collision edge of the never-clobber law — a server
  catalogue row that shares a built-in's display name can no longer have its
  id rewritten by an untouched submit (the seed's own wire value round-trips);
  and corrected the saveSettings prose: the Nocturne degrade for an unknown
  slug stays silent today (the fallback recorder has no user-visible surface
  yet). [S-console-once-19-r1 M-1/M-2]

- Command palette now reaches Books, Audiobooks, Music Albums and Recommendations; README palette claim scoped to top-level screens (Cast stays item-scoped via the detail-screen `c` key) [phlix-console-once-027]

- Palette openers made scope-honest (r2 review cure): Books without a resolvable book library now fails loud with a localized toast instead of pushing a grid scoped to an empty library id; Audiobooks opens the whole-server audiobooks scope (null library id) when no audiobook library is cached, with a localized fallback header [S-console-once-20 r1 minor]

- Pruned the dead singular music rails from `ApiClient` (`musicAlbum`, `musicTracks`: zero production callers — the album grid and detail flow ride the live `musicAlbums` list rail via `MusicStore`/`ArtistAlbumsStore`, and the track table renders the tracks the list rows already carry). Their lone pin in `tests/Api/ApiClientTest.php` went with them; the route-manifest gate's anchor/token/compared pins rotated from measured red (67→65 anchors, 68→66 swept tokens, 223→221 compared) and its cs#43 comment now states the manifest-regression-only purpose of the singular-rail membership controls. The trailer/extras and marker POST/DELETE surfaces named by the finding never existed in this class (git-history proven) — nothing to prune there, and no docs prose advertised any of it.

- Honor the server's playback preferences in the player: subtitle_mode 'on' (plus the tolerant synonym 'always') auto-arms captions at start, 'only_foreign' arms them only when no advertised audio track matches preferred_audio_language, and 'off' / 'none' / unknown / absent values — or a failed fetch — never auto-arm; the preferences ride the real carrier, GET /api/v1/users/me/settings `{settings:{subtitle_mode, preferred_audio_language, preferred_subtitle_language}}` (the plan's `/me/playback/preferences` note conflated it with the crossfade-trio endpoint — parser note).

- preferred_subtitle_language now biases the default caption pick: a languageMatches() hit wins over the rail's own default flag / first row; absent preferences keep the historic pick. Matching uses BCP-47 primary-subtag compare with a 2<->3 alpha bridge (en~eng, ja~jpn); 'und'/'mis' never match.

- Preferences are fetched lazily once per playback session and only when the media advertises subtitle tracks; the one-shot policy latch keeps a manual `c` toggle taken before the preferences settle as the owner's decision (user intent wins over policy).

- Settings screen now surfaces the server playback preferences as read-only rows (heading + subtitle mode / preferred audio / preferred subtitles, blank values skipped); App::openSettings threads the ApiClient so the rows populate (adjacent-required wiring).

- Four lang keys added across all seven catalogs after settings.footer, order-parity intact (settings.playback_heading / playback_mode / playback_audio / playback_subtitle).

- tests/AppTest.php settings-init assertion re-aimed: assertSame(init,cmd) -> assertInstanceOf(\Closure) — the wired prefs fetch makes init a fresh batch Cmd per call, identity compare is out.

- Quarantined dead-seat orphan (tests/Screen/PlayerScreenPlaybackPrefsTest.php, wrong SyncPlayService namespace, never green) moved to scratch and NOT committed; its unconditional init-time prefs arming was replaced by the tracks-gated trigger; its one-shot captionPolicyDecided latch and AuthError->SessionExpiredMsg arm were kept.

- Disclosed: landing 56ce70efa89707acd9e1c48c442752cdf092f103 carries a subject-only commit message without the Co-Authored-By trailer (shared pushed history — no rewrite); red-first evidence lives in the lane log (pre-impl filter run RC=2: 161T/11E/4F = the six intended pins + nine orphan errors; acceptance post-impl RC=0: 150T/581A/3S).

- Disclosed: ScreenConcernSingleSourceTest ratchet was ALREADY red on base (15 unpinned duplicate families incl. init:777b09e16101 Collections/Playlists pair) — test left pristine, estate-side re-pin owed; this lane's only census drift is init:bf44542cbb17 4->3 (PlayerScreen.init left the family) folded into that re-pin.

- Report-only foreign base-reds observed at HEAD (proven on the pristine-base worktree, none touched): ScreenGuideDocsTest x3 (89-vs-85 screen count, env-var census, PHLIX_TLS_CA_BUNDLE), ExceptionProseDisplayGuardTest (ParentalControlsScreen raw getMessage), ContractsErrorCodesGateTest (reconnect_exhausted unmapped); SpikeTest fails only under full-suite temp-file collision (green standalone at base and HEAD).

- Documented that the server admin maintenance surface (`/api/v1/admin/maintenance/...` tasks, jobs,
  and the one-off run POSTs) is web-portal only: the console deliberately binds none of those
  routes, and the Filesystem screen is a directory browser, not a maintenance surface
  (AdminClient class docblock + manual administration-section scope note; docs only).

- SyncPlay: the once-dark PLAYBACK_QUEUE, CHAT_MESSAGE, CHAT_TYPING and GROUP_LIST inbound frames now reach real handlers instead of dying on the log — the player overlay surfaces queue depth and typing peers on a room-context line with the latest chat line beneath it, sanitized and reset on every join and leave (finding phlix-console-once-034)

- MediaItem DTO: parse per-user state (favorite/rating/like_level/watched) from the nested `user_data` block the server attaches — the detail envelope's flags now reach DetailScreen/BrowseScreen instead of silently staying false/0; dropped the phantom top-level `is_favorite`/`like_level` reads (the shaped wire never carries them) and added `userRating` (user score, distinct from the content rating).

- **[CRITICAL]** SyncPlay member identity now adopts the server-stamped `your_id`
  carried beside `group` on the create/join `group_state` acks (SPEC §9.2;
  finding phlix-console-once-036). Previously the service compared host and
  self-election against its locally fabricated `console-*` id, which the server
  never knows — so `isHost` stayed false for the real host on both the direct
  :8097 carrier (id = JWT subject) and the hub-relay :8804 carrier (id =
  per-connection uuid), host-only controls (play/pause/seek) silently refused,
  and a `syncplay_host_elect` naming this connection never landed. Broadcast
  group_states carry no `your_id` and never reopen the adopted value; a
  non-string or empty `your_id` is ignored, and adopted ids are sanitized on
  storage (hostile ids fail closed as non-host). The fabricated
  `generateMemberId()` value remains only as the pre-join placeholder stamped
  on the first `GROUP_JOIN` (server ignores it for identity).

- The console is no longer receive-only in a watch group: host-side Space play/pause,
  arrow seeks, marker skips, start-over and chapter selection now broadcast through the
  SyncPlay `sendPlay`/`sendPause`/`sendSeek` senders with server-stamped positions
  (`[S-console-once-30]`, finding phlix-console-once-037). Followers and solo playback
  are unchanged — the broadcast is host-gated twice over (PlayerScreen gate + the
  service's own NOT_HOST refusal). New pins in `PlayerScreenTest` drive the real
  transport through the once-29 `your_id` identity path and assert frame shapes,
  follower silence and the non-room regression.

- Enforce SPEC §2 protocol_version receive law at SyncPlay inbound dispatch entry:
  `SyncPlayService::handleMessage()` now gates every frame through
  `Framing::validateEnvelope()` (revived from dead code) — flat canonical frames
  carrying a non-integer, below-floor (SRV-46: < 1), or above-implemented
  protocol_version are silently dropped, mirroring phlix-server's live
  MessageHandler guard and the @phlix/syncplay library's LW-049 receiver;
  absent-version and deprecated `{type,data}` envelopes stay accepted (BC lane).
  `SyncPlayErrorWireTest` repinned to the live path with six pins
  [S-console-once-31]

- Implement TYPE_PLAYBACK_SYNC both directions: playing-only 5s position reports (server_time omitted until sync-ready, M-SYNCPLAY-12) and directed-nudge consumption with suggested_rate clamped to [0.9, 1.1] — rateless echoes never reset a held correction (open estate item R-SP-W2-04); the rate resets only with room identity; the terminal video player exposes no external speed seam, so the nudge is honestly surfaced (status label + syncPlayRate) rather than silently re-timing frames [S-console-once-32]

- SyncPlay: `TimeSync` now carries the SPEC §5 arithmetic ported verbatim from the shipped TypeScript reference (`phlix-syncplay/src/time-sync.ts`) — classical NTP theta sign `t2 - t1 - oneWay` (ruling S-syncplay-01), weighted-mean offset over the real weight sum (retiring the max(1, weightSum) crush), integer-ms `trunc(rtt/2)` one-way with strict rtt admission [0, 1000], stability floor of 5 samples with a STRICT `< 50 ms^2` variance bound, window-slope drift recomputed fresh (no carry) clamped to [0.99, 1.01], `Math.round`-semantics aggregation, and a pure server-twin `applyDriftCorrection` projection in place of the jam-half residual (finding phlix-console-once-040). `processPong`/`applyDriftCorrection`/`getSynchronizedTime` keep the service call shapes; the wire stamp now follows the corrected theta. New `tests/Unit/Api/SyncPlay/TimeSyncTest.php` pins every §5 worked-example vector (crush/slice/odd aggregates 104/120/104, sign row, rejection rows); the `SyncPlayErrorWireTest` TIME_SYNC pin that locked the jam formula now locks the pure projection instead.

- Advisory honesty gate (SPEC §4.5, S-syncplay-09): the shipped server's estimator feed is dead (`offset_ms` 0, `latency_ms` 0, `drift_rate` 1.0, `is_stable` false) and those bytes are not sync knowledge — the client now applies an advisory only when the server attests `is_stable`, so live dead-feed frames leave the clock untouched and ping/pong stays the sole measurement path; stale or bogus stable advisories are denied by the estimator's own rtt admission bound instead of a new staleness knob. Five boundary regression tests pin movement-by-`offset_ms`, ms-scale refusal, unattested-frame refusal, stale-advisory rejection, and shape refusals (float/string `offset_ms`, int `is_stable`, non-numeric `drift_rate`); three mutations (strip the ×1000 conversion, disable the honesty gate, strip the bool guard) each convict exactly their targeted test. Refusals are silent — no user-visible strings, no i18n keys touched.

- SyncPlay: `handleTimePong` now validates the pong against the live round before feeding the clock (SPEC §10.1, findings phlix-console-once-041/043) — a pong whose echoed `client_time` is absent or mismatches the outstanding ping is dropped without consuming it, a straggler from a dead connection generation is refused via `pingEpoch`/`connectionEpoch` counters stamped on the ping tick, and a matched pong releases the slot even when `server_time` is omitted; the periodic ping is suppressed while a round is outstanding (`timePingAllowed` ported verbatim from the shipped TypeScript reference — an aged-out stamp is treated lost so a dead pong cannot wedge the clock, and a negative age from a backward clock step cannot either), and every connection teardown (`onClose`, `disconnectWebSocket`) runs `dropConnectionGeneration()`: bump epoch, clear slot, `TimeSync::reset()`, invalidate room/roster (`currentRoom`/`members`/`isHost`) so stale state cannot survive a reconnect. New `tests/Unit/Api/SyncPlay/SyncPlayPongValidationTest.php` (12 tests, red-first at base: 8 failures + 1 error) pins each leg; `SyncPlayErrorWireTest`/`SyncPlayPlaybackSyncTest` seeds rewritten to round-trip through the validation ladder.

- SyncPlay playback commands now honour the group position: play and pause seek to the commanded anchor before acting (pause holds the anchor paused), and a seek with a trusted stamp adopts the drift-adjusted position via the sync clock.

- Inbound `server_time`/`timestamp` stamps are normalised at the DTO boundary per the wire scale law (epoch-ms trusted verbatim, epoch-seconds converted, anything else lands in the untrusted lane and is adopted verbatim) — a :8097 seconds-scale stamp can no longer be mis-read as milliseconds.

- After joining a watch group, the first group state adopts the stored group anchor exactly once; later states are overlay-only and drift nudges own convergence (SPEC §10.2).

- Self-echo suppression for SyncPlay playback commands (SPEC §9.1): `SyncPlayPlaybackCommand` now parses the server-stamped `member_id` (sanitized at the same boundary), and `SyncPlayService::handlePlaybackCommand()` drops an inbound play/pause/seek whose sender id equals this connection's adopted identity — the direct server echoes the host's own commands back to it, which previously re-applied them (the re-seek rubber-band). Frames without a sender id, or from any other member, still apply. Finding phlix-console-once-045.

- 2026-12-01 (S-console-once-38, finding phlix-console-once-046 [HH]): the SyncPlay WebSocket dial now uses the estate convention path `/api/v1/syncplay/ws` (phlix-syncplay SPEC §8.4) instead of `/syncplay/{room}`. The :8097 worker gates on the handshake credential and never routes on the path, so the group id is addressed solely by the GROUP_JOIN/GROUP_LEAVE frames — the raw group id no longer appears in dial-path access logs. Bearer-carrier handshake law, TLS round-trip, envelope wire-shape and dialer scheme pins flipped to the convention path with an added access-log hygiene pin; gate scanner/pin files rotated. Also debt-cured the foreign S-console-once-51 stale size pins (AdminClient anchors 118→120, TOTAL_COMPARED 221→223; measured red at 904823c, green at a008d31). No new wire error codes, no new Lang keys; the hub :8804 relay path (`/syncplay/{server_id}`) is unchanged — correct per SPEC.

- SyncPlay: reconnect exhaustion is now FINAL, not just loud — the dead ladder walks the same room-door a manual leave uses (state cleared before a terminal onDisconnect echo, no-ghost-members REST goodbye riding inside the door), so isInRoom() stops lying, the Player's Reconnecting overlay clears instead of haunting the screen forever, and the reconnect_failed status arm stays as a defensive branch behind the not-in-group short-circuit (finding phlix-console-once-047; golden re-pin disclosed: the exhaustion test's old 'stays in the room' pin now pins the opposite truth plus the seven-entry disconnect echo)

- SyncPlay: handlePlaybackCommand's `default => 'play'` folded any unrecognized action type into a play the local player would obey — the mapper now names all three real verbs explicitly and drops anything off-vocabulary with one error_log line, is_string belt keeping blind mixed out of the log, mirroring the inbound dispatcher's own dropped-never-silently doctrine (finding phlix-console-once-048)

- Hub-relay `pending_command` fan-out now has a client-side dedupe window: a
  `(server_id, media_id, issued_at)` triple already answered within
  `DUPLICATE_COMMAND_WINDOW_SECONDS` (10s) is dropped instead of double-loading the
  title, and expired stamps re-admit the triple (phlix-console-once-049).

- build(phar): compile the distributed PHAR from a staged tree populated by `composer install --no-dev` (phlix-console-once-050 — a bare `box compile` against a dev-ful working vendor tree shipped phpunit/phpstan/squizlabs et al. inside release artifacts that the CI `--no-dev` path never produced); an enumerated detector gate now reads the `require-dev` names from composer.json, censuses the staged tree's `vendor/composer/installed.json`, and hard-fails on any offender or unparseable census, with BuildPharScriptGuardTest pinning the gate, the staging, and the fail-loud posture (no `|| true`/`continue-on-error` arms); the curl box fallback now fetches a version-tagged 4.7.1 URL and verifies a pinned SHA256 before chmod-ing it (phlix-console-once-051 — no more moving `releases/latest` binaries while the composer arm is lock-pinned), and both compiles pass `--composer-bin` so box's composer probe cannot be derailed by a stale `composer.phar` stray on the host; a local proof build confirmed zero require-dev packages inside the produced PHAR and identical sha256 across both compiles.

- PHAR requirements honesty [S-console-once-42 / review phlix-console-once-052]: the
  docs promised `ext-pcntl` was "composer-enforced (soft only in PHAR)", but humbug/box
  baked `.box/.requirements.php` from composer.json require + the lock's ext needs
  (pcntl and ffi included) and the boot stub hard-exited on any missing extension
  before the `function_exists()` guards could run — measured pre-fix: `php -n` boot of
  the built PHAR exits 1 with the Box Requirements Checker error list. box 4.7.1 has no
  per-extension exclusion (no `requirements` config key), so `box.json` now sets
  `check-requirements: false`: the PHAR ships no platform preflight and the documented
  degradation is real (post-fix, the same `php -n` boot prints the version stamp and
  exits 0). README "Requirements for PHAR" and both build.yml release notes now say so
  verbatim; the phar CI job asserts a baked checker naming pcntl or ffi can never ship;
  BuildPharScriptGuardTest + RuntimeRequirementsDocsTest pin the box.json shape and tie
  the promise to its enforcement (both mutation-proven). Composer enforcement for
  source installs and the extension census are unchanged.

- Release workflow: the rolling `latest` recreate now verifies SHA256SUMS before deleting the live release — an integrity failure can no longer tear down the only published artifact, and the delete-to-publish window is one adjacent step; the `v*.*.*` tagged-release job is the documented immutable publish path (its first tag cut is an owner action) [S-console-once-43]

- README, docs/clients/console.md and docs/upgrade/v1.md: versioned release URLs are the preferred install once tags exist (rolling tag-path URL remains the fallback that works today), the stale boot-refusal prose is replaced with the post-checked-phar truth (no platform preflight; missing extensions fail at use, `ext-pcntl` soft), and the release policy (mutable rolling vs immutable tagged) is recorded [S-console-once-43]

- tests/ReleaseWorkflowGuardTest.php: guards the two release jobs stay event-gated, the rolling reset stays ordered after the integrity check and immediately before publish, and the tag job publishes under its own versioned tag with both phar assets after the mismatch check [S-console-once-43]

- `composer.json`: the symfony/polyfill-php80/81/82 entries moved from `provide` to `replace` — `provide` only claimed the capability while still letting Composer install the real polyfills alongside (no-ops on the required PHP >= 8.3); `replace` is the dedupe verb and removes the false signal (phlix-console-once-054).

- `composer.json`: added a machine-readable `suggest` block for the optional capabilities previously documented only in prose (README): `ext-curl` (doctor/selftest server-reachability probes and watch's hub relay-token mint), `ext-posix` (Ctrl-Z suspend), `ext-ffi` (sugar-pty PTY control — fatal at boot inside a PHAR without it), and the `ffmpeg` / `ffplay` / `mpv` external tools the doctor PATH-checks (phlix-console-once-055).

- build(phar): document the php-only vendor finder constraint (phlix-console-once-056) in scripts/build-phar.sh — the 1957-entry measured purity is a deliberate trade-off, and any future widening of the box.json vendor tier is now a conscious act: BuildPharScriptGuardTest pins the finder shape and the header note together, reddening on drift in either direction.

- Console tests no longer autoload another repository's test files: the `SugarCraft\Video\Tests\` → `vendor/sugarcraft/sugar-video/tests/` mapping is dropped from `composer.json` `autoload-dev`, sugar-video's `FakeDecoder` is copied in-repo to `tests/Support/FakeDecoder.php` (`Phlix\Console\Tests\Support`, origin noted in the file header), and `PlayerScreenTest` / `GraphicsFrameCompositingTest` import the local copy — a sugar-video test-directory reshuffle can no longer break the console suite from inside vendor (phlix-console-once-057)

- Hub-only rails guard: the hub list rails (`GET /api/v1/me/servers`,
  invite-links, federation) now carry runtime hub-vs-server knowledge —
  declared via `ApiClient::setHubConnection()` or learned from a 404 on a
  hub-marker list route. On a connection known to be a plain server the rails
  short-circuit to an honest empty answer (mutations reject locally) with a
  one-line warn instead of paying a 404 round-trip; unknown connections dial
  unchanged. No new wire sites: the GateScanner route census is untouched
  [phlix-console-once-058].

- Docs: disclosed the quick-connect gap — the server's keyboardless
  connect-by-code pairing family (`/auth/quick-connect*`,
  `GET /auth/identities`) has no console caller; the manual now says
  "Connect by code — web/TV only today", `ApiClient` carries an honest
  scope note, and the developer guide Backlog tracks an owner funding
  decision for a terminal implementation [phlix-console-once-063].

- `AdminClient::traktStatus()` / `AdminClient::lastfmStatus()` — GET
  `/api/v1/admin/services/{trakt,lastfm}/status` read rails (flat
  `{connected, username}` payloads; server `Application.php:1137/:1142`),
  seated next to the existing POST disconnect rails so an admin surface can
  render link state before an irreversible disconnect
  (finding phlix-console-once-064). Tolerant fold: a missing `connected` or a
  stray `{data}` wrapper reads as not-connected.

- Spec `tests/Screen/AdminClientServicesStatusTest` (8 tests / 25 assertions,
  red-first): exact GET routes, flat mapping, null username when disconnected,
  bool coercion arms (numeric/`true`/`yes` vs junk), 401 rejects `AuthError`,
  disconnect rails unchanged beside the new reads.

- Follow-up disclosure: no admin services SCREEN exists on disk — the step
  premise ("admin sees disconnect buttons without state") was false-to-disk;
  wiring a screen needs `src/Route.php` enum + `src/App.php` factory + menu
  seats outside this step's locks (S-shell-24 / S-console-once-42 territory).
  These rails are the unlock for that UI. Zero lang keys (admin chrome is
  hardcoded-EN per sibling-screen convention; 7 catalogs untouched).

- Book detail now surfaces the signed in-browser `read_url` alongside the download: when the detail mints one, it renders as wrapped copyable text with an open-in-browser hint (the repo's URL-opening idiom — there is still no in-terminal reader), and it is offered even for titles whose download is missing (review console-once-065)

- [S-console-once-53] SyncPlay wire-contract conformance vectors + port-convergence ADR (finding phlix-console-once-066 [low]). New tests/Unit/Api/SyncPlay/SpecConformanceTest.php pins 34 SPEC-cited vectors over the identity law (§9 connection-derived member_id, §9.2 ctor-id must equal the server-stamped your_id, §9.3 one-seat semantics as adopted), the host-only command gate and member state-report path (§9.1: echo suppression covers COMMAND frames only — the host still consumes its own echoed playback_sync), the reconnect/stale-state laws (§10.1: generation loss drops TimeSync samples, membership and the outstanding ping; ping pacing ignores calls while an unanswered ping is in flight up to MAX_ACCEPTABLE_RTT; the four-step pong ladder — echo match, generation match, slot freed even without server_time, sample seeded only when present), and the §4/§10.1 clock-advisory trust legs (untrusted advisory bytes never become sync knowledge). Two divergences from the TS reference law are pinned visibly, not silently: the echo-less legacy pong leg and the absent-client_time whole-refusal (both producers always echo). New docs/dev/syncplay-port-convergence.md carries the hand-port vs shared-package ADR with the owner-actionable verdict (vectors-only; extraction re-opens only when a second PHP consumer exists) and the five-client guard map; roster note added under the Testing Strategy section of docs/dev/client-console.md. Docs + tests only: no src/ change, no user-facing strings, i18n catalogs untouched, zero new wire codes.

- **RatingSetMsg is now a payload-less success signal** [review console__msg-005]: dropped the inert `bool $success` (no handler ever read it, and a truthy-field carried a failure the emitter could not express). A rating effect now maps a truthy boundary to `RatingSetMsg`, a falsy one to `RatingSetFailedMsg` with the new `detail.rating_save_unconfirmed` sentence, and a rejection to `RatingSetFailedMsg` as before — the message type alone carries the outcome (type-as-error).

- `DetailScreenRatingsTest` gains three boundary pins: the settled success Msg carries no `success` property; a transport rejection settles on `RatingSetFailedMsg` only; the false-arm branching is pinned at the emitter source (the real client never fulfills `false`, so the arm is proven structurally, red at parent).

- DownloadCompleteMsg::sizeFormatted() now delegates to the house byte formatter Bytes::human instead of its own 1024-step ladder with decimal unit names, so the download-complete toast prints the same IEC labels as every other renderer (S-msg-04, phlix-console-msg-009).

- 2026-12-02 (S-msg-07, finding phlix-console-msg-008 [HH]): `RecommendationsLoadedMsg` and `RecommendationDismissedMsg` are now plain value objects as docs/dev/client-console.md Step 2 always prescribed — the `use Phlix\Console\Screen\RecommendationsScreen` imports and both `screenWith()` update-policy methods are gone from the Msg classes. The policy moved screen-side into new private `RecommendationsScreen::withLoaded()` (coerce rows to cards, clear loading/error) and `withDismissed()` (filter the item, clamp the selection into the surviving range). Behaviour byte-identical: all 24 Recommendations tests pass through `update()` with the same 143 assertions and zero test edits; the selection-range clamp is mutation-convicted (the empty-clamp and error-clear survivors are pre-existing coverage gaps — verified red-tolerant on the parent commit's `screenWith` shape; report-only row). The two inline FQCNs named by the finding's conversion note (`instanceof RecommendationsFailedMsg` arm and the dismiss callback return type) are normalized to the imported short names. No user-visible strings or Lang keys changed. phpstan src (4) and tests (5) logs byte-identical to the parent; phpcs warning set identical (2 pre-existing LineLength).

- `SubtitleVttLoadedMsg` no longer carries a fictional in-band error arm — narrowed to `WebVtt|null` with a promoted public readonly `$captions` prop, the dead `getError()`/`getCaptions()` accessors deleted, and VTT fetch/parse failures continue to surface out-of-band as `ShowToastMsg` exactly as before (covers phlix-console-msg-010).

- The Federation shares and Shared-with-me "action done" toast messages now document their real trust contract in the code: each carries an app-supplied sentence, never raw server prose, and server text must pass Coerce::str/Sanitize at the DTO boundary. Docblocks only — no behavior change. (phlix-console-msg-011)

- Made the Cast screen's discovery-failure state real: `discoverCmd()` now carries a rejection arm that maps a failed device fan-out to `CastDevicesFailedMsg` (curated error sentence + live `r` retry) instead of letting total failure escape — a fan-out that explodes synchronously (a dead transport layer throws before the fan-out exists, which a raw throw would leak past the command without ever becoming a Msg) is normalized into a rejected promise and lands in the same honest error state. The per-backend fault tolerance is unchanged: partial outages still resolve to empty slices and the picker's "no devices / r to rescan" placeholder. The test now drives the whole path through `init()` with a dead-transport double instead of hand-constructing the message, so emit→handle is exercised (phlix-console-msg-012)

- Internal message-name grammar pass (part 1 of the message-rename series): `MostWatchedFailedMsg` is now `BrowseMostWatchedFailedMsg` (pairing with `BrowseMostWatchedLoadedMsg`), `TranscodingLoadFailedMsg` is now `TranscodingFailedMsg` (retiring the lone `*LoadFailed` compound), and `SubtitleSearchResultMsg` is now `SubtitleSearchLoadedMsg` (restoring the Loaded/Failed pairing with `SubtitleSearchFailedMsg`). New `ShufflePlayMode` backed enum declares the two documented shuffle modes (`shuffle`, `single`) for the shuffle result carrier to be constrained to. No user-visible behavior change. (S-msg-13 [phlix-console-msg-015])

- Internal message-name grammar pass (part 2 of the message-rename series): `LoginSucceededMsg` is now `LoginDoneMsg` and `HubPairingPollSucceededMsg` is now `HubPairingPollDoneMsg` (retiring the `*Succeeded` outliers against the `Done` grammar; the sibling `HubPairingDoneMsg` is unchanged), and `ShufflePlayMsg` is now `ShufflePlayDoneMsg` with its `$mode` member constrained from a raw string to the new `ShufflePlayMode` backed enum (`Shuffle`/`Single`) via a boundary-parse `fromWire()` that defaults unknown wire values to `shuffle` (the `ShuffleResult` DTO keeps its string `mode` as the wire mirror). Nine carriers (`FavoritesLoadedMsg`, `BrowseFavoritesLoadedMsg`, `CastActionDoneMsg`, `CastActionFailedMsg`, `PlayerReadyMsg`, `PlayerPrepareFailedMsg`, `RegisterSucceededMsg`, `RegisterFailedMsg`, `DownloadCompleteMsg`) gained grammar-exception docblocks recording why they sit outside the rename sweep, each pointing at the S-msg-18 harness grammar arm and its allowlist. No user-visible behavior change. (S-msg-13b [phlix-console-msg-015])

- Property-name conventions: one word per concept across `src/Msg` (phlix-console-msg-016, S-msg-14). Poster cell identity is `$marker` everywhere (renamed `$ansi` in PosterLoadedMsg, GridPosterLoadedMsg, BookDetailPosterLoadedMsg, PhotoImageLoadedMsg); Open-command carriers use `$mediaId` (renamed `$id` in OpenDetailMsg, OpenBookMsg, OpenAudiobookMsg); the error carrier is `$reason` (renamed `$message` in 17 non-admin classes: Cast/Collections/Federation/InviteLinks/Parental/Playlist*/SharedWithMe/Stats/Transcoding families). ShowToastMsg keeps `$message` (toast text, not an error reason) as a documented exception; Admin* carriers mirror hub-side port names and stay `$message`. Convention recorded in `.claude/rules/msg-property-names.md`. Measured census after the sweep: 53 non-admin `public string $reason` declarations (33 existing + 17 renamed here + 3 sibling families), 1 `$message` survivor (ShowToastMsg), zero `$ansi`/bare-`$id` in the touched families.

- Every non-admin `src/Msg` file now carries the house `@copyright 2026 Joe Huss` / `@license MIT` header block, and a new static guard (`tests/Unit/Msg/HeaderGateTest`) enumerates the catalogue and fails any future message file that opens without it. [S-msg-15] (phlix-console-msg-018) Why: 203/205 non-admin Msg files carried the block while two opened `<?php` straight into `declare` — a norm deviation no gate watched for, caught only by the third independent review count; the InitMsg half was settled deleted by S-msg-05, and the Admin* family stays out of the gate's scope (finding raised inside the non-admin msg group; admin files carry the block today but belong to the admin lanes' file set). What: restores the header on `StatsLoadedMsg.php`; the gate asserts `@copyright` and `@license MIT` within each file's first 12 lines, both censuses non-empty so a drifted glob reddens loudly instead of passing vacuous, mutation-proven (stripping a header reddens exactly the missing-file message).

- Tests now cover the 13 App-map dispatch arms that had no behavioral
  `$app->update(new XMsg(...))` call site (OpenLogin, SubmitRegister,
  RegisterSucceeded, RegisterFailed, OpenMusicAlbums, OpenPhotos,
  OpenKeyHelp, OpenRecommendations, OpenWatchHistory, OpenPlaylists,
  AddServer, RemoveServer, TrackResolved), and AppDispatchMapTest gains a
  guard requiring every mapped key to keep a dispatch call site under
  tests/ (finding phlix-console-msg-013).

- Every emitted-and-handled console message now has a behavior test on both of its red paths: handler-state pins plus emission tests that drive a failing request and assert the exact failed carrier, for the thirteen carriers the finding found untested — the detail screen's like/similar/missing-episodes failures (optimistic like reverts, foreign-id inertness, late-duplicate toast-only arm, silent drops), the browse screen's next-up rail (empty, populated, failure-clears-rail, init and refresh emissions), the player's siblings window (locate-failure toast, episode init emission) and trickplay carriers (first-scrub fetch, one-shot latch, silent failure), the admin transcoding screen's four carriers (load pair, load failure, save success with toast-and-refetch, save failure, driven through the real edit-form submit), and the syncplay nudge rate recorder. [S-msg-17] (phlix-console-msg-014) Why: the finding counted ~35 emitted+handled classes; disk re-derivation at lane start fixed the true gap at thirteen (the rest already had behavior tests, and three classes had been renamed by landed siblings), and an untested carrier is a silent-regression surface for every handler arm that reads it. What: tests only — six new/extended test files (DetailScreenTest additions, BrowseScreenNextUpTest, PlayerScreenSiblingsTest, PlayerScreenTrickplayTest, Unit/Screen/AdminTranscodingScreenTest, Unit/Screen/PlayerScreenSyncPlayNudgeTest); each emission pin was mutation-proven against its src reject/resolve arm before the lane moved on.

- The message-catalog cross-reference harness rotated to measured truth: the untested-carrier allowlist shrank from seventeen entries to the two genuinely untested admin ones, three stale entries (admin metrics, recommendation-dismiss, recommendations failures) were deleted because landed tests now mention them, five unpaired grammar stems (CreateLibraries, PlaylistAddChoices, PlaylistChoices, ThemeCatalog loaded; PlaylistCreate failed) were seeded, and the error-word cohort was trimmed to the two members that still lack a `reason` constructor parameter (the other eleven standardised onto `reason` and the shrinking-only guard convicted them). [S-msg-17] (phlix-console-msg-014) Why: the harness lists are rot-guarded in both directions — a covered class staying allowlisted and an unpaired stem never seeded each silently disable an arm — so the lists had to move with the coverage this step added, in the same commits. What: tests/Unit/Msg/MsgCatalogCrossReferenceTest.php constant bodies only; the suite-level follow-up narrowed two batch-carrier assertions so phpstan level 9 sees the toast type on the concrete message (zero new errors in any step file).

- test(syncplay): pin the SyncPlayGroupsLoadedMsg and SyncPlayMemberLeftMsg emissions behind the msg-014 roster (S-msg-17b). PlayerScreen's 'y' rooms fetch now has an end-to-end emission proof on a ready player (modal opens on the keypress, GET /api/v1/syncplay/groups armed exactly once, resolved carrier parses both list rows with the has_password->isPublic law), plus a companion gate pin ('y' before ready is swallowed unchanged). The service->screen bridge for member-left now has the same callback-emission proof as its member-joined sibling: the registered closure queues a SyncPlayMemberLeftMsg carrying the raw member id. All three pins mutation-proven (payload-empty, id-prefix, gate-void each redden their pin).

- test(msg): pin the download-complete size boundary logic (S-msg-17c). The msg-014 roster names DownloadCompleteMsg "its sizeFormatted() boundary logic included", and that sub-item was the only roster gap left after parts a+b: the delegation onto Bytes::human() (which replaced the retired private ladder that mixed 1024-steps with decimal SI names) had no boundary test anywhere, and the screen test asserted only that the toast closure fires. New tests/Unit/Msg/DownloadCompleteMsgSizeTest.php walks the ladder end to end — non-positive clamp to "0 B", the raw-integer byte arm up to 1023 B, the KiB step at 1024 with halfway rounding, the measured thousands-comma straddle (1,048,575 renders "1,024.0 KiB"), the MiB/GiB/TiB/PiB tops and the PiB unit-cap stop at 2^60 — plus a delegation-equality arm asserting message-formatted text equals Bytes::human() for every sample, which convicts any future re-fork. DetailScreenTest gains a completion-toast wording pin (size 1536 renders "Download complete: m1.mkv (1.5 KiB) saved to /tmp/m1.mkv" through the real terminal arm), fixing DetailScreen's interpolation actually calling sizeFormatted(). Mutation-proven: perturbing the ladder divisor 1024->1000 reddens exactly the straddle and ladder-tops pins (restored; src tree byte-clean). [S-msg-17] (phlix-console-msg-014) Why: size labels are user-visible text on every download toast, and a silently re-forked formatter would misstate them estate-wide with no test to catch the drift. What: tests only — one new file plus one added test in the existing screen suite; targeted gates green (new file 5T/28A, DetailScreenTest 104T/1384A, catalog harness 14T/22A untouched), phpstan tests-config clean on both touched files, phpcs delta zero vs HEAD baseline.

- `App::boot()` now points PHP's `error_log` sink at `<Config::dir()>/logs/phlix-error.log` before the first frame is built (0700 custody idiom matching the poster-cache dir; silent fallback to stderr when the path cannot be honoured). The sanctioned diagnostics sites — `SyncPlayService`, `HubRelayConsumer`, `WorkermanEventBridge`, `ExceptionSentences` — logged to stderr, i.e. directly onto the alternate-screen TUI canvas, splicing warning text into rendered frames [phlix-console-playback-030].

- Tests: `AppTest::testBootRedirectsTheErrorLogSinkOffTheTty` pins the sink into the scratch log dir after boot; `testBootLeavesTheErrorLogSinkAloneWhenTheLogDirCannotBeBuilt` pins the fail-soft guard arm; both mutation-proven.

- Watch-party playback stays true between group corrections: when the host
  echoes where the group was, the console now advances that anchor to the
  present instant (clock-offset adjusted) instead of winding the local
  playhead back to the send-time position — and a paused group is held
  exactly where the echo says, never interpolated.

- Bootstrapped the first time_ping at the position-report cadence while the estimator is untrained (self-paced by the shared `timePingAllowed()` guard, quiet once stable, the 30s heartbeat keeping sole steady-state ownership), and gated the 'Synced' badge on estimator stability — an untrained playing room now honestly reads the new 'Syncing…' status instead of claiming a clock alignment the estimator never earned; the new `syncplay.status_syncing` key shipped in all 7 catalogs the same commit (phlix-console-playback-057)

- Pinned the QA reproduction as regression tests: ten (0,0) pong frames leave the estimator untrained (the prior-era RTT admission guard plus `handleTimePong` echo validation already reject the frames — the pin stands as the acceptance anchor), a scripted wall-clock step of one year mid-round still measures the round trip at the scripted monotonic 120 ms, and `reset()` clears the pending ping anchor. No new wire codes; the `time_ping`/`time_pong` payloads keep their SPEC §4.5 epoch-milliseconds form.

- SyncPlay join is now a single-joiner flow [S-playback-07 / playback-019,
  playback-055]: the room-picker Enter no longer fires its own
  `joinSyncPlayGroup` REST call before `onSyncPlayJoined` joined a second
  time — every direct join POSTed the join rail twice. Enter emits the
  selected list row straight into the join handler, and
  `SyncPlayService::joinRoom()` is the only joiner (one REST join + socket
  connect per join). `joinRoom()` also mirrors the room into `currentRoom`
  exactly as `createRoom()` already did (optional caller-known row keeps
  identity session-authoritative), ending the joiner-side no-op of the
  GROUP_STATE label/count rebuild branch and the null `getCurrentRoom()`
  after a successful join. The overlay now shows the group's real name and
  member count at selection time instead of the `default_group_name`
  placeholder the ack-fabrication carried. Trade-off: REST-level join
  refusals (e.g. wrong password) surface through the same Cmd-channel
  failure toast as socket failures after the modal closes, rather than the
  former in-modal error line. Zero new i18n keys; one-argument `joinRoom()`
  callers are unaffected.

- HubRelayConsumer: a throwing `pending_command` handler now logs one error_log line (class + message, off-tty sink) instead of failing dark; well-formed frames whose `issued_at` is older than the documented `STALE_COMMAND_HORIZON_SECONDS` (60 s) are dropped at ingestion as stale replays; non-`pending_command` frames are dropped via a substring pre-filter before the full JSON decode (the filter only accelerates rejection — full validation still guards dispatch).

- SyncPlayService/HubRelayConsumer: the https→wss scheme inference is now case-insensitive
  (phlix-console-playback-022). Config::normalizeUrl preserves a typed `HTTPS://` base and the
  lowercasing Config::isInsecureUrl never flags it, so the old case-sensitive prefix checks
  derived plaintext ws:// for such bases — the bearer token rode unencrypted with no warning
  path firing. Both dialers now lowercase-test the prefix, agreeing with isInsecureUrl.

- HubRelayConsumer::buildRelayUrl (phlix-console-playback-046): hostless hub bases now throw
  InvalidArgumentException instead of silently dialing `localhost` with a live relay token
  (parity with SyncPlayService); the base URL's own port is preserved (a hub mapping its relay
  to a non-standard origin port is now representable); a new optional `$relayPort` knob
  (also on the constructor) overrides both base port and the 8804 default. Note for the fold:
  bin/phlix's watch construction and a persisted config key are OUT OF LOCK and unwired —
  knob honored at the consumer API surface.

- Tests: 7 new pins in WebSocketDialerTest (case-insensitive derivation on both dialers,
  insecure-warning path control, base-port preservation, hostless throw, knob precedence,
  consumer dial URL with knob); 2 superseded pins in HubRelayConsumerTest updated to the new
  contract (origin-port-ignored → honored; localhost fallback → throws). Red-first proven at
  e14e920 (8 convictions), acceptance run `SyncPlay|HubRelay|Config` green 338T/1953A.

- WebSocketDialer: wss to IPv6 literal hosts now verifies — the dialled URI keeps parse_url's brackets (`tcp://[::1]` stream syntax) while `peer_name` is canonicalized to the bare SAN form and SNI is disabled for IP literals per RFC 6066 (the name check stays enforced via peer_name); previously the bracketed peer_name could never match a certificate, so every wss dial to an IPv6 host failed closed; malformed bracketed literals are now refused at construction as deterministic argument errors, ahead of the pump guard (phlix-console-playback-071).

- The console's local `Phlix\Console\Api\SyncPlay\Messages` duplicated the
  19-type `syncplay_` wire vocabulary already declared on the estate SSOT
  `Phlix\Shared\Relay\SyncPlayDialect` (detain/phlix-shared ^0.59.0). The dup
  class is deleted; every site now imports the dialect — a server-side type
  rename lands through one `composer update`, and the wire-guard test
  (`SyncPlayEnvelopeWireShapeTest`) enumerates the SHARED class by reflection,
  so the guard covers the vocabulary consumers actually dial with. Zero wire
  changes: all 19 type strings are byte-identical to the deleted constants.

- The two console-local envelope members the dialect deliberately excludes
  (its charter is types only) move to `Framing`: `PROTOCOL_VERSION = 1` (the
  value the encoder stamps per SPEC §2) and the dispatch-only
  `LEGACY_TYPE_ERROR = 'error'` (the deprecated Tizen-style server error
  envelope, absent from the sendable vocabulary).

- `composer.json`/`composer.lock`: `detain/phlix-shared ^0.59.0` enters the
  production closure with its PSR deps (psr/clock added; psr/log, psr/container
  promoted from the dev set — the shared package needs them at prod install,
  CI runs `composer install --no-dev`). Surgical lock edit, no re-resolve;
  RuntimeRequirementsDocsTest ext-census unaffected (shared requires no ext-*).

- Wire law: no new error codes, no envelope changes; dispatch arms, error
  lanes and the `SPEC §4/§10.1` trust legs all byte-match the vendored
  contracts/syncplay vectors before and after.

- Test hardening (phlix-console-playback-010): SyncPlay receive callbacks are now pinned through the real socket `onMessage` path — the six reflection-tautology callback tests were converted to framed-message ingestion and joined by foreign-command, self-echo-suppression, fail-open, dark-drop-with-log and garbage-frame legs; the wire-shape guard now iterates every `Messages` type constant (19/19) instead of sampling six; quality-rebuild mechanics gained end-to-end pins (stop-before-spawn, one-shot pendingSeek carry and re-apply, session dup-guard, resume-floor boundary, Auto-resolves-master, no-target close-only).

- playback: exiting a PlayerScreen now owns the watch group — teardown() leaves the SyncPlay room on every exit door (pop, Esc/q, advanceTo's swap-out, the App quit chokepoints), tearing down the open WebSocket, the 30s time-sync ping, and any armed reconnect rung instead of orphaning them with a ghost membership server-side (finding phlix-console-playback-004).

- syncplay: SyncPlayService::leaveRoom() gained a REST fallback — when the GROUP_LEAVE frame cannot go out over a live socket (socket dropped or mid-dial, or the send threw/failed), the goodbye is carried by exactly one POST to ApiClient::leaveSyncPlayGroup() (first caller of the QA R-005 orphaned route), fire-and-forget after the local state clears.

- playback: a new explicit leave control L/l on the player dispatches the same goodbye (socket frame or REST fallback) and resets the SyncPlay overlay mirror to not-in-group; outside a room it is an honest no-op — the dead SyncPlayLeftMsg arm deleted at 1e7f8b0 is replaced by a key that actually leaves.

- The audio track overlay (`a`) is honest about being a viewer: closing it on a track now shows a
  localized notice that audio track switching is not available in this player instead of silently
  pinning a selection the player could never act on. Picking an external/downloaded subtitle row
  likewise discloses that the track is not available here rather than flipping captions on with
  nothing behind them. Both notices ship in all seven language catalogs.

- perf(playback): drop the synchronous scrub-decode — seekBy() no longer calls Player::frameAt() on every left/right arrow keypress; the throwaway decoder reopen+read blocked the event loop for the worst-case decode timeout and its frame (scrubPreviewFrame field + accessor, both removed) had zero renderers. Trickplay sprites remain the scrub preview. A reopen-count pin in PlayerScreenTest guards against the sync decode returning (phlix-console-playback-006)

- perf(console): opening a player no longer pays for round-trips it can prove unnecessary. The per-user playback state the server already ships is now consumed: list rows carry a nested `user_data` block (`watched`, `position_ticks`, `duration_ticks`, `progress_percent` — WebPortalRouter `attachChildUserData`), continue-watching rows carry the ticks top-level, and `ApiClient` flattens both shapes onto the `MediaItem` DTO at every shaped-media parse site. `PlayerScreen::fetchResume()` resumes straight from a DTO-carried in-progress position (ticks > 0 and below `COMPLETE_THRESHOLD`) with ZERO rail requests — regardless of the watched flag, since a re-watch re-creates the in-progress row while the flag stays set (server S438), so skipping on `watched` would discard a live hint; that dead early-exit (keyed on a top-level `watched` key the server never emits) is replaced. A row with no per-user block (unauthenticated/older-server shape) or a detail envelope without a carried position still reads the rail exactly once. The season page-hunt behind the up-next sibling window stays bounded by `PlayerScreen::MAX_SIBLING_PAGES` (16 pages x 100 covers a 1,600-episode season, past the 1,000-episode catalog noted in m36): worst-case open cost drops from 101 sequential round-trips to 17, and a current episode listed beyond the bound resolves the same empty-window `SiblingsLoadedMsg([], -1)` the exhausted-hunt path already produced. Fake-transport request-count pins exercise both paths two-sided against real server wire shapes parsed through `ApiClient` [S-playback-22 / phlix-console-playback-042, phlix-console-playback-043].

- Cast discovery now tells the truth on a total outage: when every backend leg
  rejects, the picker shows "Cast discovery failed — no cast backend answered."
  instead of the "No cast devices found" placeholder (partial outages still
  degrade to the surviving devices). Video-incapable devices (advertised
  supports_video=false) are badged "· no video" in the picker and selecting them
  is refused locally with a clear toast — no doomed POST is sent.
  [S-playback-30 phlix-console-playback-033/034]

- Cast picker: Enter carries an in-flight lock so double-Enter during a round-trip POSTs /cast exactly once; a session left playing by Esc/q is badged " · live" on its picker row and Enter re-enters the transport instead of spawning a second session; q exits the transport like Esc [S-playback-31 / phlix-console-playback-035, phlix-console-playback-058]

- Signal/Ctrl-C/quit-command exits now drain the final watch reports before tearing anything down: a live PlayerScreen fires its exit batch (last progress heartbeat + session-end DELETE) and a playing AudiobookSession saves its position on every quit arm — the pause/stop asymmetry closed, so a quit no longer leaves the server session open or drops the un-throttled progress delta.

- The music playhead now follows real time instead of tick counts: MusicSession derives its position from monotonic hrtime deltas anchored at each (re)start/resume/tick (floor +1s), so a stalled event loop catches the displayed position up rather than drifting one nominal second per synthetic heartbeat; tests drive the clock through a new constructor seam.

- Trickplay cache hits are now provably served outside the concurrency permit: the first warm hit after a process restart resolves with zero permits acquired even when the semaphore is fully saturated, so scrubbing to a cached trickplay no longer queues behind unrelated trickplay fetches (phlix-console-playback-064)

- Download progress shape closed (findings phlix-console-playback-007): completed the
  delete-and-document branch. docs/clients/console.md Downloads section now records the
  truth — terminal-notice-only, fire-and-forget: busy marker while in flight, exactly one
  toast at the terminal, no progress stream, no cancel key, and navigating away does not
  stop the transfer. (The trio deletion itself landed under phlix-console-msg-002
  @e1cc3abd; this step adds the missing docs currency and the pins.)

- Tests: DetailScreenTest pins navigation-away-cancels-nothing (Escape dispatches only
  navigate-back, the chain still reaches its terminal, and delivering it after leaving
  releases the marker and toasts) and the shape-absence extinction pin (the three deleted
  progress carriers are class-exists-false and have zero references anywhere under src/);
  DownloadServiceHardeningTest pins the durable unobserved completion (full body lands
  with no observer attached until after it settles) and that the progress seam never
  fires.

- Publish reserve [playback-024]: the completed tmp is now renamed to the first
  free version of the target name (`show.mp4` taken → `show (1).mp4`, up to
  `DownloadService::MAX_NAME_VERSIONS`). Renaming onto an existing path was a
  silent data loss on POSIX and a hard EEXIST death on Windows; neither shape
  can occur now — the destination is vacant by construction. A target whose
  whole version ladder is taken is refused before anything is consumed, and the
  `DownloadResult` reports the path/basename actually published.

- Boot sweep [playback-025]: `DownloadService::sweepInterruptedTemporaries()`,
  called from `App::boot()`, removes interrupted-download fragments left by a
  crashed process (crash between tmp fopen and rename previously littered
  `<name>.tmp.<16 hex>` files forever). Custody-tight: only the exact mint
  shape older than one hour (`STALE_TMP_MAX_AGE_SECONDS`) is removed; finals,
  young fragments (live siblings), unknown-mtime files and look-alikes outside
  the shape (`notes.tmp.pdf`) are never touched.

- Tests: red-first coverage for the POSIX clobber arm and a Windows EEXIST
  rename emulation arm, the version-exhausted refusal, the sweep age boundary
  and shape custody, and the boot wiring.

- Downloads that hit a redirect without a target (a 302 missing its Location) now fail with a clear message instead of saving the redirect stub page as your media.

- A server response that cannot be streamed is now fully closed when the console refuses it, so refused downloads stop leaving the connection open.

- The stalled-download watchdog no longer re-arms a timer for every received chunk — same stall rule (timeout from the last data), far less event-loop churn on large downloads.

- Localized the playback surface: `PlayerScreen`'s preparing/transcode lines now read from the catalog (`player.preparing`, `player.transcode_progress` with a named `{percent}` token), the SyncPlay toast prefix migrated from literal concatenation to the parameterized `player.syncplay_error` line (`SyncPlay: {message}`, with French spacing), and `CastScreen`'s searching/no-device frames, `(unnamed)` table cell, transport state words and hint rails joined the catalog (`cast.*`); every non-English locale carries real translations (phlix-console-playback-012)

- Closed the SyncPlay unknown-code display passthrough: server error text is now log-surface only and unknown codes render the localized generic `syncplay.unknown_error` line at the UI; the `websocket_error`/`websocket_connect_failed` toasts (including the TLS escape-hatch hint) keep their diagnostics on the `error_log` surface (phlix-console-playback-012)

- Localized the SyncPlay member display defaults: the status `Ready` line, the local member's `You` label (`syncplay.you`) and the anonymous display name in `SyncPlayUser::fromArray()` (`syncplay.anonymous`); the `member_name` join-payload fallback stays wire-English as server payload (phlix-console-playback-076)

- Player: the v / a / S / C presses on an empty ladder, empty audio list, empty subtitle list, or chapterless markers payload now answer with a localized "Nothing available for this item." toast (`player.nothing_available`, all 7 catalogs) instead of a silent swallow; the `?` overlay's Player roster gains assertion tests for s/o/v/w/y/z plus a drift guard that reddens when PlayerScreen binds a key with no roster row [S-playback-42 / phlix-console-playback-037, phlix-console-playback-038]

- i18n: the hardcoded-string guard now scans the playback fleet — the `src/Api/SyncPlay` transports and service, the `src/Api/Cast` backends, the `src/Audio` sessions, the `src/Download` fleet, the `SyncPlayErrors` mapper and the three playback `src/Ui` widgets (21 files, `$playbackFiles` derived-census-exact per `tests/Docs/I18nGuardScopeTest.php`, closing the finding that the pinned list left the whole playback group outside CI's catch); 38 disclosed ratchet keeps (log-only diagnostics, developer-facing throw-arm prose, connection detail feeding the generic localized toast, wire payload tokens, brand names) and 9 protocol tokens joined `$knownTechnical` [S-playback-43]

- docs/i18n.md: guard-scope, CI-checks and Guard Keeps ledger updated to the measured 97-file / 160-keep tip state; the out-of-scope `src/Ui` fleet restated at 30 files / 58 instances after the three playback widgets enrolled [S-playback-43]

- DetailScreen: every per-item message arm now validates the originating media
  id against the screen's own id and drops mismatches — a response started by a
  detail screen stacked below the top one (More Like This navigation during an
  in-flight fetch) can no longer overwrite the shown item, apply foreign
  ratings, revert an unrelated optimistic toggle, store a foreign missing-
  episodes report, or fire stray shuffle/download toasts (fixes
  phlix-console-screens-001). The FavoriteToggleFailedMsg,
  WatchedToggleFailedMsg, LikeToggleFailedMsg and RatingSetFailedMsg payloads
  gained the mediaId field their success twins already carry; fetchRatings
  stamps the requested id onto MediaRatings at the request boundary since the
  server envelope omits one.

- DetailScreen: ratings and "More Like This" are no longer gated on poster
  availability — an item with a null, empty, or unfetchable poster URL now
  still dispatches and renders its ratings and similar-items sections; only the
  hero fetch itself is skipped when there is no artwork (fixes
  phlix-console-screens-002).

- DetailScreen: optimistic toggles now carry per-kind pending slots
  (`favoriteRevert`/`watchedRevert`/`likeRevert`, null = none pending) instead
  of one shared `previousItem` snapshot that favorite/watched/like presses
  clobbered each other through. A double press of the same kind while its
  request is in flight is ignored (no second optimistic flip, no second
  request); presses of different kinds stay independent, and a late failure
  for one kind can no longer revert or resurrect another kind's state. Success
  arms apply the authoritative server echo (isFavorite/isWatched/likeLevel
  from the message) even when it contradicts the optimistic flip; failure arms
  revert only their own kind's flag from their own slot (fixes
  phlix-console-screens-024).

- DetailScreen: in-flight toggles render a pending marker in the meta line —
  `♥…`/`✓…`/`👍…`/`👎…` — so a slow server no longer looks like a dead key;
  the marker clears on the confirming echo or when a failure reverts the flip.
  Reopening the rating picker while a rating save is in flight is now blocked
  like the toggle kinds, and a fresh load clears all pending slots so stale
  in-flight flips cannot survive a navigation.

- DetailScreen download UX: in-flight busy marker shown in the actions row while a download chain runs, repeated presses are ignored (no stacked chains or duplicate toasts), and the item's own terminal complete/fail message releases the marker; foreign terminal messages keep it [phlix-console-screens-023]

- DetailScreen download service is built once in the constructor instead of a lazy getter that mutated `$this` outside the update path [phlix-console-screens-023]

- DetailScreen `C` (cast) without a stream URL now shows the no-playable-source notice exactly like `p`, instead of silently doing nothing [phlix-console-screens-030]

- Download busy-marker release covers the whole chain: a rejection on the signed-URL fetch leg (network failure, 404, 5xx) or on the download leg now resolves to the screen's terminal failure message, so `downloadBusy` can never strand and `d` cannot be permanently dead-keyed; an auth rejection releases the marker before the session-expired navigation [phlix-console-screens-023]

- S-screens-05 (15265aa9b30f50358840f7922f2bc7a4ba9017de): extracted the DetailScreen.update() message chain into per-family handlers and split the DetailScreen.handleKey() leaf chain and BrowseScreen.handleRailsKey() rail chain into per-family handlers. Behavior-neutral move of existing key and message bindings; the visible change in release notes terms is that unhandled-instance handling remains identical.

- S-screens-05b (d3326047eb59accd128bac60cbe7aaf81de8ad5b): completed the S-screens-05 router split on the ServersScreen half — the handleKey() leaf chain now dispatches through per-family handlers (navigation / switch / refresh / add / remove) and view() through viewAddForm()/viewServerList() with per-row formatting extracted to serverListRow(). Behavior-neutral move of the existing key bindings; visible change in release-notes terms: none — unhandled-key handling remains the same no-op return.

- Typed-confirm gate + in-flight busy guard on invite-link revoke, federation-share revoke and server remove (screens-006)

- Give failed rail and shuffle messages real consumers: BrowseScreen now surfaces `FavoritesFailedMsg` (error state with `R` retry, instead of the silent fall-through that let the empty welcome arm claim "No libraries yet." over a failed leg), its continue-watching and per-library media reject legs toast instead of resolving null, and LibraryScreen consumes `ShufflePlayMsg`/`ShufflePlayFailedMsg` with the same success/failure toasts Browse and Detail already use. [S-screens-09, finding phlix-console-screens-017]

- [review console__screens-019] SearchScreen scroll-page failures no longer leave a
  permanent hole: a failed page rewinds the dedup window (scrolling back refetches),
  surfaces a partial-error disclosure on the results line, and is retryable with 'r'
  (whole-frame errors gained the same retry). LibraryFailedMsg now carries the query
  generation and the failed window, so a superseded query's failure can never paint
  over the current one.

- [review console__screens-020] Load-more failures on the paged galleries no longer
  replace the loaded content: PhotosScreen and MusicScreen keep their grid/table,
  disclose the reason inline (header/hint line, mirrors the SearchScreen idiom from
  S-screens-10), rewind the dedup window so scrolling back refetches the hole, and
  queue the failed window for an 'r' retry. Every error frame now arms 'r': the
  whole-frame states of Photos/Music, and CollectionsScreen/InviteLinksScreen via the
  RetriesFailedLoad trait (InviteLinks' failed-list message had promised a retry it
  never had). Modifier chords stay inert on all retry arms [M-CONSOLE-65], and the
  RecoveryAffordances census roster grew from five message-driven screens to eight
  (photos, collections, invite links).

- PhotosScreen grid window: a later page now updates the grid via `withTotal()` and fills only the indices that arrived, so the cursor and already-decoded covers survive paging (the old per-page full rebuild dropped the pointer to 0, blanked loaded cards to skeletons, and re-queued every visible cover for a fresh decode); unloaded slots render as the seam's own skeleton cells instead of stamped placeholder cards; the first window is seeded from a full rows×cols screenful (with overscan) instead of a rows-only estimate; Enter on an unloaded slot re-issues that slot's covering window instead of silently vanishing [phlix-console-screens-009, phlix-console-screens-021]

- **Poster-grid sweep/ownership protocol extracted to a single source: `Phlix\Console\Screen\GridSweep`.** The window ledger (`requestedRange` + dedup via `needsFetch`), the rewind-on-failure target ([phlix-console-screens-020] dispatch law), the parked retry window, the generation counter with null-carrier pass-through ([phlix-console-screens-025]), the digest map with keyed sparse writes ([phlix-console-screens-027]), splice/grid-reset digest trims ([phlix-console-screens-026]) and the release-all-except keep-set derivation all lived as hand-copied protocol in seven grid screens that were already diverging. `GridSweep` is an immutable value-object planner (static geometry: sole `CARD_WIDTH = 14`, `POSTER_HEIGHT`, spacing, `OVERSCAN`, `newGrid`/`fitCols`/`fitRows`/`windowEnd`/`fillBatch`; transitions: `withFreshWindow`/`withWindow`/`rewoundAfterFailure`/`withRetryDispatched`/`nextGeneration`; digest ops: `recordDigest`/`withoutDigests`/`withoutAllDigests`/`keepSet`/`keepSetFor`/`allDigests`; one driver: `sweepVisible`) — behavior parity was the law: each transition mirrors the converged copies' observable sequence exactly. (phlix-console-screens-012 High, part 1/3)

- **Books, Browse and Detail converged onto the planner.** `BooksScreen` replaces its `$generation`/`$requestedRange`/`$digestByIndex` trio (and per-copy `windowEnd`/`viewportCols`/`viewportRows`/`initialWindowEnd` helpers) with one `GridSweep $sweep`; `DetailScreen`'s child-grid state (`$childRequested`/`$childDigestByIndex` + container-window math) becomes one `GridSweep $childSweep`, keeping Detail's own hero-keep-set order and no-trim splice divergence; `BrowseScreen`'s rail digest map becomes a digest-only `GridSweep $digests` (no window/generation invented for rails — screens-012 measured they never had one), and its duplicated `CARD_WIDTH`/`POSTER_WIDTH` literals now share the planner's geometry. The whole-7 `CARD_WIDTH` convergence completes with parts 17b/17c (Library/PhotoAlbum/Photos, then Search).

- **New tests:** `GridSweepTest` pins the planner's laws directly (window seed, rewind-shift incl. re-request-same-window, failure rewind parking + retry dispatch clearing, fetch dedup across repeated sweeps, generation `isCurrent` null-carrier rule, sparse-key digest writes, splice/reset trims, keep-set visibility scoping, batch-fill emptiness); `GridSweepParityTest` keeps the protocol at source level — planner-private `CARD_WIDTH = 14`/generation/window fields, converged screens free of copied protocol (and citing the planner), and a census confining the remaining grid literals to the documented pending roster. The `ScreenConcernSingleSource` ratchet baseline was rotated from measured red: it already carried fifteen pre-existing families, eight vanished pins and fourteen drifted hashes at `04f91eb` (admin/Photos/Search cohorts from landed steps) — the re-pin records the current state and names the follow-up owners.

- **Library, PhotoAlbum and Photos converged onto the `GridSweep` planner (part 2/3 of S-screens-17).** `LibraryScreen` replaces its `$generation`/`$requestedRange`/`$digestByIndex` trio (and `initialWindowEnd`/`viewportCols`/`viewportRows` copies) with one `GridSweep $sweep`: query-generation bumps and digest trims flow through `nextGeneration()->withoutAllDigests()->withFreshWindow(...)`, the cursor sweep through `sweepVisible`, splice clears through `withoutDigests`, poster records through `recordDigest`. `PhotosScreen`'s full retry protocol (parked hole window, rewind-on-failure, hole refetch, whole-frame retry) becomes planner transitions (`rewoundAfterFailure`/`withWindow`/`withRetryDispatched`/`withFreshWindow`), its public `requestedRange()`/`retryWindow()` test seams now delegate to the sweep, and the cursor-out-of-window fetch law is preserved verbatim on top of the planner's window bookkeeping. `PhotoAlbumScreen`, which never had window or generation state, adopts a digest-only `GridSweep $sweep` (keep-set release + `fillBatch` + `recordDigest`) — no window/generation invented for it, mirroring Browse's rail doctrine. Behavior parity was the law: every gate now reads `isCurrent(...)` (exactly equivalent to the old strict/null-carrier forms), and the targeted screen suites pin the observable sequences unchanged. The `CARD_WIDTH = 14` roster shrinks to `GridSweep` + `SearchScreen`; the `GridSweepParityTest` converged/pending rosters were rotated accordingly, and the `ScreenConcernSingleSource` ratchet baseline was regenerated from this tree's measured census (converged copies left the census; `onPoster`/`onResize`/`loadCover`/`loadVisibleCovers` re-hashed into single post-convergence cohorts). SearchScreen is the last pending carrier (S-screens-17c). (phlix-console-screens-012 High)

- Extracted BrowseScreen's rail-stack viewport logic into a new app-local `Phlix\Console\Screen\RailStack` value object: the cursor/scroll pair, the move/clamp/prepend-shift transitions, the rails-fit collapse threshold and rail-width math, the visible-rail window count, and the overscan keep-window range now live in `RailStack` as pure immutable operations (exact same arithmetic), while the screen keeps the poster-release side effect through a thin `releaseOutsideWindow()` that drives `RailStack::keepWindow()`. The rails-collapse law (M-CONSOLE-71), the shrink-sets-move-focus-home clamp (review w13L8 round-5, R5-1), and the prepend cursor-shift law each gained a single named home in the new class; behavior is unchanged and the BrowseScreen suite (91 tests) stays green unmodified. App-local first; upstreaming to the sugar-gallery component stack is a named follow-up owned by the estate lane, not this pipeline (phlix-console-screens-037)

- Closed the RailStack extraction's test side: `BrowseScreen` gains a `railScroll()` viewport seam (the scroll half now has the same public observation surface `railCursor()` gives the focus half), and `BrowseScreenTest` gains ten direct contract tests pinning the extracted value object — start-at-top, move homing against both ends of the set, the edge-only window-slide law (in-window moves leave the window alone; bottom edge slides by one; top edge homes it), clone purity, `clampTo` homing both halves into a shrunk set with its fits/empty no-op arms, `afterPrepend` shifting an off-zero focus while an un-scrolled window stays (the `scroll > 0` arm), the rails-fit threshold boundary at `RAILS_MIN_COLS`, rail-width/visible-rail-count geometry, and the `keepWindow` overscan bounds with both null arms — plus scroll-side pins on the three screen-level laws that already asserted cursors (both-ways navigation now pins window [4,5] down and [0,0] home, the prepend law pins its no-bump, the shrink-clamp law pins the window following the cursor), so the viewport logic can never migrate back into a screen file unnoticed. One misplaced-block casualty cured in passing: the `runBatch` helper docblock orphaned by the S-screens-09 insertion (917a9353-era damage, `return.phpDocType` phpstan error live at origin tip) is restored verbatim above its helper. Measured: `--filter BrowseScreen` 91→101 tests / 316→351 assertions, green unmodified elsewhere; phpstan [OK] scoped both configs; phpcs 0 errors, warning counts held at baseline (src 14, tests 46, all LineLength) (phlix-console-screens-037)

- SearchScreen backspace now deletes one grapheme cluster, not one codepoint:
  ZWJ families (👨‍💻) and combining accents (e+U+0301) leave whole instead of
  stranding half the glyph. Cut runs the shared `DisplayCells::backspace`.

- DetailScreen avatar `initials()` slices grapheme clusters via the new
  `DisplayCells::graphemes()` (the same splitter `Width` measures with), so a
  ZWJ family or regional-flag pair is one initial and an accented capital
  keeps its mark through the fold (codepoint era of M-CONSOLE-69 superseded).

- Typed-confirmation budgets on LibraryPendingAction / PlaylistPendingAction /
  PluginUpdatePendingAction ("delete"/"update") and DuplicatePendingAction
  (primary-name width) now bill DISPLAY CELLS instead of codepoints — a
  wide-glyph paste can no longer overrun the confirm line's cell budget.

- Theme gains an app-local ASCII fallback map (`Theme::GLYPH_FALLBACKS`,
  12 entries written with `\u{...}` escapes so the composer files carry zero
  raw glyph bytes) next to the existing color-suppression arm, plus
  `glyphsSuppressed()`/`glyphText()` and a `resetGlyphs()` seam. The verdict
  is positive-evidence-only, mirroring the 043 colour law: a locale var that
  reads exactly `C`/`POSIX` or names an explicit non-UTF-8 codeset suppresses
  glyphs; unset/empty vars, bare tags and `C.UTF-8` keep them. `PHX_GLYPHS`
  (`ascii`/`unicode`) overrides the chain, mirroring `PHX_TERMINAL`.

- Substitution is render-time only, at the S-screens-21 choke point:
  `Chrome::frame` maps the hint before `fitHint`, and `fitHint` maps its own
  elision gap (width measured from the mapped string, budget law on the final
  string). The Unicode HINT constants across src/Screen stay — the docs
  census parses them from source — so LANG/C terminals see `Enter  open`
  instead of mojibake while every screen file is untouched.

- One hint bar: the vendored SugarCraft HelpBar now actually backs the console
  (new Ui\Help composer; screens' hand-rolled hint rows and the
  BrowseScreen::hintSegments() re-implementation are absorbed).
  [phlix-console-screens-013]

- Single hint vocabulary on the screens this wave touched (Collections,
  Playlists, InviteLinks, FederationShares, Cast, Browse, and the six catalog
  keys): 'q/Esc  back' spelled only where the handler binds both keys and
  plain 'Esc  back' where only Escape arms; the colon footer 'Esc: Cancel' is
  gone from Collections/Playlists/InviteLinks/FederationShares (space-form
  'Esc  cancel' via Help); the Enter glyph is the house '⏎' everywhere;
  CastScreen's 'Esc/q' outlier rotated to 'q/Esc'. Dual-armed screens outside
  this set that still print the bare 'Esc  back' row are pinned by a
  shrinking roster in HintVocabularyTest (BACK_ARMS_DEFERRED, 26 files,
  target empty) for the S-screens-21b back-token sweep. [phlix-console-screens-036]

- Hints compose per frame on Collections and Playlists: these two screens now
  build their chrome hint from the affordances the current state actually
  arms — empty list frames no longer advertise 'd  delete' or navigation keys
  the handlers gate off, loading frames advertise only what arms, the create
  overlay advertises '⏎  name' in the library step and '⏎  create' in the
  name step only once a name and library are both chosen, and the in-flight
  submit phase advertises nothing; the mirrored hintBar()/createHintBar() pair
  is single-sourced in the ComposesHintBars concern. InviteLinks and
  FederationShares received the vocabulary flips only — their static bars
  still advertise 'r  revoke' in empty/loading frames where armRevoke is
  inert; that 057 debt is pinned by a shrinking roster in HintVocabularyTest
  (REVOKE_ADVERT_DEFERRED, target empty) as S-screens-21b work.
  [phlix-console-screens-057]

- Hint-vocabulary debt rosters all retired to empty in `tests/Screen/HintVocabularyTest.php` (census arms now enforce stays-empty): the 26-file `BACK_ARMS_DEFERRED` dual-key sweep re-spells every trailing back hint as `q/Esc  back`, the 13-file `ENTER_DEFERRED` glyph sweep re-spells every HINT/ERROR/LABEL/FORM constant literal from the word `Enter` to the `⏎` glyph, and the ServersScreen remove-gate `Esc: Cancel` footer is extinct (`COLON_DEFERRED` empty) [phlix-console-screens-036]

- `FederationSharesScreen` and `InviteLinksScreen` no longer advertise a static `r  revoke` where the arm is inert in empty/error frames: revoke now rides a composed per-state bar (live only with a real selection and no in-flight request), sharing the new `Help::REVOKE` const so the canonical spelling stays single-source; both in-body `Esc  cancel` gate footers moved onto the bar; `ServersScreen` gains `listHintBar()` composing switch/add/refresh/remove/back per arm state [phlix-console-screens-057]

- The search box label, the add-server form's insecure-connection warning, the empty-URL refusal sentence, and the library/books/photos "Loading…" line now come from the shipped translation catalogs instead of English literals re-hardcoded beside them (phlix-console-screens-033): `filter.search_label` (with the truncation budget derived from the localized label's display width), `auth.insecure_warning` (one line, the same sentence the sign-in and sign-up forms speak), `server.invalid_url` (one catalog sentence for both empty and malformed URL submits — the wizard's and add-form's raw 'Enter a server URL.' copy retires there; the App submit chokepoint's belt guard still names its own const until the App-side adoption), and `detail.loading` (byte-identical in English). Locales that already carried these sentences now render them. Tests re-pinned to the catalog voice: `ServerScreenTest`, `ServersScreenAddServerTest`, and the add-form arm of `InsecureConnectionNoticeTest`; the `UserSentenceSingleSourceTest` census holds because the last raw home of the retired sentence is the one const it pins. (S-screens-22 [phlix-console-screens-033])

- Browse, Photos and Parental Controls screens now speak your language: titles,
  rail names, filter labels, form fields, validation messages, load-failure
  prose, hints and toasts route through the seven-locale catalog (98 new keys;
  English output is unchanged byte-for-byte).

- Search, photo albums and the photo viewer now speak your language: screen
  titles, hints, prompts, the searching state, load-failure prose, the
  retry note, the no-photos notice, the EXIF panel labels and the slideshow
  badge route through the seven-locale catalog (17 new keys; English output
  is unchanged byte-for-byte).

- Music, Audiobooks and Audiobook Detail screens now speak all seven locales: titles, hint rails, loading/empty lines, failure toasts, table headings, author/narrator attribution and the resume affordance route through `Lang::t` (`music.*`, `audiobooks.*`, `audiobook_detail.*`; 28 new keys × 7 catalogs, English byte-identical to the replaced literals).

- The console's long-tail screens — albums, artists, books and reading, cast, collections, playlists, favorites, federation shares, invite links, library, LiveTV rails, login/register, music artists, player, servers, settings, shared-with-me, statistics and history — now speak all seven locales: titles, hint rails, table headings, failure toasts, success acks, form fields, badges and banner copy route through `Lang::t` (120 new keys × 7 catalogs, 506 → 626 total; English values byte-identical to the replaced literals, so every pre-existing English pin stayed green UNMODIFIED).

- Consolidated the seven duplicated 'Could not load …' failure copies
  [phlix-console-screens-034] onto three shared keys in all 7 catalogs:
  `errors.load_failed_library` (was `audiobooks.load_failed`,
  `books.load_failed`, `library.load_failed`), `errors.load_failed_albums`
  (was the `photos.load_more_failed`/`music.load_more_failed` duplicate
  pair plus the last unwrapped raw copy, `ArtistAlbumsScreen`'s
  double-quoted `LOAD_MORE_FAILED` const — outside the single-quote
  hardcoded-guard scan, now deleted), and `errors.load_failed_favorites`
  (was the `browse.load_failed_favorites`/`favorites.load_failed`
  duplicate pair). Eight screens adopt the shared keys; every per-locale
  value is byte-copied from the copy it replaces, so rendering is
  unchanged in all 7 locales. ScreenConcernSingleSourceTest stays green
  unmodified (no DUPLICATE_BASELINE rotation needed). `docs/i18n.md` 23c
  note flipped to record the consolidation; `audiobook_detail.load_failed`
  and the per-noun `browse.load_failed_*` siblings keep their distinct
  copies.

- fix1 (docs currency): the Notes section still named the retired
  `detail.{season,episode,item}_plural` keys; the line now cites the shipped
  `_one`/`_many` pair so the plural-rule TODO prose points at real key names.

- Success toasts now carry the ratified period-less voice everywhere:
  `Playlist "{name}" created`, `Added "{name}" to the playlist`, and the
  invite-link revoke ack (`Invite link revoked`) join `Done` / `Share revoked`
  in the no-trailing-period family; the revoke ack is emitted as a success
  toast (it was an info toast wearing a success sentence).

- Invite-link copy drops wire jargon: no more literal `serverId` in the
  user-facing refusal, and the multi-hub hint says "Create one from the web
  portal instead" rather than "mint it".

- The A–Z hint is plain guidance ("sorted by name, A to Z") instead of
  "needs the name sort in ascending order".

- Shared With Me empty state is fully localized (new
  `shared_with_me.empty_heading` key replaces the raw English literal) and the
  notice now names the a/r key bindings.

- Watch History's window title/crumb uses the same phrase as its header
  ("Recently Watched"); the orphaned `history.frame_title` key is retired from
  all seven catalogs.

- Stats panel labels (`Playback:`, `Plays:`, `Completed:`, `Storage:`,
  `Items:`) moved from raw literals into catalog keys so they localize like
  `Used:`/`Cache:` already did.

- All seven catalogs (en, de, es, fr, it, ja, pt-br) rotate together;
  `scripts/check-i18n-catalogs.php` passes (631 keys, placeholders in sync).

- **i18n guard widened and pinned** — `scripts/check-i18n-hardcoded.php` now scans the
  whole converted non-admin screen group (every non-admin `src/Screen/*.php`, 68 files, plus
  `src/Ui/FilterBar.php` and `src/Ui/KeyReference.php` = 70) instead of a 4-file fossil list,
  and flags user-facing prose in **both quote forms including interpolated double-quoted
  fragments** — the previous single-quote-only detector let double-quoted display prose
  (load-more toasts, composed notification halves, multi-line type-to-confirm scaffolds) sit
  outside the net for a whole era (finding phlix-console-screens-032). Deliberate display
  keeps ride a new `$ratchetKeeps` map with a per-row disclosed reason (119 unique / 127
  flagged instances over 26 files: state scaffolds, docs-parsing hint bars,
  reflection/composed hint lines, single-source `TranslatorTest` constants,
  `ExceptionSentences` composed room tails, wire-matching tokens, log-only contexts,
  developer-prose exceptions); a new prose literal reddens the guard and a keep that stops
  matching a live literal fails it too, so the ratchet cannot rot.
  `tests/Docs/I18nGuardScopeTest.php` (new) pins guard `$files` == the derived non-admin
  census (new screens are born inside the guard), keeps-map well-formedness, and that the
  detector covers both quote forms and `T_ENCAPSED_AND_WHITESPACE` fragments.

- **docs ledger made true** — `docs/i18n.md`: the guard-scan list no longer claims a
  trio-and-a-table; the stale "several of these screens still render field labels ... in
  English" claim is replaced by measurement (every non-admin screen is catalog-routed; the
  English that still reaches a terminal inside the guarded scope is exactly the disclosed
  ratchet rows); the 636 (543/38/55) single-quote-era baseline is replaced by the widened-scan
  re-measure — Admin screens 730 flagged instances (23 files), other `src/Ui` 59 instances
  (14 files) both out of path scope — with a per-class Guard Keeps ledger; the CI-gate
  description and the wrapper script header follow.

- Centralized the AuthError → session-expired translation behind a new
  `Phlix\Console\Screen\TranslatesAuthErrors` trait
  (`src/Screen/TranslatesAuthErrors.php`) [phlix-console-screens-040]:
  the type predicate, the `auth.session_expired` key spelling, and the
  `SessionExpiredMsg` construction each now exist exactly once in the
  screen layer (`expiredKey`/`isSessionExpired`/`sessionExpired`/
  `expiredSentence`/`expiredOr`/`expiredOrNull`/`expiredSentenceOr`).
  PHP 8.3 removed trait constants, so the single key lives in
  `expiredKey()`'s return.

- Rewrote 110 auth-reject translation arms across 45 screens + `src/App.php`
  onto the choke point: 98 standard ternaries (incl. 7 nullable-fallback arms
  on `expiredOrNull` and the 2 literal-key sites), 5 key-pick/inline-toast
  arms on `expiredSentenceOr`, 3 `if`-guard arms on `isSessionExpired` +
  `sessionExpired()` (AdminRemoteAccessScreen, DetailScreen
  downloadTerminalMsg, ParentalControlsScreen), 1 `match(true)`-arm wrap
  (StatsScreen), and 15 union-typed reject closures kept on the
  predicate-ternary form (`self::isSessionExpired($e) ? self::sessionExpired()
  : <fallback>`) so their named `XMsg|SessionExpiredMsg` return types hold.

- Re-pinned the `ScreenConcernSingleSourceTest` duplicate-method raster from
  this tree's measured red: `armCreate 05376474e53a -> f128d393d79a` and
  `executeCreate 21ec42dcc884 -> d7a7572c7106` (both still x2; the
  Playlists/Collections byte-identical pairs predate this lane — lifting them
  into a concern trait is banked follow-up debt, not this fix).

- Rotated the `docs/dev/client-console.md` Screen-tree file-count tripwire
  90 -> 93 with the new trait; +2 of that delta is pre-existing staleness
  carried from the S-screens-25/26 waves (the tree already held 92 files at
  the base tip).

- Behavior is unchanged by design: the same translated sentence flows to the
  same surfaces. Full battery conservation: 5705 tests / 79654 assertions at
  this lane vs 5695 / 79169 at the base tip (+10 tests / +485 assertions,
  exactly the new guard suite); zero new failures — the 20 reds in both runs
  are pre-existing tip debt owned by other waves.

- Behavior: none for end users. The AuthError→SessionExpired translation shipped behaviorally in S-screens-29 (trait src/Screen/TranslatesAuthErrors.php, commit 4b44a70). This step pins the per-screen arm *behavior* that the 29 split's test group owed.

- Tests: +18 tests across 4 files (+655 insertions, 2 new files + 2 appends):
  - tests/Screen/CollectionsAuthErrorArmTest.php (new, 8 tests): all four CollectionsScreen arms — load 401→SessionExpiredMsg vs 500→CollectionsFailedMsg; delete-confirm 401→expiry vs 500→friendly composed delete; create-libraries rail 401→expiry vs 500→PlaylistCreateFailedMsg STAGE_LIBRARIES; create-submit 401→expiry vs 500→STAGE_CREATE, each with rail-shape pins (GET /api/v1/collections, DELETE /api/v1/collections/c1, GET /api/v1/libraries, POST playlists; one request per rejection).
  - tests/Screen/RecommendationsAuthErrorArmTest.php (new, 4 tests): load arm GET /api/v1/me/recommendations 401→expiry vs 500→RecommendationsFailedMsg(recommendations.load_failed); dismiss arm DELETE /api/v1/me/recommendations/m1 401→RecommendationDismissFailedMsg with reason === Lang::t('auth.session_expired') vs 500 → reason === Lang::t('recommendations.dismiss_failed').
  - tests/Screen/PlayerScreenTest.php (+2): the third nullable arm (playback-preferences, expiredOrNull) — 401 surfaces SessionExpiredMsg; 500 stays silent (empty command result, player stays ready). Markers/audio arms were already pinned (:905/:1269) and stay untouched.
  - tests/Screen/ParentalControlsScreenTest.php (+4, +3 helpers): schedules load 401→expiry vs 500→ShowToastMsg Error (not expiry, no expiry copy); delete-schedule action 401→expiry vs 500→friendly error (DELETE /api/v1/profiles/{id}/schedules/1 rail pinned).

- Honest census: AudiobookDetailScreen's three arms were already convicted by its own suite (:173/:339/:342) — no changes there. Every other composing screen's arms are pinned by own suites or by tests/Screen/AdminAuthErrorArmTest (S-screens-29 era).

- StatsScreen refresh is now gated on the in-flight loading flag, so rapid 'r' presses can no longer
  stack overview fetches, and every fetch is armed with a generation stamp mutated in the update flow
  (the loading write no longer lives inside the command body); a response settling for a superseded
  generation resolves to nothing dispatchable, so the newest fetch always owns the frame regardless of
  arrival order (last-writer-wins). [phlix-console-screens-048]

- `GridSweep::fitRows()` gains an optional `$extraLines` budget parameter (default 0, all existing callers unchanged): screens that render conditional rows above the grid now subtract those lines from the grid's viewport budget instead of letting them steal a row (review phlix-console-screens-022).

- `DetailScreen` missing-episodes notice is now paid for by the child grid: a typed `missingEpisodesNotice()` accessor is the single source for both rendering and `containerGridRows()`, grid creation on load, resize, and the arrival of a `MissingEpisodesLoadedMsg` all re-derive the viewport through it, so the bottom card row no longer clips against the panel border at quantization heights (e.g. 33 or 45 rows); an empty report renders no notice and reserves nothing (review phlix-console-screens-022).

- `tests/Screen/DetailScreenTest.php`: three new ListCursorViewport-style height pins — notice reserves its viewport row (2 visible grid rows before the report, 1 after, on a 33-row terminal), empty report reserves nothing, resize recomputes with the notice in place (45-row resize keeps 2 rows, not a clipping 3).

- A photo whose fetch or decode fails now shows a localized "This image cannot be displayed." notice instead of leaving the dim loading placeholder forever, making broken media distinguishable from an in-flight load; stale-generation failures stay inert and null/malformed URLs keep the original placeholder law (phlix-console-screens-056)

- Arrow-key repeat in the photo viewer no longer queues a full fetch + decode for every intermediate slide: paging now arms a short settle tick (0.15 s) and the load fires once under the final generation, mirroring the search debounce; first paint, EXIF toggle, resize and slideshow ticks keep their immediate behavior (phlix-console-screens-062)

- Scrolling the Music albums, Music artists and artist-albums lists stays smooth deep into large libraries: each arriving page now merges its own window bounds into tracked scalars instead of rescanning every loaded index on arrival (quadratic over a long scroll). (phlix-console-screens-061)

- **Table/list row views are now memoized across repaints; hub lists window to the frame.**
  The six screens that render row-per-item bodies (Audiobook detail, Audiobooks, Album,
  Shared With Me, Federation Shares, Invite Links) rebuilt every row string on every paint
  pass. New `RowMemoized` trait (key-checks every builder input; `rowBuildCount()` seam,
  mirroring the PlayerScreen chrome-memo law) caches cells keyed by a `rowsVersion` that
  advances only at the single row-data write sites; the AlbumScreen's ctor-readonly album
  never advances it, so its re-frames build zero rows. The three hub-list screens previously
  rendered EVERY item, so a long list silently stole the Chrome tail (hint/border rows lost);
  they now render a `ListWindow`-offset slice sized to `bodyHeight − lead lines` (2 lead
  unarmed, 5 with the revoke gate armed), cursor painted outside the memo. The armed revoke
  prompt also gained the missing trailing newline that glued the first list row onto the
  `Type 'revoke' to confirm:` line (a real off-width overflow at any non-empty list) —
  existing `Ansi::strip` gate assertions keep passing; only the hidden glue changed.

- Login/Register narrow-terminal input windows (S-screens-35): both auth forms now cap every sugar-forms Input at cols-7 cells (Chrome content budget cols-4 minus the 2-cell '> ' prompt and the cursor cell), so on 42-60 col terminals the typed value scrolls inside the frame instead of having its tail — and the caret — silently clipped past the right border; a live WindowSizeMsg re-aims the windows on the carried fields (values and focused field preserved; the form frozen mid-submit passes through untouched). Red-on-parent: uncapped value lines measured 42/43 cells against the 38-cell 42-col budget (tests/Screen/LoginScreenTest narrow pins; mutation re-widening the cap convicts all three).

- Made the parental-controls schedule edit atomic against server failures: the edit now creates the replacement schedule FIRST and only deletes the original once that create succeeded (it was a delete-then-create, so any create rejection — name collision, server validation — silently destroyed the existing schedule). A failed create now surfaces the server's reason as an error toast and the original schedule is untouched; a rare delete-after-create failure is honestly disclosed in the success toast ("delete the duplicate") instead of being swallowed (phlix-console-screens-028)

- Parental schedule forms no longer silently discard mistyped day tokens: unknown entries in the comma-separated days field are named in the validation error ("Unknown day: fun. Use mon,tue,wed,thu,fri,sat,sun."), the raw input round-trips back into the reopened form for correction, and accepted tokens are canonicalised to lowercase (phlix-console-screens-047)

- Schedule start/end validation now range-checks the clock: well-formed shapes like 99:99 are rejected with "Invalid start time. Use a time within a single day (HH:MM:SS)." instead of being shipped to the server, and the 100-character schedule-name limit counts characters (mb_strlen) rather than UTF-8 bytes (phlix-console-screens-047)

- Moved the four Parental*Msg message classes (ParentalActionDoneMsg, ParentalSchedulesLoadedMsg, ParentalStreamLimitsLoadedMsg, ParentalTagsLoadedMsg) from src/Screen/ to src/Msg/ with their namespace, restoring the documented placement contract in docs/dev/client-console.md (messages belong in src/Msg/) and bringing them back under the src/Msg/ ownership globs that previously under-scanned them; consumers (ParentalControlsScreen, its test) import the new locations (phlix-console-screens-066)

- `[S-screens-41]` src/Screen/CollectionPendingAction.php: aligned the immutability posture with the Playlist/LibraryPendingAction sibling idiom — `final readonly class` with public promoted constructor state and a clone-with `withTyped()` replacing the mutable-private `typed` property (and its clone-then-mutate workaround). Typed accumulation now carries the family's 6-character cap, matching the donors. Behavior at every existing call site (arm/confirm flow in CollectionsScreen, prompt echo, `getCollection()`) is unchanged; pinned by three new tests in tests/Screen/PendingActionTest.php. (phlix-console-screens-067)

- List scroll-centering consolidation audit (S-screens-42): verified all five ▶-cursor list screens (Favorites/WatchHistory/Collections/Playlists/Recommendations) hold zero residual hand-listed centering math — every window renders through the shared WindowedList trait delegating to ListWindow::offset (the finding's residual-migration premise is already-cured); added a screen-level offset() parity pin (tests/Screen/ListCursorViewportTest) that walks every selection of every branch and demands the rendered window is exactly the one ListWindow::offset prescribes for the screen's declared body budget.

- Typed shuffle-play payload: new `ShuffleResult` DTO parsed at the `ApiClient::shufflePlay` boundary replaces raw `$result[shuffled_ids]` reads in the four screen success handlers; `ShufflePlayMsg` now carries the typed result, so a degraded wire payload missing either key resolves to an empty list + `shuffle` default instead of fataling the strict message constructor [screens-051]

- The fourteen content screens that kept private `withError()` load-state copies (Music, MusicArtists, ArtistAlbums, Audiobooks, AudiobookDetail, BookDetail, Books, Browse, Detail, Library, Photos, Player, Search, Cast) now share the `LoadState` trait for the error/loading pair; the five `$loaded`-polarity list screens flipped to the canonical loading flag outright, and Cast keeps its documented mode-reset `withError` override over the shared state machine.

- Busy language unified [CON-58]: the six static-Loading frames (MusicArtists, ArtistAlbums, Audiobooks, BookDetail, AudiobookDetail, Stats) now render the shared `Lang::t` busy line plus the `Skeleton::bars` shimmer pattern with a frozen phase under NO_MOTION, matching the part-1 list screens; `StatsScreen` gained an `isLoading()` window over its fetch-state machine so the App shimmer/tick gate sees it.

- Eleven catalog keys added across all seven locales (`collections.loading`, `favorites.loading`, `favorites.empty`, `playlists.loading`, `playlist_detail.loading`, `history.loading`, `history.empty`, `stats.loading`, `stats.press_r_retry`, `music_artists.loading`, `artist_albums.loading`); the part-1 baked busy literals, the Favorites/History empty states and the Stats retry line now route through `Lang::t`.

- `recommendations.empty` lost its baked newline to a single catalog line [CON-60]; `scripts/check-i18n-hardcoded.php` dropped the twelve now-converted keep rows; the load-state duplicate-family census re-pinned from measured red (withError families 7→2 and 9→vanished; error/isLoaded/isLoading families re-walked).

- Comment-only deletes landed 28e9ea3 (BooksScreen tail orphan, LibraryScreen:717-720, PhotosScreen:576-578; FF first-attempt atop 5b8eb514).

- TRUE targeted belt at fix tip (r2 measured; fixer claim 273T/1995A RC0 was FALSE-ON-DISK and is NOT an accepted-gate figure): `--filter (Books|Library|Photos)` => Tests 297, Assertions 1189, Failures 1, Skipped 1, RC1 — byte-identical at parent 5b8eb514 (control re-run). Sole failure LibraryScreenTest::testLetterKeyUnderNonNameSortDisclosesWhy (tests/Screen/LibraryScreenTest.php:354) is a DOCUMENTED base standing red (present in the 23-name set above); fix commit is provably behavior-neutral. The false figures sit in the immutable commit body of 28e9ea3; this row is the authoritative ledger correction (r2 MINOR-2).

- Bank phantom-name + attribution errors cured in this pass per r2 MINOR-1/INFO-1 (exec-dir artifact edit, no repo change).

- **Console storage** — TokenStore and Config now write through a shared atomic JSON publisher: lock-serialized read-merge-writes (a stale writer can no longer resurrect cleared tokens or clobber a concurrent sign-in), exclusive temp creation that fails hard instead of falling through to a non-exclusive write, payloads that must encode fully and land their full byte length with fsync of file and directory before the rename, no post-rename chmod (the temp is born 0600 and the mode travels through rename), and a boot sweep of the store's own crash-leftover temps; TokenStore::clear() now honors its 'no-op if absent' docblock and creates nothing on fresh installs [S-shell-01].

- [S-shell-01 fix1 register note] Register errata from r1: the disclosed pre-existing LoadFailureSentenceTest conviction traces to f5a2214 [S-console-once-14c] as the introducer of that sentence (the carrier body's a7672ce [S-console-once-16] attribution was off by one commit — that commit touched en.php but not this string), and the exclusive-open ('x') hard-failure arm of publish() is unpinnable by test because the temp name carries random bytes (audit-verified shape, accepted at r1) [console__shell #001, r1 INFO-2/INFO-3].

- **Console config vault trust gate** — Config::dir() no longer falls back to the shared system temp dir: with XDG_CONFIG_HOME, HOME and USERPROFILE all unusable it now refuses loudly (with the remedy in the message) instead of minting a bearer-credential vault in /tmp; an EXISTING vault root must be current-user-owned and writable by nobody else or resolution fails CLOSED (never healed silently, unlike the poster cache — a credential-vault anomaly must be seen), the POSIX mode law is skipped on Windows where the claim was fiction and NTFS per-user ACLs carry custody [#022], and path building joins on DIRECTORY_SEPARATOR with trailing separators of either family trimmed from the anchor, so a 'USERPROFILE=C:\Users\me\'-style value can no longer mint doubled/mixed-separator paths. Conviction lives at vault resolution (Config::dir(), which Config::path() and TokenStore::default() route through; all production writes take the default path); an explicit caller-supplied path stays operator custody guarded by the pre-existing mkdir arms, and a non-directory planted at the vault path keeps its historical write-door error semantics [S-shell-02] [console__shell #011, #022, #023].

- [S-shell-02 fix1 register note] r1 cure (MINOR-1): the new vault trust gate made Config::dir() partial while two boot log sinks documented it as total, so bin/phlix phlixBootErrorLogSink() and App::redirectErrorLogOffTty() now belt the whole resolution+redirect arm in try/catch(Throwable){return;} — a refused vault keeps boot silent exactly as their docblocks promise; the two save-failure toast arms no longer call Config::path() inside their own catch (they route through App::safeConfigPathLabel(), which degrades the label to 'a config directory refused by its trust gate'); pins added: world-writable vault must leave the App sink untouched (ini_get('error_log') unchanged) while TokenStore::default() still refuses, and a source-walk asserts the bin/phlix sink's belt wraps the Config::dir() resolution itself. Measured: tests/Config family 106→108 tests / 293→301 assertions OK; blast gate 550→552 / 2587→2595 with zero errors and the same two foreign base-red failures (BinPhlixTest selftest .config.json.lock diff, ExceptionProseDisplayGuard ParentalControlsScreen:459 — signature-identical at pure base, untouched by the intervening tip); phpcs zero-delta vs base on every touched file (src/App.php carries pre-existing 2 errors/21 warnings at :785/:787 plus LineLength in untouched regions — named-not-chased, outside this step's contract; bin/phlix 1E/8W pre-existing and outside the CI <file>src</file> scope; new tests phpcs-tests.xml clean); phpstan level-9 src + tests config both [OK]; zero lang keys. INFO dispositions: #023-separator widening for the non-vault literal-join sites (App logs dir, bin/phlix data paths, TrickplayCache) stays a closeout documentation row, not a code change — those are operator-chosen paths, not the credential vault root; join()'s docblock now states honestly that a UNC/absolute leading double-separator collapses to one (the trim-then-glue law as built).

- Deterministic legacy `server_url` migration: the synthetic server id is now derived from the normalized URL instead of a fresh random per load, and `Config::load()` persists the migrated document immediately through the atomic writer — a legacy user who never re-authenticates keeps one stable id and roster across boots; write-back failures are disclosed loudly on `loadError` and the fossil stays intact, id-less server rows derive their id under the same law, and the false "runs once" comments now state the mechanism that carries the law [review console__shell #008].

- Load errors now carry machine codes rendered at display seams (localized toasts, `phlix doctor` prints code + sentence), corrupt config warnings also surface on the setup-wizard boot path, malformed per-server token entries are counted into a visible notice, and config+token boot notices join into one toast [review console__shell #015 #021 #037 #047]

- [S-shell-05] Bearer-token shape law + queued revocation drain (findings phlix-console-shell-038, phlix-console-shell-039). TokenBundle now validates its access token against the RFC 6750 character set at construction and accepts only the exact 'Bearer' type; wire-loaded malformed shapes throw loudly, disk-loaded malformed shapes fold into the machine-coded dropped-entries count. Unconfirmed server revocations (logout / server removal where the revoke call failed) are now queued in config.json under 'pending_revocations', drained on the next boot, surfaced by count, and kept until confirmed (401/403 treated as already-revoked). Console-local only: no wire routes, payloads, or error codes changed.

- SleepTimer: generation guard (App playTrack epoch pattern) — every `startFromPreset`/`cancel` bumps a generation counter and each tick chain captures the generation it was scheduled under, producing null (skipped dispatch) when superseded. A double start can no longer leave two live decrement chains running the countdown at double speed; the guard is internal so out-of-group callers missing an `isActive` check stay harmless. Covered by three new `SleepTimerTest` cases (superseded chain self-cancels, double start runs one second per tick, cancel kills an armed chain).

- `phlix doctor` capabilities report now qualifies every graphics-protocol claim inside tmux ("reported; tmux passthrough unverified") instead of over-reporting the outer terminal, and raw env echoes (TERM) pass through the shared `\p{C}` control-character sanitizer before printing, so an escape-sequence-bearing environment value can no longer paint control content into the doctor surface [shell-041, shell-040]

- Colour gating now rides the vendor sugar-colorprofile DetectionChain (Theme::detection() caches one verdict per process; CLICOLOR/CLICOLOR_FORCE/FORCE_COLOR/NO_COLOR honoured, NO_COLOR semantics unchanged), the Style default profile installs at the real boot gate in bin/phlix, unset/empty TERM degrades to the chain's safe ANSI profile instead of refusing `phlix run` (only dumb/unknown still refuse), and the new --force-color flag overrides the refusal while `--force-color=<value>` fails loud; PHX_TERMINAL overrides the TERM the ladder reads. Doctor's colour line names the chain's winning source.

- Theme fallback disclosure + built-in id tripwire [S-shell-10, findings 014/056]: Theme::byName() still falls back to Nocturne for an unknown id but now records it, exposing lastFallbackId()/fallbackDisclosure() — a one-line localized 'theme.plugin_only' note (new key in all seven catalogs) for the surfaces that apply a theme, so a member on a server-legal plugin theme slug learns why the console looks different; blank/unset values stay silent. ThemePaletteSoleSourceTest gains the console-leg tripwire pinning the 3-id built-in vocabulary (mirrors phlix-server BuiltInThemes::IDS and the phlix-ui presets; swaps to the shared constant when the phlix-shared/contracts upstream rider publishes it).

- **fix(console)**: the CON-3 modifier-chord choke now runs AHEAD of the palette/search/key-help gates [phlix-console-shell-024] — an Alt+':' or Alt+'/' chord can no longer open an overlay through a rune-only gate match before the choke ever sees it. The ':' and '/' predicates gained the `!$alt` rejection the '?' gate always had [phlix-console-shell-029], so chords aimed at opted-in (typed-buffer / focused-field) screens land in the screen instead of popping overlays. Ctrl-K exemption and logged-out semantics unchanged. Pinned: AppModifierChordChokeTest ordering matrix + AppPasteTest pasted-gate-rune regression.

- **docs**: docs/vendor-patches.md records two upstream report items (write-ups only, no vendor patches): sugar-core InputReader surfacing raw control bytes as plain Char keys, and paste-replay semantics belonging upstream of App::pasteAsKeys().

- Switching to an unknown server id is now a toast-only refusal: the stack the user is standing on survives instead of being wiped (console-shell-030).

- A failed track switch no longer freezes the now-playing heartbeat: the epoch supersession moved from click-time to resolve-time, so the outgoing track keeps ticking (and the bar keeps advancing) across a failed fetch; on the success path the generation still advances exactly once, at spawn (console-shell-031).

- `openAdminSection` replaced its twenty sequential arms with one `match` lookup, and an unwired admin section route now throws naming the route instead of silently no-op'ing (console-shell-032).

- App.php inline fully-qualified names shortened: `AuthUser`/`Msg`/`BootResolvedMsg` at the boot callback and `ServerEntry` (now imported) at the hub-id merge and dedupe closures (console-shell-033).

- Dead-local half of console-shell-033 verified already discharged upstream (S-shell-15): `SyncPlayModal::$maxCursor` and `ChapterList::$cursor` are consumed — no deletions needed, no files touched.

- Exit-signal teardown is now total: the `armExitSignals` handler runs `teardownForExit()` inside try/catch and `Program::kill()` in a `finally`, so a throwing teardown can no longer short-circuit the kill and leave a live loop with a stranded raw terminal; aborts are logged with class and message (console-shell-046).

- `teardownForExit()` collects failures instead of propagating the first one: the exit-report drain is guarded, every `Teardownable` on the stack (and the now-playing session) is released per-item in its own try/catch, and any failures are reported together through `error_log` as one line naming the path, the count and each `screen::teardown(): reason` — one broken teardown no longer skips the screens behind it (console-shell-007, console-shell-046).

- The hand-rolled teardown walk is unified: `replace()` and the exit arms now share one `releaseTeardownables()` delegation (the old `tearDownFrames()` duplicate is gone), keeping the whole-stack release law in a single place; the `Teardownable` interface itself is unchanged (console-shell-054).

- SyncPlayModal: the rooms list renders cursor 0 ('Create new room') plus
  rooms 1..8 (MAX_ROOMS_SHOWN); beyond that rooms are announced only through
  the '+N more' row. Both movers now clamp at the last DRAWN row instead of
  count+1, and select() refuses indices past the window — with more than
  eight public rooms Enter could join a room the user never saw, and on a
  three-room list the cursor rested on a phantom fourth position naming no
  drawn row. The dead $maxCursor local in up() is consumed by the shared
  visibleMaxCursor() law.

- ChapterList: body() previously laid out EVERY chapter row unbounded while
  dims() sized the box at rows-4 — past the cap the rows, including the
  cursor's own, were clipped off the canvas and Down made nothing happen.
  The body now windows the visible slice around the cursor through the
  app-wide ListWindow offset law; the dead $cursor local in rowLabels() is
  gone and a public dims() accessor exposes the box for tests.

- FilterBar: render() now takes the terminal width and budgets the genre
  chip strip (two-cell margin), sliding a cursor-centered window around the
  chips via ListWindow; an oversized lone cursor chip truncates, and when
  even the fixed labels eat the screen the chips yield entirely. A zero-width
  call keeps the legacy unbounded row for callers without a terminal measure.

- Width: SyncPlayModal and ChapterList overlay boxes gain the overlay-fit
  clamp min(max(MIN, min(cols-8, MAX)), max(1, cols-2)) so a narrow terminal
  is never painted past by a box whose minimum floor exceeds it.

- FilterBar: the search backspace now spells the explicit 'UTF-8' mb_substr
  encoding argument, matching SyncPlayModal — a bare call follows
  mbstring.internal_encoding, so a host with a legacy single-byte default would
  slice multibyte queries one byte at a time and leave a dangling lead byte.
  SearchScreen's backspace has since diverged by design (DisplayCells::backspace
  cluster cut, [screens-031]); the stale "same codepoint way across every text
  surface" claims in SyncPlayModal's docblock, SearchScreen's comment and the
  SyncPlayModalBackspaceTest header were rewritten to state the per-surface truth.

- Chrome::tooSmallNotice: the size sentence collapses to a short numeric form
  `cols×rows<min_cols×min_rows` when it cannot fit the cell budget (048) — at
  12 cols the sentence lost the required minimum to the ellipsis, the exact
  digits a shrunken terminal needs. Wider sub-floor frames keep the full
  sentence; no new i18n keys.

- **i18n: App shell display prose routed through the catalog [S-shell-19, findings shell-004/005]** — `src/App.php`'s user-facing literals now render via `Lang::t`: the boot connecting chrome (`boot.connecting`/`boot.connecting_body`), server roster toasts (`servers.*`, `server.save_url_failed`), settings/merge/fetch acks (`settings.*`, `boot.settings_*`), the revocation-pending notices (`boot.revocation_pending_one`/`_many` with `{count}`), the admin-gate refusal (`admin.gate_refusal`), the playback failure acks (`audio.play_*_failed`) and the `Server not found: {server_id}` toast (`servers.not_found`). The three insecure-connection spellings (border banner const, save-time toast, add-server warning) collapse onto the existing `auth.insecure_warning` catalog key; `stats.admin_required` and `palette.photos` reuse existing keys. The retired `INSECURE_SERVER_BANNER`/`ADMIN_GATE_REFUSAL`/`PLAY_TRACK_FAILED`/`PLAY_AUDIOBOOK_FAILED` consts' English values moved byte-identically into the catalogs, so default-locale rendering is unchanged (AppTest banner needles re-anchored to the catalog sentence). All seven locale catalogs gain the 17-key App-shell block (724 keys, placeholders in sync); `src/App.php` enters the hardcoded-string guard through a new `$coreFiles` group with 21 disclosed ratchet keeps (log-only lines, developer throw-arm prose, debug HUD labels) mirrored in docs/i18n.md's Guard Keeps ledger; `tests/Docs/I18nGuardScopeTest.php` pins the new group and the App-level playback sentence test re-anchors from const reflection to the en catalog carrier.

- Route widget headers, fallback labels and the SyncPlay modal title through the Lang catalog (S-shell-20, findings shell-016/017/052): 13 new keys (sidebar.title, recommendations.unknown/because_watched/match_percent, audio.tracks_header, chapters.header/row_prefix, quality.header, sleep_timer.header, subtitles.header, rating.header, chrome.cancel, syncplay.modal_title) across all seven locales; the product brand now rides as a `{brand}` parameter instead of a hardcoded literal, and the sleep-timer Cancel button uses the new `chrome.cancel` key. English renders are byte-identical to the previous literals, so all existing width and content pins hold.

- Casing law sweep over the post-rotation catalogs: `keys.row.seek_cast_fast`
  was the only value violating the `keys.row.*` table-description convention
  (every sibling starts sentence-case in each Latin catalog); upper-cased its
  first letter in en/de/es/fr/it/pt-br (ja unaffected). [phlix-console-shell-051]

- pt-br 60-col render spot-check (measured, not assumed): the fixed key-ref
  row renders 30 cells vs 60-col chrome (en: 36); the longest pt-br single
  value (`detail.hint`, 232 cells raw) passes through `Chrome::fitHint` to
  54 cells inside the 60-col budget — longer inflections elide, never
  overflow. No code action required. [phlix-console-shell-051]

- Diagnostic-surface exemption written into
  `docs/dev/client-console.md`: the metrics HUD (`App::metricsLines()`
  labels `Mem`/`Term`/`Route`/`Depth`/`Theme`/`Audio` + audio states) and
  the doctor report headers (`Capabilities::report()`) stay English by
  documented exemption — opt-in maintainer diagnostics whose bytes bug
  reports quote verbatim; the catalog sentence-casing law (standalone
  sentences/tables upper-case, mid-sentence interpolations, placeholders,
  legends, option labels lower-case) recorded alongside.
  [phlix-console-shell-053]

- testAddServerMsgAppendsAndActivatesTheNewServer: success arm asserted
  `assertNull($cmd)` (silent add); now asserts the echo toast (disclosed
  golden move).

- `Route.php` header docblock now states the current vendor contract: sugar-core persists a pushed screen's next model (`Program::persistScreenModel` via `ScreenStack::replaceCurrentModel`), so the stale "ScreenStack discards a nested screen's updated model" justification for the hand-rolled stack is retired; hosting the App's frames on the vendor stack is recorded as a deferred follow-up (review console-shell-027).
- Development dependencies upgraded: PHPUnit 11 to 12 (test suite migrated from docblock annotations to attributes), plus the rest of the Composer tree (guzzle, symfony, sebastian and phpunit components) refreshed; the `sugarcraft/*` dev-master pins are left at their locked refs. GitHub Actions (checkout, setup-php, upload/download-artifact, action-gh-release) bumped to their latest pinned majors. PHPUnit 13 is not adopted because it needs PHP 8.4 and the declared floor is 8.3.
- The locked `sugarcraft/*` dev-master fleet is refreshed to current upstream (sugar-panels, sugar-image, sugar-video, sugar-core and the rest of the chain), so the weekly Dependencies proposal is green again. Screens and modal menus drop the leading cursor-home that sugar-panels now puts on every frame (one `PanelRender` door), the video player opens in the poster grid's exact colour depth (`ansi256`/`truecolor`) now that sugar-image reports those as one `ascii` protocol plus a mode detail, and `docs/terminal-graphics.md` states the new `Mosaic::auto()` precedence.
- Favorites, Watch history, Playlists, Shared with me, Federation shares, Invite links, Recommendations and the admin Watch history, Webhooks, Duplicates and Auth providers screens now show the same animated loading skeleton as the library screens instead of a bare "Loading…" line. Set `NO_MOTION` or `PHLIX_NO_ANIMATION` to keep the skeleton still. (CON-S11 [CON-11, CON-24])
- Press `?` for a keyboard-shortcut reference for the current screen; it is also available as "Keyboard shortcuts" in the command palette. (CON-S16 [CON-17])

### Fixed


- Fixed the admin Server Restart screen crashing the client the moment the operator confirmed the restart: `restartCmd()` returned a bare closure whose value was a raw `React\Promise` promise, which the Program dispatched as a `Msg` and TypeError'd in the future-tick queue; it now rides the `Cmd::promise`/`AsyncCmd` rail like every other async screen Cmd, with dispatch-shape regression tests driving the confirmed flow through a real Program (phlix-console-admin-001)

- Fixed the seven admin rails (metrics snapshot/history/connections/routes, webhook subscriptions, auth-provider list, watch history) that re-read a `data` key after `ApiClient::decode()` had already stripped the `{success, data}` envelope — they silently resolved empty on every hosted server; each rail now consumes the post-decode payload the controller actually sends (AuthProviderController's bare `{providers: [...]}` top-level read corrected in place) [S-admin-02] (admin-002 High)

- Fixed every admin mutation that fired at the moment a key was pressed instead of when its command was dispatched: twelve admin screens (Libraries, Dlna, RemoteAccess, Settings, UserProfiles, Users, LiveTv, PluginCatalog, Plugins, Backup, Transcoding — AuthProviders already deferred) passed already-started HTTP requests into `actionCmd()` as arguments, so the profile delete, library scan, relay toggle, backup run, plugin install and their siblings hit the server during key handling — before the reducer ever accepted the command, and even when the state transition declined it. They now hand `Cmd::promise()` a deferred callable and the request starts exactly once, at dispatch (phlix-console-admin-012)

- fix(admin): pressing `r` (refresh) on the ten admin system screens (Backup, Libraries, Settings, Users, DLNA, Plugins, User Profiles, Plugin Detail, Live TV, Remote Access) no longer releases single-flight protection while a mutation (delete, toggle, scan, install, claim …) is still in flight. A new `TracksActionBusy` trait splits the two busy notions: `busy` stays the fetch flag and `$actionBusy` tracks dispatched mutations, cleared only by the action's own Done/Failed transition; input gates and the Working status note honour `busy || actionBusy`, and `r` stays an always-available refresh when the screen is otherwise idle. (review phlix-console-admin-013)

- fix(admin): tag scan-status results with their poll epoch so a stale-generation
  status can no longer arm a second tick chain. `AdminScanStatusLoadedMsg` now
  carries `pollEpoch` (issue-time tag), `AdminLibrariesScreen::onStatusLoaded()`
  drops statuses from a previous epoch before the owner-tag check, and all four
  status-fetch issuers pass the epoch at call time. Cures phlix-console-admin-014
  (a late status resolving after an action/refresh epoch bump previously doubled
  the live pollers); the promised-in-docblock epoch guard is now real.

- Hardened the display boundary against terminal-hijacking bytes: residual C0 control characters and DEL are scrubbed from every rendered file label and log row before width truncation, and `LogTail::fromArray` applies the same belt at the entry point so DTO consumers are display-safe by construction (phlix-console-admin-019)

- fix(admin): typed-confirm prompts now follow one canonical grammar — consequence sentence first, then the instruction, then the live typed echo; the confirm word renders bold via Style (zero billed cells since Width is ANSI-aware) so the token cannot collapse against apostrophes [review phlix-console-admin-054]. Mistype errors name the expected token instead of repeating the instruction ("That didn't match 'restart'. Nothing was done." on the restart rail, the same shape on the plugin-update rail) [review phlix-console-admin-029]. Every destructive y/n confirm now carries a short honest consequence sentence sized for the 100-column budget: user delete/reject/disable and the set-admin arms, backup delete and S3 upload, Live-TV tuner/recording/series-rule deletes (per section, named object), plugin uninstall, catalog-source removal, hub unenroll and subdomain release, profile delete and PIN clear [review phlix-console-admin-020]. Unknown pending-action verbs now fail loud with a LogicException instead of rendering a meaningless "Confirm action on ..." prompt (PendingAction, LibraryPendingAction, BackupPendingAction; the playlist/collection siblings are out of this step's scope). Tests: the CU-030 source-adjacency scanner is replaced by a runtime roster that asserts the quoted-word shape, bold wrap, and consequence-before-instruction order on all five typed prompts (merge, library delete-all, backup restore, restart, update); a new 100-column pin proves every prompt — with its widest word fully typed — stays inside the content budget and that a CJK-named restore keeps the whole frame within the viewport.

- Admin libraries confirmations now run through the shared `Ui/ConfirmGate`
  [review phlix-console-admin-024]: the `LibraryPendingAction` value object
  is retired and the rescan prompt joins the same single gate slot
  (`HostsConfirmGate`). Every prompt string is byte-identical — the four
  y/n sentences, the DELETE-ALL typed-word frame and the rescan confirm.
  A fired confirmation now disarms the gate (the old library-action stayed
  armed through the busy window, so a stray keypress could re-issue the
  mutation); an unknown verb fails loud at arm time instead of rendering.
  The i18n guard census was re-measured with the retirement: 71 files,
  115 flagged instances, 107 unique keep pairs (twelve library rows left
  the ledger with the VO); docs/i18n.md carries the re-measured figures.

- The reset-password reveal now honours its once-shown contract (`AdminUsersScreen`). The new password is painted ONCE on the status line with an operational instruction — "copy it now; press any key to hide it" — and the NEXT keystroke of any kind retires it (the dismissing key is consumed and never fires an action), so a revealed secret no longer lingers on the status line indefinitely; the reveal is also deliberately no longer duplicated into the transient success toast. The class, `$note` and `AdminClient::resetUserPassword` contract prose now describe the ENFORCED behaviour instead of a wish (phlix-console-admin-035).

- A reset whose success payload carries an empty `new_password` fails with a distinct sentence — "The server did not return a new password for <name>." — instead of rendering the dangling-colon "New password for <name>: " note plus a duplicated toast (phlix-console-admin-035).

- The admin create/edit password policy counts CODEPOINTS (`mb_strlen`), not UTF-8 bytes: a 4-character multibyte passphrase padded to 8 bytes is now correctly rejected by `MIN_PASSWORD = 8` (phlix-console-admin-065).

- Tests: reset reveal is pinned as status-line-only with the copy-it-now instruction and a toast-free refetch; expiry is pinned on two keystroke paths (navigation key and plain char — both dismiss with no armed action and the secret gone from the view); the empty-payload distinct failure and both multibyte boundary cases (8-byte/4-codepoint rejection, 8-codepoint acceptance) are pinned. Red-first: the four behavioural pins fail on the pre-fix code.

- Guard: `$adminFiles` 4 → 8 (alphabetical); `$knownTechnical` += the four metrics wire-stat
  chips `  req:`/`  err:`/`  user:`/`  ip:` (fixed-position technical labels, the S-playback-43
  protocol-constant class) — the widened detectors also lowered the live-tv and backup pending
  measures (93→88, 47→42). Guard scope 99 → 103 files, disclosed keeps 165 → 169.

- Guard: `$adminFiles` 8 → 10; measured emits at the commit — `(105 files, 185 disclosed ratchet keeps)` and `(931 keys, placeholders in sync)`, both RC=0.

- Guard: `$adminFiles` 2 → 4 (alphabetical); `$knownTechnical` += IEC binary unit symbols
  KiB/MiB/GiB/TiB/PiB (locale-neutral technical tokens, S-playback-43 protocol-constant class);
  5 disclosed keeps in the hint-bar class. Guard scope 97 → 99 files, disclosed keeps 160 → 165.

- fix(api): the five client-authored English wire sentences (decode fallbacks, subtitle fetch, server-switch rejection, playlist-id failure) now render through the Lang catalog with new api.* keys in all 7 locales; en values are byte-identical to the former literals so existing display pins hold [console-api-015]

- fix(api): getPlaylists coerces every row into the typed {id,name,library_id:string} triple its @return promised; non-array and id-less rows are dropped instead of reaching screens that dereference them [console-api-027]

- fix(api): setLike rejects out-of-range like levels asynchronously instead of throwing synchronously at the call site, honoring the never-throws-synchronously promise contract [console-api-033]

- fix(api): ensureRange inclusive-window off-by-one dropped page-boundary items in all seven window stores [S-api-07 / phlix-console-api-001]

- Fix: `App::saveSettings()` no longer PUTs the phantom `slideshow_interval` key to `/api/v1/users/me/settings` — the server's `updateSettings` allowlist has no column for it and silently drops it (phlix-console-once-032); the photo slideshow interval is now sent device-local only (still persisted in local Config and applied to future slideshows), and a new pin keeps every settings-PUT key within the server's accepted fields (`theme` + the six allowedFields).

- Fixed the server-initiated `TIME_SYNC` advisory jamming the watch-party clock: `handleTimeSync()` consumed the wrong legs — it required a `client_time` field the SPEC §4.5 frame never carries and fed the seconds-scale `server_time` (§4's named unit exception on the :8097 carrier) into millisecond arithmetic, shoving the offset by tens of millions of seconds, while the legs that actually carry the correction (`offset_ms`, `drift_rate`, `is_stable`) were ignored. The handler now reads the advisory legs at the wire boundary (presence-guarded, no `client_time` expectation), refuses any `server_time` outside the LW-050 epoch-seconds trust window [1e9, 4e9) whole rather than scale-dividing it into the clock, converts seconds to milliseconds exactly once at the boundary, and lands the correction on the ported §5 estimator arithmetic via the same synthesized-quad shape `processPong()` builds — the retired jam-half mutation is no longer reachable from the advisory path. A `drift_rate` leg is validated for shape only (it describes the server's clock; the client keeps its own §5 window slope). (phlix-console-once-042)

- Fixed an inbound command misclassification: every remote pause and seek previously degraded to "play" because the wire frame type never reached the command parser; the verb is now carried through, and the group-position getter finally consumes what the state handler stored.

- Fixed: host-only SyncPlay controls (sendPlay/sendPause/sendSeek) now return a typed
  SyncPlayControlResult (sent / not_host / not_connected) with a localized refusalMessage()
  instead of silently doing nothing when the caller is not the group host — a non-host keypress
  surfaces "Only the group host can do that." rather than vanishing (phlix-console-playback-001, CRITICAL).

- Fixed: HOST_ELECT ingest sanitizes elected_id via Sanitize::untrustedForDisplay before the
  isHost comparison and before forwarding it to the onHostChanged listener, so a raw control-byte
  payload can no longer asymmetrically match (or leak to the UI) against the sanitized memberId
  adopted from your_id (phlix-console-playback-050).

- Hardened the SyncPlay time-sync estimator against wall-clock steps: the class now runs two injectable clocks — the wall clock stays the offset reference (the server speaks wall time) while every interval is measured on a monotonic `hrtime(true)`-backed clock. A ping round records a (wall, monotonic) anchor via the new `stampPing()` seam, the matching pong reconstructs its receive stamp from the monotonic elapsed, the drift window slope reads per-sample monotonic stamps, and `getSampleAgeMs()` ages on the monotonic clock, so an NTP correction or suspend/resume jump can no longer poison the RTT, flatten or forge the drift slope, or make an old sample read young (phlix-console-playback-013)

- fix(console): tear the SyncPlay reconnect client down when the ladder exhausts and make the dead state visible [S-playback-06] —
  exhaustion previously fired the error toast and returned, leaving the 30s
  time-sync ping timer armed forever (capturing the service, no GC) and the
  status line stuck on "Connecting…" as if a live socket were still dialing.
  It now routes through disconnectWebSocket(): the ping and ladder timers are
  cancelled, the last socket is detached, and the room stays joined so the user
  chooses leave-or-rejoin. Dropped sockets are handler-silenced and closed at
  onClose (and at each rung dial when an errored socket still owns the slot),
  mirroring the HubRelayConsumer detach discipline; stale captured echoes stay
  inert via the existing identity guards. getSyncStatus gained the previously
  unused reconnecting arm plus a new terminal reconnect-failed state that a
  rejoin clears, and the client-generated `reconnect_exhausted` code now maps
  through SyncPlayErrors instead of passing raw English to the toast. New keys
  `syncplay.reconnect_exhausted` + `syncplay.status_reconnect_failed` across
  all 7 catalogs. Pins updated to the new (intended) behavior: an abandoned
  socket now shows closeCalls=1 and silenced handlers at the drop [phlix-console-playback-016, phlix-console-playback-017].

- Fixed silent fail-closed on plaintext-only :8097 workers: an inferred-`wss` dial whose failure detail carries a TLS signature now surfaces one honest curated error naming the escape hatch (raw detail is preserved on the rejection/log path and on later ladder rungs; the exhaustion message gains the hint when the hatch was relevant).

- fix(syncplay): WorkermanEventBridge::stop() now vacates the install seam — a watchdog-drained pump used to keep holding Worker::$globalEvent, so installOnce()'s conservative "a pump already exists" gate never re-installed and every later SyncPlay/relay dial died on the drained bridge's late-work LogicException for the life of the process (phlix-console-playback-069). The reset is identity-guarded: a bridge that does not own the slot never pulls another pump (runWatch's Select) out of it, and the drained bridge keeps refusing late work loudly. Pinned red-first by WorkermanEventBridgeTest seam re-install + identity-guard tests.

- Watch-state reporting integrity in the player ([S-playback-17], findings
  phlix-console-playback-026/027/028/029):
  - The completion latch is now screen-scoped: a quality switch (or any player
    rebuild) past the 95% threshold no longer re-fires `completeSession`/
    `endSession` against the already-reported run.
  - A failed `completeSession` still closes the server session (best-effort
    `endSession`) and now dispatches the composed batch of the follow-on
    (auto-advance) Cmd plus the "Could not mark as watched." toast — the
    advance Msg is no longer dropped and the next episode still starts.
  - The playback session id is retired the moment the complete/end chain
    settles (success or failure): the 10s progress heartbeat stops posting
    against the closed session and leaving the player no longer sends a
    duplicate `endSession`.
  - A transient `createSession` failure is retried a bounded number of times
    (3 attempts); permanent failure logs one diagnostic line instead of
    silently losing resume/watch-time reporting, and classified 403/429
    denials still surface immediately without retries.

- Subtitle track picks now do what the menu promises: choosing a track under `S` re-fetches and
  renders that track's subtitles (matched to the server's subtitle list by language and codec),
  and the `Off` row truly turns captions off — previously the selection was remembered but never
  used, and `Off` left the caption flag stuck on. (S-playback-18
  [phlix-console-playback-005, phlix-console-playback-015])

- fix(console): clamp cast position arithmetic so hostile wire ints saturate at the int boundary instead of promoting to float. Coerce gains clampedMul()/clampedAdd() (operand-bound guards, no overflow intermediate); the CastScreen position seed and seek delta, and CastClient's DLNA position_ticks scaling, now go through them — a PHP_INT_MAX-seeded position can no longer TypeError the strict property write on seek, and DLNA ticks can no longer render as scientific notation on the wire. Coerce::nint range-bounds the incoming wire value upstream (S-api-16); this closes the arithmetic tail.

- Fixed the transport seeding its seek anchor from the item's total runtime instead of the resume position: `onCastStarted` no longer multiplies runtime × 1000 into `positionMs`, keeping the device position unknown (null) until the first status poll so an arrow-press in the pre-poll window stays blocked behind the null guard rather than seeking near the end of the movie (phlix-console-playback-032)

- fix(console): gate audio playback on real companion liveness [S-playback-32] —
  starting a track or audiobook with no ffplay/mpv backend (or whose companion
  dies mid-playback) now surfaces a localized error instead of advancing a fake
  playhead: App checks `isPlaying()` after `start()` (never `hasStarted()`) and
  after every tick, freezing the clock at the last alive position, tearing the
  dead session down, and never POSTing a resume position past the death point.
  New i18n keys `audio.no_backend` + `audio.died` across all 7 catalogs.

- Fixed the Trickplay disk tier being documented but never wired: production builds now construct `TrickplayCache` through `forProduction()`, which passes a `DiskCache` over an owner-only (0700) directory under the XDG config home with a dedicated entry cap, and every persisted blob now carries a format version (`tv`) and write timestamp (`ts`) — entries older than 24h and blobs from a newer layout are refused, self-healed away, and refetched (file age was never a usable TTL because `DiskCache::get` touches mtime on every read); timestampless legacy blobs still serve under the existing host-pinning clamp, and a failed disk write can no longer strand the caller in a permanent wait (phlix-console-playback-060)

- fix(console): WatchedToggledMsg now patches the toggled item in the media/favorites store caches instead of invalidating every cached page (phlix-console-screens-063)

- **BrowseScreen 'R' no longer paints the terminal "No libraries yet." empty state during the refresh window** — the refresh arm clears `librariesLoaded`, so the interim view is the honest loading spinner until the refetched libraries leg re-answers (phlix-console-screens-004).

- **BrowseScreen 'R' resets filter state** — the watch filter returns to All and the most-watched paging offset re-zeroes on refresh, so the ♥ Favorites badge never advertises over unfiltered refetched rails and '['/']' page from the top after 'R' (phlix-console-screens-018).

- **Favorites watch-filter arm** — `matchesWatchFilter` gained an explicit `FILTER_FAVORITES` branch keeping `is_favorite` items; in-flight continue-watching/library legs landing under the favorites filter were previously matched against `!watched`, stranding unwatched non-favorites on screen (phlix-console-screens-018).

- Shared `PosterAccept` trait (`src/Screen/PosterAccept.php`) now carries the
  overlay-vs-inline poster branch documented in
  `.claude/rules/poster-placement-modes.md`; all seven card screens
  (Books, Photos, PhotoAlbum, Library, Search, Browse, Detail) adopt it instead
  of copy-pasting the mode check, and the four previously non-compliant grid
  screens (Books, Photos, PhotoAlbum) plus the photo viewer now actually paint
  overlay-mode (sixel/kitty/iTerm2) poster images instead of silently storing
  the marker as inline ANSI.

- `GridPosterLoadedMsg` producers on Books, Photos and PhotoAlbum carry the
  full four-field result (`imageId` + `digest`) from `PosterLoader::load()`;
  the update arms forward `imageId` into `onPoster()`.

- `PhotoImageLoadedMsg` gains optional `imageId`/`digest` fields (back-compat
  2-arg construction preserved); `PhotoViewerScreen::withImage()` embeds a
  layout-sized `ImageOverlay::markerBlock()` on overlay modes with a live
  placement, falling back to the marker body when the placement is gone or the
  loader is inline.

- Tests: `tests/Screen/PosterCardCallSiteTest.php` extended — structural pin
  that every card screen uses the shared trait, plus overlay-bytes /
  fallback-marker / inline behavior coverage for Books, Photos, PhotoAlbum and
  the photo viewer (findings phlix-console-screens-014, -038).

- `onPoster` digest maps on the fixed screens use key-preserving copy-assign;
  the donor-style `[...$map, ...[$index => $digest]]` spread renumbers
  integer keys, so a sparse card index stored under a positional key and its
  placement was wrongly released on the next scroll. (Donor screens keep the
  latent variant; S-screens-16 refactors those maps.)

- Fixed: count headers now inflect through the catalog — the books, photo-album,
  photos and album headers and DetailScreen's child-count line concatenated the
  raw count into an English noun ("1 books", "1 photos", "1 albums", "1 items");
  they route through `_one`/`_many` rows (`books.count_line_*`,
  `photo_album.count_line_*`, `photos.album_count_line_*`, `album.track_count_*`,
  `detail.season|episode|item_one|_many`) across all seven catalogs, the
  `detail.*_plural` scheme retires, Lang::t keys stay literal (COPY R-010), and
  NumericCopyGuardTest pins all of it [finding phlix-console-screens-008].

- Guards extended: the retired literals and jargon are now census-pinned in
  `UserSentenceSingleSourceTest` (src + all catalogs), and the new
  period-less success sentences join its named-form pins.

- fix(boot): redirect PHP's error_log sink to a file under the config dir at
  bin/phlix startup so exception diagnostics can never splice raw transport
  prose onto the live TUI canvas (stderr == render surface under the
  alternate screen); App::boot keeps its file-sink belt, the ExceptionSentences
  log-surface docblock law and the display guard now pin the venue on both
  seats, and the headless `run --selftest` HOME law is re-worded to allow the
  0700 sink dir as boot's only artifact [review console__screens-007].

- Fixed the photo viewer's EXIF panel silently clipping its right half on narrow terminals: below 56 columns (image floor 20 + gap 2 + panel 30 + chrome 4) the side-by-side join could not fit, so the EXIF view now collapses to one full-width "Label: value" line per pair instead of truncating the panel off-frame (phlix-console-screens-050)

- List screens no longer disagree about what "loading" means when an error is shown: adopting the shared trait makes a displayed error never also report loading on the converted hosts, closing the divergent re-arm paths flagged in the estate review (screens-039/058/060).

- fix(shell): the `phlix doctor` env survey now delegates recognition to the vendor's public chain-table API instead of a frozen six-variable mirror [S-shell-07] — `Capabilities::detectFromEnv()` previously hand-copied the retired probe's private env rules over TERM/TERM_PROGRAM/LC_TERMINAL/KITTY_WINDOW_ID/XTERM_VERSION/TMUX only, so nine keys the real table consults (TERM_PROGRAM_VERSION, KITTY_PID, KONSOLE_VERSION, VTE_VERSION, MLTERM, GHOSTTY_BIN_DIR, WEZTERM_EXECUTABLE, TERMINAL_NAME, ComSpec) were invisible and every vendor row update silently diverged. It now reads `SugarCraft\Image\TermDb::snapshotEnv()` + `TermDb::matchChain()` and flattens the resulting TermInfo under the vendor's Kitty → iTerm2 → Sixel precedence — mutually-exclusive flags preserved (mintty still reports iterm2 with sixel false). Side effects of the real table: an empty-but-set advertisement no longer counts (a blank KITTY_WINDOW_ID or TMUX is refused where the old getenv()!==false mirror over-reported), tmux panes that self-advertise via TERM_PROGRAM=tmux are recognized, ghostty/warp/rio/kitty-by-$TERM/contour and konsole ≥ 22.03.70 speak their table claims, and Windows Terminal (WT_SESSION) is honored by the color side while the table correctly claims no graphics protocol. Recognition still writes nothing to the terminal and flips no tty modes. Tests rebuilt hermetic: all fifteen table keys plus the eight color-side keys are pinned per test with a loud-red tripwire against TermDb::ENV_KEYS, expectations are hand-derived from the vendor rows, and a per-key sweep proves the snapshot equals the public-chain derivation (guarding against a mirror re-appearing).
- Ctrl/Alt+letter chords no longer trigger screen actions: a modifier chord is no longer treated as the plain letter key. (CON-S2 [CON-3])
- The Space bar now pauses/resumes audio on the Album and Audiobook screens (it was bound to a key the terminal never sends). (CON-S10 [CON-10])
- Poster artwork no longer leaks memory or shows the wrong image: re-searching, refreshing or
  pressing `R` now releases the superseded pictures, and a poster that arrives late for a query
  you already replaced is dropped instead of landing on a new card. (S-screens-16
  [phlix-console-screens-025, 026, 027, 044])

### Removed


- Removed dead duplicate `AdminClient::pluginUpdateInfo()` — byte-identical to `pluginUpdates()`, zero call sites (route-manifest gate dead-method debt).

- `AudiobooksStore::all()` / `fetchAllPages()` and the eager full-list caches
  (`allLists` / `allInFlight`), plus `AudiobooksLoadedMsg` — no callers remain
  (mirrors the BooksStore conversion). `page()` / `ensureRange()` stay.

- Six dead message types the app never sent or handled are gone, together with the one dangling import they left behind in the library screen, so the message vocabulary now contains only types the client actually uses — no change to how the client behaves. The features these types pointed at (incoming-shares list, palette SyncPlay entry, facets command channel) stay tracked as scope gaps for an owner build-vs-delete decision. (S-msg-01 [phlix-console-msg-003, phlix-console-msg-004])

- Delete the orphaned download-progress message trio (`DownloadAvailableMsg`, `DownloadStartedMsg`, `DownloadProgressMsg`) and their dead `DetailScreen` arms: no emitters existed, and the available-URL arm interpolated a raw signed URL into a toast. The download flow is terminal-toast-only by design — exactly one `DownloadCompleteMsg` / `DownloadFailedMsg` toast per download; the null progress-callback comment now states that posture.

- Deleted `Phlix\Console\Msg\InitMsg` and the four never-constructed init arms in `SharedWithMeScreen`, `InviteLinksScreen`, `StatsScreen` and `FederationSharesScreen` (nothing in the app ever dispatches it — `App`'s open discipline calls `$screen->init()` directly); `StatsScreenTest` coverage of the dead arm now drives the live `init()` path (phlix-console-msg-006).

- Deleted the dead `SubtitleDownloadedMsg` and `SyncPlayLeftMsg` message classes, their `PlayerScreen` update() arms, and the orphaned `onSyncPlayLeft()` handler — neither message was ever dispatched, so the arms were unreachable (the live `SyncPlayMemberLeftMsg` path is untouched).

- Retired the `LogoutMsg` alias class: `SettingsScreen` now emits `RequestLogoutMsg` directly and the duplicate dispatch-map key was removed (map 64 to 63 entries); `RequestLogoutMsg` is the single logout message.

- `PlayerScreen::selectedAudioTrack()` — the pinned-but-unwired audio selection it exposed is gone
  with the pin it reported.

- Deleting a collection or playlist now reloads the list from the server so remaining items stay visible, and the typed-confirm delete flows through a legal dispatch command (S-screens-07).

- Delete failures read as full sentences composed with the server reason
  (`Could not delete the collection: …`, `Could not delete the playlist: …`)
  instead of the clipped `Delete failed` stem.

- Deleted the 44 per-screen `private const SESSION_EXPIRED_KEY` copies and
  pruned 81 now-unused `AuthError`/`SessionExpiredMsg` imports; composed the
  trait in all 46 translating classes (45 screens + `App`).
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
