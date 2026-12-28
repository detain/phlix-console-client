---
name: focusring-vs-vendored-sugar-focus
description: Adopt ruling [S-screens-033, dated 2026-12-28] — the vendored sugar-focus FocusRing is BrowseScreen's single ring engine for the rails↔sidebar focus; the package stays, and FocusKeymap's first consumer is a named, separately-funded follow-up.
paths:
  - src/Screen/BrowseScreen.php
  - src/Ui/Sidebar.php
  - tests/Screen/BrowseScreenTest.php
---

# BrowseScreen focus ring vs the vendored sugar-focus

**Decision: ADOPT — ruled 2026-12-28 under owner ruling `go`** (RULINGS.tsv:234,
n22 2026-12-27, bulk go per launcher recommendation, build-out preference). The
finding behind this seat (CONSOLE-SCREENS-UPSTREAM-007) called sugar-focus
"nearly unused" and demanded the orphan-seam state end either by adoption or by
deleting the package. It ends by adoption, because on the measured tree the
adoption is already real where the seat points: `vendor/sugarcraft/sugar-focus`
is required directly in `composer.json`, and BrowseScreen drives its entire
region-focus cycle through it.

## What "adopted" means here, measured at HEAD

BrowseScreen holds exactly two ring slots — `self::RAILS` and `self::SIDEBAR`
(`:94-95`) — and every cycle law over them is the vendored engine's:

- The ring is built vendor-side in the constructor:
  `FocusRing::of(self::RAILS, self::SIDEBAR)` (`:182`), held immutably in the
  `private FocusRing $focus` field (`:134`).
- Tab / Shift-Tab route through `FocusRing::next()` / `previous()` (`:884`),
  clone-mutated whole-screen like everything else in this file.
- Key routing asks the ring who is focused — `isFocused(self::SIDEBAR)` decides
  `handleSidebarKey` vs `handleRailsKey` (`:953`) — and the public focus getter
  is `current()` verbatim (`focusedRegion(): ?string`, `:1715`).
- The import is `SugarCraft\Focus\FocusRing` (`:59`); there is no app-local
  cycling code left to delete. The engine has been vendored since `07c0889`
  ("feat: sidebar + focus-ring nav chrome in BrowseScreen (#16)", 2026-06-22).

The behavior is pinned by `tests/Screen/BrowseScreenTest.php`
(`testDefaultFocusIsTheRails`, `testTabSwitchesFocusBetweenRailsAndSidebar`,
`testShiftTabSwitchesFocusBackwards`, plus the sidebar/rails routing arms that
drive Tab on their way to their own assertions), so the vendored cycle law is
already under test, not just under import.

## What stays app-side, and why that is not a seam

Two app-side wraps remain around the vendor ring, and both are the screen's own
business, not duplicated ring math:

1. **The collapse guard.** Tab is a no-op when `RailStack::railsFit($this->cols)`
   is false (`:876-883`): a screen that lost its rails to a resize must not
   focus invisible ones (M-CONSOLE-71). That is app geometry — the vendor ring
   cannot know which regions currently exist on screen.
2. **The accent sync.** `withFocus()` (`:1656-1663`) mirrors the ring's state
   into `Sidebar::withFocus()` so the rendered accent follows the logical focus.
   The ring's own docblock assigns exactly this split to the host: "the owning
   model wires keys to it and reads `isFocused()` when drawing."

## The honest remainder: FocusKeymap has zero consumers

`sugar-focus` ships two classes; only `FocusRing` is consumed
(`grep -rn 'SugarCraft\\Focus' src/ tests/` lands on BrowseScreen's import
alone). `FocusKeymap` — per-region key bindings — is today unused. The finding's
adoption ask pointed at **SearchScreen's hand-rolled six-slot filter ring**
(`$filtering`, `$chipField`, `cycleNext()`/`cyclePrev()`), whose optional GENRE
slot makes its length dynamic. That rewrite is out of this seat's custody:
SearchScreen.php is not in the seat's file list, its ring is a different surface
from BrowseScreen's region ring, and the same finding is separately listed for
the shell group's FilterBar. It is recorded here as the named first-consumer
candidate for FocusKeymap — to be funded as its own row, not smuggled into a
docs ruling.

## Why not "delete the dead package"

The package is not dead: deleting it would mean re-homing BrowseScreen's live
region-focus into app code — a behavior rewrite in S-screens-016's ring area
with zero user-visible gain, against the owner's build-out preference. The
`docs/dev/dependencies.md` census already tracks its pin (`dev-master`,
diverged from `candy-focus-final`); nothing in this ruling changes that.

## What would reopen it

A queue row that adopts `FocusKeymap` for SearchScreen's filter cycle (or any
third ring) should update this row with its date and outcome. A flip toward
deletion must first re-home the rails↔sidebar ring and re-pin the three
BrowseScreenTest arms above — the tests, not this prose, are the wall.
