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
