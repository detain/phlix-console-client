# CI Baseline — Phase C9

This document records the CI baseline established during Phase C9 completion.
Every gate claim below is cited to the workflow files as they exist on disk and
is enforced there. Sections explicitly labelled historical ("20-Run CI
History", "Baseline Coverage (as of C9.1)") are point-in-time records, not
live gates.

> **Currency pass (2026-10-29, review console__writer M-CONSOLE-53).** Every
> command claim below was re-anchored to the workflow files as they exist at
> `759d7c5`, and each carries its `path:line` citation so the next drift is
> catchable by reading the citation against the file. Sections that are dated
> historical records ("20-Run CI History", "Baseline Coverage (as of C9.1)")
> are kept verbatim; where a value recorded there is no longer enforced, that
> is stated rather than quietly rewritten.
>
> **Currency pass 2 (2026-10-29, review console__ipd M-CONSOLE-27 r2).** The
> drift the note above anticipated arrived: `7b08db5` expanded the two phar
> release-body texts in `build.yml`, shifting every line from old `:126` down
> by 2 (and from old `:212` by 4). The five release-job coordinates were
> re-anchored to `65f5f23` and `tests/Docs/CiBaselineClaimsDocsTest.php` now
> pins every gate heading, job range, and step command in this file to the
> workflow files on disk — stale coordinates in this doc fail CI.
>
> **Currency pass 3 (2026-12-02, S-console-once-43).** The `latest` recreate
> gained verify-before-delete ordering (integrity is checked before the live
> release is torn down; the reset sits immediately before publish), the
> immutable-release path is documented, and every build.yml coordinate in the
> Build Gates section below was re-anchored to the post-edit file on disk.

## Current CI Gates (`.github/workflows/ci.yml`)

### test (PHPUnit)

Runs `vendor/bin/phpunit` for one testsuite at a time (`ci.yml:43`) across the
3 × 2 matrix of PHP 8.3, 8.4, 8.5 (`ci.yml:16`) by `Unit` and `Integration`
(`ci.yml:17`) — six legs, each named in the Actions run as
`Test (PHP <version>, <testsuite>)` — on runners that also get `ffmpeg` and
`libsixel-bin` installed (`ci.yml:28-29` — `sixel2png` is required by
sugar-video's `GraphicsRenderer`; without it SIXEL output is empty and those
tests skip gracefully). The job declares `timeout-minutes: 20` (`ci.yml:12`),
so a hang is a red leg on a known clock instead of a runner killed at GitHub's
360-minute default with no diagnosis.

The two legs partition the suite, they do not duplicate it: `phpunit.xml.dist`
declares `Integration` as `tests/` minus `tests/Unit` and `Unit` as exactly what
was subtracted, so every test runs once per PHP version. The step after the run
convicts any drift in that arithmetic: `Assert shard count conservation`
(`ci.yml:45`) reddens a leg whose executed count differs from its own
enumeration, and reddens when `Unit + Integration` stops equalling the bare
full-suite enumeration.

The run is governed by `phpunit.xml.dist`, which sets `failOnWarning="true"`
and `failOnRisky="true"` (`phpunit.xml.dist:7-8`): a PHP warning or a risky
test is a red build.

**No coverage threshold is enforced in `phpunit.xml.dist` — and one now runs in
CI.** The C9 baseline carried a global line-coverage floor of **66%** and a
`src/Screen/PlayerScreen.php` per-file floor of **70%** via a `<threshold>` block
in `phpunit.xml.dist` (added at `5e71b9d`, C9.1). PHPUnit 11 schema validation
rejected that element and `failOnWarning` turned the config warning into a hard
failure, so the threshold was removed by `09b4228` (2026-08-22) and the cobertura
report together with it (`0e3dbce`, same day — no workflow consumed the
artifact). The test job still sets up `coverage: pcov` (`ci.yml:26`) and still
runs no coverage step of its own: between then and [review console-screens-063 /
S-screens-061] no CI step failed on coverage at all. The floor now lives in its
own job,
`### coverage` below, because a threshold element in `phpunit.xml.dist` cannot
come back: `deps.yml` runs the same bare suite under `coverage: none`
(`deps.yml:48`), and a configured report forces collection there too, which
PHPUnit reports as the warning "No code coverage driver available" — red under
`failOnWarning`. `tests/Docs/CiBaselineClaimsDocsTest.php` keeps pinning that
element's absence, so the floor stays an executable gate rather than a config
line. Any future change to the floor value moves `DEFAULT_MIN_COVERAGE` in
`scripts/coverage-threshold-check.php` and the prose below in the same change.

**Failure means:** the test suite is broken, or a warning/risky test appeared.

### phpstan

Two steps, both across PHP 8.3, 8.4, 8.5:

1. `vendor/bin/phpstan analyse --no-progress` (`ci.yml:101`) — `phpstan.neon` at
   **level 9** on `src/` and the `bin/phlix` entrypoint (`phpstan.neon:2,5,12`).
2. `vendor/bin/phpstan analyse -c phpstan-tests.neon --no-progress`
   (`ci.yml:104`) — `phpstan-tests.neon` at **level 2** on `tests/`
   (`phpstan-tests.neon:32`; `tests/` carries 1000+ level-9 errors, see the
   note in `phpstan.neon:13-14`). This leg postdates C9.

**Failure means:** type-safety regression in production code, or in test code
at the level 2 bar.

### phpcs

**Not** bare `--standard=PSR12` on both trees. The job first asserts phpcs is
actually installed (`ci.yml:125-131`), then runs two steps across PHP 8.3, 8.4,
8.5:

1. `./vendor/bin/phpcs --standard=phpcs.xml --colors src/` (`ci.yml:153`)
2. `./vendor/bin/phpcs --standard=phpcs-tests.xml --colors tests/`
   (`ci.yml:163`)

`phpcs.xml` is a PSR-12 ruleset for `src/` with **zero sniff exclusions**; the
only remaining violation class there is `Generic.Files.LineLength` warnings,
printed but non-blocking via `ignore_warnings_on_exit` (see the file's
`<description>` for the 2026-10-02 dead-gate-repair measurement).
`phpcs-tests.xml` is PSR-12 for `tests/` excluding exactly one sniff
(`PSR1.Classes.ClassDeclaration.MultipleClasses`, measured and justified in its
`<description>`).

The gate is phpcs's **nonzero exit code**, never a grep of report prose — and
neither step may gain `-n` or `|| true` (the known dead-gate pattern; see the
step comments at `ci.yml:133-152` and `ci.yml:155-162`).

**Failure means:** PSR-12 **errors** in either source or test code (warnings
print but do not block, by explicit config policy).

### i18n (postdates C9)

`php scripts/check-i18n-hardcoded.php && php scripts/check-i18n-catalogs.php`
(`ci.yml:177`), single job on PHP 8.3 (`ci.yml:173`). Guards the hardcoded-
string scan list and the 7-locale catalog parity.

**Failure means:** a new hardcoded English string escaped translation, or the
locale catalogs drifted apart.

### vendor-patches

Greps vendor PHP files for hand-patching markers (`ci.yml:199`), single job on
PHP 8.3 (`ci.yml:187`). The current
pattern matches: `FIXED-BY`, `PATCH{`, `// PATCH`, `/* PATCH`, and the
ANSI-red `PATCH` (`\x1b[1;31mPATCH`). Bare `ORIGINAL` is deliberately **not**
matched — vendor packages legitimately contain constants/comments such as
`COMPOSER_ORIGINAL_INIS` or `ORIGINAL_NODE`; it was dropped from the pattern by
`09b4228` (see the in-step comment at `ci.yml:197-198`).

**Failure means:** Someone hand-patched a vendor file. Fork the package instead.

### smoke

Bootstraps the full application with a stub HTTP server and runs
`php bin/phlix run --selftest`. The step (`ci.yml:230-241`) starts
`php -S 127.0.0.1:8099 tests/stub/router.php` in the same shell step
(background processes die with the step), waits on the port, then runs
`PHLIX_SERVER_URL=http://127.0.0.1:8099 php bin/phlix run --selftest`
(`ci.yml:241`). The job `needs: test` (`ci.yml:210`) and runs across PHP
8.3, 8.4, 8.5. The selftest (`runSelftest()` in `bin/phlix`) verifies config
loading, object graph wiring (including that `PlayerScreen`'s
`SyncPlayService` is non-null), HTTP reachability (one real `GET
/api/v1/libraries`), and decode-ok on the response body.

**Failure means:** Application fails to boot or its self-test fails.

### coverage — "Coverage Floor" (postdates C9, review console-screens-063)

One job on PHP 8.3 (`ci.yml:268`) that installs the `pcov` driver (`ci.yml:270`),
runs the **whole** suite into a Clover report —
`vendor/bin/phpunit --coverage-clover coverage.xml` (`ci.yml:279`) — and then
asserts the floor with `php scripts/coverage-threshold-check.php coverage.xml`
(`ci.yml:286`). The enforced number is that script's `DEFAULT_MIN_COVERAGE`,
**90%** of statements; `MIN_COVERAGE=…` overrides it per run.

Two reasons it is a job and not a `phpunit.xml.dist` element, both recorded in
that file's own comments: a configured coverage report forces collection in every
workflow that loads it, and `deps.yml` runs the same bare suite under
`coverage: none` (`deps.yml:48`), so PHPUnit reports "No code coverage driver
available" as a phpunit warning and `failOnWarning` makes that red — the
regression `0e3dbce` removed. The whole-suite (not per-shard) leg is deliberate:
a floor measured on half the tests is a different quantity than the one enforced.

Every inability to measure exits 1 rather than skipping — a missing report, an
empty report, unparseable XML, a missing or non-numeric metric, a zero-statement
report, an internally inconsistent one. `tests/Unit/CoverageThresholdCheckTest.php`
drives each arm as a real subprocess against planted reports, and
`tests/Unit/Screen/ScreenSuiteInventoryTest.php` pins the screen→suite inventory
this job's floor is the numeric half of. Do NOT add `|| true`, a conditional or
`continue-on-error` to either step: a gate that cannot measure must not look
clean (the phlix-server post-mortem in the script's header is the precedent).

**Failure means:** statement coverage fell below 90%, or the gate could not
measure the run at all.

### composer-audit — "Security Audit" (postdates C9, S246)

`php scripts/security-audit-check.php` (`ci.yml:324`) audits the **whole**
`composer.lock` (runtime AND development dependencies) against advisories.
Single job on PHP 8.3 (`ci.yml:318`). It must remain the **last job in the
file**: `tests/Unit/SecurityAuditCheckTest.php` slices ci.yml from
`composer-audit:` to EOF and fails on exclusion, `continue-on-error`, or any
neutering wrap (`ci.yml:301-306`).

**Failure means:** an advisory landed in the lock, or the gate was weakened.

## Build Gates (`.github/workflows/build.yml`)

### phar job (`build.yml:16-137`)

1. `composer install --no-dev` (`build.yml:34`), then `box compile` →
   `build/phlix.phar` (`build.yml:37`)
2. Asserts the built phar carries a real commit stamp (`build.yml:71-82`) —
   [CON-S34] `php build/phlix.phar version` must print `(commit <hex>)`;
   a `dev` stamp means box's `git-commit-placeholder` did not run. The step
   above it (`build.yml:39-69`) asserts the baked extension check stays
   disabled so the runtime guards remain reachable [review
   phlix-console-once-052].
3. Smoke-tests the phar (`build.yml:84-98`) — three legs, and **no `help`
   invocation**: `php build/phlix.phar --version` (`:86`);
   `php build/phlix.phar bogus || test $? -eq 2` — the unknown-command probe
   must exit 2 (`:87`); and the stub-server selftest,
   `PHLIX_SERVER_URL=http://127.0.0.1:8099 php build/phlix.phar run --selftest`
   (`:91-98`), same in-step server pattern as the CI smoke job.
4. Asserts the build is reproducible (`build.yml:100-116`) — [stable-PHAR] the
   phar is compiled a second time and both artifacts must share one sha256;
   a mismatch exits 1 with no `continue-on-error` anywhere in this workflow.
   The historical nondeterminism was box's random stub alias, pinned away by
   `box.json`'s `"alias"` key; a byte-drifting rebuild convicts here.
5. Generates `SHA256SUMS` (`sha256sum phlix.phar > SHA256SUMS` in `build/`,
   `build.yml:118-123`)
6. Uploads `phlix.phar` and `SHA256SUMS` as artifacts (`build.yml:125-137`)

### release-latest job (`build.yml:139-208`, on master push only)

Overwrites the rolling `latest` **prerelease** with the raw, directly
downloadable `phlix.phar` + `SHA256SUMS` (GitHub artifacts are always served
zipped; a Release is the only way to ship a bare runnable phar). Skipped on PRs
and tag pushes. Ordered for minimal blast radius [S-console-once-43]: the
`Verify SHA256SUMS` step (`build.yml:167-171`) runs BEFORE anything is torn
down, and the reset + tag cleanup (`build.yml:173-184`) sits immediately
before the publish (`build.yml:186-208`) — so a failed integrity check can no
longer leave the repo without a `latest` release, and the window where the
`latest` download URLs 404 is only the delete-to-publish gap. This rolling
release tracks master HEAD and is mutable by design; the durable artifacts are
the versioned releases below.

### release-tag job (`build.yml:210-292`, on tag push `v*.*.*`)

The immutable release path (not yet exercised — no `v*.*.*` tag has ever been
pushed; cutting the first one is an owner action, see
`docs/upgrade/v1.md`). The job never runs on master pushes.

1. Extracts the version from the tag name (`build.yml:228-234`) and verifies
   `SHA256SUMS` integrity (`build.yml:248-252`)
2. Compares the tag version against `PHLIX_VERSION` baked in the phar
   (`build.yml:254-270`)
3. Publishes a version-named, non-prerelease GitHub Release with
   `phlix.phar` + `SHA256SUMS` (`build.yml:272-292`); the tag is never moved
   or deleted afterwards — fixes ship as new versions.

**Failure means:** Version number mismatch between tag and built artifact.

## PHP Version Matrix (complete job inventory)

| Job (`ci.yml`)               | 8.3 | 8.4 | 8.5 | matrix `fail-fast: false` |
|------------------------------|-----|-----|-----|---------------------------|
| test (`Unit` + `Integration` legs) | ✓ | ✓ | ✓ | ✓ |
| phpstan (both legs)          | ✓   | ✓   | ✓   | ✓ |
| phpcs (both legs)            | ✓   | ✓   | ✓   | ✓ |
| smoke                        | ✓   | ✓   | ✓   | ✓ |
| i18n                         | ✓   | —   | —   | single-version job (`ci.yml:173`) |
| vendor-patches               | runner-default PHP — no setup-php step | | | |
| coverage (Coverage Floor)    | ✓   | —   | —   | single-version job (`ci.yml:268`) |
| composer-audit (Security Audit) | ✓ | — | — | single-version job (`ci.yml:318`) |

All jobs with a matrix use `fail-fast: false` — all PHP versions run to
completion regardless of individual job results. `build.yml` runs its phar job
on PHP 8.3 only (`build.yml:26`).

## 20-Run CI History

The table below captures the last 20 CI workflow runs. A red "CI" indicator in a
run does not always mean the job failed — in some cases it means the job never
executed due to earlier failure in the dependency chain or being skipped.

| Run #      | Conclusion | Duration | Date                | Job Ran |
|------------|------------|----------|---------------------|---------|
| 31365890253| failure    | 45s      | 2026-08-10T07:26:53Z| CI (Dependencies) — see schedule trigger |
| 31254376902| failure    | 1m30s    | 2026-08-08T11:10:13Z| CI job ran |
| 31254376906| failure    | 39s      | 2026-08-08T11:10:13Z| Build job ran |
| 31254252367| failure    | 1m33s    | 2026-08-08T11:06:45Z| CI job ran |
| 31254252362| failure    | 29s      | 2026-08-08T11:06:45Z| Build job ran |
| 31245575558| failure    | 1m17s    | 2026-08-08T07:10:40Z| CI job ran |
| 31245575569| success    | 43s      | 2026-08-08T07:10:40Z| Build job ran |
| 31245252710| failure    | 1m38s    | 2026-08-08T07:01:55Z| CI job ran |
| 31245252721| success    | 52s      | 2026-08-08T07:01:55Z| Build job ran |
| 31244898708| failure    | 1m16s    | 2026-08-08T06:52:27Z| CI job ran |
| 31244898735| success    | 45s      | 2026-08-08T06:52:27Z| Build job ran |
| 31229314690| success    | 1m36s    | 2026-08-08T00:09:47Z| CI job ran |
| 31229314695| success    | 49s      | 2026-08-08T00:09:47Z| Build job ran |
| 31227194438| failure    | 1m13s    | 2026-08-07T23:27:42Z| CI job ran |
| 31227194400| success    | 47s      | 2026-08-07T23:27:42Z| Build job ran |
| 31226767891| failure    | 1m0s     | 2026-08-07T23:19:25Z| CI job ran |
| 31226767899| success    | 46s      | 2026-08-07T23:19:25Z| Build job ran |
| 31225158318| failure    | 59s      | 2026-08-07T22:50:02Z| CI job ran |
| 31225158235| success    | 41s      | 2026-08-07T22:50:02Z| Build job ran |
| 31224979250| failure    | 1m45s    | 2026-08-07T22:46:40Z| CI job ran |

*(Historical record as of C9; runs listed date 2026-08-07/10.)*

**Note on red CI indicators:** A red CI status in GitHub does not always mean the
CI job itself failed. It can indicate:
- The job was skipped due to `if: false()` conditions
- The job never started because an earlier dependency (e.g. `Dependencies`) failed
- The workflow was cancelled before the CI job could execute
- The job executed but the runner crashed before reporting results

Always verify by checking the run's individual job statuses, not just the
overall workflow conclusion.

## Baseline Coverage (as of C9.1)

| Metric              | Value  |
|---------------------|--------|
| Global line cover   | 67.53% |
| PlayerScreen cover  | See phpunit.xml.dist |
| Coverage floor      | 66% global / 70% PlayerScreen — **historical**: that phpunit `<threshold>` enforcement was removed 2026-08-22 (`09b4228`/`0e3dbce`), and no coverage gate ran in CI between then and 2026-12-28, when the statement floor in `scripts/coverage-threshold-check.php` became the live gate. See "coverage" above. |

*(Dated snapshot of the measurement taken when the C9.1 floors were set; the
figures themselves are kept verbatim as history.)*

## Dependencies

- `sugarcraft/*` packages are locked to `dev-master` (`composer.json:24-39,46`)
  — upstream carries no mainline tags (see `docs/dev/dependencies.md`).
- Dependency drift is detected weekly via `deps.yml` (Monday 06:00 UTC,
  `deps.yml:29-30`).
- The workflow **never writes master** (since the 2026-10-29 supply-chain
  repair `6fba622`): it runs phpstan, phpstan-tests, phpunit and the whole-lock
  security audit against the proposed lock, and only if all pass does it open a
  PR for a human to diff-review and merge (`deps.yml:53-90`; the workflow
  header forbids restoring a master-writing path, `deps.yml:17-27`).
