<?php

declare(strict_types=1);

namespace Phlix\Console\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the bin/phlix CLI entry point.
 *
 * Verifies:
 * - `help` exits 0 and prints help text
 * - `bogus-command` exits 2 and prints error to STDERR
 * - `--version` exits 0 and prints "phlix <version>"
 * - `version` exits 0 and prints "phlix <version>"
 */
final class BinPhlixTest extends TestCase
{
    private string $binPath;

    protected function setUp(): void
    {
        $this->binPath = __DIR__ . '/../bin/phlix';
    }

    public function testHelpExitsZero(): void
    {
        $output = $this->runPhlix(['help']);
        $this->assertSame(0, $output['exitCode'], 'help should exit with code 0');
    }

    public function testHelpPrintsUsage(): void
    {
        $output = $this->runPhlix(['help']);
        $this->assertStringContainsString('phlix — Phlix console client', $output['stdout']);
        $this->assertStringContainsString('phlix doctor', $output['stdout']);
        $this->assertStringContainsString('phlix poster', $output['stdout']);
        $this->assertStringContainsString('phlix frame', $output['stdout']);
        $this->assertStringContainsString('phlix run', $output['stdout']);
        $this->assertStringContainsString('phlix version', $output['stdout']);
        $this->assertStringContainsString('phlix help', $output['stdout']);
    }

    /**
     * CON-S22: the doctor truth rows (extension census, external-tool PATH
     * probe, colour verdict, poster-cache lines) and the terminfo wording of
     * the capability report are pinned, so a silent row loss reddens CI.
     */
    public function testDoctorPrintsTheExtensionToolColourAndCacheRows(): void
    {
        $result = $this->runPhlixWithDeadline(['doctor'], 15.0, $this->scratchHome());

        $this->assertSame(0, $result['exitCode'], 'doctor stderr: ' . $result['stderr']);
        $out = $result['stdout'];
        $this->assertStringContainsString("PHP extensions:\n", $out);
        foreach (['gd', 'intl', 'mbstring', 'ffi', 'json', 'curl', 'pcntl'] as $ext) {
            $this->assertMatchesRegularExpression(
                '/^  ' . preg_quote($ext, '/') . ' *: (loaded|MISSING)$/m',
                $out,
                "doctor lost the $ext extension row"
            );
        }
        $this->assertStringContainsString("External tools (PATH):\n", $out);
        foreach (['ffmpeg', 'ffprobe', 'ffplay', 'mpv'] as $tool) {
            $this->assertMatchesRegularExpression(
                '/^  ' . preg_quote($tool, '/') . ' *: \S/m',
                $out,
                "doctor lost the $tool PATH row"
            );
        }
        $this->assertMatchesRegularExpression('/^Colour output: (enabled|suppressed \([^)]*\))$/m', $out);
        $this->assertStringContainsString('Poster cache directory: ', $out);
        $this->assertMatchesRegularExpression('/^Poster cache entry limit: \d+$/m', $out);
        $this->assertMatchesRegularExpression('/^Poster cache current entries: \d+$/m', $out);
        $this->assertStringContainsString('Protocol source : environment (+terminfo database)', $out);
    }

    /**
     * [review console-once-019] the found arm of the PATH probe: with PATH
     * pinned to a stub directory holding an executable `ffprobe`, doctor must
     * name that exact candidate — ffprobe is required by the frame/poster
     * workflows and used to be missing from the probe list entirely. The
     * other three tools sit outside the stub, so they stay "not found",
     * which is what proves the probe reads PATH rather than the host.
     */
    public function testDoctorFindsAStubbedToolOnPath(): void
    {
        $stub = $this->scratchPathDir();
        file_put_contents($stub . '/ffprobe', "#!/bin/sh\nexit 0\n");
        chmod($stub . '/ffprobe', 0o755);

        $result = $this->runPhlixWithDeadline(['doctor'], 15.0, $this->scratchHome(), ['PATH' => $stub]);

        $this->assertSame(0, $result['exitCode'], 'doctor stderr: ' . $result['stderr']);
        $this->assertMatchesRegularExpression(
            '/^  ffprobe *: ' . preg_quote($stub, '/') . '\/ffprobe$/m',
            $result['stdout'],
            'doctor must report the stubbed ffprobe it found on PATH'
        );
        foreach (['ffmpeg', 'ffplay', 'mpv'] as $tool) {
            $this->assertMatchesRegularExpression(
                '/^  ' . preg_quote($tool, '/') . ' *: not found$/m',
                $result['stdout'],
                "doctor must say not found for the $tool absent from the stub PATH"
            );
        }
    }

    /**
     * [review console-once-019] the not-found arm: an empty PATH directory
     * means every probed tool reports "not found" — the probe never falls
     * back to the host PATH (runPhlixWithDeadline replaces the environment
     * wholesale, so this pins what the child actually sees).
     */
    public function testDoctorReportsNotFoundOnAnEmptyPathDir(): void
    {
        $stub = $this->scratchPathDir();

        $result = $this->runPhlixWithDeadline(['doctor'], 15.0, $this->scratchHome(), ['PATH' => $stub]);

        $this->assertSame(0, $result['exitCode'], 'doctor stderr: ' . $result['stderr']);
        foreach (['ffmpeg', 'ffprobe', 'ffplay', 'mpv'] as $tool) {
            $this->assertMatchesRegularExpression(
                '/^  ' . preg_quote($tool, '/') . ' *: not found$/m',
                $result['stdout'],
                "doctor lost the not-found verdict for $tool on an empty PATH"
            );
        }
    }

    /**
     * A fresh private directory to serve as a stub PATH for the doctor probe.
     */
    private function scratchPathDir(): string
    {
        $dir = sys_get_temp_dir() . '/opencode/fix-M-CONSOLE-35/phpunit-path-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException("stub PATH dir {$dir} could not be created");
        }

        return $dir;
    }

    /**
     * [review console__tuispec #1 / CU-053] end-to-end wiring: the default
     * `phlix doctor` must report the ENV snapshot (the retired live probe
     * may never run on a default path), and --probe must switch the label.
     * An isolated HOME means no server URL, so doctor exits before the
     * reachability curl; the non-tty pipes keep even the --probe arm silent.
     */
    public function testDoctorDefaultsToEnvSnapshotAndProbeFlagOptsIn(): void
    {
        $quiet = $this->runPhlixWithDeadline(['doctor'], 15.0, $this->scratchHome(), ['TERM_PROGRAM' => 'ghostty']);
        $this->assertSame(0, $quiet['exitCode'], 'doctor stdout: ' . $quiet['stdout'] . ' stderr: ' . $quiet['stderr']);
        $this->assertStringContainsString('Protocol source : environment', $quiet['stdout']);
        $this->assertStringContainsString('Render protocol : kitty', $quiet['stdout'], 'the env table must drive the default answer');
        $this->assertStringNotContainsString('live DA1/XTWINOPS query', $quiet['stdout']);

        $probing = $this->runPhlixWithDeadline(['doctor', '--probe'], 15.0, $this->scratchHome(), ['TERM_PROGRAM' => 'ghostty']);
        $this->assertSame(0, $probing['exitCode'], 'doctor --probe stderr: ' . $probing['stderr']);
        $this->assertStringContainsString('Protocol source : live DA1/XTWINOPS query', $probing['stdout']);
    }

    /**
     * [S-shell-09 finding 025] the doctor colour line names the winning
     * source of the vendor chain instead of the retired hand-rolled prose:
     * NO_COLOR rides the ladder and reports where the verdict came from.
     */
    public function testDoctorReportsChainReasonForNoColor(): void
    {
        $result = $this->runPhlixWithDeadline(['doctor'], 15.0, $this->scratchHome(), ['NO_COLOR' => '1']);

        $this->assertSame(0, $result['exitCode'], 'doctor stderr: ' . $result['stderr']);
        $this->assertMatchesRegularExpression('/^Colour output: suppressed \(env:NO_COLOR\)$/m', $result['stdout']);
    }

    /**
     * [CON-36] a corrupted token.json used to leave doctor at rc=0 in total
     * silence: the store swallowed the decode failure. Doctor now WARNs it,
     * exactly as it WARNs a broken config file — and still exits 0 (a
     * diagnostic, not a failure).
     */
    public function testDoctorWarnsOnACorruptedTokenFile(): void
    {
        $home = $this->scratchHome();
        mkdir($home . '/.config/phlix', 0o700, true);
        file_put_contents($home . '/.config/phlix/token.json', '{"by_server": ');

        $result = $this->runPhlixWithDeadline(['doctor'], 15.0, $home);
        $this->assertSame(0, $result['exitCode'], 'doctor stderr: ' . $result['stderr']);
        // [S-shell-04 / bf5e16f] the WARN line carries the load error's
        // machine code — same shape as the Config WARN above, which is the
        // CON-36 law verbatim ('exactly as it WARNs a broken config file').
        $this->assertStringContainsString(
            'Token WARN [token.load.invalid_json]: Token file at ' . $home . '/.config/phlix/token.json is not valid JSON',
            $result['stdout'],
        );
    }

    public function testDoctorHelpAdvertisesTheProbeOptIn(): void
    {
        $output = $this->runPhlix(['help']);
        $this->assertStringContainsString('phlix doctor [--probe]', $output['stdout']);
    }

    public function testNoArgumentExitsZeroAndPrintsHelp(): void
    {
        $output = $this->runPhlix([]);
        $this->assertSame(0, $output['exitCode'], 'no argument should exit with code 0');
        $this->assertStringContainsString('phlix — Phlix console client', $output['stdout']);
    }

    public function testUnknownCommandExitsTwo(): void
    {
        $output = $this->runPhlix(['bogus-command']);
        $this->assertSame(2, $output['exitCode'], 'unknown command should exit with code 2');
    }

    public function testUnknownCommandPrintsErrorToStderr(): void
    {
        $output = $this->runPhlix(['bogus-command']);
        $this->assertStringContainsString('Unknown command: bogus-command', $output['stderr']);
    }

    public function testUnknownCommandPrintsHelpToStderr(): void
    {
        $output = $this->runPhlix(['bogus-command']);
        $this->assertStringContainsString('phlix — Phlix console client', $output['stderr']);
    }

    public function testVersionFlagExitsZero(): void
    {
        $output = $this->runPhlix(['--version']);
        $this->assertSame(0, $output['exitCode'], '--version should exit with code 0');
    }

    public function testVersionFlagPrintsOneLine(): void
    {
        $output = $this->runPhlix(['--version']);
        $this->assertMatchesRegularExpression('/^phlix .+$/', $output['stdout']);
    }

    public function testVersionFlagMatchesExpectedPattern(): void
    {
        $output = $this->runPhlix(['--version']);
        $this->assertMatchesRegularExpression('/^phlix .+$/', $output['stdout']);
    }

    public function testVersionShortFlagExitsZero(): void
    {
        $output = $this->runPhlix(['-V']);
        $this->assertSame(0, $output['exitCode'], '-V should exit with code 0');
    }

    public function testVersionShortFlagPrintsOneLine(): void
    {
        $output = $this->runPhlix(['-V']);
        $this->assertMatchesRegularExpression('/^phlix .+$/', $output['stdout']);
    }

    public function testVersionCommandExitsZero(): void
    {
        $output = $this->runPhlix(['version']);
        $this->assertSame(0, $output['exitCode'], 'version should exit with code 0');
    }

    public function testVersionCommandPrintsOneLine(): void
    {
        $output = $this->runPhlix(['version']);
        $this->assertMatchesRegularExpression('/^phlix .+$/', $output['stdout']);
    }

    public function testWatchWithoutHubAndServerIdExitsTwo(): void
    {
        $output = $this->runPhlix(['watch']);
        $this->assertSame(2, $output['exitCode'], 'watch without --hub/--server-id should exit with code 2');
        $this->assertStringContainsString('watch needs --hub and --server-id', $output['stderr']);
    }

    public function testWatchWithoutTokenExitsTwo(): void
    {
        $output = $this->runPhlix(['watch', '--hub', 'http://hub.example.com', '--server-id', 'srv-123']);
        $this->assertSame(2, $output['exitCode'], 'watch without a token source should exit with code 2');
        $this->assertStringContainsString('watch needs a token', $output['stderr']);
    }

    public function testWatchHostlessHubExitsTwo(): void
    {
        $output = $this->runPhlix(['watch', '--hub', 'https://', '--server-id', 'srv-123']);
        $this->assertSame(2, $output['exitCode'], 'a hostless --hub must be a usage error');
        $this->assertStringContainsString('not a valid hub URL', $output['stderr']);
    }

    public function testWatchUnknownOptionExitsTwo(): void
    {
        $output = $this->runPhlix(['watch', '--bogus']);
        $this->assertSame(2, $output['exitCode'], 'watch with an unknown option should exit with code 2');
        $this->assertStringContainsString('Unknown option: --bogus', $output['stderr']);
    }

    public function testWatchValueOptionWithoutValueExitsTwo(): void
    {
        $output = $this->runPhlix(['watch', '--timeout']);
        $this->assertSame(2, $output['exitCode'], 'value option without value should exit 2');
        $this->assertStringContainsString('Option --timeout needs a value', $output['stderr']);
    }

    public function testWatchMalformedTimeoutExitsTwo(): void
    {
        $output = $this->runPhlix(['watch', '--timeout', 'abc']);
        $this->assertSame(2, $output['exitCode'], 'watch with a non-numeric --timeout should exit with code 2');
        $this->assertStringContainsString('--timeout needs a positive integer', $output['stderr']);
    }

    public function testWatchFlagWithValueExitsTwo(): void
    {
        $output = $this->runPhlix(['watch', '--once=false']);
        $this->assertSame(2, $output['exitCode'], 'watch with a value on a flag should exit with code 2');
        $this->assertStringContainsString('Option --once does not take a value', $output['stderr']);
    }

    /**
     * [finding console-023] the published `watch` help line and runWatch's
     * STDERR usage must enumerate the same flag set: [--hub|--server-id|
     * --once|--timeout] plus the required --hub-token-stdin |
     * --relay-token-stdin carrier pair, with the env equivalents named in
     * both strings. They drifted once (help omitted the carrier pair); this
     * pin compares the extracted token sets for equality so they cannot
     * drift again.
     */
    public function testWatchHelpLineAndRunWatchUsageListTheSameFlags(): void
    {
        $help = $this->runPhlix(['help']);
        $this->assertSame(0, $help['exitCode'], 'help should exit with code 0');

        // runWatch prints its usage only when parseWatchArgs rejects argv;
        // an unknown option is the cheapest deterministic trigger (exit 2).
        $usage = $this->runPhlix(['watch', '--bogus']);
        $this->assertSame(2, $usage['exitCode'], 'unknown watch option should exit with code 2');

        $helpFlags = $this->flagTokens(
            $this->usageBlock($help['stdout'], 'phlix watch [', 'consume hub-relay', 'help'),
        );
        $usageFlags = $this->flagTokens(
            $this->usageBlock($usage['stderr'], 'phlix watch [', '(or env', 'usage'),
        );

        foreach (['--hub', '--server-id', '--once', '--timeout'] as $flag) {
            $this->assertContains($flag, $helpFlags, "help must list {$flag}");
            $this->assertContains($flag, $usageFlags, "usage must list {$flag}");
        }
        foreach (['--hub-token-stdin', '--relay-token-stdin'] as $carrier) {
            $this->assertContains($carrier, $helpFlags, "help must list the carrier {$carrier}");
            $this->assertContains($carrier, $usageFlags, "usage must list the carrier {$carrier}");
        }

        sort($helpFlags);
        sort($usageFlags);
        $this->assertSame(
            $usageFlags,
            $helpFlags,
            'the watch help line and runWatch usage drifted apart',
        );

        // Both strings must also name the env equivalents (the usage
        // "(or env …)" tail and the help paragraph's env line).
        foreach (['PHLIX_HUB_URL', 'PHLIX_HUB_SERVER_ID', 'PHLIX_HUB_TOKEN', 'PHLIX_RELAY_TOKEN'] as $env) {
            $this->assertStringContainsString($env, $help['stdout'], "help must name env {$env}");
            $this->assertStringContainsString($env, $usage['stderr'], "usage must name env {$env}");
        }
    }

    /**
     * The substring between two literal anchors of a usage paragraph. A
     * missing anchor is itself the drift this pin guards, so it fails
     * loudly instead of yielding an empty token set.
     */
    private function usageBlock(string $haystack, string $open, string $close, string $label): string
    {
        $start = strpos($haystack, $open);
        if ($start === false) {
            throw new \RuntimeException("{$label} output must contain '{$open}'");
        }
        $rest = substr($haystack, $start + strlen($open));
        $end = strpos($rest, $close);
        if ($end === false) {
            throw new \RuntimeException("{$label} output must contain '{$close}'");
        }

        return substr($rest, 0, $end);
    }

    /**
     * @return list<string> the distinct --flag tokens appearing in a usage block
     */
    private function flagTokens(string $block): array
    {
        preg_match_all('/--+[a-z][a-z0-9-]*/', $block, $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * Regression (M-CONSOLE-32): `phlix run` on non-TTY stdin used to render
     * the full TUI (escape sequences included) into the pipe and spin forever
     * against the dead input stream — only an external kill ended it (exit
     * 124 under `timeout`). Any CI script, pipe, or nohup launch of `run`
     * hung. The command boundary now refuses with a clear "needs a TTY"
     * error on STDERR and exits 2, the usage-error code this entrypoint
     * already reserves for unknown commands and bad watch flags.
     *
     * The proc_open pipe here is exactly what a CI runner presents, so this
     * test reproduces the finding's vector honestly: if the guard regresses,
     * the deadline path reports the freeze as a red assertion — the suite
     * itself never hangs.
     */
    public function testRunOnNonTtyStdinRefusesWithExitTwoInsteadOfFreezing(): void
    {
        $result = $this->runPhlixWithDeadline(['run'], 10.0);

        $this->assertFalse(
            $result['timedOut'],
            'phlix run on non-TTY stdin must exit on its own; it was still '
                . 'running after the 10s deadline (the M-CONSOLE-32 freeze)',
        );
        $this->assertSame(
            2,
            $result['exitCode'],
            'the non-TTY refusal must exit 2 (usage-error doctrine)',
        );
        $this->assertStringContainsString(
            'needs a TTY',
            $result['stderr'],
            'the refusal must name the TTY requirement the help text promises',
        );
        $this->assertStringStartsWith(
            'Error:',
            $result['stderr'],
            'refusal goes to STDERR with the repo-standard Error: prefix',
        );
        $this->assertSame(
            '',
            $result['stdout'],
            'the refusal must not paint TUI escape sequences into stdout',
        );
    }

    /**
     * The freeze cure must not take the headless selftest down with it:
     * docs/dev/client-console.md states `run --selftest` "Runs without a
     * TTY", and CI leans on it. Pinned to an empty scratch HOME it must
     * still run the check ladder — [S-shell-005] the no-config rungs now
     * SKIP and the ladder exits 0 — and must never reach the exit-2 TTY
     * refusal. The scratch HOME law: the selftest writes no config — the
     * artifacts boot may leave are the 0700 error-log sink dir
     * [screens-007] and the poster cache dir the wiring rung builds
     * through; config.json and token.json must stay absent.
     */
    public function testRunSelftestStaysHeadlessUnderNonTtyStdin(): void
    {
        $fakeHome = sys_get_temp_dir() . '/phlix-mcon32-' . bin2hex(random_bytes(4));
        mkdir($fakeHome, 0700);

        try {
            $result = $this->runPhlixWithDeadline(['run', '--selftest'], 15.0, $fakeHome);

            $this->assertFalse($result['timedOut'], 'run --selftest must stay headless-terminating');
            $this->assertStringNotContainsString(
                'needs a TTY',
                $result['stderr'],
                'the TTY refusal must not gate --selftest',
            );
            $this->assertNotSame(2, $result['exitCode'], '--selftest is not a usage error on non-TTY stdin');
            $this->assertSame(0, $result['exitCode'], 'a no-config ladder that SKIPs must exit 0 [S-shell-005]');
            $this->assertStringContainsString(
                'config-loaded',
                $result['stdout'],
                '--selftest must still print its check ladder',
            );
            $this->assertFileDoesNotExist(
                $fakeHome . '/.config/phlix/config.json',
                'headless run --selftest with no config must not write a config file',
            );
            $this->assertFileDoesNotExist(
                $fakeHome . '/.config/phlix/token.json',
                'headless run --selftest must not write a token file',
            );
            $phlixDir = $fakeHome . '/.config/phlix';
            if (is_dir($phlixDir)) {
                // Exact-set belt: besides the log sink and the poster cache
                // dir the wiring rung builds through, the only tolerated
                // artifact is the flock sidecar the config read path creates
                // (AtomicJsonPublisher names it '.'<basename>'.lock'). The
                // law's real teeth are the two assertFileDoesNotExist calls
                // above — no config.json, no token.json — and the sidecar
                // proves nothing was published.
                $this->assertSame(
                    ['.', '..', '.config.json.lock', 'logs', 'posters'],
                    array_values((array) scandir($phlixDir)),
                    'the only HOME artifacts boot may create are the error-log sink dir, the poster cache dir the wiring rung builds, and the config lock sidecar [screens-007, S-shell-005]',
                );
            }
        } finally {
            if (is_dir($fakeHome)) {
                exec('rm -rf ' . escapeshellarg($fakeHome));
            }
        }
    }

    /**
     * [phlix-console-client__shell::S-shell-005] `--selftest` must be
     * passable on a pristine HOME: with no server configured the ladder
     * prints a distinct SKIP line per server-dependent rung, still runs the
     * wiring rung (the help's "runs the wiring ladder headless" keeps its
     * word), and exits 0. A fresh install is not a broken wiring.
     */
    public function testRunSelftestSkipsInsteadOfFailingOnAPristineHome(): void
    {
        $result = $this->runPhlixWithDeadline(['run', '--selftest'], 15.0, $this->scratchHome());

        $this->assertFalse($result['timedOut'], 'run --selftest must stay headless-terminating');
        $this->assertSame(
            0,
            $result['exitCode'],
            'a pristine HOME (no config, no PHLIX_SERVER_URL) must exit 0 with SKIPs [S-shell-005]',
        );
        $this->assertMatchesRegularExpression('/^SKIP config-loaded no server configured$/m', $result['stdout']);
        $this->assertMatchesRegularExpression('/^SKIP http-reachable no server configured$/m', $result['stdout']);
        $this->assertMatchesRegularExpression('/^SKIP decode-ok no server configured$/m', $result['stdout']);
        $this->assertMatchesRegularExpression(
            '/^OK graph-wired$/m',
            $result['stdout'],
            'the wiring rung must still run without a server — the help promises a wiring ladder [S-shell-005]',
        );
        $this->assertStringNotContainsString('FAIL', $result['stdout'], 'no rung may FAIL on a clean pristine boot');
    }

    /**
     * [S-shell-005 r1] The SKIP arm keys on ABSENCE, never on an empty URL: a
     * config.json that exists but could not be honoured — invalid JSON, zero
     * bytes, unreadable — carries Config::$loadError, and Config's own law is
     * that such a file is LOUD, not silence. The ladder must FAIL that rung
     * naming the same stable machine code `phlix doctor` leads with, and exit
     * 1 — never print "no server configured" and send the user off to add a
     * server for a config that is present and broken.
     */
    public function testRunSelftestFailsNotSkipsOnABrokenConfigFile(): void
    {
        // name => [bytes written, mode after write, expected machine code]
        $cases = [
            'invalid_json' => ['this is not json {{{', 0o600, 'config.load.invalid_json'],
            'empty' => ['', 0o600, 'config.load.empty'],
            // chmod, not the write mode: the umask would not stop us reading
            // our own 0600 file, so 0000 is what mints ConfigUnreadable.
            'unreadable' => ['{"servers":[]}', 0o000, 'config.load.unreadable'],
        ];

        foreach ($cases as $name => [$bytes, $mode, $machineCode]) {
            $home = $this->scratchHome();
            try {
                mkdir($home . '/.config/phlix', 0o700, true);
                $path = $home . '/.config/phlix/config.json';
                file_put_contents($path, $bytes);
                chmod($path, $mode);

                $result = $this->runPhlixWithDeadline(['run', '--selftest'], 15.0, $home);

                $this->assertFalse($result['timedOut'], "run --selftest must stay headless-terminating ({$name})");
                $this->assertSame(
                    1,
                    $result['exitCode'],
                    "a config.json that exists but cannot be honoured ({$name}) is a broken file, never a fresh-install SKIP [S-shell-005 r1]",
                );
                $this->assertMatchesRegularExpression(
                    '/^FAIL config-loaded ' . preg_quote($machineCode, '/') . '$/m',
                    $result['stdout'],
                    "the config-loaded rung must name the load failure ({$name}) with the same machine code doctor prints [S-shell-005 r1]",
                );
                $this->assertStringNotContainsString(
                    'no server configured',
                    $result['stdout'],
                    "the false reason 'no server configured' must not appear for a present-but-broken file ({$name}) [S-shell-005 r1]",
                );
            } finally {
                if (is_dir($home)) {
                    exec('rm -rf ' . escapeshellarg($home));
                }
            }
        }
    }

    /**
     * [S-shell-005] With a server configured the ladder must stay byte-identical
     * to the pre-cure OK/FAIL rungs. The CI smoke job (ci.yml stub server) and
     * the phar smoke (build.yml) exercise it end to end; the venue curl law
     * (BinPhlixTest header: no test may execute curl in-suite) makes the pin
     * here structural — every rung string the old configured ladder printed
     * survives verbatim in the source.
     */
    public function testConfiguredSelftestLadderKeepsItsOkAndFailStrings(): void
    {
        $src = (string) file_get_contents('bin/phlix');

        $needles = [
            "'OK config-loaded'",
            "'OK graph-wired'",
            "'OK http-reachable'",
            "'OK decode-ok'",
            "'FAIL graph-wired null services: '",
            "'FAIL http-reachable connection failed (HTTP 0)'",
            "'FAIL decode-ok json error: '",
        ];
        foreach ($needles as $needle) {
            $this->assertStringContainsString(
                $needle,
                $src,
                "the configured ladder lost {$needle} — S-shell-005 only adds an unconfigured SKIP arm [S-shell-005]",
            );
        }

        // The SKIP arms key off the unconfigured state only; the OK arms must
        // not have been rewritten into SKIPs for the configured case.
        $this->assertStringContainsString("\$checks[] = 'SKIP config-loaded no server configured';", $src);
        $this->assertStringContainsString("\$checks[] = 'SKIP http-reachable no server configured';", $src);
        $this->assertStringContainsString("\$checks[] = 'SKIP decode-ok no server configured';", $src);
    }

    /**
     * [S-shell-005] The SKIP cure must not swallow a genuine boot failure:
     * an un-honourable credential vault (a group/world-writable config dir)
     * fails closed — Config::dir() throws, the ladder never prints its rungs,
     * and the entrypoint still exits 1. rc=1 is reserved for real wiring
     * failures, never for an absent config.
     */
    public function testRunSelftestStillExitsOneOnAGenuineBootFailure(): void
    {
        $home = $this->scratchHome();
        mkdir($home . '/.config/phlix', 0o700, true);
        // chmod, not the mkdir mode: the umask would silently strip the
        // group-write bit and the vault gate would stay shut.
        chmod($home . '/.config/phlix', 0o777);

        $result = $this->runPhlixWithDeadline(['run', '--selftest'], 15.0, $home);

        $this->assertFalse($result['timedOut']);
        $this->assertSame(1, $result['exitCode'], 'a fail-closed vault is a genuine boot failure, never a SKIP [S-shell-005]');
        $this->assertStringNotContainsString('OK graph-wired', $result['stdout'], 'the ladder must not report a boot it never completed');
    }

    /**
     * Code and help must agree verbatim: the published help line for `run`
     * promises "(needs a TTY and a full-screen TERM)" — both halves are what
     * the refusals now enforce (the stdin/stdout TTY guard and the dumb-TERM
     * guard). If either side drifts, this goes red and the finding is
     * reopened.
     */
    public function testHelpTextPromisesTheTtyRequirementTheRefusalEnforces(): void
    {
        $result = $this->runPhlix(['help']);

        $this->assertMatchesRegularExpression('/phlix run.*\(needs a TTY and a full-screen TERM\)/', $result['stdout']);
    }

    // ------------------------------------------------------------------
    // M-CONSOLE-35: bearer/JWT secrets must not be silent argv residents
    // (CWE-214: /proc/<pid>/cmdline is world-readable for the process
    // lifetime; shell history keeps the flag line forever). The carrier
    // ladder is env → stdin → (loud, deprecated) argv literal. Doctrine
    // sibling: `phlix run` refuses a non-TTY with exit 2 instead of
    // pretending (1b7dd9e exit-code honesty).
    //
    // Venue law baked into these shapes: the hub-token carrier MINTS a
    // relay token via curl on every (re)connect, and this venue's PHP
    // 8.3.6 + curl 8.5.0 segfaults at process shutdown after ANY
    // curl_exec (reproduced with bare `php -r`, zero repo code — an env
    // artifact, not ours). No test here may execute mintRelayToken. The
    // dial is always host:8804 regardless of the hub URL, so every
    // hub-token-path test below supplies a relay token through a NON-
    // minting carrier (relay literal/flag/env), which the token provider
    // prefers before minting.
    // ------------------------------------------------------------------

    /**
     * Hub URL at 127.0.0.1:9 (discard, closed); the relay socket dials the
     * fixed :8804 (also closed), so watch fails connect instantly, runs the
     * `--once --timeout 1` ladder, and exits 1 — long enough to prove the
     * carrier RESOLVED, never reaching a real hub.
     */
    private const WATCH_UNREACHABLE_HUB = 'http://127.0.0.1:9';

    /**
     * [review console m42] the insecure-http law is single-sourced on
     * Config::isInsecureUrl; watch used to be the one token-carrying path
     * that never consulted it. Positive leg: an http:// hub prints the
     * STDERR warning (dial still proceeds — LAN hubs stay usable, the
     * interactive posture). Negative leg: the https:// twin prints no
     * warning. Both run `--once --timeout 1` against the discard port so
     * nothing reaches a real hub.
     */
    public function testWatchWarnsOnInsecureHttpHubAndStaysSilentOnHttps(): void
    {
        $insecure = $this->runPhlixWithDeadline(
            ['watch', '--hub', self::WATCH_UNREACHABLE_HUB, '--server-id', 'srv-1',
                '--once', '--timeout', '1'],
            8.0,
            $this->scratchHome(),
            ['PHLIX_RELAY_TOKEN' => 'RELAY-SECRET-m42'],
        );
        $this->assertStringContainsString(
            'insecure http hub',
            $insecure['stderr'],
            'an http:// hub must raise the insecure-carrier warning on STDERR',
        );

        $secure = $this->runPhlixWithDeadline(
            ['watch', '--hub', 'https://127.0.0.1:9', '--server-id', 'srv-1',
                '--once', '--timeout', '1'],
            8.0,
            $this->scratchHome(),
            ['PHLIX_RELAY_TOKEN' => 'RELAY-SECRET-m42'],
        );
        $this->assertStringNotContainsString(
            'insecure http hub',
            $secure['stderr'],
            'an https:// hub must not raise the insecure-carrier warning',
        );
    }

    /**
     * [review console m50] help/version carry no render surface. A bogus
     * --mode used to be swallowed by the global argv scan (exit 2) before
     * the command switch — hiding the recovery path the scan's own error
     * message advertises. Both info commands must now run and exit 0.
     */
    public function testHelpAndVersionAreUnreachableByABogusModeNoLonger(): void
    {
        $help = $this->runPhlix(['help', '--mode=bogus']);
        $this->assertSame(0, $help['exitCode'], 'help must survive --mode=bogus');
        $this->assertStringContainsString('phlix help', $help['stdout']);

        $version = $this->runPhlix(['version', '--mode=bogus']);
        $this->assertSame(0, $version['exitCode'], 'version must survive --mode=bogus');
        $this->assertMatchesRegularExpression('/^phlix \d/m', $version['stdout']);

        // The scan law stays authoritative for real render commands.
        $poster = $this->runPhlix(['poster', 'x.png', '--mode=bogus']);
        $this->assertSame(2, $poster['exitCode'], 'poster must still reject a bogus mode');
    }

    /**
     * [review console m43] the mintRelayToken handle carries the hub user's
     * bearer token. TLS verification must be pinned EXPLICITLY on that
     * handle, mirroring the doctor/selftest probes' posture, not left to
     * curl defaults. Structural (token-substring walk over the extracted
     * function) — the venue curl law forbids executing curl in-suite.
     */
    public function testTheBearerCarryingMintPinsTlsVerificationExplicitly(): void
    {
        $src = file_get_contents('bin/phlix');
        $this->assertIsString($src);

        $this->assertSame(
            1,
            preg_match(
                '/function mintRelayToken.*?CURLOPT_SSL_VERIFYPEER,\s*true.*?CURLOPT_SSL_VERIFYHOST,\s*2.*?\n\}/s',
                $src,
            ),
            'mintRelayToken must explicitly set CURLOPT_SSL_VERIFYPEER=true and CURLOPT_SSL_VERIFYHOST=2 (m43)',
        );
    }

    /**
     * [review console__secaudit #4 / CU-056] the stated law is that EVERY
     * curl probe pins TLS verification explicitly, "the law survives any
     * future global-default or wrapper change" (bin/phlix mint comment) —
     * but only VERIFYPEER was honoured on the doctor and selftest probes,
     * leaving host-name matching on libcurl's compiled VERIFYHOST default.
     * Structural pair-law over the whole script: every handle that sets
     * VERIFYPEER=true must set VERIFYHOST=2 on the SAME handle (segments
     * split at each curl_exec), and the site count cannot silently shrink
     * below the three probes the law speaks of.
     */
    public function testEveryCurlProbePinsPeerAndHostNameVerification(): void
    {
        $src = file_get_contents('bin/phlix');
        $this->assertIsString($src);

        $peerSites = preg_match_all('/CURLOPT_SSL_VERIFYPEER,\s*true/', $src);
        $hostSites = preg_match_all('/CURLOPT_SSL_VERIFYHOST,\s*2/', $src);

        $this->assertGreaterThanOrEqual(
            3,
            $peerSites,
            'doctor, selftest and the bearer-carrying mint are the three probes the pin law covers'
        );
        $this->assertSame(
            $peerSites,
            $hostSites,
            'every probe that pins VERIFYPEER must pin VERIFYHOST=2 too — the compiled default is not the law'
        );

        $segments = preg_split('/@?curl_exec\(/', $src);
        $this->assertIsArray($segments);

        foreach ($segments as $index => $segment) {
            if (preg_match('/CURLOPT_SSL_VERIFYPEER,\s*true/', $segment) === 1) {
                $this->assertSame(
                    1,
                    preg_match('/CURLOPT_SSL_VERIFYHOST,\s*2/', $segment),
                    "curl handle #{$index} sets VERIFYPEER without VERIFYHOST on the same handle"
                );
            }
        }
    }

    /**
     * [review console m39] the run boundary law is symmetric: stdin refused
     * a non-terminal; stdout used to swallow the raw escape stream. Both
     * guards must exist, STDOUT-checked after STDIN (so the historical
     * stdin message stays first when neither is a terminal), and both must
     * sit behind the headless `--selftest` short-circuit. Structural pin —
     * a real stdout-TTY-with-stdin-pipe vector needs a controlling
     * terminal the suite must not assume.
     * [review console-once-020] the needles re-anchor from raw
     * stream_isatty(STDIN/STDOUT) to phlixStreamIsTty(): the gates now
     * consult the sugar-core Tty façade (mintty/WSL env probes BEFORE
     * isatty), and the pin additionally proves the helper exists with
     * that order — EnvDetect first, façade second.
     */
    public function testRunRefusesNonTtyStdoutAfterTheStdinGuard(): void
    {
        $src = file_get_contents('bin/phlix');
        $this->assertIsString($src);

        $stdinAt = strpos($src, 'phlixStreamIsTty(STDIN)');
        $stdoutAt = strpos($src, 'phlixStreamIsTty(STDOUT)');
        $selftestAt = strpos($src, "in_array('--selftest', \$argv, true)");
        $this->assertNotFalse($stdinAt);
        $this->assertNotFalse($stdoutAt, 'the run case must gate stdout with phlixStreamIsTty(STDOUT) (m39)');
        $this->assertLessThan($stdoutAt, $stdinAt, 'the stdin refusal must stay first (message-stable law)');
        $this->assertLessThan($stdinAt, $selftestAt, 'both guards sit behind the headless --selftest short-circuit');
        $this->assertStringContainsString('stdout is not a terminal', $src);

        // [console-once-020] the helper's own order law: the vendor env
        // probes gate BEFORE the façade's isatty-backed isTty().
        $minttyAt = strpos($src, 'EnvDetect::isMintty() || EnvDetect::isCygwin()');
        $facadeAt = strpos($src, '(new Tty($stream))->isTty()');
        $this->assertNotFalse($minttyAt, 'phlixStreamIsTty must consult the vendor EnvDetect probes');
        $this->assertNotFalse($facadeAt, 'phlixStreamIsTty must delegate the isatty leg to the sugar-core Tty façade');
        $this->assertLessThan($facadeAt, $minttyAt, 'the mintty/Cygwin env probe must precede isatty (detection order law)');
        $this->assertStringContainsString('use SugarCraft\Core\Util\Tty\EnvDetect;', $src);
        $this->assertStringContainsString('use SugarCraft\Core\Util\Tty;', $src);
    }

    /**
     * [review console-once-020] mintty-safe pre-flight: MSYS2/Git-Bash
     * wraps a real PTY in a pipe, so raw stream_isatty(STDIN) answers
     * false there and `phlix run` refused users who DO have a terminal.
     * The STDIN/STDOUT gates now consult the sugar-core façade (EnvDetect
     * mintty/Cygwin probes BEFORE isatty), so a child spawned on pipes
     * with MSYSTEM set must get PAST both "needs a TTY" refusals. The
     * app then boots against pipe stdio and is killed at the deadline —
     * the assertion is about the gates, not the boot: no exit-2 TTY
     * refusal may appear. The reverse control (same pipes, no MSYSTEM)
     * is testRunOnNonTtyStdinRefusesWithExitTwoInsteadOfFreezing. The
     * Windows live-box proof stays report-only [seat S-cononce-019].
     */
    public function testRunAcceptsMinttyEnvOnPipedStdio(): void
    {
        $fakeHome = sys_get_temp_dir() . '/phlix-cononce020-' . bin2hex(random_bytes(4));
        mkdir($fakeHome, 0700);

        try {
            $result = $this->runPhlixWithDeadline(['run'], 10.0, $fakeHome, [
                'MSYSTEM' => 'MINGW64',
                'TERM' => 'xterm-256color',
            ]);

            $this->assertStringNotContainsString(
                'needs a TTY',
                $result['stderr'],
                'MSYSTEM (mintty/MSYS2/Git-Bash) must satisfy the STDIN/STDOUT gates before isatty',
            );
            if (!$result['timedOut']) {
                $this->assertNotSame(
                    2,
                    $result['exitCode'],
                    'a mintty-env child must never reach the exit-2 TTY refusal',
                );
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($fakeHome));
        }
    }

    /**
     * [review CON-16 -> S-shell-09 finding 043] boot matrix on a REAL
     * terminal: stdin and stdout are a pty (stream_isatty() true on both), so
     * the TTY guards pass and only the effective TERM decides. The refusal
     * set is now the NAMED-basic terminals dumb and unknown (the renderer
     * would still paint garbage there); an uninformative TERM (unset or
     * empty) no longer refuses — the vendor DetectionChain cannot say
     * "dumb", so the app boots degraded instead of locking the user out
     * (the termDegradeMatrix legs below pin the other half).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function basicTermMatrix(): array
    {
        return [
            'TERM=dumb' => ['dumb', '(TERM=dumb)'],
            'TERM=unknown' => ['unknown', '(TERM=unknown)'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('basicTermMatrix')]
    public function testRunOnARealTtyRefusesABasicTerm(?string $term, string $label): void
    {
        $result = $this->runPhlixOnPty(['run'], 10.0, $term);

        $this->assertFalse($result['timedOut'], 'the basic-TERM refusal must exit on its own');
        $this->assertSame(2, $result['exitCode'], 'a basic TERM is a usage error (exit 2 doctrine)');
        $this->assertStringStartsWith('Error: phlix run needs a full-screen terminal ' . $label, $result['stderr']);
        $this->assertStringContainsString(
            'TERM=xterm-256color phlix run',
            $result['stderr'],
            'the refusal names the fix',
        );
        $this->assertStringContainsString(
            'headless check? use: phlix run --selftest',
            $result['stderr'],
            'the refusal reuses the TTY guards\' --selftest guidance idiom',
        );
        $this->assertSame('', $result['tty'], 'nothing may be painted onto the basic terminal');
    }

    /**
     * [S-shell-09 finding 043] the degrade arms: with no TERM information the
     * run must NOT be refused on a real terminal — bin/phlix installs the
     * chain's conservative profile at the real gate and boots, so neither
     * refusal message may appear and the exit is never the usage-error code.
     *
     * @return array<string, array{0: string|null}>
     */
    public static function termDegradeMatrix(): array
    {
        return [
            'TERM empty' => [''],
            'TERM unset' => [null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('termDegradeMatrix')]
    public function testRunOnARealTtyDegradesInsteadOfRefusingAnUninformativeTerm(?string $term): void
    {
        $result = $this->runPhlixOnPty(['run'], 3.0, $term);

        $this->assertStringNotContainsString('needs a full-screen terminal', $result['stderr']);
        $this->assertStringNotContainsString('needs a TTY', $result['stderr'], 'the pty must satisfy both TTY guards');
        if (!$result['timedOut']) {
            $this->assertNotSame(2, $result['exitCode'], 'an uninformative TERM is not a usage error [finding 043]');
        }
    }

    /**
     * Control legs of the CON-16 matrix: a capable TERM on the same real
     * terminal passes the guard (NO_COLOR is a colour preference, never a
     * terminal-capability signal, so it must not refuse either), and the
     * headless `--selftest` short-circuit stays ahead of the TERM refusal
     * exactly as it stays ahead of the TTY guards.
     */
    public function testRunOnARealTtyWithACapableTermPassesTheGuardEvenUnderNoColor(): void
    {
        $result = $this->runPhlixOnPty(['run'], 3.0, 'xterm-256color', ['NO_COLOR' => '1']);

        $this->assertStringNotContainsString('needs a full-screen terminal', $result['stderr']);
        $this->assertStringNotContainsString('needs a TTY', $result['stderr'], 'the pty must satisfy both TTY guards');
        if (!$result['timedOut']) {
            $this->assertNotSame(2, $result['exitCode'], 'a capable TERM is not a usage error');
        }
    }

    public function testRunSelftestOnARealTtyIsNotGatedByABasicTerm(): void
    {
        $result = $this->runPhlixOnPty(['run', '--selftest'], 15.0, 'dumb');

        $this->assertFalse($result['timedOut'], 'run --selftest must stay terminating');
        $this->assertStringNotContainsString('needs a full-screen terminal', $result['stderr']);
        $this->assertNotSame(2, $result['exitCode'], '--selftest is not a usage error under a basic TERM');
        $this->assertStringContainsString('config-loaded', $result['tty'], '--selftest still prints its ladder');
    }

    /**
     * [S-shell-09 finding 043] --force-color outranks the basic-TERM run
     * refusal: on a real pty with TERM=dumb the flag must clear the gate and
     * boot the app (the refusal text may never appear). The flag also installs
     * the chain step-1 truecolor profile — it is a claim of capability, not
     * just a gate bypass.
     */
    public function testForceColorBypassesTheBasicTermRefusalOnAPty(): void
    {
        $result = $this->runPhlixOnPty(['run', '--force-color'], 3.0, 'dumb');

        $this->assertStringNotContainsString('needs a full-screen terminal', $result['stderr']);
        $this->assertStringNotContainsString('needs a TTY', $result['stderr']);
        if (!$result['timedOut']) {
            $this->assertNotSame(2, $result['exitCode'], '--force-color is not a usage error under a dumb TERM');
        }
    }

    /**
     * [S-shell-09 finding 043] PHX_TERMINAL overrides the TERM the detection
     * ladder reads for BOTH arms: a capable override rehabilitates a dumb
     * terminal (no refusal, app boots degraded-but-allowed).
     */
    public function testPhxTerminalOverridesTheDumbTermRefusalOnAPty(): void
    {
        $result = $this->runPhlixOnPty(['run'], 3.0, 'dumb', ['PHX_TERMINAL' => 'xterm-256color']);

        $this->assertStringNotContainsString('needs a full-screen terminal', $result['stderr']);
        $this->assertStringNotContainsString('needs a TTY', $result['stderr']);
        if (!$result['timedOut']) {
            $this->assertNotSame(2, $result['exitCode'], 'PHX_TERMINAL=xterm-256color is not a usage error');
        }
    }

    /**
     * The override cuts both ways: a basic PHX_TERMINAL imposes the refusal
     * on an ambient capable TERM, and the label names the EFFECTIVE value —
     * proof the gate reads the chain view, not raw getenv.
     */
    public function testPhxTerminalCanImposeTheRefusalOnACapableTerm(): void
    {
        $result = $this->runPhlixOnPty(['run'], 10.0, 'xterm-256color', ['PHX_TERMINAL' => 'dumb']);

        $this->assertFalse($result['timedOut'], 'the imposed refusal must exit on its own');
        $this->assertSame(2, $result['exitCode'], 'an imposed dumb TERM is a usage error');
        $this->assertStringStartsWith(
            'Error: phlix run needs a full-screen terminal (TERM=dumb)',
            $result['stderr'],
            'the refusal label names the effective (overridden) TERM',
        );
        $this->assertSame('', $result['tty'], 'nothing may be painted when the override refuses');
    }

    /**
     * [S-shell-09 finding 043] the misparse guard: --force-color takes no
     * value. The =-form fails loud (exit 2) on EVERY command — even a value
     * that looks like a subcommand (help) must never reach its handler.
     */
    public function testForceColorFlagTakesNoValue(): void
    {
        $result = $this->runPhlix(['--force-color=help']);

        $this->assertSame(2, $result['exitCode']);
        $this->assertStringContainsString('takes no value', $result['stderr']);
        $this->assertStringNotContainsString('phlix — Phlix console client', $result['stdout'], 'help must never run');
    }

    /**
     * Structural pin: the basic-TERM refusal sits AFTER both TTY guards (a
     * pipe keeps its historical "needs a TTY" message whatever TERM says)
     * and consults the same cached Theme detection verdict the colour arm
     * uses, so the refusal and suppression can never disagree. The vendor
     * chain is the sole colour authority [finding 025] and the Style default
     * profile installs at the real boot gate — bin/phlix, never src/App.php
     * [finding 043].
     */
    public function testBasicTermRefusalFollowsTheTtyGuardsAndSharesThemesPredicate(): void
    {
        $src = file_get_contents('bin/phlix');
        $this->assertIsString($src);

        // [console-once-020] needle re-anchored: the stdout guard now runs
        // through the mintty-safe façade helper.
        $stdoutAt = strpos($src, 'phlixStreamIsTty(STDOUT)');
        $termAt = strpos($src, 'Theme::basicTerminal()');
        $this->assertNotFalse($stdoutAt);
        $this->assertNotFalse($termAt, 'the run case must refuse via Theme::basicTerminal() (CON-16)');
        $this->assertLessThan($termAt, $stdoutAt, 'the TERM refusal must follow both TTY guards');
        $this->assertStringContainsString(
            'if (!$forceColor && Theme::basicTerminal()) {',
            $src,
            '--force-color must outrank the basic-TERM refusal [S-shell-09]',
        );
        $this->assertStringContainsString(
            // Re-pinned after S-shell-001 projected the newer enum across the
            // deprecated-Style boundary with ->toCore(); the structural fact
            // (the install happens at the boot gate) is unchanged.
            'Style::setDefaultProfile(Theme::detection()->toColorProfile()->toCore());',
            $src,
            'the Style default profile installs at the real boot gate [finding 025]',
        );

        $themeSrc = (string) file_get_contents('src/Ui/Theme.php');
        $this->assertStringContainsString(
            'DetectionChain::detect(',
            $themeSrc,
            'Theme must route colour verdicts through the vendor chain [finding 025]',
        );
        $this->assertStringContainsString(
            'public static function basicTerminal(): bool',
            $themeSrc,
            'the shared basic-TERM predicate survives as the run-gate arm',
        );
    }

    /**
     * [phlix-console-client__admin::S-cadmin-001 / finding console-admin-001]
     * the boot smoke. The colour install point —
     * `Style::setDefaultProfile(Theme::detection()->toColorProfile()->toCore())`
     * — sits BEHIND every refusal gate and AHEAD of App::boot, so nothing that
     * ran it before this test existed: `--selftest` short-circuits above it,
     * every piped run dies at the TTY guard below it, and the suite never
     * executes bin/phlix past those guards. When toColorProfile() began
     * answering the newer SugarCraft\ColorProfile enum while Style still
     * took the deprecated Core\Util one, the boundary TypeError fataled the
     * WHOLE TUI with every gate green (df7838a bridged it with ->toCore()).
     *
     * This drives the one vector that reaches the install point: a real pty
     * (both stream_isatty() guards pass), a capable TERM, first paint as the
     * readiness signal, then Ctrl-C so the boot terminates on its own. Red at
     * the parent of df7838a — the fatal paints nothing, prints `Error:` and
     * exits 1 — green at the tip.
     */
    public function testBootSmokeOnAPtyPassesTheColourInstallPointAndQuitsCleanly(): void
    {
        $result = $this->runPhlixBootSmoke();

        $this->assertFalse(
            $result['timedOut'],
            'the PTY boot must reach a clean Ctrl-C quit inside the deadline',
        );
        $this->assertStringNotContainsString(
            'TypeError',
            $result['stderr'] . $result['tty'],
            'a TypeError at the Style::setDefaultProfile install point is the console-admin-001 fatal',
        );
        $this->assertStringNotContainsString(
            'ColorProfile',
            $result['stderr'] . $result['tty'],
            'the enum-boundary fatal names ColorProfile in its message',
        );
        $this->assertStringNotContainsString(
            'Error:',
            $result['stderr'],
            'the entrypoint catch turns any boot fatal into "Error: …" + exit 1',
        );
        $this->assertSame(
            0,
            $result['exitCode'],
            'the boot path must exit 0 on a clean quit (console-admin-001 fatal exit was 1)',
        );
        $this->assertGreaterThan(
            200,
            strlen($result['tty']),
            'past the install point the app paints a frame; a boot fatal paints nothing',
        );
    }

    /**
     * [review console__screens-007] error_log()'s CLI default sink is stderr
     * — the same stream the alternate-screen TUI renders on, so exception
     * diagnostics spliced text onto live canvas rows. Boot must redirect the
     * sink to a file under the config dir BEFORE any command dispatches.
     * Structural pins, mirroring the repo's source-walk doctrine: the
     * redirect exists, names a file rooted at Config::dir() (never a
     * hardcoded HOME), the eager call is present, and it sits above the
     * command switch so every path (run, watch, poster, frame) inherits it.
     */
    public function testBootRedirectsErrorLogToAFileBeforeTheCommandSwitch(): void
    {
        $source = (string) file_get_contents($this->binPath);

        $this->assertStringContainsString(
            "ini_set('error_log', \$dir . '/phlix-error.log');",
            $source,
            'bin/phlix must redirect the error_log sink to a file [screens-007]'
        );
        $this->assertStringContainsString(
            "Config::dir() . '/logs'",
            $source,
            'the sink path derives from Config::dir(), not a hardcoded HOME [screens-007]'
        );
        $this->assertStringContainsString(
            'phlixBootErrorLogSink();',
            $source,
            'the redirect must run eagerly at boot, not from a command arm [screens-007]'
        );

        $redirectAt = strpos($source, 'phlixBootErrorLogSink();');
        $switchAt = strpos($source, 'switch ($cmd)');
        $this->assertNotFalse($redirectAt);
        $this->assertNotFalse($switchAt);
        $this->assertLessThan(
            $switchAt,
            $redirectAt,
            'the eager redirect call must sit above the command switch [screens-007]'
        );
    }

    /**
     * Behavioural twin: a real child boot under a fresh scratch HOME must
     * honour the redirect — the 0700 sink directory is created by boot
     * itself before a command that performs no other filesystem writes
     * runs. `help` is exactly that command: fixed string, exit 0.
     */
    public function testBootCreatesTheErrorLogSinkDirUnderTheScratchHome(): void
    {
        $home = $this->scratchHome();

        $result = $this->runPhlixWithDeadline(['help'], 8.0, $home);

        $this->assertFalse($result['timedOut']);
        $this->assertSame(0, $result['exitCode']);
        $this->assertStringContainsString('phlix — Phlix console client', $result['stdout']);

        $logDir = $home . '/.config/phlix/logs';
        $this->assertDirectoryExists($logDir, 'boot must create the error_log sink dir under HOME [screens-007]');
        clearstatcache();
        $this->assertSame(
            '0700',
            substr(sprintf('%o', (int) fileperms($logDir)), -4),
            'the sink dir keeps the 0700 custody idiom [screens-007]'
        );
    }

    private function scratchHome(): string
    {
        $dir = sys_get_temp_dir() . '/opencode/fix-M-CONSOLE-35/phpunit-home-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException("scratch HOME {$dir} could not be created");
        }

        return $dir;
    }

    /**
     * CON-69: the deprecated literal-argv carriers are removed — exit 2 with
     * a migration hint naming env + --*-token-stdin; the secret is never
     * echoed, and the run never dials.
     *
     * @return array<string, array{list<string>, string, string, string}>
     */
    public static function removedArgvCarrierProvider(): array
    {
        return [
            'hub-token split' => [['--hub-token', 'LEAKED-JWT-77aa'], 'LEAKED-JWT-77aa', 'PHLIX_HUB_TOKEN', '--hub-token-stdin'],
            'relay-token split' => [['--relay-token', 'RELAY-SECRET-4b7a'], 'RELAY-SECRET-4b7a', 'PHLIX_RELAY_TOKEN', '--relay-token-stdin'],
            'hub-token inline' => [['--hub-token=LEAKED-JWT-88bb'], 'LEAKED-JWT-88bb', 'PHLIX_HUB_TOKEN', '--hub-token-stdin'],
            'relay-token inline' => [['--relay-token=RELAY-SECRET-99cc'], 'RELAY-SECRET-99cc', 'PHLIX_RELAY_TOKEN', '--relay-token-stdin'],
        ];
    }

    /**
     * @param list<string> $flags
     */
    #[DataProvider('removedArgvCarrierProvider')]
    public function testWatchArgvSecretFlagsAreRefusedWithMigrationHint(
        array $flags,
        string $secret,
        string $env,
        string $stdinFlag,
    ): void {
        $result = $this->runPhlixWithDeadline(
            array_merge(['watch', '--hub', self::WATCH_UNREACHABLE_HUB, '--server-id', 'srv-1'], $flags, ['--once', '--timeout', '1']),
            8.0,
            $this->scratchHome(),
        );

        $this->assertFalse($result['timedOut']);
        $this->assertSame(2, $result['exitCode']);
        $this->assertStringContainsString('was removed', $result['stderr']);
        $this->assertStringContainsString($env, $result['stderr']);
        $this->assertStringContainsString($stdinFlag, $result['stderr']);
        $this->assertStringNotContainsString($secret, $result['stderr']);
        $this->assertStringNotContainsString($secret, $result['stdout']);
    }

    public function testWatchEnvTokenCarrierProducesNoWarning(): void
    {
        $result = $this->runPhlixWithDeadline(
            ['watch', '--once', '--timeout', '1'],
            8.0,
            $this->scratchHome(),
            [
                'PHLIX_HUB_URL' => self::WATCH_UNREACHABLE_HUB,
                'PHLIX_HUB_SERVER_ID' => 'srv-1',
                'PHLIX_RELAY_TOKEN' => 'ENV-CARRIER-c3d2',
            ],
        );

        $this->assertFalse($result['timedOut']);
        $this->assertSame(1, $result['exitCode']);
        $this->assertDoesNotMatchRegularExpression('/^warning: /m', $result['stderr']);
        $this->assertStringNotContainsString('ENV-CARRIER-c3d2', $result['stderr']);
    }

    public function testWatchRelayTokenFromStdinIsAcceptedSilently(): void
    {
        $result = $this->runPhlixWithDeadline(
            ['watch', '--hub', self::WATCH_UNREACHABLE_HUB, '--server-id', 'srv-1',
                '--relay-token-stdin', '--once', '--timeout', '1'],
            8.0,
            $this->scratchHome(),
            [],
            "STDIN-RELAY-f0aa\n",
        );

        $this->assertFalse($result['timedOut']);
        $this->assertSame(
            1,
            $result['exitCode'],
            'the stdin carrier resolved the token; the run reached the dial ladder',
        );
        $this->assertDoesNotMatchRegularExpression('/^warning: /m', $result['stderr']);
        $this->assertStringContainsString('hub relay:', $result['stderr']);
        $this->assertStringNotContainsString('STDIN-RELAY-f0aa', $result['stderr']);
    }

    public function testWatchHubTokenFromStdinIsAcceptedSilently(): void
    {
        // PHLIX_RELAY_TOKEN shadows minting (venue curl law); the hub token
        // must still be READ from stdin and resolve — an empty stdin makes
        // this exact invocation exit 2 instead (next test's twin).
        $result = $this->runPhlixWithDeadline(
            ['watch', '--hub', self::WATCH_UNREACHABLE_HUB, '--server-id', 'srv-1',
                '--hub-token-stdin', '--once', '--timeout', '1'],
            8.0,
            $this->scratchHome(),
            ['PHLIX_RELAY_TOKEN' => 'shadow-relay-2f2f'],
            "STDIN-HUB-e8b1\n",
        );

        $this->assertFalse($result['timedOut']);
        $this->assertSame(1, $result['exitCode']);
        $this->assertDoesNotMatchRegularExpression('/^warning: /m', $result['stderr']);
        $this->assertStringContainsString('hub relay:', $result['stderr']);
        $this->assertStringNotContainsString('STDIN-HUB-e8b1', $result['stderr']);
    }

    public function testWatchStdinCarrierWithEmptyStdinExitsTwo(): void
    {
        $result = $this->runPhlixWithDeadline(
            ['watch', '--hub', self::WATCH_UNREACHABLE_HUB, '--server-id', 'srv-1',
                '--relay-token-stdin', '--once', '--timeout', '1'],
            8.0,
            $this->scratchHome(),
            [],
            '',
        );

        $this->assertFalse($result['timedOut']);
        $this->assertSame(2, $result['exitCode']);
        $this->assertStringContainsString('token on STDIN', $result['stderr']);
    }

    public function testWatchBothStdinCarriersRefusedAtParse(): void
    {
        $result = $this->runPhlix(['watch', '--hub', self::WATCH_UNREACHABLE_HUB, '--server-id', 'srv-1',
            '--hub-token-stdin', '--relay-token-stdin']);

        $this->assertSame(2, $result['exitCode']);
        $this->assertStringContainsString('Only one', $result['stderr']);
    }

    public function testWatchStdinCarriersRejectInlineValues(): void
    {
        $result = $this->runPhlix(['watch', '--hub', self::WATCH_UNREACHABLE_HUB, '--server-id', 'srv-1',
            '--hub-token-stdin=x']);

        $this->assertSame(2, $result['exitCode']);
        $this->assertStringContainsString('does not take a value', $result['stderr']);
    }

    public function testHelpTextDocumentsTheSecretCarrierLadder(): void
    {
        $result = $this->runPhlix(['help']);

        $this->assertStringContainsString('--hub-token-stdin', $result['stdout']);
        $this->assertStringContainsString('--relay-token-stdin', $result['stdout']);
        $this->assertStringContainsString('REMOVED', $result['stdout']);
    }

    // ------------------------------------------------------------------
    // M-CONSOLE-60 / M-CONSOLE-61 (review console__tuiarch): the usage
    // surface promises what the parser delivers, and every accepted form
    // is advertised. `--help`/`-h` are the most expected flags in the CLI
    // ecosystem — answering them with "Unknown command: --help" reads as
    // breakage; and a malformed `--mode` value is the textbook usage
    // error, which this entrypoint's own header contract (:9-10) prices at
    // exit 2, not the generic caught-exception exit 1 it leaked to.
    // ------------------------------------------------------------------

    public function testHelpFlagsExitZeroAndPrintUsage(): void
    {
        foreach (['--help', '-h'] as $flag) {
            $output = $this->runPhlix([$flag]);
            $this->assertSame(0, $output['exitCode'], $flag . ' should exit with code 0');
            $this->assertStringContainsString(
                'phlix — Phlix console client',
                $output['stdout'],
                $flag . ' should print the usage block on stdout',
            );
        }
    }

    public function testHelpTextAdvertisesEveryAcceptedInvocationForm(): void
    {
        $stdout = $this->runPhlix(['help'])['stdout'];

        foreach (['-V', '--version', '-h', '--help', '--selftest'] as $token) {
            $this->assertStringContainsString(
                $token,
                $stdout,
                "HELP_TEXT must advertise the accepted form {$token}",
            );
        }
    }

    /**
     * The README's "full command inventory" sentence and HELP_TEXT must
     * carry the same alias set — the help-is-SSOT convention holds only
     * when both advertised surfaces agree.
     */
    public function testReadmeCommandInventoryCarriesEveryAliasHelpAdvertises(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');

        $this->assertStringContainsString('(`-V` / `--version`)', $readme);
        $this->assertStringContainsString('(`-h` / `--help`)', $readme);
        $this->assertStringContainsString('`run --selftest`', $readme);
    }

    public function testMalformedModeFlagIsAUsageErrorExitTwo(): void
    {
        $output = $this->runPhlix(['run', '--mode=banana']);

        $this->assertSame(2, $output['exitCode'], 'a bad --mode value must exit 2 (usage-error contract)');
        $this->assertStringContainsString('unknown render mode', $output['stderr']);
        $this->assertStringNotContainsString(
            'needs a TTY',
            $output['stderr'],
            'mode validation must run at the scan, before the run-case TTY gate',
        );
    }

    public function testMalformedModeFlagReddensEvenForModelessCommands(): void
    {
        // `doctor` never consumes $mode; the review-era run accepted
        // --mode=banana with exit 0. A usage error is a usage error at the
        // entrypoint boundary, whichever command follows it.
        $output = $this->runPhlix(['doctor', '--mode=banana']);

        $this->assertSame(2, $output['exitCode']);
        $this->assertStringContainsString('unknown render mode', $output['stderr']);
    }

    /**
     * Review m2: "phlix version can't identify a build" — and `doctor`, the
     * diagnostic surface, never printed the client's own stamp at all.
     * It does now (with the M8 truth: a rolling master stamp, not a
     * release). The expected constant is parsed from bin/phlix, never
     * restated from prose.
     */
    public function testDoctorReportsTheClientVersionStamp(): void
    {
        $source = (string) file_get_contents($this->binPath);
        $this->assertSame(
            1,
            preg_match("/const PHLIX_VERSION = '([^']+)';/", $source, $matches),
            'bin/phlix no longer declares PHLIX_VERSION as a plain const; re-derive this pin.'
        );

        $result = $this->runPhlixWithDeadline(['doctor'], 15.0, $this->scratchHome());

        $this->assertFalse($result['timedOut'], 'doctor must answer inside the deadline');
        $this->assertSame(0, $result['exitCode']);
        $this->assertStringContainsString(
            'phlix version: ' . $matches[1],
            $result['stdout'],
            'doctor must lead the environment dump with the client version (review m2).'
        );
    }

    /**
     * CON-58/CON-59: build provenance. `doctor` and `version` print the commit
     * ("dev" from source), box.json bakes it via git-commit, and the third
     * version string (metadata.version) stays deleted.
     */
    public function testVersionAndDoctorReportCommitAndBoxBakesIt(): void
    {
        $version = $this->runPhlix(['version']);
        $this->assertSame(0, $version['exitCode']);
        // [review console-once-044] the version line carries the same
        // rolling-master hedge doctor has always printed.
        $this->assertMatchesRegularExpression(
            '/^phlix \S+ \(rolling master stamp, not a release; commit dev\)$/m',
            $version['stdout'],
        );

        $doctor = $this->runPhlixWithDeadline(['doctor'], 15.0, $this->scratchHome());
        $this->assertStringContainsString('phlix commit: dev', $doctor['stdout']);

        $box = json_decode((string) file_get_contents(dirname($this->binPath, 2) . '/box.json'), true);
        $this->assertSame('git_commit', $box['git-commit'] ?? null);
        $this->assertArrayNotHasKey('version', $box['metadata'] ?? []);
        $this->assertStringContainsString("const PHLIX_COMMIT = '@git_commit@';", (string) file_get_contents($this->binPath));
    }

    /**
     * Structural pin (tests/Docs doctrine: parse the code side, never
     * restate prose): the bare-mode absorption is gated by the
     * mode-consuming command allow-list AND final argv position, and the
     * flag form is validated post-scan against the per-command sets
     * ($allowedModes — m3 split: frame takes sugar-video's nine names,
     * run/poster/modeless commands the wider sugar-image set). The pure
     * behavioural vector for the restriction (a mid-argv mode word for
     * `frame`) needs an ffmpeg fixture, so the scan law is pinned at the
     * source — a regression to the `$i >= 2` anywhere-scan reddens this.
     */
    public function testBareModeScanIsRestrictedToTrailingArgsOfModeConsumingCommands(): void
    {
        $source = (string) file_get_contents($this->binPath);

        $this->assertStringContainsString("in_array(\$cmd, ['run', 'poster', 'frame'], true)", $source);
        $this->assertStringContainsString('$argv[count($argv) - 1]', $source);
        $this->assertStringContainsString('!in_array(strtolower(trim((string) $mode)), $allowedModes((string) $cmd), true)', $source);
        $this->assertStringNotContainsString(
            '$i >= 2',
            $source,
            'the anywhere-position bare-mode absorption must not come back',
        );
    }

    /**
     * Review m3: the shared $KNOWN_MODES list let `phlix frame --mode=half`
     * pass the gate, then sugar-video's Mode::from('half') threw a
     * ValueError caught by the outer handler — exit 1, not the reserved
     * usage-error 2. The frame set is now the enum's nine resolvable names;
     * sugar-image-only words are refused at the scan.
     */
    public function testFrameRejectsSugarImageOnlyModesWithUsageExitTwo(): void
    {
        foreach (['half', 'ansi', 'quarter', 'chafa'] as $mode) {
            $output = $this->runPhlix(['frame', '/nonexistent.mp4', '--mode=' . $mode]);

            $this->assertSame(2, $output['exitCode'], "`frame --mode={$mode}` is not a sugar-video mode; must exit 2 at the scan");
            $this->assertStringContainsString('unknown render mode for frame', $output['stderr']);
        }
    }

    public function testFrameAcceptsEveryCanonicalModePastTheGate(): void
    {
        // /nonexistent.mp4 fails later inside the spike (exit 1 file error),
        // never at the mode scan: what proves acceptance is the ABSENCE of
        // the usage message for each of the nine names the arm advertises.
        foreach (['auto', 'halfblock', 'quarterblock', 'ascii', 'ansi256', 'truecolor', 'sixel', 'kitty', 'iterm2'] as $mode) {
            $output = $this->runPhlix(['frame', '/nonexistent.mp4', '--mode=' . $mode]);

            $this->assertStringNotContainsString(
                'unknown render mode',
                $output['stderr'],
                "`frame --mode={$mode}` is in the usage arm and must clear the gate"
            );
        }
    }

    /**
     * Review CON-37: `phlix frame` on a source ffmpeg cannot decode printed a
     * fabricated `0x0 0.00fps` probe line, zero frames, and exited 0. It now
     * takes the poster rc=1 path: the spike throws naming ffmpeg's exit.
     */
    public function testFrameExitsOneWhenTheDecoderYieldsNothing(): void
    {
        exec('command -v ffmpeg', $_, $rc);
        if ($rc !== 0) {
            $this->markTestSkipped('ffmpeg not available');
        }
        $base = tempnam(sys_get_temp_dir(), 'phlix_con37_');
        $bad = $base . '.mp4';
        file_put_contents($bad, 'this is not a video container');
        try {
            $output = $this->runPhlix(['frame', $bad, '1', '20', '6', 'ascii']);
        } finally {
            @unlink($bad);
            @unlink($base);
        }

        $this->assertSame(1, $output['exitCode'], 'a zero-frame decode must not exit 0');
        // The decoder can end this source two lawful ways, and which one wins
        // is a reap race inside sugar-video: FfmpegDecoder::refuseAbnormalExit()
        // throws the typed FfmpegDecodeFailure only if ffmpeg has already been
        // reaped when next() first pulls; if it is still running, next()
        // answers the pump contract's timeout-null and VideoSpike::frames()
        // takes the zero-frame wrap instead [S-api-006 r1, flake]. Both arms
        // exit 1 and both name ffmpeg's exit code — that shared contract is
        // the CON-37 law this leg pins, so the verdict LINE accepts either arm.
        $this->assertMatchesRegularExpression(
            '/no frames decoded|before the stream ended/',
            $output['stderr'],
            'the refusal must name the dead decode: the zero-frame wrap or the typed decode failure',
        );
        $this->assertStringContainsString('ffmpeg exited with code', $output['stderr']);
        $this->assertStringNotContainsString('--- frame', $output['stdout']);
        $this->assertStringNotContainsString('0x0', $output['stdout']);
    }

    public function testPosterStillResolvesSugarImageAliasesTheGateUsedToShare(): void
    {
        // The m3 split must not shrink poster/run: the aliases and chafa
        // stay valid sugar-image vocabulary.
        foreach (['half', 'ansi', 'quarter', 'chafa'] as $mode) {
            $output = $this->runPhlix(['poster', '/nonexistent.png', '--mode=' . $mode]);

            $this->assertStringNotContainsString(
                'unknown render mode',
                $output['stderr'],
                "`poster --mode={$mode}` is sugar-image vocabulary and must clear the gate"
            );
        }
    }

    /**
     * Run the phlix binary with given arguments and capture output.
     *
     * @param array<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runPhlix(array $args): array
    {
        $binPath = $this->binPath;
        $command = array_merge([$binPath], $args);

        $descriptors = [
            0 => ['pipe', 'r'],  // stdin
            1 => ['pipe', 'w'],  // stdout
            2 => ['pipe', 'w'],  // stderr
        ];

        $process = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to open process');
        }

        // Close stdin
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    /**
     * Spawn bin/phlix with stdin AND stdout on a real pty (so both
     * stream_isatty() guards pass) and stderr on a pipe, under a pinned
     * environment: a throwaway HOME, PATH, and TERM set to $term (null =
     * unset). Skips when this PHP build cannot allocate a pty. A child still
     * running at the deadline is SIGKILLed and reported `timedOut: true`.
     *
     * @param list<string>          $args
     * @param array<string, string> $extraEnv
     *
     * @return array{exitCode: int, tty: string, stderr: string, timedOut: bool}
     */
    private function runPhlixOnPty(array $args, float $deadline, ?string $term, array $extraEnv = []): array
    {
        $home = sys_get_temp_dir() . '/phlix-con16-' . bin2hex(random_bytes(4));
        if (!mkdir($home, 0o700, true) && !is_dir($home)) {
            throw new \RuntimeException("scratch HOME {$home} could not be created");
        }
        $env = [
            'HOME' => $home,
            'XDG_CONFIG_HOME' => $home . '/.config',
            'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
        ] + $extraEnv;
        // proc_open() drops empty-string env values, so TERM travels through
        // env(1): the only way to hand the child a set-but-empty TERM.
        $command = array_merge([PHP_BINARY, $this->binPath], $args);
        if ($term !== null) {
            $command = array_merge(['env', 'TERM=' . $term], $command);
        }

        try {
            $process = @proc_open(
                $command,
                [0 => ['pty'], 1 => ['pty'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env,
            );
            if (!is_resource($process)) {
                $this->markTestSkipped('this PHP build cannot allocate a pty');
            }
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $tty = '';
            $stderr = '';
            $exitCode = -1;
            $timedOut = true;
            $deadlineAt = microtime(true) + $deadline;
            while (microtime(true) < $deadlineAt) {
                // A pty master reads EIO once the child side closes — that
                // is end-of-stream here, not a failure, hence the silence.
                $tty .= (string) @fread($pipes[1], 65536);
                $stderr .= (string) @fread($pipes[2], 65536);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    $timedOut = false;
                    break;
                }
                usleep(20000);
            }
            if ($timedOut) {
                proc_terminate($process, SIGKILL);
            }
            $tty .= (string) @stream_get_contents($pipes[1]);
            $stderr .= (string) @stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            $closed = proc_close($process);
            if ($timedOut) {
                $exitCode = $closed;
            }

            return ['exitCode' => $exitCode, 'tty' => $tty, 'stderr' => $stderr, 'timedOut' => $timedOut];
        } finally {
            exec('rm -rf ' . escapeshellarg($home));
        }
    }

    /**
     * The console-admin-001 boot-smoke driver: spawn `bin/phlix run` on a
     * real pty with a capable TERM and a throwaway HOME, wait for the first
     * painted frame (proof the render loop is live and reading keys — and
     * that the colour install point was passed), send Ctrl-C, and reap the
     * child under a wall-clock deadline. Skips when this PHP build cannot
     * allocate a pty; a child still running at the deadline is SIGKILLed and
     * reported `timedOut: true`, so a boot regression reddens instead of
     * hanging the suite.
     *
     * @return array{exitCode: int, tty: string, stderr: string, timedOut: bool}
     */
    private function runPhlixBootSmoke(): array
    {
        $home = sys_get_temp_dir() . '/phlix-cadmin001-' . bin2hex(random_bytes(4));
        if (!mkdir($home, 0o700, true) && !is_dir($home)) {
            throw new \RuntimeException("scratch HOME {$home} could not be created");
        }
        $env = [
            'HOME' => $home,
            'XDG_CONFIG_HOME' => $home . '/.config',
            'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
            'TERM' => 'xterm-256color',
        ];

        try {
            $process = @proc_open(
                [PHP_BINARY, $this->binPath, 'run'],
                [0 => ['pty'], 1 => ['pty'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env,
            );
            if (!is_resource($process)) {
                $this->markTestSkipped('this PHP build cannot allocate a pty');
            }
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $tty = '';
            $stderr = '';
            $exitCode = -1;
            $timedOut = true;
            $quitSent = false;
            $deadlineAt = microtime(true) + 20.0;
            while (microtime(true) < $deadlineAt) {
                // EIO on the pty master once the child side closes: end of
                // stream here, not a failure, hence the silence.
                $tty .= (string) @fread($pipes[1], 65536);
                $stderr .= (string) @fread($pipes[2], 65536);
                if (!$quitSent && strlen($tty) > 200) {
                    usleep(300000);
                    @fwrite($pipes[0], "\x03");
                    $quitSent = true;
                }
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    $timedOut = false;
                    break;
                }
                usleep(20000);
            }
            if ($timedOut) {
                proc_terminate($process, SIGKILL);
            }
            $tty .= (string) @stream_get_contents($pipes[1]);
            $stderr .= (string) @stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            $closed = proc_close($process);
            if ($timedOut) {
                $exitCode = $closed;
            }

            return ['exitCode' => $exitCode, 'tty' => $tty, 'stderr' => $stderr, 'timedOut' => $timedOut];
        } finally {
            exec('rm -rf ' . escapeshellarg($home));
        }
    }

    /**
     * Spawn bin/phlix with a piped (never a terminal) stdin and drain both
     * output streams under a wall-clock deadline. Unlike runPhlix(), whose
     * blocking reads would hang the suite on a regressed freeze, this
     * returns `timedOut: true` after the deadline with the child killed, so
     * the freeze becomes a red assertion instead of a stuck CI job.
     *
     * @param list<string>  $args      argv after the script name.
     * @param float         $deadline  seconds to wait before declaring the child frozen.
     * @param string|null   $homeOverride when set, the child runs with HOME/XDG
     *                                    pinned to this scratch directory (a full
     *                                    environment replacement — no host config
     *                                    or PHLIX_* variables leak in).
     * @param array<string,string> $extraEnv additional variables merged into the
     *                                    replacement environment (secret-carrier
     *                                    tests pin what the child actually reads).
     * @param string|null   $stdinContent when set, written to the child's stdin
     *                                    before the close (the stdin token carrier).
     *
     * @return array{exitCode: int, stdout: string, stderr: string, timedOut: bool}
     */
    private function runPhlixWithDeadline(
        array $args,
        float $deadline,
        ?string $homeOverride = null,
        array $extraEnv = [],
        ?string $stdinContent = null,
    ): array {
        $env = null;
        if ($homeOverride !== null) {
            // array_merge, not `+`: the union operator keeps the LEFT-hand
            // value on a key collision, so a caller's PATH/TERM_PROGRAM pin
            // was silently discarded and the child inherited the host PATH.
            // $extraEnv is the pinning surface — it must win.
            $env = array_merge([
                'HOME' => $homeOverride,
                'XDG_CONFIG_HOME' => $homeOverride . '/.config',
                'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
            ], $extraEnv);
        }

        $descriptors = [
            0 => ['pipe', 'r'],  // stdin — a pipe: stream_isatty(STDIN) is false
            1 => ['pipe', 'w'],  // stdout
            2 => ['pipe', 'w'],  // stderr
        ];

        $process = proc_open(array_merge([PHP_BINARY, $this->binPath], $args), $descriptors, $pipes, null, $env);
        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to open process');
        }
        if ($stdinContent !== null) {
            // The stdin token carrier: write the secret line, then close so
            // a reader draining php://stdin sees EOF (tokens never carry
            // internal newlines, so the close also terminates the read).
            fwrite($pipes[0], $stdinContent);
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadlineAt = microtime(true) + $deadline;
        $timedOut = true;
        while (microtime(true) < $deadlineAt) {
            $stdout .= (string) fread($pipes[1], 65536);
            $stderr .= (string) fread($pipes[2], 65536);
            // EOF on both streams can only mean the child closed its stdio,
            // i.e. it exited on its own (a frozen child holds the write ends
            // open forever).
            if (feof($pipes[1]) && feof($pipes[2])) {
                $timedOut = false;
                break;
            }
            usleep(20000);
        }

        if ($timedOut) {
            proc_terminate($process, SIGKILL);
        }
        // Final drain of whatever raced in just before the exit.
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exitCode' => proc_close($process),
            'stdout' => $stdout,
            'stderr' => $stderr,
            'timedOut' => $timedOut,
        ];
    }
}
