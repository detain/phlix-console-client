<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Pins the bin/phlix argv boot guard [owner PHP-8.5 wave, review cure].
 *
 * The wave's first landing fell a missing `$argv` back onto `$_SERVER['argv']`
 * and then onto `[]`, which routes every command to `help` with exit 0 — a
 * silent wrong answer in exactly the state the fallback claims to serve,
 * because ONE ini switch (register_argc_argv) gates both carriers together:
 * on 8.3 `php -d register_argc_argv=0` strips both at once (measured; the ini
 * file ships it `Off` at /etc/php/8.3/cli/php.ini:690 yet the CLI forces it
 * On, so a plain launch still sees argv). On 8.5 the CLI registers both
 * carriers whatever the switch says — even the `-d` override leaves them
 * populated (measured) — so the blind state there is reached only by a
 * non-CLI SAPI or a harness that unsets both. Leg 2 pins the refusal through
 * an include driver that unsets both carriers, the one construction that
 * reaches the empty state identically on 8.3 and 8.5; leg 1 pins that the
 * plain launch — what CI's legs actually run — still dispatches.
 *
 * The cure is a loud refusal (exit 2 naming register_argc_argv, Composer's
 * own handling), so leg 2 pins the refusal and leg 3 pins the law that made
 * the isset-preserving form necessary: ExceptionProseDisplayGuardTest's PTY
 * driver includes the seat with a synthesized $argv, and the guard must pass
 * it through untouched.
 */
final class BinPhlixArgvGuardTest extends TestCase
{
    private string $entrypoint;

    private ?string $driver = null;

    private ?string $blindDriver = null;

    protected function setUp(): void
    {
        $this->entrypoint = dirname(__DIR__) . '/bin/phlix';
    }

    protected function tearDown(): void
    {
        if ($this->driver !== null) {
            @unlink($this->driver);
            $this->driver = null;
        }
        if ($this->blindDriver !== null) {
            @unlink($this->blindDriver);
            $this->blindDriver = null;
        }
        parent::tearDown();
    }

    /**
     * Launch a php child with $args (stdin from /dev/null, both streams
     * captured) and reap it.
     *
     * @param list<string> $args
     *
     * @return array{exit: int, out: string, err: string}
     */
    private function launch(array $args): array
    {
        $process = @proc_open(
            $args,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process, 'the PHP CLI under test must be launchable: ' . PHP_BINARY);

        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'out' => $out, 'err' => $err];
    }

    public function testPlainCliLaunchDispatchesTheNamedCommand(): void
    {
        $result = $this->launch([PHP_BINARY, $this->entrypoint, 'version']);

        self::assertSame(
            0,
            $result['exit'],
            'the CLI SAPI registers argv whatever php.ini says, so a plain launch must reach the command',
        );
        self::assertMatchesRegularExpression('/^phlix \d+\.\d+\.\d+/m', $result['out']);
        self::assertStringNotContainsString('cannot see its command line', $result['err']);
    }

    public function testTheArgvBlindStateRefusesLoudlyInsteadOfPaintingHelp(): void
    {
        // The blind state is ONE state: both carriers gone together. On 8.3 a
        // `-d register_argc_argv=0` launch reaches it, but on 8.5 the CLI
        // registers argv regardless of the switch (measured), so that route
        // only convicts half the matrix. An include driver that unsets both
        // carriers reaches the identical empty state on both platforms — the
        // same shape a non-CLI SAPI or a clobbering harness produces — and is
        // what the guard exists for.
        $this->blindDriver = sys_get_temp_dir() . '/phlix-argv-blind-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents(
            $this->blindDriver,
            "<?php\nunset(\$argv);\nunset(\$_SERVER['argv']);\ninclude "
            . var_export($this->entrypoint, true) . ";\n",
        );

        $result = $this->launch([PHP_BINARY, $this->blindDriver]);

        self::assertSame(
            2,
            $result['exit'],
            'with both carriers gone at once, the boot must refuse, never exit 0',
        );
        self::assertStringContainsString('cannot see its command line', $result['err']);
        self::assertStringContainsString(
            'register_argc_argv',
            $result['err'],
            'the refusal names the ini switch at fault, the way Composer handles it',
        );
        self::assertSame(
            '',
            $result['out'],
            'no help paint on the refused boot: the silent degrade this guard retires must stay unreachable',
        );
    }

    public function testASynthesizedArgvSurvivesTheGuardForIncludeDrivers(): void
    {
        $this->driver = sys_get_temp_dir() . '/phlix-argv-driver-' . bin2hex(random_bytes(6)) . '.php';
        // The ExceptionProseDisplayGuardTest PTY-driver contract in miniature:
        // the seat is INCLUDED, not launched, with a synthesized $argv — the
        // isset-preserving form must hand that value straight to the dispatch.
        file_put_contents(
            $this->driver,
            "<?php\n\$argv = ['phlix', 'version'];\ninclude " . var_export($this->entrypoint, true) . ";\n",
        );

        $result = $this->launch([PHP_BINARY, $this->driver]);

        self::assertSame(0, $result['exit'], 'an include driver with a synthesized $argv must still reach the command');
        self::assertMatchesRegularExpression('/^phlix \d+\.\d+\.\d+/m', $result['out']);
    }
}
