---
name: keybindings-vs-vendored-sugar-core
description: Split ruling [S-screens-062, dated 2026-12-28] — the vendored sugar-core `Keys\KeyBindings` registry is ADOPTED as the single source for the case-insensitive key map (named keys, true chords, single-case letters), with screens consulting it and `KeyReference` rendering its key column from `label()`; the 11 shift-case arms and the two range bands (A–Z rail, 0–9 seek) KEEP local gates because the vendor deliberately folds letter case and rejects `shift+<printable>`, and an upstream chord ask decides when they fold in.
paths:
  - src/Ui/KeyReference.php
  - src/Screen/KeyHelpScreen.php
  - src/Ui/KeyRune.php
  - src/Ui/Help.php
  - src/App.php
  - src/Screen/TakesModifierChords.php
  - tests/Screen/KeyHelpScreenTest.php
  - tests/Ui/KeyReferenceTest.php
  - docs/clients/console.md
---

# Key bindings: hand-written rune gates vs the vendored sugar-core KeyBindings

**Decision: SPLIT — ruled 2026-12-28 under owner ruling `go`** (RULINGS.tsv:257,
n22 2026-12-27, bulk go per launcher recommendation, build-out preference). The
finding behind this seat (console-screens-064) is real and its numbers are
worse than the finding knew; the fix it names — "declare bindings once via
KeyBindings; screens consult the table, and KeyHelp can render FROM it" — is
adopted for the half of this app's key map the vendor can actually express, and
refused for the half it cannot, which is a vendor-law conflict, not an
implementation shortcut.

## The drift class, measured at HEAD 079d828

`SugarCraft\Core\Keys\KeyBindings` ships in the pinned vendor
(`vendor/sugarcraft/sugar-core/src/Keys/KeyBindings.php`) and has **zero `src/`
consumers** — `grep -rn 'KeyBindings' src tests` lands on exactly one line, the
forward-pointing NOTE at `tests/Screen/KeyHelpScreenTest.php:42-44`. In its
place:

- **58 of the 106 files** under `src/Screen/` hand-gate runes (60 across all of
  `src/`): 281 rune reads — 269 of them `rune === …` — over 52 distinct
  single-character runes, plus 528 `KeyType::` references.
- One key map is **hand-spelled three times**: the gates themselves,
  `src/Ui/KeyReference.php` (15 sections, 103 rows, 56 distinct key cells — the
  `?` overlay's data), and `docs/clients/console.md`'s Keybindings chapter
  (139 table rows).
- A fourth artifact polices the gap: the second leg of
  `tests/Screen/KeyHelpScreenTest.php` (the S-screens-026 contract) proves a
  rendered chord is really bound by **grepping the gate source** — literal
  `rune === 'c'` matches, a `ctype_alpha` hit for the letter rail, a
  `forwardToInner` hit for the digit row, and a read of the *vendor's*
  `Program.php` for SIGTSTP. That regex map is the drift class admitted: no
  dispatch structure is being checked, only the survival of a spelling.

`KeyReferenceTest` already keeps the overlay and the manual from drifting apart
(in both directions). Nothing keeps either of them from drifting away from what
the code reads — which is precisely what -064 called silent.

## Why a blanket ADOPT is impossible: the vendor folds case on purpose

`KeyBindings` normalizes every printable rune through `mb_strtolower`
(`tokenOf()`, `KeyBindings.php:527-534`) and `parseChord()` **rejects**
`shift+<printable>` as a token (`:383-385`) — the class docblock states the
reason: "the rune already carries the shifted glyph and case is dropped (m26),
so `shift+a` is rejected as a token rather than accepted as a binding no key
press could ever produce". sugar-core treats shift-over-a-letter as not-a-key,
everywhere, for every host.

This app's shipped key map treats it as a **second binding layer**, and the
manual documents that layer as user-visible contract:

| site | split |
| --- | --- |
| `src/Screen/PlayerScreen.php:2779` / `:2792` | `S` subtitle-track picker vs `s` skip intro/outro (manual `console.md:638`) |
| `src/Screen/PlayerScreen.php:2784` / `:2805` | `C` chapter picker vs `c` toggle captions (manual `:639`) |
| `src/Screen/Detail/DetailLeafKeys.php:117` | `C` cast (manual `:660`) |
| `src/Screen/WatchHistoryScreen.php:190` / `:194` | `d` removes the row vs `D` arms the typed clear-all gate |
| `src/Screen/AdminLiveTvScreen.php:389` / `:392`, `:409` / `:412` | `e` enable/disable vs `E` rename (tuner, channel); `E` alone edits a recording rule (`:476`) |
| `src/Screen/AdminLiveTvScreen.php:363` / `:435` / `:439` | `r` refreshes, `R` arms a single recording, `S` arms a series recording |
| `src/Screen/BrowseScreen.php:908` | `R` only — home refreshes on shift, not on plain `r` (manual `:605`) |
| `src/Screen/AdminPluginsScreen.php:221`, `src/Screen/ParentalControlsScreen.php:343` | `C` only, `E` only |

Twelve arms are bound to a shifted letter, in six files: five split against the
same letter's lowercase arm inside the very same handler, seven are reachable
only under shift. Under the registry
`c` and `C` are **one token**, so an id bound to either fires on both, and
`actionFor()` cannot split them: it returns the first action in *declaration
order* that matches (`:511-520`), so a same-token pair resolves to whichever
row was declared first regardless of what the user pressed. Folding these arms
is not a refactor, it deletes keys the manual promises — and the
`WatchHistoryScreen` pair is the worst case: the fold would arm a
**clear-all** gate on a plain lowercase press.

Two more shipped surfaces sit outside the registry's vocabulary for a different
reason: the **A–Z letter rail** (`LibraryScreen.php:419-422`, `ctype_alpha`
over the enabled-letter index) and the **0–9 percent seek**, which is not even
this repo's code — it is `ctype_digit($msg->rune)` in
`vendor/sugarcraft/sugar-video/src/Player.php:1145`, reached through
`PlayerScreen::forwardToInner()`. A registry living in `src/` cannot be the
single source for a chord the vendor's own Player owns; that is why the -026
evidence map has to grep `forwardToInner` instead of a key.

So the honest options were "adopt for the half the vendor can carry" or "keep
the hand gates and document why". The build-out preference points at the first.

## What ADOPT covers — and what it cures for free

The case-insensitive half of the map is the bulk of it: the named keys
(`↑↓←→`, Enter, Esc, Tab, Space, PgUp, PgDn, Home, End), the true chords
(Ctrl-K, Ctrl-C), and every single-letter verb whose two cases mean the same
thing — the ones the gates already fold (`j`, `k`, `p`, `f`, `h`, `m`, `o`, `u`,
`n`, `[`, `]`, `/`, `:`, `?` …). For that half the
registry states three laws this repo currently re-types per site:

1. **Case folding, spelled once.** Today the fold is hand-typed as a same-line
   `('x' || … 'X')` pair **129 times**, and typed inconsistently: `r` is gated
   in 44 files but only 15 also gate `R` (and one of those, `BrowseScreen`,
   gates `R` alone by design); `q` in 42 files, 11 with the `Q` twin. Thirty and
   thirty-one files respectively strand the key under Caps Lock — exactly the
   failure m26 exists to prevent, reproduced per gate because nothing forces the
   second spelling.
2. **The CON-3 choke stops being load-bearing.** `App.php:1165-1184` drops
   every modifier-held Char/Space before the screens, guarded by the
   `TakesModifierChords` marker (6 implementers) plus **27** hand-written
   `!$msg->ctrl && !$msg->alt` predicates across 16 files. That machinery exists
   for one reason, stated in the marker's own docblock: "the per-screen key arms
   match on the rune alone", so a terminal reporting Ctrl-Y as `y` would confirm
   a destructive prompt. Chord-exact matching puts that law in the table and
   makes the class structurally impossible at the gate; the choke then narrows
   to what it should have always been — the text-capture screens.
3. **The decoder ambiguity disappears.** A bare space arrives as
   `KeyType::Space` or as `Char` with rune `' '` depending on the path; both
   normalize to the token `space` (`tokenOf()`), which today is a per-site
   `($msg->type === KeyType::Space || …)` spelling.

And it gifts something the hand gates cannot have at all: `fromFile()` folds a
user override file (XDG slot, `keys.json`) onto the app's table, and
`label()` derives the overlay's key column from the chords — "so a user override
lands in the UI truthfully without the app editing a single string"
(`KeyBindings.php:596-611`). The registry to build on is
**`fromMap()` with the console's own verbs, not `defaults()`**: the default
table is the candy-* game vocabulary (`soft-drop`, `hard-drop`, `rotate-cw`,
`hold`, `flap`, `defuse`, `flag`) plus text-editor primitives, none of which is
a phlix action id.

The app-side single-codepoint law (`src/Ui/KeyRune.php`, CONSOLE-SCREENS-PHP-007)
survives adoption rather than competing with it: chord equality already refuses a
pasted `"12"` against a `1` binding, because `chordOf()` produces `12` and no
canonical chord has a multi-character printable base. It stays necessary for the
**bands** (the rail, and any 0–9 declared as a range), and it is worth recording
that the vendor's own digit arm at `Player.php:1145` uses `ctype_digit`, which
admits the pasted `12` — the hole KeyRune exists to close.

## The ruling, stated for the next contributor

- **New screen, case-insensitive key:** declare it in the app's `KeyBindings`
  table and dispatch through `matches()` / `actionFor()`. Do not add a fourth
  hand-typed spelling to `KeyReference`; its key column becomes
  `label($actionId)`.
- **New screen, shift-case layer or a range band:** a local gate is sanctioned
  by this ruling — leave the one-line comment naming it, so the residual is
  countable against the twelve sites above rather than growing silently.
- **Admin screens** stay out of the overlay's table entirely (the existing
  scope exemption in `KeyReference`'s docblock: their keys ride their own hint
  lines and the manual's Administration subsection).

## The funded follow-up (HH, ~the seat's 120 min)

This DD lands **no code**: the registry keeps zero `src/` consumers after this
commit, by design. The sweep re-cuts the 58 rune-gating files under
`src/Screen/`, which share locks with 40+
open rows across the `admin`, `playback`, `msg` and `once` lanes (the seat's
conflict list), and a docs ruling cannot hold both seams at once. The row is
owner-filed; this seat cannot file rows. Scope:

1. One app-side registry (a `Phlix\Console\Ui\Bindings` module over
   `KeyBindings::fromMap()`), declaring the case-insensitive map with per-action
   help ids.
2. The named-key and true-chord arms of the screens' `update()` switch to
   `matches()`; the CON-3 predicates and the `!ctrl && !alt` guards on those
   arms go away with them.
3. `KeyReference::sections()` renders its **key column** from `label()`; the
   verbs stay in the catalog — the vendor's own division of labour
   (`KeyBindings.php:118-125`: "only the key column derives from the registry,
   the verbs stay in the app's strings").
4. Catalog cost, named because it is the part that stalls: 6 `help.*` strings
   bake the chord into the translated value (`'help.retry' => 'r  retry'`,
   `resources/lang/en.php:1525-1530`) across all **7** locale files, and
   `tests/Docs/CollectionsClaimsDocsTest.php` parses the `HINT` literals out of
   screen *source*, so the sweep must split key from verb in the catalog and
   carry that census with it.
5. The -026 cross-check's second leg switches from the regex gate-scan to
   consulting the registry — the switch its NOTE at
   `tests/Screen/KeyHelpScreenTest.php:42-44` already reserves.
6. The differential oracle is the existing pair: the `KeyHelpScreenTest` golden
   leg (15 sections in table order, every body line) and `KeyReferenceTest`'s
   bidirectional manual cross-check must stay byte-green across the swap, so the
   adoption lands as a refactor and not a re-keying.

## What would reopen it

- **The upstream ask.** sugar-core needs a case-significant chord spelling (or
  a per-registry opt-out of the m26 fold) before `S`/`s`, `C`/`c`, `E`/`e`,
  `D`/`d` and the shift-only `R` can join the table. That is an estate-lane
  filing, not a local patch: candy-* hosts depend on the fold, and a vendor edit
  here would be a fork. When it lands, the twelve residual arms fold in and this
  ruling becomes a plain ADOPT.
- If the sweep stalls, the fallback is **not** a second app-side registry class
  beside the vendor's — it is `KeyReference`'s table growing a machine-readable
  chord column the gates themselves read, which is a worse copy of the same
  shape and should cost its own row.
- A new screen hand-gating a chord the registry already declares goes red under
  the follow-up's own pin; that pin is what stops this ruling from decaying back
  into the drift -064 named.
