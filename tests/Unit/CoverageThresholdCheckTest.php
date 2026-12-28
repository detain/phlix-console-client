<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * [review console-screens-063 / S-screens-061] the coverage floor's own gate test.
 *
 * A floor that cannot measure is worse than no floor: it reads green. The
 * phlix-server estate has that exact scar tissue recorded at length — its
 * predecessor step parsed the Clover report with `xmllint`, which is not on the
 * runner image, swallowed the 127 with `2>/dev/null || echo "0"`, and the very
 * next line read the resulting `0` as "empty report, nothing to check" and
 * `exit 0`'d. MIN_COVERAGE=40 gated nothing for the life of that repo.
 *
 * So this file does not test the arithmetic in isolation, it tests that EVERY
 * failure mode is loud: a missing report, an empty report, unparseable XML, a
 * missing metric, a non-numeric metric, a zero-statement report and an
 * internally inconsistent report must all exit 1. The zero-statement arm is the
 * one that used to `exit 0`, so it is pinned by name.
 *
 * The gate is driven as a real subprocess against planted reports — the same
 * shape `SecurityAuditCheckTest` uses for the security-audit gate — because a
 * gate whose failure path only exists in-process proves nothing about what the
 * CI step sees.
 *
 * The last two tests pin the wiring rather than the logic: a gate no job runs is
 * the same fiction as a floor no step enforces, and a doc that names a different
 * number from the one the script enforces is a floor nobody can trust.
 */
final class CoverageThresholdCheckTest extends TestCase
{
    private const SCRIPT   = __DIR__ . '/../../scripts/coverage-threshold-check.php';

    private const WORKFLOW = __DIR__ . '/../../.github/workflows/ci.yml';

    private const DOC      = 'docs/steps/ci-baseline-C9.md';

    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workDir = sys_get_temp_dir() . '/phlix-covgate-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->workDir, 0o700, true), 'could not create the scratch dir');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->workDir);

        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // The verdict.
    // -----------------------------------------------------------------------

    public function testAReportAtTheDefaultFloorPasses(): void
    {
        $report = $this->clover(1000, 950);
        $result = $this->runGate($report);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('Statement coverage: 95.00% (950 / 1000)', $result['output']);
        self::assertStringContainsString('Coverage check passed.', $result['output']);
    }

    public function testAReportBelowTheDefaultFloorFails(): void
    {
        $result = $this->runGate($this->clover(1000, 899));

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('::error::', $result['output']);
        self::assertStringContainsString('below minimum', $result['output']);
    }

    /**
     * Boundary: exactly on the floor is a pass. A `<` that became a `<=` would
     * reject the measured value the day someone raises the floor to the
     * measurement, and nobody would trust the ratchet again.
     */
    public function testTheFloorIsInclusiveAtItsEdge(): void
    {
        $floor  = self::defaultFloor();
        $result = $this->runGate($this->clover(1000, (int) round($floor * 10)));

        self::assertSame(0, $result['exit'], $result['output']);
    }

    // -----------------------------------------------------------------------
    // MIN_COVERAGE: the owner-facing knob.
    // -----------------------------------------------------------------------

    public function testMinCoverageRaisesTheBarForOneRun(): void
    {
        $result = $this->runGate($this->clover(1000, 950), ['MIN_COVERAGE' => '96']);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('Minimum required:   96%', $result['output']);
    }

    public function testMinCoverageLowersTheBarForOneRun(): void
    {
        $result = $this->runGate($this->clover(1000, 500), ['MIN_COVERAGE' => '50']);

        self::assertSame(0, $result['exit'], $result['output']);
    }

    public function testANonNumericMinCoverageIsAFailureNotADefault(): void
    {
        $result = $this->runGate($this->clover(1000, 950), ['MIN_COVERAGE' => 'plenty']);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('is not a number', $result['output']);
    }

    // -----------------------------------------------------------------------
    // Every inability to measure must be LOUD. These are the arms that were
    // `exit 0` in the defect this gate replaces.
    // -----------------------------------------------------------------------

    public function testAMissingReportFailsTheGate(): void
    {
        $result = $this->runGate($this->workDir . '/never-written.xml');

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('does not exist', $result['output']);
    }

    public function testAnEmptyReportFailsTheGate(): void
    {
        $path = $this->workDir . '/empty.xml';
        file_put_contents($path, '');

        $result = $this->runGate($path);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('is empty (0 bytes)', $result['output']);
    }

    public function testAnUnparseableReportFailsTheGate(): void
    {
        $result = $this->runGate($this->write('<coverage><project><metrics '));

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('not parseable XML', $result['output']);
    }

    public function testAMissingMetricFailsTheGate(): void
    {
        $result = $this->runGate($this->clover(1000, null));

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('has no coveredstatements', $result['output']);
    }

    public function testANonNumericMetricFailsTheGate(): void
    {
        $result = $this->runGate($this->clover('many', 950));

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('is not a non-negative integer', $result['output']);
    }

    /**
     * THE dead-gate arm. `statements="0"` means the run measured nothing — the
     * predecessor treated that as "nothing to check" and passed. A gate that
     * cannot measure must fail, and this pin is what stops it being softened
     * back into a skip.
     */
    public function testAZeroStatementReportFailsAndNeverSkips(): void
    {
        $result = $this->runGate($this->clover(0, 0));

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('measured nothing', $result['output']);
    }

    public function testAnInternallyInconsistentReportFailsTheGate(): void
    {
        $result = $this->runGate($this->clover(500, 600));

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('internally inconsistent', $result['output']);
    }

    // -----------------------------------------------------------------------
    // Wiring: a gate no job runs is the same fiction as a floor no step enforces.
    // -----------------------------------------------------------------------

    public function testTheCoverageJobRunsTheGateAgainstADriver(): void
    {
        $yaml = (string) file_get_contents(self::WORKFLOW);

        self::assertStringContainsString(
            'php scripts/coverage-threshold-check.php',
            $yaml,
            'the floor is only real if a CI step runs it — this is the step.',
        );

        $job = self::coverageJob($yaml);

        // The whole point of keeping the threshold out of phpunit.xml.dist is
        // that only a job WITH a driver may collect. A coverage job that forgot
        // its driver cannot produce the report it gates on.
        self::assertStringContainsString(
            'coverage: pcov',
            $job,
            'the coverage job must install a driver or it can only ever measure nothing.',
        );
        self::assertStringContainsString('--coverage-clover', $job);

        // The job's own comments NAME the dead-gate pattern to forbid it, so the
        // check runs on executable lines only — otherwise the warning about
        // `|| true` would convict the job that carries it.
        $executable = self::withoutCommentLines($job);
        self::assertStringNotContainsString(
            '|| true',
            $executable,
            'a swallowed exit code is the exact corpse this gate was written to bury.',
        );
        self::assertStringNotContainsString('continue-on-error', $executable);
    }

    /**
     * Drop whole-line YAML comments, keeping executable content. A `#` that opens
     * a line (after indentation) is a comment; the workflows in this repo carry no
     * trailing-comment prose worth parsing around.
     */
    private static function withoutCommentLines(string $yaml): string
    {
        $kept = [];
        foreach (preg_split('/\R/', $yaml) ?: [] as $line) {
            if (preg_match('/^\s*#/', $line) === 1) {
                continue;
            }

            $kept[] = $line;
        }

        return implode("\n", $kept);
    }

    /**
     * The doc and the script must state one number. A doc that drifts above the
     * enforced floor advertises a bar CI does not hold; one that drifts below
     * hides it.
     */
    public function testTheDocumentedFloorEqualsTheEnforcedOne(): void
    {
        $doc     = (string) file_get_contents(self::DOC);
        $section = self::coverageSection($doc);
        $floor   = self::defaultFloor();

        self::assertMatchesRegularExpression(
            '/' . preg_quote(self::formatFloor($floor), '/') . '\s*%/',
            $section,
            'docs/steps/ci-baseline-C9.md no longer names the floor the script enforces ('
            . $floor . '%) — move the doc and DEFAULT_MIN_COVERAGE in the same change.',
        );
    }

    /**
     * Non-vacuity control for the floor parse: the reader must actually see the
     * constant, so a renamed or removed constant cannot pass the pin above by
     * comparing against a default the test invented.
     */
    public function testTheFloorIsReadFromTheScriptNotRestated(): void
    {
        $source = (string) file_get_contents(self::SCRIPT);

        self::assertSame(
            1,
            preg_match('/^const DEFAULT_MIN_COVERAGE\s*=\s*([0-9.]+);/m', $source, $matches),
            'scripts/coverage-threshold-check.php must declare DEFAULT_MIN_COVERAGE exactly once — '
            . 'this test reads the enforced value rather than pattern-matching prose.',
        );
        self::assertGreaterThan(0.0, (float) $matches[1]);
        self::assertLessThanOrEqual(100.0, (float) $matches[1]);
    }

    // -----------------------------------------------------------------------
    // Helpers.
    // -----------------------------------------------------------------------

    /**
     * @param array<string,string> $env
     *
     * @return array{exit: int, output: string}
     */
    private function runGate(string $reportPath, array $env = []): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes       = [];
        $process     = proc_open(
            ['php', self::SCRIPT, $reportPath],
            $descriptors,
            $pipes,
            null,
            $env === [] ? null : $env + ['PATH' => (string) getenv('PATH')],
        );

        self::assertNotFalse($process, 'could not start the coverage gate script');

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => $stdout . $stderr];
    }

    /**
     * A minimal PHPUnit-shaped Clover document. Either metric can be withheld
     * (null) or given a non-numeric value (string) to drive the loud arms.
     */
    private function clover(int|string|null $statements, int|string|null $covered): string
    {
        $attrs = '';
        if ($statements !== null) {
            $attrs .= ' statements="' . $statements . '"';
        }
        if ($covered !== null) {
            $attrs .= ' coveredstatements="' . $covered . '"';
        }

        return $this->write(
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<coverage generated="1760000000">' . "\n"
            . '  <project timestamp="1760000000">' . "\n"
            . '    <metrics files="2" loc="120" ncloc="100" classes="2" methods="8"'
            . ' coveredmethods="6" conditionals="0" coveredconditionals="0"'
            . ' paths="0" coveredpaths="0" lines="60" executedlines="50"'
            . $attrs . '/>' . "\n"
            . '  </project>' . "\n"
            . '</coverage>' . "\n"
        );
    }

    private function write(string $contents): string
    {
        $path = $this->workDir . '/report-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($path, $contents);

        return $path;
    }

    private static function defaultFloor(): float
    {
        $source = (string) file_get_contents(self::SCRIPT);

        self::assertSame(
            1,
            preg_match('/^const DEFAULT_MIN_COVERAGE\s*=\s*([0-9.]+);/m', $source, $matches),
            'the coverage gate must declare its floor as DEFAULT_MIN_COVERAGE',
        );

        return (float) $matches[1];
    }

    /** 90.0 prints as "90" so the doc's `90%` and the script agree as text. */
    private static function formatFloor(float $floor): string
    {
        $text = rtrim(rtrim(sprintf('%.2f', $floor), '0'), '.');

        return $text === '' ? '0' : $text;
    }

    /**
     * The coverage job block, from its key to the next job key.
     */
    private static function coverageJob(string $yaml): string
    {
        $start = strpos($yaml, "\n  coverage:\n");
        self::assertNotFalse($start, 'ci.yml must declare a `coverage:` job');

        $rest = substr($yaml, $start + 1);
        $next = strpos($rest, "\n  composer-audit:", 1);
        self::assertNotFalse($next, 'the coverage job must sit before composer-audit, which stays last');

        return substr($rest, 0, $next);
    }

    private static function coverageSection(string $doc): string
    {
        $start = strpos($doc, '### coverage');
        self::assertNotFalse($start, 'the doc must document the coverage gate');

        $end = strpos($doc, '### composer-audit', $start);
        self::assertNotFalse($end, 'the coverage section must precede the composer-audit section');

        return substr($doc, $start, $end - $start);
    }
}
