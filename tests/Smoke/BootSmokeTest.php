<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Smoke;

use PHPUnit\Framework\TestCase;

/**
 * Headless boot smoke [phlix-console-client__screens::S-screens-002].
 *
 * The colour install point — `Style::setDefaultProfile(Theme::detection()
 * ->toColorProfile()->toCore())` — sits BEHIND every `run` refusal gate and
 * AHEAD of App::boot, so the only vector that reaches it is a real boot of
 * the launcher on a terminal. When toColorProfile() began answering the
 * newer SugarCraft\ColorProfile enum while Style still took the deprecated
 * Core\Util one, the boundary TypeError fataled the WHOLE TUI with every
 * other gate green (df7838a bridged it with ->toCore()). A smoke that boots
 * and paints is the permanent guard against that class: red here means the
 * committed launcher no longer starts.
 *
 * Two legs, one driver:
 *  - `php bin/phlix run` — the committed entrypoint;
 *  - `php build/phlix.phar run` — the distribution artifact, boot-proved
 *    IDENTICALLY (the phar is a gitignored build output, so this leg skips
 *    when it has not been built — the same posture PharTest takes; rebuild
 *    ritual: scripts/build-phar.sh).
 *
 * Each leg spawns under a HOME-pinned scratch (throwaway 0700 dir, full
 * environment replacement — no host config or PHLIX_* leak in) with
 * TERM=xterm-256color on a real pty (both stream_isatty() guards pass),
 * waits for the first painted frame, sends Ctrl-C for a cooperative exit,
 * and reaps under a wall-clock deadline: a boot regression reddens instead
 * of hanging the suite. Skips when this PHP build cannot allocate a pty.
 *
 * This file opens the tests/Smoke family the plan's S-screens-001 harness
 * names; until that lane lands, the driver is self-contained here — the
 * runPhlixBootSmoke idiom from BinPhlixTest, parameterised by entrypoint so
 * launcher and phar share one boot proof.
 */
final class BootSmokeTest extends TestCase
{
    /** Seconds one boot may take to paint, quit under Ctrl-C and be reaped. */
    private const BOOT_DEADLINE = 25.0;

    /** Painted bytes that prove the render loop is live (a fatal paints nothing). */
    private const FIRST_FRAME_BYTES = 200;

    public function testLauncherBootsToFirstFrameWithZeroTypeErrors(): void
    {
        $result = $this->bootOnPty(dirname(__DIR__, 2) . '/bin/phlix');

        $this->assertBooted($result, 'bin/phlix');
    }

    public function testBuiltPharBootsIdentically(): void
    {
        $phar = dirname(__DIR__, 2) . '/build/phlix.phar';
        if (!is_file($phar)) {
            $this->markTestSkipped('PHAR not built yet. Run: scripts/build-phar.sh');
        }

        $result = $this->bootOnPty($phar);

        $this->assertBooted($result, 'build/phlix.phar');
    }

    /**
     * The shared boot assertion: past the install point the app paints a
     * frame and quits 0 on Ctrl-C; a TypeError at the Style boundary names
     * ColorProfile, paints nothing, and dies through the entrypoint catch
     * as `Error: …` + exit 1.
     *
     * @param array{exitCode: int, tty: string, stderr: string, timedOut: bool} $result
     */
    private function assertBooted(array $result, string $label): void
    {
        $stream = $result['stderr'] . $result['tty'];

        $this->assertFalse(
            $result['timedOut'],
            "the PTY boot of {$label} must reach a clean Ctrl-C quit inside the deadline",
        );
        $this->assertStringNotContainsString(
            'TypeError',
            $stream,
            "a TypeError at the Style::setDefaultProfile install point is the console-shell-001 fatal ({$label})",
        );
        $this->assertStringNotContainsString(
            'ColorProfile',
            $stream,
            "the enum-boundary fatal names ColorProfile in its message ({$label})",
        );
        $this->assertStringNotContainsString(
            'Error:',
            $result['stderr'],
            "the entrypoint catch turns any boot fatal into \"Error: …\" + exit 1 ({$label})",
        );
        $this->assertSame(
            0,
            $result['exitCode'],
            "the boot path must exit 0 on a clean quit ({$label})",
        );
        $this->assertGreaterThan(
            self::FIRST_FRAME_BYTES,
            strlen($result['tty']),
            "past the install point the app paints a frame; a boot fatal paints nothing ({$label})",
        );
    }

    /**
     * Spawn `run` on $entrypoint with stdin AND stdout on a real pty under a
     * pinned environment (throwaway HOME, TERM=xterm-256color), wait for
     * first paint, send Ctrl-C, reap under BOOT_DEADLINE. A child still
     * running at the deadline is SIGKILLed and reported `timedOut: true`.
     *
     * @return array{exitCode: int, tty: string, stderr: string, timedOut: bool}
     */
    private function bootOnPty(string $entrypoint): array
    {
        $home = sys_get_temp_dir() . '/phlix-screens002-' . bin2hex(random_bytes(4));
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
                [PHP_BINARY, $entrypoint, 'run'],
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
            $deadlineAt = microtime(true) + self::BOOT_DEADLINE;
            while (microtime(true) < $deadlineAt) {
                // EIO on the pty master once the child side closes: end of
                // stream here, not a failure, hence the silence.
                $tty .= (string) @fread($pipes[1], 65536);
                $stderr .= (string) @fread($pipes[2], 65536);
                if (!$quitSent && strlen($tty) > self::FIRST_FRAME_BYTES) {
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
}
