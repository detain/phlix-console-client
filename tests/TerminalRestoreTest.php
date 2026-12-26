<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Route;
use Phlix\Console\Screen\Teardownable;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use RuntimeException;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Image\Mosaic;

/**
 * [review console__shell 045/046/007 — S-shell-13] terminal-restore laws.
 *
 * 045 asked for the end-to-end proof the suite never had: the app runs under a
 * REAL PTY, gets SIGTERMed, and the terminal demonstrably comes back cooked
 * with the cursor shown. The e2e legs boot the real `php bin/phlix run`
 * itself inside `script -qec '<inner>' /dev/null` (the plan's named harness;
 * util-linux's script allocates its own pty and never touches any multiplexer
 * the operator has open), poll the slave from INSIDE that PTY session until
 * `stty -a` proves raw mode engaged (the poll also makes a boot that never
 * rendered fail loudly instead of letting the restore asserts pass vacuously),
 * signal the app, and then read `stty -a` again from the still-open session —
 * which is the only honest vantage point: the app's own slave fd is gone after
 * exit, but the session shell still shares the device, so what the flags say
 * at that moment IS what the app left behind.
 *
 * The negative-control leg kills with the UNARMED SIGUSR1 (default
 * disposition — neither App nor sugar-core ever arms it; vendor arms are
 * INT/TERM/HUP/WINCH/TSTP): the process dies without running run()'s finally,
 * and the harness must SEE the stranded `-icanon`. Without that fang, a
 * "cooked after TERM" assert could be green because stty never reads anything
 * meaningful, not because the app restored the terminal.
 *
 * 046 is pinned directly by the unit leg: a throwing Teardownable must not
 * skip Program::kill() (the throw used to propagate through the signal
 * handler and orphan the loop — red-on-parent), must not skip the frames
 * behind it in the walk, and must be reported through the sanctioned
 * error_log sink rather than swallowed.
 *
 * 024 rotates the exit code: the signal legs must now see 128+N — TERM →
 * S13EXIT=143, INT → S13EXIT=130 — because the handler restores the terminal
 * itself and re-raises the default disposition instead of unwinding to a
 * clean 0. The restore pins (S13COOKED / S13ECHOOK / cursor-show) stay green
 * on both legs: the handler's releaseTerminal() is what puts the terminal
 * back BEFORE the re-raise kills the process.
 *
 * [S-shell-002] completes the exit-code law from the other side: the legs
 * boot the real `php bin/phlix run` (not a mirror fixture — the S-shell-09
 * boot breakage they were written around is cured by S-shell-001), and the
 * cooperative Ctrl-C leg pins a POSITIVE rc=0 clean exit. A "not 2" pin
 * would have let any crash pass; 0 is asserted, so both the signal deaths
 * and a fataled boot redden the battery.
 */
final class TerminalRestoreTest extends TestCase
{
    private const CURSOR_HIDE = "\x1b[?25l";

    private const CURSOR_SHOW = "\x1b[?25h";

    /** Seconds an app boot + raw-mode claim may take inside the PTY. */
    private const RAW_DEADLINE = 12.5;

    public function testSigTermRestoresCookedTerminalAndShowsCursor(): void
    {
        $run = $this->runUnderScript('TERM');

        self::assertStringContainsString(
            'S13RAWW',
            $run['bytes'],
            'the app never engaged raw mode on the pty — the restore asserts below would be vacuous'
            . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString(
            'S13EXIT=143',
            $run['bytes'],
            'the SIGTERMed app must die by the signal (128+SIGTERM=143): the handler restores the'
            . ' terminal and re-raises the default disposition — a 0 here means the re-raise was'
            . ' lost and supervisors cannot tell a killed phlix from a clean quit'
            . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString(
            'S13COOKED',
            $run['bytes'],
            'stty inside the PTY session still reports -icanon after the app exited: the SIGTERM'
            . ' path stranded the terminal in raw mode' . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString('S13ICANONOK', $run['bytes']);
        self::assertStringContainsString(
            'S13ECHOOK',
            $run['bytes'],
            'echo never came back — the terminal restore is incomplete' . $this->dumpTail($run['bytes']),
        );

        $bytes = $run['bytes'];
        $hide = strrpos($bytes, self::CURSOR_HIDE);
        $show = strrpos($bytes, self::CURSOR_SHOW);
        self::assertNotFalse($hide, 'the app never hid the cursor — nothing proves the restore fired');
        self::assertNotFalse(
            $show,
            'no cursor-show sequence followed the SIGTERM unwind: the user keeps an invisible cursor'
            . $this->dumpTail($bytes),
        );
        self::assertGreaterThan($hide, $show, 'the cursor was hidden again after the restore');
    }

    public function testSigIntAlsoDiesByTheSignalWithTheTerminalRestored(): void
    {
        // [review console__shell 024] the second half of the 128+N law: Ctrl-C
        // in a PTY delivers SIGINT to the app's own process group, so the INT
        // arm must answer 130 the same way TERM answers 143 — the handler
        // re-raises the default disposition after restoring the terminal.
        $run = $this->runUnderScript('INT');

        self::assertStringContainsString(
            'S13RAWW',
            $run['bytes'],
            'the app never engaged raw mode on the pty — the restore asserts below would be vacuous'
            . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString(
            'S13EXIT=130',
            $run['bytes'],
            'the SIGINT-ed app must die by the signal (128+SIGINT=130)' . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString(
            'S13COOKED',
            $run['bytes'],
            'stty inside the PTY session still reports -icanon after the app exited: the SIGINT'
            . ' path stranded the terminal in raw mode' . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString(
            'S13ECHOOK',
            $run['bytes'],
            'echo never came back after the SIGINT unwind' . $this->dumpTail($run['bytes']),
        );
    }

    /**
     * [S-shell-002] the positive rc=0 leg: the cooperative quit — a real
     * Ctrl-C byte written into the PTY session once the app has proven raw
     * mode — must exit the REAL bin clean with 0, not merely "not a usage
     * error". The 128+N signal legs pin the re-raise; this one pins the other
     * half of the law: a quit that unwinds run()'s finally exits 0 with the
     * terminal cooked, the echo back and the cursor shown again. A crash
     * cannot pass: exit 1/2 or a 128+N death fails the rc pin.
     */
    public function testCooperativeCtrlCQuitExitsZeroWithTheTerminalRestored(): void
    {
        $run = $this->runUnderScript('QUIT');

        self::assertStringContainsString(
            'S13RAWW',
            $run['bytes'],
            'the app never engaged raw mode on the pty — the rc=0 and restore asserts would be vacuous'
            . $this->dumpTail($run['bytes']),
        );
        self::assertSame(
            1,
            preg_match('/S13EXIT=0(?![0-9])/', $run['bytes']),
            'the cooperatively quit app must exit 0 — a positive rc=0 pin, since assertNotSame(2, ...) '
            . 'would let a crash (exit 1) or a signal death (128+N) pass' . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString(
            'S13COOKED',
            $run['bytes'],
            'stty inside the PTY session still reports -icanon after the clean quit: run()\'s finally'
            . ' stranded the terminal in raw mode' . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString(
            'S13ECHOOK',
            $run['bytes'],
            'echo never came back after the clean quit' . $this->dumpTail($run['bytes']),
        );

        $bytes = $run['bytes'];
        $hide = strrpos($bytes, self::CURSOR_HIDE);
        $show = strrpos($bytes, self::CURSOR_SHOW);
        self::assertNotFalse($hide, 'the app never hid the cursor — nothing proves the restore fired');
        self::assertNotFalse(
            $show,
            'no cursor-show sequence followed the clean quit: the user keeps an invisible cursor'
            . $this->dumpTail($bytes),
        );
        self::assertGreaterThan($hide, $show, 'the cursor was hidden again after the clean-quit restore');
    }

    public function testUnarmedSignalStrandsTheTerminalAndTheHarnessSeesIt(): void
    {
        // Negative control for the leg above (045's teeth): SIGUSR1 carries no
        // disposition from App or the vendor, so the default action kills the
        // process WITHOUT run()'s finally ever executing. The terminal must
        // then read stranded (-icanon still set), proving the stty-vantage
        // check genuinely distinguishes restored from abandoned.
        $run = $this->runUnderScript('USR1');

        self::assertStringContainsString(
            'S13RAWW',
            $run['bytes'],
            'control leg lost its premise: the app never rendered raw at all' . $this->dumpTail($run['bytes']),
        );
        self::assertStringContainsString(
            'S13STRANDED',
            $run['bytes'],
            'the harness cannot detect a stranded terminal — S13COOKED in the positive leg would be'
            . ' meaningless' . $this->dumpTail($run['bytes']),
        );
        // Teeth for the positive leg's cursor asserts: the default-kill path
        // never reaches teardownTerminal(), so the cursor-show sequence must be
        // ABSENT here. If this ever shows one, "show after hide" in the TERM
        // leg could not be attributed to the app's restore.
        self::assertStringNotContainsString(
            self::CURSOR_SHOW,
            $run['bytes'],
            'the control session emitted a cursor-show without any teardown path running — the'
            . ' positive leg\'s cursor ordering no longer proves the restore'
            . $this->dumpTail($run['bytes']),
        );
    }

    public function testThrowingTeardownStillKillsTheLoopContinuesTheWalkAndReports(): void
    {
        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('pcntl not available');
        }

        $log = $this->scratchDir() . '/error.log';
        $previousLog = ini_get('error_log');
        ini_set('error_log', $log);

        $thrower = new ThrowingTeardownScreen();
        $healthy = new CountingTeardownScreen();
        $app = $this->appWithStack([
            ['route' => Route::Player, 'screen' => $thrower],
            ['route' => Route::Browse, 'screen' => $healthy],
        ]);
        $program = new Program($app, new ProgramOptions(
            input: fopen('php://memory', 'r+') ?: throw new RuntimeException('memory stream unavailable'),
            output: fopen('php://memory', 'r+') ?: throw new RuntimeException('memory stream unavailable'),
            loop: new StreamSelectLoop(),
        ));

        // [review console__shell r1] capture every disposition armExitSignals()
        // overwrites (src/App.php SIGINT/SIGTERM/SIGHUP/SIGQUIT), mirroring
        // tests/AppTest.php — restoring only SIGINT left the app's stale
        // closure installed on the other arms for the rest of the process.
        $prev = [
            SIGINT => pcntl_signal_get_handler(SIGINT),
            SIGTERM => pcntl_signal_get_handler(SIGTERM),
            SIGHUP => pcntl_signal_get_handler(SIGHUP),
        ];
        if (defined('SIGQUIT')) {
            $prev[SIGQUIT] = pcntl_signal_get_handler(SIGQUIT);
        }
        try {
            $app->armSignalTeardown($program);
            self::assertNull($app->init(), 'arming changes nothing but the handlers');

            $handler = pcntl_signal_get_handler(SIGTERM);
            self::assertInstanceOf(\Closure::class, $handler, 'the exit arms carry our handler after init()');

            // [review console__shell 046] red-on-parent: before the fix the
            // throw escaped the bare handler body and $program->kill() never
            // ran, leaving the loop spinning with the terminal in raw mode.
            $handler();

            self::assertTrue($program->wait(), 'kill() must run even when the teardown throws');
            self::assertSame(
                1,
                $healthy->teardownCalls,
                'the walk must continue past a throwing frame — a buried screen is as load-bearing as the top one',
            );

            $reported = is_file($log) ? (string) file_get_contents($log) : '';
            self::assertStringContainsString(
                'teardown reported 1 failure(s)',
                $reported,
                'collected teardown failures must surface through error_log, not vanish',
            );
            self::assertStringContainsString('simulated teardown failure', $reported);
        } finally {
            foreach ($prev as $signo => $previous) {
                if (is_array($previous) || $previous instanceof \Closure) {
                    pcntl_signal($signo, $previous);
                } else {
                    pcntl_signal($signo, is_int($previous) ? $previous : SIG_DFL);
                }
            }
            ini_set('error_log', $previousLog === false ? '' : (string) $previousLog);
            if (is_file($log)) {
                @unlink($log);
            }
        }
    }

    /**
     * Boot [self::bootScript()] — the real `php bin/phlix run` — under
     * `script -qec '<inner>' /dev/null`, wait for the inner script to finish,
     * and return everything the PTY session printed. $signalKind is the
     * `kill -<KIND>` argument the inner script uses once raw mode is confirmed
     * (TERM/INT for the 128+N legs, USR1 for the control); the sentinel 'QUIT'
     * arms no kill at all — this driver instead writes a literal Ctrl-C byte
     * into the session once raw mode is proven, so the app exits through its
     * own cooperative quit path and the leg can assert a positive rc=0.
     *
     * @return array{bytes: string, exitCode: int}
     */
    private function runUnderScript(string $signalKind): array
    {
        $script = trim((string) @shell_exec('command -v script'));
        if ($script === '' || !is_executable($script)) {
            self::markTestSkipped('util-linux script(1) is not available');
        }

        $cooperativeQuit = $signalKind === 'QUIT';
        $scratch = $this->scratchDir();
        $home = $scratch . '/home';
        if (!mkdir($home, 0o700, true) && !is_dir($home)) {
            throw new RuntimeException("scratch HOME {$home} could not be created");
        }

        $inner = $this->innerScript($signalKind);
        $env = [
            'HOME' => $home,
            'XDG_CONFIG_HOME' => $home . '/.config',
            'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
            'SHELL' => '/bin/sh',
            'TERM' => 'xterm-256color',
            'PHPI' => PHP_BINARY,
            'PHLIXBIN' => dirname(__DIR__) . '/bin/phlix',
        ];

        $process = @proc_open(
            [$script, '-qec', $inner, '/dev/null'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        if (!is_resource($process)) {
            self::markTestSkipped('script(1) could not be spawned under proc_open');
        }

        // The QUIT leg keeps the session's stdin open: script(1) forwards
        // bytes written to it onto the pty master, where the discipline turns
        // \x03 into a real SIGINT for the app's own process group — the same
        // vector a user's Ctrl-C takes. Every other leg needs no more input.
        $quitSent = false;
        if (!$cooperativeQuit) {
            fclose($pipes[0]);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $bytes = '';
        $deadline = microtime(true) + 90.0;
        $status = ['running' => true];
        while (microtime(true) < $deadline) {
            $bytes .= (string) @fread($pipes[1], 65536);
            $bytes .= (string) @fread($pipes[2], 65536);
            if ($cooperativeQuit && !$quitSent && str_contains($bytes, 'S13RAWW')) {
                @fwrite($pipes[0], "\x03");
                @fflush($pipes[0]);
                $quitSent = true;
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(20000);
        }

        if ($status['running']) {
            proc_terminate($process, 9);
            self::fail('the script(1) session outlived its hard deadline; tail: ' . $this->dumpTail($bytes));
        }

        // One final drain: the master may still hold output written before exit.
        $bytes .= (string) @stream_get_contents($pipes[1]);
        $bytes .= (string) @stream_get_contents($pipes[2]);
        if ($cooperativeQuit && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return ['bytes' => $bytes, 'exitCode' => $exitCode];
    }

    /**
     * The inner session script. Everything the laws assert rides on these
     * markers; the script is deliberately POSIX-sh so it survives whatever
     * shell script(1) execs. `stty -a` runs INSIDE the pty session so it
     * observes the exact device the app manipulated, from an fd that stays
     * open after the app exits (the session shell itself).
     */
    private function innerScript(string $signalKind): string
    {
        $rawPolls = (int) ceil(self::RAW_DEADLINE / 0.25);

        // Newline-joined: proc_open hands this to script(1) as ONE argv, which
        // execs `sh -c <string>` — a multi-line command string is a complete
        // POSIX script, and no `;`-vs-`&` join hazards arise between statements.
        $lines = [
            // Explicit /dev/tty: POSIX shells give background jobs /dev/null
            // stdin; same-pg reads then need no SIGTTIN exemption games.
            $this->bootScript() . ' &',
            'APP=$!',
            'i=0',
            "while [ \$i -lt {$rawPolls} ]; do kill -0 \"\$APP\" 2>/dev/null || break;"
            . " stty -a 2>/dev/null | grep -q -- '-icanon' && break; sleep 0.25; i=\$((i+1)); done",
            "if stty -a 2>/dev/null | grep -q -- '-icanon'; then echo S13RAWW; else echo S13RAWN; fi",
            // Settle: raw mode engages a hair before setupTerminal() flushes the
            // cursor-hide bytes; signalling on the instant of -icanon races the
            // flush and would end a healthy run with show-but-no-hide.
            'sleep 0.3',
        ];
        if ($signalKind !== 'QUIT') {
            $lines[] = 'kill -' . $signalKind . ' "$APP" 2>/dev/null';
        }

        return implode("\n", array_merge($lines, [
            'j=0',
            "while [ \$j -lt {$rawPolls} ]; do kill -0 \"\$APP\" 2>/dev/null || break;"
            . ' sleep 0.25; j=$((j+1)); done',
            'if kill -0 "$APP" 2>/dev/null; then echo S13STUCK; kill -9 "$APP" 2>/dev/null; fi',
            'wait "$APP" 2>/dev/null',
            'echo "S13EXIT=$?"',
            "if stty -a 2>/dev/null | grep -q -- '-icanon'; then echo S13STRANDED; else echo S13COOKED; fi",
            'if stty -a 2>/dev/null | grep -Eq "(^|[[:space:]])icanon([[:space:]]|$)";'
            . ' then echo S13ICANONOK; else echo S13ICANONBAD; fi',
            'if stty -a 2>/dev/null | grep -Eq "(^|[[:space:]])echo([[:space:]]|$)";'
            . ' then echo S13ECHOOK; else echo S13ECHOBAD; fi',
            'exit 0',
        ]));
    }

    /**
     * The command the PTY legs boot: the REAL CLI, `php bin/phlix run`. Every
     * law this class pins — the colour install point behind the TTY/TERM
     * gates, App::boot(), armSignalTeardown(), Program::run()'s finally and
     * the vendor terminal-restore chain — is then the bin's own code rather
     * than a hand-built mirror of it.
     *
     * The legs used to boot a mirror fixture instead: the bin's S-shell-09
     * colour-install line TypeErrors on a vendor enum boundary and the banked
     * breakage made the real boot untestable here. S-shell-001 bridged it with
     * the ->toCore() projection, so the bypass is retired — a boot that fatals
     * now reddens these legs at the S13RAWW poll instead of passing unseen.
     *
     * `$PHPI`/`$PHLIXBIN` travel through the session environment (see
     * [self::runUnderScript()]); the script is deliberately POSIX-sh so it
     * survives whatever shell script(1) execs.
     */
    private function bootScript(): string
    {
        return '$PHPI "$PHLIXBIN" run < /dev/tty';
    }

    /**
     * An App over a hand-made stack, mirroring AppTest::appWithStack() — the
     * signal-handler unit legs must construct App exactly the way the real
     * boot does so armSignalTeardown/init behave identically.
     *
     * @param list<array{route: Route, screen: Model}> $stack
     */
    private function appWithStack(array $stack): App
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $stack,
        );
    }

    /** @var list<string> scratch dirs created by the current test, purged in tearDown */
    private array $scratchDirs = [];

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-shell13-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new RuntimeException("scratch dir {$dir} could not be created");
        }

        $this->scratchDirs[] = $dir;

        return $dir;
    }

    private function dumpTail(string $bytes): string
    {
        $tail = substr(preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', $bytes) ?? $bytes, -400);

        return "\n--- session tail ---\n" . $tail . "\n---";
    }

    /** Scratch homes/logs created by a test are purged so the suite leaves nothing behind. */
    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            $this->deleteTree($dir);
        }
        $this->scratchDirs = [];

        parent::tearDown();
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $dir . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteTree($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}

/**
 * A Teardownable whose teardown() blows up — the 046 conviction carrier. Lives
 * beside its only consumer, exactly like AppTest's SpyTeardownScreen (the
 * MultipleClasses carve-out in phpcs-tests.xml documents the pattern).
 */
final class ThrowingTeardownScreen implements Model, Teardownable
{
    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * @return array{Model, null}
     */
    public function update(Msg $msg): array
    {
        return [$this, null];
    }

    public function view(): string
    {
        return '';
    }

    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    public function teardown(): void
    {
        throw new RuntimeException('simulated teardown failure');
    }
}

final class CountingTeardownScreen implements Model, Teardownable
{
    public int $teardownCalls = 0;

    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * @return array{Model, null}
     */
    public function update(Msg $msg): array
    {
        return [$this, null];
    }

    public function view(): string
    {
        return '';
    }

    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    public function teardown(): void
    {
        $this->teardownCalls++;
    }
}
