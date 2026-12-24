<?php

/**
 * The @-heal arms of the two custody helpers stay silent-success but must no
 * longer be mute [review console__shell #022]: a boot that lost its log
 * redirect, or a cache dir that never got tightened to 0700, has to leave a
 * trace in the sanctioned error_log sink instead of a mystery. Guards kept —
 * nothing here may turn a missed heal into a throw.
 *
 * Venue notes (same doctrine as ConfigDirTrustTest's foreign-owner leg): the
 * mkdir failures are fabricated deterministically by parking a FILE at the
 * directory path — mkdir() returns false with EEXIST and is_dir() stays false,
 * with no dependence on the harness user, the mount or the mask. A genuine
 * chmod() failure needs a directory the process does not own (EPERM) or a
 * read-only mount, neither of which a non-root harness can fabricate, so the
 * two heal arms are pinned by code shape below.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\App;
use Phlix\Console\Config\Config;
use PHPUnit\Framework\TestCase;

final class SilentHealTraceTest extends TestCase
{
    private string $dir = '';

    /** @var array<string,string|null> */
    private array $envPrevious = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-heal-trace-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->restoreEnv();
        foreach ([$this->dir . '/xdg', $this->dir] as $root) {
            $this->removeTree($root);
        }
        parent::tearDown();
    }

    public function testPreparePosterCacheDirReportsAMkdirItCouldNotHonour(): void
    {
        $home = $this->fakeVault();
        $occupied = $home . '/phlix/posters';
        self::assertIsInt(file_put_contents($occupied, 'not a directory'));

        $written = $this->captureErrorLog(static fn (): string => Config::preparePosterCacheDir());

        self::assertStringContainsString('phlix-console: could not create the poster cache directory: ', $written);
        self::assertStringContainsString($occupied, $written, 'the trace must name the path that was refused');
        self::assertFileExists(
            $occupied,
            'a refused cache dir is still DiskCache\'s failure to report — nothing removed'
        );
    }

    public function testRedirectErrorLogOffTtyReportsAMkdirItCouldNotHonour(): void
    {
        $home = $this->fakeVault();
        $occupied = $home . '/phlix/logs';
        self::assertIsInt(file_put_contents($occupied, 'not a directory'));

        $sinkBefore = ini_get('error_log');
        $written = $this->captureErrorLog(function (): void {
            $sink = new \ReflectionMethod(App::class, 'redirectErrorLogOffTty');
            $sink->invoke(null);
        });

        self::assertStringContainsString('phlix-console: could not create the log directory: ', $written);
        self::assertStringContainsString($occupied, $written);
        self::assertSame(
            $sinkBefore,
            ini_get('error_log'),
            'the failed heal must still be silent in control flow — it never blocks boot [console__shell #011]'
        );
        self::assertFileExists($occupied);
    }

    /**
     * Code-shape pins for the two legs a non-root harness cannot convict:
     * each heal arm must report a false chmod() through the sink, and must
     * keep doing it as a report, not a throw.
     */
    public function testBothHealArmsReportAChmodFailureWithoutThrowing(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Config/Config.php');
        $app = (string) file_get_contents(dirname(__DIR__, 2) . '/src/App.php');

        $cases = [
            'function preparePosterCacheDir' => [$config, 'the poster cache directory'],
            'function redirectErrorLogOffTty' => [$app, 'the log directory'],
        ];
        foreach ($cases as $label => [$source, $noun]) {
            $bodyAt = $this->bodyStart($source, $label);

            $chmodAt = strpos($source, 'if (!@chmod($dir, 0o700)) {', $bodyAt);
            self::assertNotFalse($chmodAt, "{$label} must keep guarding the chmod, and report when it fails [#022]");

            $reportAt = strpos($source, "could not tighten {$noun}", $chmodAt);
            self::assertNotFalse($reportAt, "{$label}'s chmod arm must error_log its failure [#022]");
            self::assertLessThan($chmodAt + 400, $reportAt, "{$label}'s trace must sit inside the chmod arm");
            self::assertStringContainsString('error_log(', substr($source, $chmodAt, $reportAt - $chmodAt + 60));
        }
    }

    /** @return non-negative-int */
    private function bodyStart(string $source, string $label): int
    {
        $at = strpos($source, $label);
        self::assertIsInt($at, "{$label} vanished from the source this pin reads");

        return $at;
    }

    /**
     * A resolvable private vault under a scratch XDG_CONFIG_HOME, so Config::dir()
     * returns a path we own and can occupy.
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
     * Run $body with error_log pointed at a scratch file; return what landed.
     * Same capture idiom as SyncPlayPlaybackCommandDefaultArmTest.
     */
    private function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-heal-log-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $body();
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        return $written;
    }

    private function restoreEnv(): void
    {
        foreach ($this->envPrevious as $name => $value) {
            $value === null ? putenv($name) : putenv($name . '=' . $value);
        }
        $this->envPrevious = [];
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
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($root);
    }
}
