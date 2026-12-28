---
name: railstack-vs-vendored-rail
description: Adopt-or-keep ruling [S-screens-030] — the vendored sugar-gallery Rail drives each rail's horizontal card window; the app-local RailStack stays the single owner of the vertical stack axis.
paths:
  - src/Screen/RailStack.php
  - src/Screen/BrowseScreen.php
  - src/Ui/CursorList.php
  - tests/Unit/Screen/RailStackAdoptionDecisionTest.php
---

# RailStack vs the vendored sugar-gallery rail

**Decision: KEEP.** `src/Screen/RailStack.php` stays app-local as the owner of
the rail-stack viewport, and the vendored `SugarCraft\Gallery\Rail` stays exactly
where it already is — the engine of each individual rail. No migration step is
funded (the acceptance funds one only for `adopt`).

The two classes are not rivals; they are axes. `Rail` is a **single horizontal
carousel** — the cursor, scroll, card window and paint of one rail's cards.
`RailStack` owns the **vertical stack** — which rail of the set is focused, how
many rails the panel shows, the poster keep-window across rails, and the
transitions that shrink or grow the set (`clampTo`, `reanchorTo`, `afterPrepend`).
The vendor package models none of that axis: it has no stack surface at all
(pinned by reflection in `RailStackAdoptionDecisionTest`). "Adopt the vendored
rail" was therefore never a consumer-side swap — it would have meant writing new
APIs into the vendor, which is the estate lane's named upstreaming follow-up
(RailStack's own docblock), not this pipeline's.

## Why the split is the right resting place

1. **The horizontal axis is already adopted where it fits.** BrowseScreen holds
   each rail's state as a vendored `Rail` (`railById(): ?Rail`), drives left/right
   with `$rail->moveCursor($delta, $perRow)`, and takes the window size from
   `Rail::perRow()`. There was nothing left to adopt on that axis.
2. **Adoption on the stack axis would re-fork the S-screens-006/-034 cure.**
   RailStack's slide and overscan laws delegate to `CursorList::slideTo()` and
   `CursorList::overscanWindow()` — the repo's single source, shared with every
   cursor list so a rail window and a list window cannot drift. The vendored
   Rail's own window math (`windowedScroll()`) is private, so a wholesale adopt
   would mean copying that math back out app-side — the exact drift class those
   steps cured.
3. **The fit/collapse law is app geometry the vendor cannot see.**
   `RailStack::railsFit()` pays the fixed sidebar budget before laying any rail
   (22 + 2 + one card + the 4-cell Chrome border = 42 columns);
   `Rail::fitsViewport()` only asks whether one rail fits one card. The collapse
   decision belongs to the screen that owns the sidebar.

## What would reopen it

If the estate lane upstreams a stack component into sugar-gallery beside
`Rail.php`, the consumer swap must carry the delegation with it — the stack
laws keep living in one shared window law, never a second copy. The decision
test pins the current split (reflection surface, delegation identities, the
vendor import seam), so a silent flip goes red there and reopens this ruling
rather than passing.
