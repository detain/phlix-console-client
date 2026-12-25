<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Display-surface law for {@see \Phlix\Console\I18n\ExceptionSentences}
 * (review console__writer M15): a screen must never put a raw
 * `$e->getMessage()` in front of the user. Raw transport/library prose
 * (`SQLSTATE[...]`, curl socket errors, vendor type errors) reached red
 * toasts at 44 sites across 24 screens while the sanitizer carried the
 * doctrine; every one now goes through `ExceptionSentences::sentence()`
 * (standalone reason slot) or `::composed()` (context + at most one
 * sanitized reason).
 *
 * The law is structural, line-scoped, and fail-loud:
 *
 *  - a line in `src/Screen/` that calls `->getMessage()` must either pass
 *    it through ExceptionSentences, or be a PROBE (`str_contains` /
 *    `stripos` — reads the text for classification, never displays it),
 *    or be one of the two explicitly-carried exemptions below;
 *  - comments/docblocks (`*`, `//`) are prose about the law, not violations;
 *  - the exemptions are asserted to still be what they claim: the curated
 *    `DownloadException` arm (app-authored single-line failure prose that
 *    OUTRANKS the generic sentence for usefulness) and the login/register
 *    maps (server envelope prose is wire truth by ExceptionSentences' own
 *    doctrine). If an exemption's surrounding code changes, the pin
 *    reddens and the author re-adjudicates it here.
 *
 * Scope is the render surface: `error_log()` sinks are where the
 * diagnostics are SUPPOSED to land and are deliberately outside this law
 * — both sites outside the scanned directory (DownloadService, the WS
 * callback guards) and in-screen lines that literally hand the raw message
 * to error_log (the scanner skips any line carrying `error_log(`; e.g. the
 * parental delete-after-create diagnostic). The sinks' own venue is pinned by
 * {@see testTheErrorLogSinkIsAFileNotTheRenderSurface()}: boot redirects
 * error_log to a file so even the sanctioned sink can never be the canvas
 * [review console__screens-007] — and behaviourally by
 * {@see testAForcedFailureAfterRealBootKeepsThePaintedFrameClean()}, which
 * forces a real failure through a real boot in a real terminal [review
 * console__admin-036 / S-admin-25].
 */
final class ExceptionProseDisplayGuardTest extends TestCase
{
    /** Screen directory whose toasts/overlays this law guards. */
    private const SCREEN_DIR = 'src/Screen';

    /**
     * Carried exemptions: file basename => [needle proving the shape, allowed line].
     * Both must appear together or the exemption is stale (and the raw site
     * becomes a violation again).
     *
     * @var array<string, array{string, string}>
     */
    private const EXEMPTIONS = [
        'DetailScreen.php' => [
            'instanceof DownloadException',
            '? $e->getMessage()',
        ],
    ];

    public function testNoScreenDisplaysARawThrowableMessage(): void
    {
        $root = self::repoRoot();
        $files = glob($root . '/' . self::SCREEN_DIR . '/*.php');
        self::assertIsArray($files, 'src/Screen is missing — wrong venue, not a clean scan');
        self::assertGreaterThan(10, count($files), 'the screen census collapsed; guard mis-located');

        $violations = [];
        foreach ($files as $path) {
            $lines = file($path);
            self::assertIsArray($lines);
            $basename = basename($path);

            foreach ($lines as $index => $line) {
                if (!str_contains($line, '->getMessage()')) {
                    continue;
                }

                $trimmed = trim($line);
                if (str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//')) {
                    continue; // prose about the law
                }

                if (str_contains($line, 'error_log(')) {
                    continue; // the header's documented sink scope, enforced line-side
                }

                if (
                    str_contains($line, 'ExceptionSentences::')
                    || str_contains($line, 'str_contains(')
                    || str_contains($line, 'stripos(')
                ) {
                    continue; // sanitized or a probe
                }

                if (self::exempted($basename, $lines, (int) $index)) {
                    continue;
                }

                $violations[] = $basename . ':' . ($index + 1) . ' ' . $trimmed;
            }
        }

        self::assertSame(
            [],
            $violations,
            'Raw $e->getMessage() reached the render surface — internals (SQLSTATE, curl, vendor'
            . ' type errors) leaking into user-visible toasts. Route through'
            . ' ExceptionSentences::sentence()/composed() [review M15]. Violations: '
            . implode(' | ', $violations),
        );
    }

    public function testTheExceptionSentencesChokepointIsLiveNotDecorative(): void
    {
        $root = self::repoRoot();
        $users = 0;
        foreach ((array) glob($root . '/' . self::SCREEN_DIR . '/*.php') as $path) {
            if (str_contains((string) file_get_contents((string) $path), 'ExceptionSentences::')) {
                $users++;
            }
        }

        self::assertGreaterThanOrEqual(
            20,
            $users,
            'The M15 sweep left fewer than twenty screens consuming the chokepoint — something'
            . ' re-inlined raw prose or the sanitizer went unused again.',
        );
    }

    /**
     * [review console__screens-007] the law's second half: the LOG surface
     * must not be the render surface either. error_log()'s CLI default sink
     * is stderr — under the alternate-screen TUI the very canvas the
     * renderer paints, so a sanctioned diagnostic (this file's own scope
     * excludes error_log sites) still spliced raw text onto live rows.
     * Boot (bin/phlix) redirects the sink to a file under the config dir,
     * and App::boot repeats the redirect as the library-consumer belt
     * [phlix-console-playback-030]. Structural pair-pin: both seats keep
     * their ini_set to a file path, so neither leg can quietly regress to
     * the stderr venue.
     */
    public function testTheErrorLogSinkIsAFileNotTheRenderSurface(): void
    {
        $root = self::repoRoot();

        $bin = (string) file_get_contents($root . '/bin/phlix');
        $this->assertStringContainsString(
            "ini_set('error_log'",
            $bin,
            'bin/phlix lost its boot redirect of the error_log sink [screens-007]'
        );
        $this->assertStringContainsString(
            "Config::dir() . '/logs'",
            $bin,
            'the boot sink must be a file under the config dir, not a hardcoded path [screens-007]'
        );

        $app = (string) file_get_contents($root . '/src/App.php');
        // [review console-shell-021] the belt moved to a named constant so the
        // claim/rotate arms and the sink share one path; the pin follows the
        // shape — the sink is still a file named phlix-error.log under
        // Config::dir() . '/logs', never the render surface.
        $this->assertStringContainsString(
            "private const ERROR_LOG_FILE = 'phlix-error.log';",
            $app,
            'the file-sink belt must still name phlix-error.log [screens-007 / playback-030 / shell-021]'
        );
        $this->assertStringContainsString(
            "\$file = \$dir . '/' . self::ERROR_LOG_FILE;",
            $app,
            'the sink path must still derive from Config::dir(), not a hardcoded HOME [screens-007 / shell-021]'
        );
        $this->assertStringContainsString(
            "ini_set('error_log', \$file);",
            $app,
            'App::boot must keep the file-sink belt for library consumers [screens-007 / playback-030]'
        );
    }

    /**
     * [review console__admin-036 / S-admin-25] the behavioural twin of the
     * pair-pin above. QA's live complaint: a failed login painted
     * 'login failed: Phlix\Console\Api\NetworkError: … RuntimeException:
     * … (ECONNREFUSED)' across visible canvas rows, because error_log()'s
     * CLI default sink is stderr — the render surface under the
     * alternate screen. The structural pins above only convict edits to
     * the literals; they cannot convict a misbehaving venue. This test
     * boots the real bin/phlix seat inside a `script(1)` PTY (carried by
     * the 'doctor' arm, the only lightweight command whose case breaks
     * instead of exit()ing, so control returns to the driver after the
     * eager sink redirect has run), forces the exact QA failure chain
     * through the real ExceptionSentences chokepoint, and inspects the
     * byte stream the terminal actually received: the frame must carry
     * the curated sentence and none of the transport internals, while the
     * redirected file sink must carry the chain verbatim. Curated i18n
     * prose on the frame is lawful — the display law governs internals,
     * not sentences. Isolated PTY via script(1); the user's tmux is never
     * touched.
     */
    public function testAForcedFailureAfterRealBootKeepsThePaintedFrameClean(): void
    {
        $script = self::ptyHarness();
        if ($script === null) {
            self::markTestSkipped(
                'script(1) is unavailable — the render-surface venue cannot be pinned in this environment'
            );
        }

        $root = self::repoRoot();
        $scratch = self::scratchDir();
        $home = $scratch . '/home';
        if (!mkdir($home, 0o700, true) && !is_dir($home)) {
            throw new RuntimeException("scratch HOME {$home} could not be created");
        }

        $driver = $scratch . '/driver.php';
        $typescript = $scratch . '/frame.log';
        file_put_contents($driver, self::frameDriverSource());

        $process = proc_open(
            [$script, '-qec', PHP_BINARY . ' ' . escapeshellarg($driver) . ' ' . escapeshellarg($root), $typescript],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $scratch . '/harness.out.log', 'w'],
                2 => ['file', $scratch . '/harness.err.log', 'w'],
            ],
            $pipes,
            $root,
            [
                'HOME' => $home,
                'XDG_CONFIG_HOME' => $home . '/.config',
                'TERM' => 'xterm-256color',
                'LANG' => 'C',
                'LC_ALL' => 'C',
                'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
            ],
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Failed to open the script(1) PTY harness');
        }
        // stdin EOF: script(1) keeps pumping the session until the child exits.
        fclose($pipes[0]);

        $deadlineAt = microtime(true) + 20.0;
        while (proc_get_status($process)['running']) {
            if (microtime(true) > $deadlineAt) {
                proc_terminate($process, SIGKILL);
                proc_close($process);
                self::fail('the PTY frame harness timed out — no verdict on the render surface [admin-036]');
            }
            usleep(20000);
        }

        $exitCode = proc_close($process);
        self::assertSame(0, $exitCode, 'a non-zero boot-driver exit poisons every frame assertion below');

        $frame = (string) file_get_contents($typescript);

        // The capture was live, and the curated path rendered its toast text.
        self::assertStringContainsString(
            'PHLIX-GUARD-FRAME-SENTINEL',
            $frame,
            'the PTY capture produced no sentinel — a harness misfire, not a verdict',
        );
        self::assertStringContainsString(
            'Could not reach the server. Check the URL and your connection.',
            $frame,
            'the curated errors.network sentence must still reach the user [M15 display law]',
        );

        // The exact QA complaint: none of the failure chain may reach the
        // painted frame — internals belong to the log surface only.
        $internals = ['ECONNREFUSED', 'Connection refused', 'RuntimeException', 'NetworkError', 'login failed'];
        foreach ($internals as $internal) {
            self::assertStringNotContainsString(
                $internal,
                $frame,
                "transport-chain internal '{$internal}' reached the painted frame [admin-036]",
            );
        }

        // And the diagnostic is not lost: it landed verbatim in the file sink.
        $sinkFile = $home . '/.config/phlix/logs/phlix-error.log';
        self::assertFileExists($sinkFile, 'boot must create the redirected error_log sink [screens-007]');
        $sink = (string) file_get_contents($sinkFile);
        self::assertStringContainsString(
            'login failed: Phlix\Console\Api\NetworkError',
            $sink,
            'the chokepoint diagnostic belongs in the file sink',
        );
        self::assertStringContainsString(
            ' <- RuntimeException: Connection to tcp://127.0.0.1:9 failed: Connection refused (ECONNREFUSED)',
            $sink,
            'the unwrapped transport chain belongs in the file sink [w12 L1 doctrine]',
        );
    }

    /**
     * Path to the util-linux script(1) PTY harness, or null where absent
     * (venue-skip idiom mirrors the PharTest skips).
     */
    private static function ptyHarness(): ?string
    {
        foreach (['/usr/bin/script', '/bin/script'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Scratch root for the frame harness; mirrors BinPhlixTest::scratchHome(). */
    private static function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-admin036-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new RuntimeException("scratch dir {$dir} could not be created");
        }

        return $dir;
    }

    /**
     * The driver bin/phlix's boot seat runs under the PTY: it executes the
     * real binary through the 'doctor' arm (eager error_log sink redirect
     * included; that case breaks so the include returns) and then forces
     * the admin-036 failure chain through ExceptionSentences::composed(),
     * echoing the curated return and a frame sentinel.
     */
    private static function frameDriverSource(): string
    {
        return <<<'PHP'
        <?php
        $repo = $argv[1];
        require $repo . '/vendor/autoload.php';

        // Real boot seat: the eager error_log sink redirect runs above the
        // command switch, and 'doctor' breaks (does not exit) so control
        // returns here with the redirected venue still in effect.
        $argv = [$repo . '/bin/phlix', 'doctor'];
        include $repo . '/bin/phlix';

        // The QA chain (admin-036): transport detail parked in the previous
        // link, routed through the real chokepoint.
        $failure = new \Phlix\Console\Api\NetworkError(
            'Network request failed',
            0,
            null,
            new \RuntimeException('Connection to tcp://127.0.0.1:9 failed: Connection refused (ECONNREFUSED)'),
        );
        echo \Phlix\Console\I18n\ExceptionSentences::composed('login', $failure), "\n";
        echo "PHLIX-GUARD-FRAME-SENTINEL\n";
        PHP;
    }

    /**
     * @param list<string> $lines
     * @phpstan-param array<array-key, string> $lines
     */
    private static function exempted(string $basename, array $lines, int $index): bool
    {
        if (!isset(self::EXEMPTIONS[$basename])) {
            return false;
        }

        [$needle, $allowed] = self::EXEMPTIONS[$basename];
        if (trim($lines[$index]) !== $allowed) {
            return false;
        }

        // The curated-instanceof shape must sit in the three lines above.
        $window = implode('', array_slice($lines, max(0, $index - 3), 3));

        return str_contains($window, $needle);
    }

    private static function repoRoot(): string
    {
        $root = dirname(__DIR__);
        if (!is_file($root . '/bin/phlix')) {
            throw new RuntimeException('repo root lookup failed from ' . __DIR__);
        }

        return $root;
    }
}
