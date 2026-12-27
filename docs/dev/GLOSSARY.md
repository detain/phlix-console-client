# Estate Jargon Glossary

The dev docs and the guard-test docblocks lean on a handful of estate words as
load-bearing prose. They are defined once here so a newcomer never has to
guess what a law convicts or where a rail scrolls. Where a term has a concrete
carrier in this repository, the entry names it.

## The load-bearing five

### law

A rule the repo treats as binding rather than advisory — and, crucially, one
with a tripwire: violating a law reddens a guard test (a *pin*), it does not
merely fail a review. The word is deliberately stronger than "convention" to
mark rules someone wrote down after drift actually happened. Examples in this
client: the sentence-casing law for catalog prose (one casing rule across all
locales), the stores' epoch law (a stale generation's write is refused, never
merged), and the estate's ui-pin skew law (every release of the shared
SyncPlay package is a multi-repo event).

### SSOT — Single Source of Truth

The one place a piece of truth is authored; every other copy derives from it
or is pinned against it, and nothing else may redefine it. Example:
`phlix-syncplay/SPEC.md` is the contract SSOT for watch-party — the console's
DTOs mirror it and the conformance vectors cite it, so a drift between port
and SPEC is a red test, not a fork. The same word covers file-level SSOTs:
`ListWindow.php` is the SSOT for viewport offset math so lists and tables
cannot drift apart.

### posture

A repository's deliberately chosen, documented operational stance toward a
recurring risk — the answer to "how do we live with this?" A posture is picked
on purpose, states its review point, and is defended in writing; *drift* is
what it is not. Examples: the `dev-master` dependency posture
(`docs/dev/dependencies.md` — no usable upstream tags exist, so the whole
`sugarcraft/*` chain floats together behind a PR-only refresh gate) and the
vectors-only SyncPlay convergence posture
(`docs/dev/syncplay-port-convergence.md` — guard the hand ports with
SPEC-cited golden vectors rather than extract a one-consumer package).

### rail

Two related senses, both from the shipped UI:

1. A horizontally scrolling strip of poster cards on a screen — the home
   Browse rails (continue-watching, Up Next, Most Watched). A rail has its own
   cursor and viewport math (`Screen/RailStack.php`); the grid is the vertical
   alternative.
2. By extension, one named fetch-slice of a client's surface — the admin
   clients are built "rail by rail", so `PHLIX_ADMIN_DEADLINE_SECONDS` is the
   deadline "the admin rails are built with", and pruning a *rail* means
   deleting one such slice (its fetcher, its panels, its e2e leg) as a unit.

### PHAR-slot

The release slot a published PHAR occupies on GitHub Releases. There are two,
and they behave differently (README, "PHAR (end user)"): the **versioned
slot** — an immutable release per `v*.*.*` tag at a permanent download URL
(nothing to download until the first tag lands) — and the **rolling slot** —
the mutable `latest` *prerelease*, deleted and republished around every
master push. "Slot" names the download path, not the file: GitHub's
`/releases/latest/download/...` shortlink excludes prereleases, so the
rolling slot's PHAR must be fetched from the `latest` **tag** path or it 404s.

## Also used in this repo's docs and tests

pin
: A test that re-derives a fact from the live tree (reflection, a file scan,
  a parsed config) and asserts the docs still state it — the `tests/Docs/`
  family. "The docs are pinned" means a code rename reddens the prose that
  described it.

ledger
: A document section whose job is to record provenance — ids, dates, verdicts
  — rather than explain: the CHANGELOG entries, a step's findings line, a
  doc's Provenance appendix. Review-step and finding ids live on ledger lines,
  not in explanatory prose.

ratchet
: A gate designed to only tighten — its allowlist may shrink but never gain an
  entry without a written reason (e.g. the Msg catalog's untested-allowlist
  rot guard).

estate
: The whole family of Phlix repositories taken together — server, hub, the
  shared packages, and every client. "Estate-wide" marks a claim that crosses
  repo lines; an *estate precedent* is a decision already taken in a sibling
  repo that this repo adopts as an argument.

hand port
: A client's own re-implementation of a contract another repo versions
  centrally, as opposed to linking the shared package. The console (PHP) and
  the Roku client (BrightScript) are the estate's two SyncPlay hand ports;
  they are why the SPEC-cited conformance vectors exist.
