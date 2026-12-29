# Upstream Lift Proposals

This document records the console-client's standing **proposals** to lift
general-purpose terminal-UI primitives from `src/Ui/` into the shared
SugarCraft widget layer (sugar-core / sugar-tui). Nothing here has been lifted
yet: the actual lift is cross-repo vendor work, so each candidate is proposed
here and executed later as upstream PRs plus thin console adapters — never as
a silent local fork.

Three laws govern every lift in this list:

1. **No behavior rewrite during the lift.** The vendor copy must be the
   shipped console logic (renamed/parameterized at the seams only), pinned by
   a parity table test before the console adapter is allowed to delegate.
2. **The console keeps a thin adapter.** Call sites keep importing
   `Phlix\Console\Ui\*`; the adapter forwards to the vendor widget. That way a
   vendor bump can never strand the app mid-migration.
3. **Estate precedent.** Shared widget packages already exist (`candy-*`) and
   sugar-core already hosts this layer — the same argument as the `AtomicJsonFile`
   lift proposal. Duplicated primitives drift; the
   estate has already fought width-drift and windowing-drift laws in sibling
   codebases.

## Candidates (review console-shell-028)

### L-1 `Scrubber` — timeline scrub bar

`src/Ui/Scrubber.php` renders `m:ss [████████│░░░░░░░] h:mm:ss` with chapter
boundaries as `│` ticks. The bar itself is general-purpose: progress
visualization with marker overlays, deliberately glyph-based (`█`/`░`) so it
survives monochrome / `NO_COLOR` terminals. The only console coupling is the
`Phlix\Console\Api\Dto\Chapter` parameter type — the lift replaces it with a
plain `list<{int offsetMs?, string label?}>`-style marker input (or a small
vendor value object) and the console maps `Chapter` to it inside the adapter.

### L-2 `Skeleton` — shimmer loading placeholder

`src/Ui/Skeleton.php` is a pure, stateless placeholder: a brighter band
sweeping a `░` field, rendered as a deterministic function of
(width, lines, phase, theme) with no internal state and no time source — the
App drives the animation by feeding an ever-advancing phase. That phase-in
shape is already vendor-friendly (it depends only on `SugarCraft\Core\Util\Width`
today), so the lift is nearly a move: parameterize the theme seam down to the
glyph/SGR strings the renderer needs, and any TUI hosting a loading state gets
the same sweep without copying the band-position formula.

### L-3 `Motion` — animation opt-out gate

`src/Ui/Motion.php` resolves the accessibility policy "is animation allowed"
from `NO_MOTION` / `PHLIX_NO_ANIMATION` (any non-empty value other than
`0`/`false`/`no`/`off` disables). Every animated widget in the estate needs
exactly this gate; keeping it console-local guarantees the next TUI reinvents
it slightly differently. The lift is a straight move (no console coupling at
all) plus keeping `PHLIX_NO_ANIMATION` admitted in the console's reading of
the shared gate.

### L-4 `ListWindow` — viewport offset math

`src/Ui/ListWindow.php` is the window law behind every scrolling list:
first-visible-row index keeping the selection on screen, centring on overflow,
never scrolling past the last page — the formula `Table::scrollY()` already
uses, single-sourced here so plain lists and tables cannot drift
apart. It is pure integer math with zero console types. This is the strongest
candidate: the estate's list widgets (sugar-table, sugar-navstack, panels)
each re-implement some version of the same clamp today, and drifting windowing
across them is the exact misalignment class this file was created to prevent
locally.

### L-5 `ConfirmGate` — destructive-confirm gate (review console-admin-031)

`src/Ui/ConfirmGate.php` is the canonical destructive-confirm gate: one immutable
value object plus one key-driven state machine, carrying semantics the vendored
counterpart simply does not have. `SugarCraft\Core\Undo\ArmedAction` is
single-key only — `y` plus an optional one-character locale affirmative, and
**every other rune cancels**. The gate adds the typed-word tier: a fixed app
confirmation word (never server data, with a non-empty belt on the exact-match
test), two submit postures (auto-fire the instant the word lands, or Enter-submit
with a mismatch sentence naming the expected token), codepoint-wise backspace
editing so one mistype never strands the operator, an explicit stray-key posture
(in (y/n) mode a stray key is ignored, not a cancel — the gate stays armed), a
display-cell budget that freezes the prefix on overshoot instead of corrupting
it, modifier-chord rejection (ctrl/alt chords carry commands, never text), the
precedence law that an armed gate owns the keys ahead of the screen's own
bindings, and the consequence → instruction → live-echo grammar resolved through
the catalogs. Every re-implementation cost in the console's admin surface traces
back to this primitive missing upstream; the single-grammar law that stops the
drift lives in the gate's own docblock.

The proposal is filed upstream as
[sugarcraft/sugar-core#1](https://github.com/sugarcraft/sugar-core/issues/1),
which enumerates the typed-word/auto-fire/backspace/stray semantics and the
lift constraints. Decision recorded: the lift is gated on that issue — until a
vendor copy passes the parity pin, `ConfirmGate` stays the shipped implementation
and screens keep routing through it; no forced local churn. The lift itself
follows the same three laws as L-1 through L-4.

### L-6 `Program` exit-teardown hook (review console-shell-034, UPSTREAM-002)

`src/App.php` (`armExitSignals()` + `armSignalTeardown()`, the region S-shell-024
owns) re-arms SIGINT/SIGTERM/SIGHUP/SIGQUIT itself because sugar-core owns no
stop-path cleanup hook: `stopProgram` and the `QuitMsg` arm are just
`running=false` + `loop->stop()`, and `run()`'s finally restores only the
TERMINAL. The compensation is correct today but fragile by construction — it
mirrors the shape of a private vendor method, and every app whose frames own
subprocesses must duplicate the whole ordering contract to avoid the
stranded-terminal class it guards against.

Decision recorded [seat S-shell-035, owner ruling `go` (RULINGS.tsv:228)]:
**fund upstream**. The ask is a model-teardown hook in `Program` that runs on
EVERY exit path (in-loop stop, `run()` return, and each signal disposition
including SIGQUIT) before loop unwind and terminal restore; once a vendor copy
passes the parity pin, the app deletes its arms outright — the hook is a strict
superset, so behavior only grows. `tests/TerminalRestoreTest.php` mirrors the
same failure class and moves upstream with the hook. No local rewrite meanwhile:
the arms stay the shipped implementation, and the pointer from copy to this row
is deliberately withheld because `App.php` is outside this seat's lock (the
re-arm region is S-shell-024's custody — one lane per copy). The adjacent
`Route.php` stack migration below is the same root gap seen from the other side;
one hook design resolves both rows.

### L-7 `Truncate::withEllipsis` — closed by delegation (review console-shell-034, UPSTREAM-006)

The finding's delta (an rtrim of trailing spaces before the ellipsis marker,
which `Width::clipCells` lacked) was adjudicated in the sweep that shipped
before this seat ran: since [review console__shell S-shell-034] `Truncate` is a
one-line delegate to the vendored {@see Width::clipCells()} and the local
re-roll of its guard/fits/budget arithmetic is deleted. The only disclosed
shape note — `clipCells` lets whitespace stranded at the cut ride into the
result — is the shape the extinct mb_substr family produced, so it is not a
regression. Decision: **resolved; nothing to fund, nothing kept duplicated**.
The class docblock carries the disclosure.

### L-8 `FilterBar` drive machine vs sugar-forms (review console-shell-034, UPSTREAM-007)

`src/Ui/FilterBar.php` hand-rolls a tab-cycle/focus/edit state machine while
`src/Ui/EmbeddedForm.php` — already consolidated over `Form::update()` for ten
admin screens — is "INTERIM BY DESIGN" pending the same vendor gap: sugar-forms
exposes no `Form::onSubmit()` / `Form::onAbort()` (or an `embedded()` view), and
that ask lived only in a class docblock, in NO registry file. Decision [seat
S-shell-035, ruling `go`]: **keep local with pointer**; the hooks ask is now
registered as item 5 of `docs/vendor-patches.md` so the vendor-maintenance lanes
can see it. Rebuilding FilterBar as an EmbeddedForm composition is the follow-up
once the hooks land, with the current FilterBar tests kept as the parity oracle;
doing it now would drive a second interim dialect against a vendor Form that
still cannot bubble its own resolution — exactly the speculative churn this seat
forbids.

### L-9 `Clock::format` — propose `Format::clock` upstream (review console-shell-034, UPSTREAM-010)

`src/Ui/Clock.php` renders `m:ss`, switching to `h:mm:ss` past an hour. The
vendored `Format::duration` is different vocabulary ("5m 12s"), so this is a
new-method ask, not a rewrite: `Format::clock(int $seconds): string` in
sugar-core (or a timecode value object in sugar-video). Decision [seat
S-shell-035, ruling `go`]: **fund upstream**; `Clock` stays the shipped
formatter with its pointer until the helper lands. The scrubber labels (L-1) are
the same vocabulary and should share it — every TUI with a timeline needs exactly
one such renderer.

### L-10 `Capabilities::sanitizePrintable` — propose `Sanitize::printable` upstream (review console-shell-034, UPSTREAM-011)

`Capabilities::sanitizePrintable()` is strictly stronger than the vendored
`Sanitize::controlChars()`: a byte-level CR/LF/TAB pass, a fail-closed UTF-8
repair BEFORE the regex (malformed bytes would null out every `/u` pattern), then
a `\p{C}` sweep — while the vendor misses 0x7F and all Unicode Cf format runes
(RLO, zero-widths) and has no repair-first step. The same recipe is re-expressed
in `App::dispatch`'s rune filter. Decision [seat S-shell-035, ruling `go`]:
**fund upstream** as `Sanitize::printable()`, the display-side companion to
vendor-patches items 1/2 (the input side), shipped as a NEW method rather than a
rewrite of `controlChars` — the Unicode sweep is a behavior change for existing
callers. Until the vendor method lands the console copy stands as the single
app-side filter (public and static on purpose: one filter to adopt, not private
per-call-site copies), with its pointer below; both sites delegate the day the
vendor helper exists.

### L-11 `PendingAction` family → `Ui\ConfirmGate` — in-repo lift, migration NOT complete (review console-shell-034)

Not an upstream ask: the shared layer already exists one directory over.
`Ui\ConfirmGate` is the canonical gate and its docblock claims it replaces "the
near-identical per-screen confirm VOs (the PendingAction family)". That claim is
ahead of the code. Three media VOs still hand-roll the typed-word machine —
`CollectionPendingAction`, `PlaylistPendingAction`, `HistoryClearPendingAction` —
each carrying its own `word()` (the same `Lang::t('confirm.word.delete')` one
liner, pinned twice by `word:22c80e3c9847` in
`tests/Unit/Screen/ScreenConcernSingleSourceTest.php`), its own `isConfirmed()`
with the non-empty belt, and its own `withTyped()` display-cell budget. Six
screens (Collections, Playlists, Servers, InviteLinks, FederationShares,
WatchHistory) drive those copies with `$pending->withTyped($msg->rune)` at the
key switch instead of `handleKey()`.

The copies are strictly WEAKER than the gate, not merely parallel: none of them
has `withBackspace()`, the stray-key posture, `mismatchSentence()` or
modifier-chord rejection. So collapsing them is a behavior change (a mistyped
Delete today strands the buffer; the gate would edit it back), and law 1 forbids
a lift that rewrites behavior without a parity table first.

Decision recorded [seat S-shell-035, owner ruling `go`]: **lift into this repo's
shared layer**, sequenced — parity pin on the three VOs' rendered prompts and
exact-match arms first, then fold each VO onto `ConfirmGate::typedAutoFire()`
with the entity as `payload` (the parameter type is already `mixed`, so the
`MediaItem` needs no vendor seam at all), then delete the local `word()`/
`isConfirmed()`/`withTyped()` copies and re-pin the census downward. Until that
lane runs, the VOs are kept-local and each one carries a `@see` pointer at the
gate so the duplication is intentional and census-visible. No churn in this seat
beyond those pointers: the pin comment already names this "follow-up debt …
owned by the next consolidation lane", and this row is the record of who owns it
and what blocks it.

### L-12 `PagedCache` / `SingleFlight` — sugar-async family decision (review console-api-018, seat S-api-042)

The finding: seven stores repeated one `ensureRange` ceremony around
`AsyncCache` rented with TTL disabled, and the duplication had already
materialized drift — BooksStore clamped the window end to `total - 1` while
PhotosStore did not. The seat proposed publishing `PagedCache` (window math +
clamp + epoch preemption) and a `SingleFlight` combinator in sugar-async and
adopting them everywhere.

Decision recorded [seat S-api-042, owner ruling `go` (RULINGS.tsv:255)]:
**half already shipped upstream, half stays local with the law pinned once.**

- **SingleFlight: adopted, nothing left to fund.** sugar-async already
  publishes the combinator — `AsyncOps::singleFlight()` and `AsyncCache`'s
  keyed loader dedupe ride one `InFlightMap` whose release-ordering law is
  pinned in the library. The stores adopted it under S-api-017: the
  hand-rolled Deferred maps are gone and each store keeps only its epoch
  preemption guard, which is store policy (invalidate must fence a whole
  generation's writes), not flight plumbing.
- **PagedCache: stays `RangeWindow` in this repo.** The window math is
  already single-sourced — every store routes limit and fan-out through
  `RangeWindow` (S-api-006/S-api-030) — and the clamp drift the finding
  measured resolves under the published law rather than against a vendor
  type: the two shapes are not one law. The books/audiobooks endpoints send
  no total, so those stores pass a caller-known `$total` into `ensureRange()`
  and clamp the end; the envelope-carried stores cannot know the total before
  the dial and are bounded by `MAX_RANGE_PAGES` instead. Folding both arms
  into a vendor `PagedCache` would re-run law 1 without a parity table for a
  difference that is real. This seat therefore pins the second half of the
  law once — `RangeWindow::clampEnd()` — and the two total-knowing stores
  adopt it, with `RangeWindowTest` pinning the clamp arm, the not-known arm
  and the shared law across both stores.
- **The vendor ask**: a `PagedCache` seam earns its keep only if a second
  paged consumer appears in the estate; recorded as a standing ask below so
  the census sees it, funded nowhere on this board.

### L-13 `WebSocketDialer` — the wss dial ceremony → sugar-ws-rpc (review console-playback-045, seat S-playback-037)

The ceremony is the work that turns a canonical `ws(s)://` URL into a live,
verified Workerman client socket: **URL** admission, the TLS stream **ctx**,
and the auth **carrier** (subprotocol offer or request header). Its home should
be `sugarcraft/sugar-ws-rpc`, which already owns the URL grammar as `WsUrl`.
It is not there, and the estate's three WS clients each hand-roll it — with
measurably different answers. This row is the drift note the seat names as the
console interim, and the register entry for the ask.

The three copies, measured at this commit:

| Copy | TLS posture | CA anchor | Carrier |
| --- | --- | --- | --- |
| this repo: `src/Api/SyncPlay/WebSocketDialer.php:166-199` | `verify_peer`/`verify_peer_name` true and `allow_self_signed` false written down explicitly, then **restored after the caller's options merge** (:182-184) — no caller can dial an unverified socket through this door | `PHLIX_TLS_CA_BUNDLE` (`BrowserTransport::ENV_TLS_CA_BUNDLE`, `src/Api/BrowserTransport.php:150`); env beats a caller `cafile`; an unreadable bundle throws (:190-192) | split by transport: `SyncPlayService.php:1482` offers `bearer, <jwt>` on `websocketClientProtocol`, `HubRelayConsumer.php:554` sends `Authorization: Bearer` |
| `phlix-server/src/Hub/RelayConsumer.php:1271-1313` | same two-layer form, but a **wholesale operator off-switch**: `PHLIX_RELAY_TLS_VERIFY=0` yields `verify_peer=false` + `verify_peer_name=false` + `allow_self_signed=true` (:1273-1283); its secure arm also states a `crypto_method` TLS-1.2/1.3 floor this dialer does not (:1310) | `PHLIX_RELAY_TLS_CAFILE` / `config/relay.php`, refused loud when unreadable (:1285-1302) | n/a (relay tunnel carries no auth on the upgrade) |
| `phlix-hub/src/Federation/FederationPeerManager.php:989-993` | explicit-secure with **no escape hatch by design** — its docblock (:875-877) names the server mirror as the difference | `PHLIX_FEDERATION_CA_BUNDLE`, unreadable = dial refused at plan time | its own dial plan + admission parse (:1736, :1755) |

Three env spellings of one trust anchor (`PHLIX_TLS_CA_BUNDLE` here,
`PHLIX_RELAY_TLS_CAFILE` on the server, `PHLIX_FEDERATION_CA_BUNDLE` on the
hub), and three different statements of "verification is on" — only the server
ships a way to switch it off. The console copy is the strongest — the only one
where a caller can hand in tightening material and still cannot move the floor —
which is the argument for promoting it rather than keeping it as the best of
three forks. The hub already cites the server's shape as precedent in prose, so
the duplication is deliberate and unenforced; only a shared seat ends it.

**Already upstream** (read-only survey of the `sugar-ws-rpc` checkout,
2026-12-29): `WsUrl::parse()` does the whole URL leg and more — scheme, host,
port, path and query resolved at the boundary, userinfo refused outright, the
fragment dropped per RFC 6455 §3, ports defaulted to 80/443, and bracketed IPv6
admitted strictly and stored **bare**, with `hostAuthority()` re-bracketing it
on demand. That pair is exactly this repo's phlix-console-playback-071 cure (the
dialled URI keeps the brackets, `peer_name` takes the bare SAN spelling), so the
URL half of the promotion already exists upstream and this repo simply is not
consuming it. `Transport\TransportConfig` validates subprotocol tokens and their
uniqueness, carries `withHeaders()` and a `tlsVerify` boolean, and `WsUrl`
exposes `isSecure()`.

**What the destination-side half still needs** — the ask, none of it
implementable from inside this repo:

1. **A Workerman-backed seat.** The package's only production transport
   (`Transport/WebSocketTransport.php`) is react/event-loop + ratchet/rfc6455
   with a synchronous bounded dial, and `workerman` appears nowhere in it, while
   every estate dialer constructs a `Workerman\Connection\AsyncTcpConnection`
   itself — this repo at `WebSocketDialer.php:79-144`, the server's relay at
   `phlix-server/src/Hub/RelayConsumer.php:1188`, the hub's federation leaf at
   `phlix-hub/src/Federation/FederationPeerManager.php:1736`.
   The seat must own the vendor's two-layer form — a `ws://` URI so
   `Protocols\Ws` framing resolves, then the public `$transport = 'ssl'` set
   before `connect()` — because the pinned Workerman 5.x ships no
   `Protocols\Wss` and a raw `wss://` URI throws in the constructor (this lock
   installs 5.2.4 and `Protocols/` there holds only Frame, Http, Text, Websocket
   and Ws; the class docblock's `v5.2.2` and its vendor line citations are the
   source layout that cure was written against). Either
   `Transport/WorkermanTransport.php` behind an optional `workerman/workerman`
   require, or a sibling `sugar-ws-rpc-workerman` package.
2. **A TLS-posture value object** that can express all three shapes above:
   `floor` (never-loosen — console and hub), `operator-opt-out` (the server
   relay's documented knob) and `test-tighten` (a `cafile` pin that may only
   narrow). `withTlsVerify(bool)` today models only the second, and the boolean
   is the wrong shape for the first: the console's law is that the key cannot be
   turned off, not that someone may turn it off.
3. **Context derivation from `WsUrl`** — `peer_name` from the bare host,
   `SNI_enabled` false for IP literals (RFC 6066) and true otherwise, the name
   doubling as the SNI name for hostnames and IPv4. The parts are upstream; the
   derivation is not.
4. **One CA-anchor law**: a single env spelling across the estate (today three),
   env-beats-caller precedence, and an unreadable anchor that refuses the dial
   loudly instead of degrading to the system store the operator replaced.
5. **The carrier leg with its ordering contract.** Both the two-entry
   `bearer, <token>` subprotocol offer and the `Authorization: Bearer` header
   must be armed before `connect()`, because `Protocols\Ws::onConnect()` builds
   the handshake the moment the TCP socket is established — the vendor gives no
   second chance. That is phlix-server's S237 dual-carrier law, and the estate's
   own split is that only browsers are *forced* onto the subprotocol
   (`HubRelayConsumer.php:33-37` records a PHP client choosing the header
   instead). `TransportConfig::withSubprotocols()` already validates the token
   shape; what is missing is the pre-`connect()` guarantee and the
   credential-carrier idiom.
6. **A pump precondition.** This repo's dial refuses to construct without a
   Workerman event pump (`WorkermanEventBridge::pumpOrThrow()`,
   `src/Api/SyncPlay/WebSocketDialer.php:129`), so the failure is a named
   `RuntimeException` rather than a `TypeError` inside the pump. A vendor seat
   inherits that rule or the next consumer re-rolls it.
7. **Adoption**, tracked upstream per the seat's Acceptance line: the server's
   `Hub/RelayConsumer` and the hub's `Federation/FederationPeerManager` move
   onto the promoted dialer, and the server's off-switch becomes item 2's named
   policy rather than a private array literal.

**Why this repo cannot delegate yet**: `sugarcraft/sugar-ws-rpc` is not a
dependency of this project at all — it is absent from `composer.json`'s `require`
and from `vendor/sugarcraft/`, and `docs/dev/dependencies.md` enumerates the
26-package `dev-master` chain it is not part of. Writing
`use SugarCraft\WsRpc\…` here would fail the level-9 static gate and the battery
on the spot. Establishing the edge is a vendor-sync seat (a `composer require`
plus a lock bump), which this lane's laws forbid it to run and no open queue row
carries. The seat's other named file — "then `src/Api/SyncPlay/WebSocketDialer.php`
delegates" — is therefore blocked on that edge, not on this repo's code: the
delegation is a two-line change the day the Workerman seat is installable.

**Decision recorded [seat S-playback-037, owner ruling `go` (RULINGS.tsv:274)]**:
**fund upstream**. `WebSocketDialer` stays the shipped implementation — the
estate's reference copy, not a fork to be reconciled — with its pointer in the
class docblock, and this row is the drift note the seat's Acceptance line asks
for ("Console-side interim: none beyond delegation. Until promoted, keep the
drift note in docs."). No local rewrite, because law 1 forbids moving behavior
during a lift: the day the Workerman seat exists, the parity oracle travels with
it — `tests/Unit/Api/SyncPlay/WebSocketDialerTest.php` (28 methods: the raw
vendor-construction regression pin, the tighten-never-loosen arms including
`verify_peer_name => false` inversion, env-beats-caller, the unreadable-anchor
refusal, the bracketed/bare IPv6 pair, the malformed-host arms ahead of the pump
guard, and both consumers' default factory routing),
`tests/Unit/Api/SyncPlay/SyncPlayTlsDialRoundTripTest.php` (a real self-signed
loopback TLS round trip, with a forked rejection child proving a foreign `cafile`
pin cannot open the socket) and
`tests/Unit/Api/SyncPlay/SyncPlayBearerCarrierHandshakeTest.php` (the bearer
offer and its subset echo). Per law 2 the console keeps the
`Api\SyncPlay\WebSocketDialer` seam, so both call sites
(`SyncPlayService.php:559`, `HubRelayConsumer.php:292`) ride a vendor bump
without change.

## Standing-asks index (review console-shell-034, UPSTREAM-012)

Every ask this repo carries, in one place, with the file:line that pays for it.
The fragmentation this table ends: four items lived in
`docs/vendor-patches.md`, the widget lifts in this file, and the sugar-forms
hooks ask in a class docblock in NO registry (now item 5 of the former).

| Ask | Home | Console copy that compensates | Registered |
| --- | --- | --- | --- |
| `InputReader` leaks raw control bytes as Char keys | sugar-core | `App::dispatch` rune filter | vendor-patches 1 |
| Paste-replay ownership | sugar-core | `App::pasteAsKeys()` | vendor-patches 2 |
| `Width` emoji-presentation choice | sugar-core | `Ui\DisplayCells` (parity-pinned) | vendor-patches 3 |
| Shareable A–Z letter rail | sugarcraft pkg | `Ui\LetterRail` | vendor-patches 4 |
| `Form::onSubmit()` / `onAbort()` (or `embedded()`) | sugar-forms | `Ui\EmbeddedForm` ("INTERIM BY DESIGN") + hand-rolled `Ui\FilterBar` machine | vendor-patches 5 / L-8 |
| Model teardown on every exit path, SIGQUIT included | sugar-core `Program` | `App::armExitSignals()` + `armSignalTeardown()` (S-shell-024's copy) | L-6 |
| `Format::clock(int): string` | sugar-core `Format` | `Ui\Clock::format()` | L-9 |
| `Sanitize::printable()` (display side) | sugar-core `Sanitize` | `Capabilities::sanitizePrintable()` | L-10 |
| `Scrubber` / `Skeleton` / `Motion` gate / `ListWindow` clamp | sugar-tui / sugar-animation / sugar-table | `Ui\Scrubber`, `Ui\Skeleton`, `Ui\Motion`, `Ui\ListWindow` | L-1..L-4 |
| `ConfirmGate` typed-word primitive | sugar-core `Undo\ArmedAction` | `Ui\ConfirmGate` (shipped; filed as sugarcraft/sugar-core#1) | L-5 |
| Vendor `AtomicJsonFile` adoption (short-write, 0600 temp, stale-temp sweep, bounded lock) | sugar-core | `Config\AtomicJsonPublisher` | console-shell-034 UPSTREAM-001 — OUT of this seat's coverage (the seat names 002 and 006..012); no open queue row carries it, so the consolidation stays unbooked. Nothing decided here. |
| `PendingAction` family collapse | this repo, `Ui\ConfirmGate` | three media VOs | L-11 |
| `PagedCache` (window + clamp + epoch preemption) | sugar-async | `Store\RangeWindow` — law pinned once, `clampEnd` adopted by the two total-knowing stores; SingleFlight half already adopted (S-api-017) | L-12 |
| `WsDialer` — wss dial ceremony (URL, TLS ctx, auth carrier) on a Workerman seat | sugar-ws-rpc (owns `WsUrl`; no Workerman seat, no TLS-ctx derivation) | `Api\SyncPlay\WebSocketDialer` (shipped; estate reference copy — server `Hub/RelayConsumer` + hub `Federation/FederationPeerManager` each hand-roll a drifted copy) | L-13 |

## Related follow-up (review console-shell-027)

`src/Route.php` originally justified the App's hand-rolled screen stack by a
vendor limitation that no longer exists: sugar-core's `Program` now persists a
pushed screen's next model back into the stack (`persistScreenModel` via
`ScreenStack::replaceCurrentModel`). Hosting the App's frames on the vendor
stack is therefore feasible. It is **deferred** (not done in the docblock-truth
pass) because the App's frames carry teardown and config bookkeeping
(`tearDownFrames`, `Teardownable`, per-frame `route` labels, config forwarding
on `replace()`) that the vendor stack does not model; a migration means either
vendor-side lifecycle hooks or an adapter owning that bookkeeping. This row is
the record; it lands as upstream work, same three laws as the widget lifts.
