# ADR: SyncPlay port convergence — shared PHP package vs vectors-only guard

- **Status:** PROPOSED — recommendation **VECTORS-ONLY** (ratify or overrule)
- **Step:** S-console-once-53 (part 2/2 of the finding phlix-console-once-066 remedy)
- **Finding:** phlix-console-once-066 [low] — the console hand-ports the
  SyncPlay protocol in PHP (`src/Api/SyncPlay/`, 8 files + 47 DTO files in
  `src/Api/Dto/`), duplicating contracts the estate already versions centrally.
- **Contract SSOT:** `phlix-syncplay/SPEC.md` (the versioned wire contract) and
  `@phlix/syncplay` (its reference TypeScript implementation).

## Context: who speaks SyncPlay today

Verified against the estate checkouts (2026-12):

| Client | SyncPlay implementation | Convergence posture |
| --- | --- | --- |
| phlix-ui | links `@phlix/syncplay` (`github:detain/phlix-syncplay#v0.1.10`) | conformant by dependency |
| phlix-mobile-client | links `@phlix/syncplay` (#v0.1.8 pin) + own transport | conformant by dependency |
| phlix-tizen-client | links `@phlix/syncplay` (#v0.1.8 pin) + `syncplayTransport.ts` seam | conformant by dependency |
| phlix-windows-client | consumes the ui bundle (which embeds the library) | conformant by delegation |
| phlix-roku-client | hand port: `source/lib/SyncPlayManager.brs`, `SyncPlayProtocol.brs` | **ported — vectors candidate** |
| phlix-console-client | hand port: PHP `src/Api/SyncPlay/` | **ported — vectors imported here** |

Four of six clients are already converged through the versioned package
(three by dependency, one by delegation). Only the two hand ports (console
PHP, roku BrightScript) can re-diverge from the SPEC — and no mechanism
today tells them they drifted.

## Option A — extract a shared PHP package from the console port

Pull `src/Api/SyncPlay/` (service, TimeSync, Framing, Messages, DTOs) into a
versioned `phlix-syncplay-php` package that future PHP consumers pin, the way
clients pin `@phlix/syncplay`.

**Against:**
- The console is the estate's ONLY PHP client. Server/hub are PHP but are the
  PRODUCERS — they implement the server side of the SPEC and must not share a
  client library's code path; bundling the two adds a release-coupling between
  server and console with zero second consumer to justify it.
- A package with exactly one consumer is a directory rename wearing a version
  number: it adds a tag/pin/cascade ritual per change (the estate's ui-pin
  skew law makes every release a five-repo event) without removing a single
  line of duplicated truth from the roku port, which stays BrightScript
  regardless.
- The finding's "duplicates shared contracts" half is already answered by
  wire-level guards the console ships (`SyncPlayAccessVocabularyWireTest`,
  envelope-shape and bearer-carrier pins) — the DTOs mirror the contract
  registry; they do not redefine it.

**For:** a second PHP client (e.g. a future CLI watch tool or plugin host
bridge) would then have something to pin. That is the honest trigger to
re-open this option; today it is speculative.

## Option B — vectors-only convergence guard (RECOMMENDED)

Keep both hand ports, but pin them to the SPEC text with shared golden-vector
conformance fixtures: each port ships a conformance suite whose vectors are
AUTHORED FROM `SPEC.md` sections (never reverse-engineered from code), so a
port that silently re-diverges reddens a test that names its section. The
console's first layer lands in this step:
`tests/Unit/Api/SyncPlay/SpecConformanceTest.php` (§9 identity/echo/gates,
§10 reconnect/resume — the sections §7.1 already routes to ports).

**For:** zero new release ceremony; directly satisfies the finding's second
listed remedy ("import conformance tests from SPEC §9/§10 golden vectors");
scales cross-language (the same §-cited rows re-express in BrightScript, TS,
or a shared JSON fixture later without a shared-code ABI); turns drift into a
red test instead of a silent behavioral fork — the actual risk the finding
names.

**Against:** vectors detect, they don't prevent — two ports may re-implement
the same law twice; accepted cost, since they already do and Option A's
remedy is release-coupling for one consumer.

## Decision (verdict line — owner-actionable)

**VECTORS-ONLY. Do not extract a PHP package.** Ratify the SPEC-cited
conformance-vector pattern started at `SpecConformanceTest`, with a
follow-up wave lifting the §-cited rows into a machine-readable fixture under
phlix-syncplay that roku (and any future port) imports. Re-open Option A only
when a SECOND PHP consumer exists.

## Vector ledger of this first layer

Pinned (green against the console port): §9 item 2 host-only command refusals
(identity gate precedes transport) + the ungated member `playback_sync` report
arm; §9.2 ctor/stamped identity truth table incl. absent/empty/non-string
never reopening; §9.1 echo suppression scoped to COMMAND frames (play/pause/
seek) with the S294 own-echo-consumed state-report exception and fail-open on
absent `member_id`; §10.1 items 1-3 (estimator reset pristine; generation
loss drops samples/membership/outstanding ping and bumps the counter); §10.1
ping pacing truth table incl. the MAX_ACCEPTABLE_RTT loss escape and
backward-clock leg; §10.1 four-step pong ladder; §4/§10.1 advisory stamp-trust
legs (seconds band, bool attestation, numeric drift leg, int offset); §10.2
fresh-`group_state`-as-only-resume-path.

Divergence rows (pinned as the port actually behaves, named in the test):
- **Legacy echo-less pong:** §10.1 item 3 keeps the pre-echo shape valid
  within an epoch; the console refuses a pong without an echoed
  `client_time` (its producers always echo). Either side may close this —
  the vector makes the choice visible.
- **queue/transfer senders:** §9 item 2's host-only set covers
  `playback_queue` and `host_transfer`; the console has no sender for
  either (server-side gating is unaffected).

Coverage gaps this layer documents rather than fakes green:
- **Post-leave intended-membership latch** (§10.1): not ported. The console's
  voluntary `leaveRoom()` tears the socket down, so the in-flight-echo class
  has no console producer today; a stray manual frame would still adopt.
- **Stale-replay monotonic-stamp watermark** (§10.1): not ported — a replayed
  `group_state` with an older server stamp would rewind the room model.
  Primary candidate for a follow-up console step; this vectors layer is the
  guard that turns that claim into a red test when the vector is added.

## Register note — which clients these vectors could later guard

- **console** — guarded now (§9/§10 layer in `SpecConformanceTest`; §5
  estimator vectors already live in `TimeSyncTest`).
- **roku** — the strongest next candidate: the only other hand port
  (BrightScript `SyncPlayManager`/`SyncPlayProtocol`); same §-cited rows
  re-express against its module.
- **phlix-syncplay (`@phlix/syncplay`)** — the vectors are the library's own
  normative text; promoting the rows to a shared machine-readable fixture
  gives the package suite a cross-port contract mirror its browser tests
  can't self-convict.
- **mobile / tizen / windows** — already conformant by pinning the versioned
  package (windows via the ui bundle); they need no vector layer of their
  own unless a client-side port bypasses the library.
