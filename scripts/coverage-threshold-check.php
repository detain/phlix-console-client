<?php

/**
 * The console client's minimum-coverage gate: make the floor the owner asked for
 * in [review console-screens-063 / S-screens-061] actually executable.
 *
 * ## Why the floor lives HERE and not in phpunit.xml.dist
 *
 * `phpunit.xml.dist` carries a comment saying the same thing in the file's own
 * words: a configured coverage `<report>` forces collection in EVERY workflow
 * that loads that file, and `deps.yml` runs the bare suite under `coverage: none`
 * — so PHPUnit's CodeCoverage::activate finds no driver and emits "No code
 * coverage driver available" as a phpunit WARNING, which `failOnWarning="true"`
 * turns into a red build. That is exactly what `0e3dbce` removed on 2026-08-22.
 * `tests/Docs/CiBaselineClaimsDocsTest` additionally pins the absence of a
 * threshold element from that file. So the floor is a command-line gate in a job
 * that has a driver, and `phpunit.xml.dist` stays driver-agnostic.
 *
 * ## Why PHP rather than xmllint / bc
 *
 * The phlix-server estate has the scar tissue for the shell-tool shape of this
 * gate: `scripts/coverage-threshold-check.php` there documents at length that
 * its predecessor piped the Clover report through `xmllint` and `bc`, neither of
 * which is installed on the GitHub runner image, and swallowed the failure with
 * `2>/dev/null || echo "0"` — which the next line read as "empty report" and
 * rewarded with `exit 0`. A floor of 40% therefore gated nothing for the life of
 * that repo. PHP is already guaranteed here (setup-php ran, and the suite that
 * wrote this report ran on it), so this file parses its own input and does its
 * own arithmetic.
 *
 * ## The contract
 *
 * Every failure mode is LOUD. There is deliberately no `exit 0` fallback and no
 * `|| echo "0"` anywhere in this file: a missing report, an empty report, a
 * missing parser, an unparseable report, a missing or non-numeric metric, a
 * zero-statement report and an internally inconsistent report are ALL exit 1. A
 * gate that cannot measure must not report success — "invisible" is
 * indistinguishable from "clean", and that is the whole defect class.
 *
 * `tests/Unit/CoverageThresholdCheckTest.php` proves each of those arms convicts
 * against planted reports, so a future edit that softens one has to pass through
 * that file on purpose rather than by accident.
 *
 * Usage:
 *   php scripts/coverage-threshold-check.php [path/to/coverage.xml]
 *   MIN_COVERAGE=92 php scripts/coverage-threshold-check.php
 *
 * Exit codes: 0 = coverage met the floor. 1 = below floor, OR the gate could not
 * measure at all (which is a failure, not a skip).
 */

declare(strict_types=1);

/**
 * The floor, in statement-coverage percent.
 *
 * Owner-facing history: the C9 baseline asked for 66% global and 70% on
 * PlayerScreen (`docs/steps/ci-baseline-C9.md`), enforced through a phpunit
 * threshold element that PHPUnit 11 schema validation rejected, so it was removed
 * on 2026-08-22 and no floor ran in CI between then and this gate.
 *
 * The value below is a RATCHET, not an aspiration. Measured at the moment this
 * gate was introduced: 94.49% statement coverage (23,471 of 24,839 statements,
 * full suite, PHP 8.3, pcov). 90% is chosen because it is (a) far above the old
 * 66% floor, so the gate is real rather than decorative, (b) four points below
 * the measurement, so ordinary refactoring does not trip it, and (c) a number a
 * reader can check against the report. Raising it toward the measurement, or
 * adding a per-file floor for the screens, is an owner call — the seat names the
 * threshold value as one.
 */
const DEFAULT_MIN_COVERAGE = 90.0;

/**
 * Emit a GitHub Actions error annotation and stop.
 *
 * Annotations go to STDOUT because that is the stream the runner scans for
 * workflow commands, and it is what this repo's `security-audit-check.php`
 * already does with its `echo "::error::..."` guards.
 */
function fail(string $headline, string ...$detail): never
{
    fwrite(STDOUT, '::error::' . $headline . "\n");

    foreach ($detail as $line) {
        fwrite(STDOUT, '  ' . $line . "\n");
    }

    exit(1);
}

$reportPath = $argv[1] ?? (dirname(__DIR__) . '/coverage.xml');

// ---------------------------------------------------------------------------
// Guard 1 — the report exists and has bytes in it.
// ---------------------------------------------------------------------------

if (!is_file($reportPath)) {
    fail(
        sprintf('Coverage report "%s" does not exist — the coverage gate cannot run.', $reportPath),
        'The "Run the whole suite with Clover coverage" step in .github/workflows/ci.yml writes it',
        'with --coverage-clover, so a missing file means that leg failed or pcov did not load.',
        'Fix the run; do not skip the gate.',
    );
}

if (filesize($reportPath) === 0) {
    fail(sprintf('Coverage report "%s" is empty (0 bytes).', $reportPath));
}

// ---------------------------------------------------------------------------
// Guard 2 — a parser is actually present.
//
// ext-dom is bundled with PHP and on by default, so this should never fire —
// which is precisely why it is an assertion rather than an assumption. This is
// the direct analogue of this repo's "Assert PHPCS is actually installed" step.
// ---------------------------------------------------------------------------

if (!class_exists(DOMDocument::class) || !class_exists(DOMXPath::class)) {
    fail(
        'PHP is missing ext-dom (DOMDocument/DOMXPath) — the coverage report cannot be parsed.',
        'Add "dom" to the setup-php `extensions:` list of the coverage job in',
        '.github/workflows/ci.yml. Do NOT wrap this check in a conditional that',
        'skips when the parser is absent.',
    );
}

// ---------------------------------------------------------------------------
// Guard 3 — the report parses.
// ---------------------------------------------------------------------------

$previousUseErrors = libxml_use_internal_errors(true);
libxml_clear_errors();

$dom    = new DOMDocument();
$loaded = $dom->load($reportPath, LIBXML_NONET);

$parseErrors = libxml_get_errors();
libxml_clear_errors();
libxml_use_internal_errors($previousUseErrors);

if ($loaded === false) {
    $first = $parseErrors[0] ?? null;

    fail(
        sprintf('Coverage report "%s" is not parseable XML.', $reportPath),
        $first instanceof LibXMLError
            ? sprintf('libxml: %s (line %d)', trim($first->message), $first->line)
            : 'libxml reported no detail.',
    );
}

// ---------------------------------------------------------------------------
// Guard 4 — the metrics are present AND numeric.
//
// An attribute that is absent, empty or non-numeric means the report is not the
// shape this gate understands, and the honest response is to fail rather than to
// invent a 0 and skip.
// ---------------------------------------------------------------------------

$xpath = new DOMXPath($dom);

/**
 * Read one project-level Clover metric as a non-negative integer, or die trying.
 */
function readMetric(DOMXPath $xpath, string $attribute, string $reportPath): int
{
    $expression = '/coverage/project/metrics/@' . $attribute;
    $nodes      = $xpath->query($expression);

    if ($nodes === false || $nodes->length === 0) {
        fail(
            sprintf('Coverage report "%s" has no %s at %s.', $reportPath, $attribute, $expression),
            'PHPUnit\'s Clover writer always emits this attribute, so its absence means the file',
            'is not PHPUnit Clover XML (Cobertura\'s @line-rate, for instance, lives elsewhere).',
        );
    }

    $raw = trim((string) $nodes->item(0)?->nodeValue);

    if ($raw === '' || preg_match('/^\d+$/', $raw) !== 1) {
        fail(
            sprintf('Coverage metric %s is not a non-negative integer.', $attribute),
            sprintf('Parsed value: "%s" (from %s)', $raw, $expression),
            'A gate that cannot read its own input must fail, not skip.',
        );
    }

    return (int) $raw;
}

$statements = readMetric($xpath, 'statements', $reportPath);
$covered    = readMetric($xpath, 'coveredstatements', $reportPath);

// ---------------------------------------------------------------------------
// Guard 5 — a zero-statement report is BROKEN, not a reason to skip.
// ---------------------------------------------------------------------------

if ($statements === 0) {
    fail(
        'Coverage report contains 0 statements — the run measured nothing.',
        'This is a BROKEN report, not an empty one. Check that a coverage driver (pcov) is',
        'loaded and that phpunit.xml.dist\'s <source> still includes src/.',
        'A gate that measures nothing must never report success.',
    );
}

if ($covered > $statements) {
    fail(sprintf(
        'Coverage report is internally inconsistent: coveredstatements (%d) > statements (%d).',
        $covered,
        $statements,
    ));
}

// ---------------------------------------------------------------------------
// The threshold itself.
// ---------------------------------------------------------------------------

$minRaw      = getenv('MIN_COVERAGE');
$minCoverage = DEFAULT_MIN_COVERAGE;

if (is_string($minRaw) && trim($minRaw) !== '') {
    $minRaw = trim($minRaw);

    if (!is_numeric($minRaw)) {
        fail(
            sprintf('MIN_COVERAGE is set to "%s", which is not a number.', $minRaw),
            'Set it to a percentage (e.g. MIN_COVERAGE=92) or unset it to use the default.',
        );
    }

    $minCoverage = (float) $minRaw;
}

// Round before comparing so the printed figure and the verdict can never
// disagree at the boundary.
$percentage = round($covered * 100 / $statements, 2);

fwrite(STDOUT, sprintf("Statement coverage: %.2f%% (%d / %d)\n", $percentage, $covered, $statements));
fwrite(STDOUT, sprintf("Minimum required:   %s%%\n", rtrim(rtrim(sprintf('%.2f', $minCoverage), '0'), '.')));

if ($percentage < $minCoverage) {
    fail(sprintf('Coverage %.2f%% is below minimum %.2f%%', $percentage, $minCoverage));
}

fwrite(STDOUT, "Coverage check passed.\n");

exit(0);
