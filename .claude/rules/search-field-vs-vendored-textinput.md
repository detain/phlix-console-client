---
name: search-field-vs-vendored-textinput
description: Adopt ruling [S-screens-028, dated 2026-12-28] — the vendored sugar-forms `TextInput` is the repo's single text-field engine behind the existing `EmbeddedForm`/`HostsTextInput` seam; the last three hand-rolled query buffers (SearchScreen, LibraryScreen's box, PairingWizard) converge onto it via a FUNDED HH extraction follow-up. The debounce trio stays screen-side: it is fetch policy, not field policy.
paths:
  - src/Screen/SearchScreen.php
  - src/Screen/LibraryScreen.php
  - src/Screen/PairingWizard.php
  - src/Ui/FilterBar.php
  - src/Ui/EmbeddedForm.php
  - src/Screen/HostsTextInput.php
---

# Search/text-field seam: sugar-forms TextInput vs the promoted local trio

**Decision: ADOPT — ruled 2026-12-28 under owner ruling `go`** (RULINGS.tsv:256,
n22 2026-12-27, bulk go per launcher recommendation, build-out preference).
All text entry converges on the vendored `SugarCraft\Forms\TextInput\TextInput`
behind the seam that already exists in this repo; a **funded HH extraction
step** performs the swap (this seat rules; the migration is the follow-up).
Promoting a local trio is rejected.

## The seam already exists — 18 screens ride it

`SugarCraft\Forms\Field\Input` (the TextInput pass-through) is embedded through
`src/Ui/EmbeddedForm.php` and gated for the App's `/` and `:` shortcuts through
`src/Screen/HostsTextInput.php`; Login, Register, Server, Settings,
ParentalControls and every Admin form screen already hold their text in it.
The drift law "every screen instantiating a text `Input` implements the marker"
is pinned by `tests/Screen/TextInputCaptureGateTest`. There is no second seam
to build — the adoption is a consumer-side move of three stragglers onto the
first.

## What is actually left local, measured at HEAD d8189ec

The seat's trio is the last hand-rolled text buffers in the screens group, and
they are three private spellings of one law, each weaker than the vendor:

1. **SearchScreen** — `$searchText` string, `editSearch()` appends, deletion
   via `DisplayCells::backspace` (the repo's one private grapheme law, the
   -031 fix), plus the debounce trio (`SEARCH_DEBOUNCE = 0.3` +
   `SearchDebouncedMsg` + `searchSeq` generation).
2. **LibraryScreen** — the box itself lives in the shell group's `FilterBar`
   and deletes CODEPOINTS (`mb_substr` with explicit `'UTF-8'`, the law
   -031's comment leaves it holding); the screen owns the identical debounce
   trio.
3. **PairingWizard** (+ `AdminRemoteAccessScreen`) — `inputBuffer` +
   `appendChar` only: a literal `'_'` painted as cursor, a `MAX_HUB_URL_CHARS`
   clamp whose own docblock imitates "the same clamp posture the sugar-forms
   fields take via `withCharLimit`", and **no backspace arm at all** — a
   mistyped hub URL cannot be corrected.

The seat's outside-group pointer is stale at HEAD: `Ui/CommandPalette` carries
no local debounce trio — its text already rides the vendored sugar-quickpick
`QuickPick` filter (adopted under the -017 line). Nothing to rule there.

## Why ADOPT, not PROMOTE

1. **A promoted trio would be a second text engine beside the first.** The
   vendor already owns this repo's form text; promoting SearchScreen's local
   idiom and adapting the others to it forks the editing law inside one repo —
   the drift class the CursorList single-source laws (-006/-034) and the
   sibling rulings -027/-030 exist to refuse.
2. **The vendor strictly covers the field axis.** TextInput is ICU-cluster
   aware (one backspace never orphans a combining mark or splits a ZWJ family
   — SearchScreen's private `DisplayCells` law, done canonically), has a real
   cursor with cell-width scroll window, `withCharLimit` (the wizard's
   hand-built clamp, canonically), `withKeyOverrides` — whose `OVERRIDE_NOOP`
   arm lets a search screen keep its existing key map (arrows drive the grid,
   `'r'` retries, Enter opens; unbound keys fall through untouched) while
   Char/Space/Backspace/Delete go to the field — plus `focus()`/`blur()` and
   `withValidateOn` (the -001 and -038 axes), history and mask modes.
3. **The conflicts the seat feared are cured.** Adoption "rewrites the input
   paths S-screens-001 (focus routing) and -038 (validation timing) cure" —
   both rows are `done` on the board, and the vendor models exactly those two
   axes, so the seam the rest of the repo standardized on is the seam the
   stragglers can join.
4. **The direction of travel is already this way.** CommandPalette rides
   QuickPick's filter; `EmbeddedForm`'s docblock declares its long-term home
   to be inside sugar-forms itself. Promoting local buffers runs against both.

## What adoption does NOT absorb

The debounce trio is fetch policy, not field policy. TextInput deliberately
leaves Enter semantics to its parent Model — the same law family that keeps
"when does a query fire" out of the widget. `SEARCH_DEBOUNCE`,
`SearchDebouncedMsg` and the generation counter stay screen-side under either
option; the extraction must preserve the -051 coalescing law (a burst that
settles on the already-applied query must not wipe the keep-set).

## The funded follow-up (HH)

Extract the three stragglers onto the seam, consumer-side only, zero vendor
edits: SearchScreen's buffer → a TextInput configured with key overrides that
keep the grid's arrows; PairingWizard's `appendChar` box → TextInput with
`withCharLimit` (which also gifts the wizard the deletion arm it never had);
LibraryScreen's swap is gated on the shell group's `FilterBar` box moving onto
the same seam — cross-group pointer, same posture as the -031 comment leaves
it. SyncPlayModal (shell) is the same pointer. The row itself is owner-filed;
this seat cannot file rows.

## What would reopen it

If the extraction stalls because sugar-forms refuses the embedded-host hooks
(the `EmbeddedForm` interim-by-design ask upstream), the fallback is NOT a
promoted local engine — it is the interim trait growing the missing hooks
app-side while the vendor seam stays the named destination. And if the vendor
ever regresses its cluster law below `DisplayCells::backspace`, the pin on the
extraction (the follow-up's own tests) goes red and reopens this ruling.
