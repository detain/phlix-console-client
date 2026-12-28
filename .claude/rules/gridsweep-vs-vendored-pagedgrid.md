---
name: gridsweep-vs-vendored-pagedgrid
description: Split ruling [S-screens-027, dated 2026-12-28] — the vendored `SparseWindow` is ADOPTED (a funded follow-up re-points GridSweep's raw window pairs and the Msg-DTO windows onto it); `PagedPosterGrid` stays unconsumed and GridSweep remains the sweep planner, because the vendor owns a fixed-page model with no generation/rewind/keep-set surface.
paths:
  - src/Screen/GridSweep.php
  - src/Msg/LibraryFailedMsg.php
  - tests/Screen/Grid/GridSweepTest.php
  - tests/Screen/Grid/GridSweepParityTest.php
---

# GridSweep vs the vendored PagedPosterGrid / SparseWindow

**Decision: SPLIT — ruled 2026-12-28 under owner ruling `go`** (RULINGS.tsv:246,
n22 2026-12-27, bulk go per launcher recommendation, build-out preference). The
finding behind this seat (console-screens-029 / CONSOLE-SCREENS-UPSTREAM-001)
said GridSweep re-implements what sugar-gallery's `PagedPosterGrid` +
`SparseWindow` exist to own, and that both vendor classes have **zero `src/`
consumers** (`grep -rn 'PagedPosterGrid\|SparseWindow' src/ tests/` lands on
nothing — verified at this HEAD). The seat demands the orphan-seam state end by
adoption or by a recorded keep; it ends by adoption on one class and a recorded
keep on the other, because the two are not one decision.

The app already consumes the vendored `PosterGrid` itself — `GridSweep::newGrid()`
(`:84`), `needsFetch()` delegating to `PosterGrid::needsFetch()` (`:239`), and the
S-screens-003 eviction leg `evictOutsideWindow()` calling
`PosterGrid::withoutItemsOutside()` (`:390-395`). The open question is only the
two companions that sit *beside* the grid.

## `SparseWindow` — ADOPT (this is the build-out)

`SparseWindow` is a complete, pure value object: `new()`/`fromPair()` admit and
coerce the inclusive `[start, end]` pair, `toPair()` hands it back to the grid's
raw seams, and `widen()`/`contains()`/`overlaps()`/`count()`/`isEmpty()` carry the
window arithmetic (`vendor/.../SparseWindow.php:42-155`). It needs nothing
vendor-side to be used — it is dead purely by neglect.

GridSweep is the exact place it should live. The sweep holds three window fields
as raw tuples — `$requestedRange`, `$rewindTarget`, `$retryWindow`
(`src/Screen/GridSweep.php:66-72`) — threads raw pairs through
`withoutDigestsOutside()` (`:343`) and `evictOutsideWindow()` (`:390`), and those
pairs leak past the sweep into the wire: `LibraryFailedMsg::$window` is a bare
`?array` (`src/Msg/LibraryFailedMsg.php:26-33`). That leak is the finding's one
concrete, actionable complaint, and the build-out preference points straight at
it: typing the window is a consumer-side change with zero vendor edit and zero
behavior change.

**Funded follow-up (MM):** re-point GridSweep's window fields, the
`withoutDigestsOutside()`/`evictOutsideWindow()` legs, and the `?array $window`
parameters on the grid Msg DTOs onto `SparseWindow`. The differential oracle is
the existing `tests/Screen/Grid/GridSweepTest.php` + `GridSweepParityTest.php`
(the seven converged screens the parity test pins at `:31`): the page-plan and
rewind sequences must be byte-identical across the swap, so the typing lands as a
refactor and not a behavior rewrite. This row records and scopes the MM; the
driver cuts the board row. It is deliberately not folded into this DD, because
the adoption re-cuts S-screens-003's eviction wiring and shares `GridSweep.php`
with `S-cadmin-021` (the seat's named conflicts) — a docs ruling cannot hold both
seams still.

## `PagedPosterGrid` — KEEP GridSweep as the planner

`PagedPosterGrid` is not the same job. It models a **fixed-size page** fetch —
page `p` covers `[p*pageSize, (p+1)*pageSize-1]`, it records a `fetchedPages`
set, answers `pagesToFetch()` and splices with `withLoadedPage()`
(`vendor/.../PagedPosterGrid.php:30-182`). GridSweep models an
**overscan-widened contiguous range** — `withWindow(start, end)` deduped through
`PosterGrid::needsFetch()` against the live viewport (`:226`, `:239`). The app
never asks for fixed pages; promoting the vendor class to "the real planner" is
not a consumer swap, it is a rewrite of every grid screen's fetch model.

Worse, the vendor class has no surface for the three laws that are the sweep's
actual reason to exist:

1. **Generation / supersession** — the `Ticket` epoch, `nextGeneration()` and the
   untagged doctrine (`GridSweep.php:139-202`). `PagedPosterGrid` carries no
   epoch concept at all.
2. **The rewind-on-failure law** — `rewindTarget`, the parked `retryWindow`,
   `rewoundAfterFailure()` (`:218-258`). The vendor's `prune()` forgets pages that
   left the window; it has no notion of a failed request falling back to what was
   on screen.
3. **The digest keep-set** — `recordDigest`/`withoutDigests`/`keepSet` (`:291-428`).
   The vendor models none of it, and per the seat's outside-my-group row the
   keep-set's joint home is `PosterLoader`/`DiskCache` (the api/media group), not
   this seam — moving it here would strand one half.

So the honest options were "rewrite the fetch model + write generation/rewind
into the vendor" or "keep the planner app-local." The second is what
GridSweep's own docblock already names: "App-local first; upstreaming the
planner into sugar-gallery beside the grid itself is the named follow-up owned by
the estate lane, not this pipeline" (`GridSweep.php:42-43`). That is the
RailStack shape (`railstack-vs-vendored-rail.md`): adoption would mean authoring
new vendor APIs, which is the estate lane's job, not this pipeline's.

## On "prune the dead vendor references"

There is nothing to prune. Neither class is referenced anywhere in `src/` or
`tests/` (verified grep), so the "keep" branch's cleanup ask is already satisfied
on disk — the finding's "dead references" are an *unconsumed vendor surface*, not
stale app imports. Nothing is deleted: `PagedPosterGrid`/`SparseWindow` stay in
the package (the estate's other gallery hosts may want them, and `SparseWindow`
is about to gain its first consumer via the funded MM above), and the orphan-seam
state the finding condemns ends by adoption on the typed-window half and by this
recorded keep on the page-planner half.

## What would reopen it

- When the funded `SparseWindow` MM lands, update this row with its date and
  outcome; the raw-pair legs above should then read `SparseWindow`, not
  `array{0:int,1:int}`.
- If the estate lane upstreams a generation/rewind/keep-set planner into
  sugar-gallery beside `PosterGrid`, the consumer swap must carry all three laws
  with it — the window, rewind and digest arithmetic keep living in one shared
  law, never a second copy. A flip toward `PagedPosterGrid` as the planner is a
  fetch-model rewrite (range → fixed page) and needs its own funded row, not a
  quiet re-point.
