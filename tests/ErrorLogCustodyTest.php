<?php

/**
 * Custody of the off-tty error log [review console-shell-021]: the file is
 * minted 0600 AT CREATION (not left to PHP's first append, which would be
 * 0666 & ~umask — world-readable under the stock 022), and its growth is
 * bounded by PHLIX_ERROR_LOG_MAX_BYTES with truncate-on-exceed rotation on
 * boot. Diagnostics carry exception text and home paths, so world-readability
 * must be impossible and an unbounded log must be impossible too.
 *
 * Venue notes (same doctrine as SilentHealTraceTest): the redirect runs
 * through the real Config::dir() under a scratch XDG_CONFIG_HOME vault we own;
 * the mode convictions run under umask(0o000) so the ambient mask cannot do
 * the pinning's work — a chmod-intercepting sandbox can only make modes
 * stricter, never looser, than the request.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\App;
use PHPUnit\Framework\TestCase;

final class ErrorLogCustodyTest extends TestCase
{
    /** The disclosed default cap (App::DEFAULT_ERROR_LOG_MAX_BYTES), mirrored here on purpose: a silent default change reddens this file. */
    private const DEFAULT_CAP = 1_048_576;

    private string $dir = '';

    /** @var array<string,string|null> */
    private array $envPrevious = [];

    private string|false $sinkPrevious = false;

    private string $captureFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-errlog-custody-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);

        // Stray traces during the call land in a capture file, never on the
        // phpunit stderr; a clean boot must leave it empty.
        $capture = tempnam($this->dir, 'capture-');
        self::assertIsString($capture);
        $this->captureFile = $capture;
        $this->sinkPrevious = ini_get('error_log');
        ini_set('error_log', $capture);
    }

    protected function tearDown(): void
    {
        foreach ($this->envPrevious as $name => $value) {
            $value === null ? putenv($name) : putenv($name . '=' . $value);
        }
        $this->envPrevious = [];

        if ($this->sinkPrevious === false) {
            ini_restore('error_log');
        } else {
            ini_set('error_log', $this->sinkPrevious);
        }

        $this->removeTree($this->dir);
        parent::tearDown();
    }

    public function testFreshBootMintsTheLogFilePrivateEvenUnderUmaskZero(): void
    {
        $home = $this->fakeVault();

        $umask = umask(0o000);
        try {
            $this->invokeBootRedirect();
        } finally {
            umask($umask);
        }

        $file = $home . '/phlix/logs/phlix-error.log';
        self::assertFileExists($file, 'boot must claim the log file itself, not wait for the first append');
        self::assertSame(0o600, fileperms($file) & 0o777, 'the log is minted owner-only at creation [#shell-021]');
        self::assertSame(0, fileperms($file) & 0o077, 'group/world readability must be impossible');
        self::assertSame($file, ini_get('error_log'), 'the sink still moves to the claimed file');
        self::assertSame('', (string) file_get_contents($this->captureFile), 'a clean boot leaves no failure trace');
    }

    public function testBootHealsAPrePoisonedWorldReadableLogToPrivate(): void
    {
        $home = $this->fakeVault();
        $file = $this->poisonLog($home, "old diagnostic line\n", 0o666);

        $this->invokeBootRedirect();

        self::assertSame(0o600, fileperms($file) & 0o777, 'a leftover world-readable log is tightened on boot');
        self::assertSame(
            "old diagnostic line\n",
            (string) file_get_contents($file),
            'under the cap the rotation is a no-op — heal is not truncate'
        );
    }

    public function testOversizedLogIsCappedAtTheKnobAndKeepsItsNewestLines(): void
    {
        $home = $this->fakeVault();
        $this->setEnv('PHLIX_ERROR_LOG_MAX_BYTES', '4096');

        $lines = [];
        for ($i = 0; $i < 200; $i++) {
            $lines[] = sprintf('oldest-fragment-%04d %s', $i, str_repeat('x', 40));
        }
        $lines[] = 'NEWEST-MARKER the line whoever opens the log came for';
        $file = $this->poisonLog($home, implode("\n", $lines) . "\n");
        self::assertGreaterThan(4096, (int) filesize($file));

        $this->invokeBootRedirect();

        clearstatcache(true, $file);
        $content = (string) file_get_contents($file);
        self::assertLessThanOrEqual(4096, strlen($content), 'the disclosed cap is a hard bound [#shell-021]');
        self::assertStringStartsWith(
            'phlix-console: error log rotated on boot, newest bytes kept',
            $content,
            'the rotation discloses itself at the head of the kept tail'
        );
        self::assertStringContainsString('NEWEST-MARKER', $content, 'the newest bytes survive the cut');
        self::assertStringNotContainsString('oldest-fragment-0000', $content, 'the oldest bytes are the ones dropped');
        self::assertSame(0o600, fileperms($file) & 0o777, 'rotation never re-opens the mode');
        self::assertSame($file, ini_get('error_log'));
    }

    public function testOversizedLogIsCappedAtTheDisclosedDefaultWhenTheKnobIsUnset(): void
    {
        $home = $this->fakeVault();

        // 'poisoned diagnostic line\n' is 25 bytes; +64 lines overshoots the cap.
        $poison = str_repeat("poisoned diagnostic line\n", (int) ceil(self::DEFAULT_CAP / 25) + 64);
        $file = $this->poisonLog($home, $poison);
        self::assertGreaterThan(self::DEFAULT_CAP, (int) filesize($file));

        $this->invokeBootRedirect();

        clearstatcache(true, $file);
        self::assertLessThanOrEqual(
            self::DEFAULT_CAP,
            (int) filesize($file),
            'the default bound holds with the knob unset',
        );
    }

    /** @return array<non-empty-string, array{string}> */
    public static function junkCapProvider(): array
    {
        return [
            'empty' => [''],
            'not a number' => ['abc'],
            'zero' => ['0'],
            'negative' => ['-5'],
            'fractional' => ['1.5'],
        ];
    }

    /** A junk cap value is not a licence for an unbounded log: the default still binds. */
    #[\PHPUnit\Framework\Attributes\DataProvider('junkCapProvider')]
    public function testJunkKnobFallsBackToTheDefaultCap(string $junk): void
    {
        $home = $this->fakeVault();
        $this->setEnv('PHLIX_ERROR_LOG_MAX_BYTES', $junk);

        $poison = str_repeat("poisoned diagnostic line\n", (int) ceil(self::DEFAULT_CAP / 25) + 64);
        $file = $this->poisonLog($home, $poison);

        $this->invokeBootRedirect();

        clearstatcache(true, $file);
        self::assertLessThanOrEqual(
            self::DEFAULT_CAP,
            (int) filesize($file),
            'knob value ' . var_export($junk, true) . ' must fall back, never disable the bound',
        );
    }

    public function testCapSmallerThanTheBannerStillHolds(): void
    {
        $home = $this->fakeVault();
        $this->setEnv('PHLIX_ERROR_LOG_MAX_BYTES', '64');

        $file = $this->poisonLog($home, str_repeat("y\n", 2048));

        $this->invokeBootRedirect();

        clearstatcache(true, $file);
        self::assertLessThanOrEqual(64, (int) filesize($file), 'the bound holds below the banner length too');
        self::assertSame(0o600, fileperms($file) & 0o777);
    }

    public function testRotationIsSilentWhenTheLogIsUnderTheCap(): void
    {
        $home = $this->fakeVault();
        $this->setEnv('PHLIX_ERROR_LOG_MAX_BYTES', '4096');
        $file = $this->poisonLog($home, "small log\n");

        $this->invokeBootRedirect();

        self::assertSame("small log\n", (string) file_get_contents($file));
        self::assertSame('', (string) file_get_contents($this->captureFile));
    }

    private function invokeBootRedirect(): void
    {
        $sink = new \ReflectionMethod(App::class, 'redirectErrorLogOffTty');
        $sink->invoke(null);
    }

    /**
     * A resolvable private vault under a scratch XDG_CONFIG_HOME, so Config::dir()
     * returns a path we own (same venue as SilentHealTraceTest::fakeVault()).
     */
    private function fakeVault(): string
    {
        $home = $this->dir . '/xdg';
        mkdir($home . '/phlix', 0o700, true);
        $this->envPrevious['XDG_CONFIG_HOME'] = ($previous = getenv('XDG_CONFIG_HOME')) === false ? null : $previous;
        putenv('XDG_CONFIG_HOME=' . $home);

        return $home;
    }

    /**
     * Lay a pre-existing log at the boot path (directory included, as an older
     * release would have left it) with the given content and file mode.
     */
    private function poisonLog(string $home, string $content, int $mode = 0o600): string
    {
        $logs = $home . '/phlix/logs';
        if (!is_dir($logs)) {
            mkdir($logs, 0o700, true);
        }
        $file = $logs . '/phlix-error.log';
        self::assertIsInt(file_put_contents($file, $content));
        self::assertTrue(chmod($file, $mode));

        return $file;
    }

    private function setEnv(string $name, string $value): void
    {
        $this->envPrevious[$name] = ($previous = getenv($name)) === false ? null : $previous;
        putenv($name . '=' . $value);
    }

    private function removeTree(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $root . '/' . $entry;
            @chmod($path, 0o700);
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($root);
    }
}
