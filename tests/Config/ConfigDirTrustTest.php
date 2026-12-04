<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use PHPUnit\Framework\TestCase;

/**
 * Trust-door laws for the credential vault root [review console__shell
 * #011, #022, #023]:
 *
 *  - no shared-temp fallback: absence of XDG_CONFIG_HOME/HOME/USERPROFILE is
 *    a loud refusal, never a /tmp vault;
 *  - an existing vault directory must be current-user-owned and writable by
 *    nobody else, or the door FAILS CLOSED — unlike the poster cache, the
 *    config dir is never healed silently;
 *  - the conviction lives at vault resolution — dir()/path()/
 *    TokenStore::default() — and every production write door resolves its
 *    path that way, so a faked-anchor bypass does not exist; an explicit
 *    caller-supplied path is operator custody and keeps the write doors'
 *    long-standing failure semantics;
 *  - paths join on DIRECTORY_SEPARATOR with either separator family trimmed,
 *    so a trailing-separator USERPROFILE cannot mint doubled/mixed paths.
 *
 * Venue notes: the world-writable convictions create their directories via
 * mkdir mode-mask under umask(0o000) — the mask is real on every venue this
 * family has measured (a chmod-intercepting sandbox can only make modes
 * stricter, never looser, than the request). The Windows ACL skip leg and the
 * foreign-owner leg cannot be fabricated by a non-root harness; both are
 * pinned by code shape and honest docblocks instead.
 */
final class ConfigDirTrustTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-dirtrust-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $f) {
                if (is_dir($f)) {
                    @chmod($f, 0o700);
                    @rmdir($f);
                } else {
                    @unlink($f);
                }
            }
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function testRefusesSharedTempFallbackWhenNoAnchorResolves(): void
    {
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => null, 'HOME' => null, 'USERPROFILE' => null]);
        try {
            $refused = false;
            try {
                Config::dir();
            } catch (\RuntimeException $e) {
                $refused = true;
                self::assertStringContainsString('XDG_CONFIG_HOME', $e->getMessage());
                self::assertStringContainsString('USERPROFILE', $e->getMessage());
                self::assertStringNotContainsString(
                    rtrim(sys_get_temp_dir(), '/'),
                    $e->getMessage(),
                    'the refusal must not disclose a temp path',
                );
            }
            self::assertTrue(
                $refused,
                'no config anchor is a refusal, never a temp-dir vault [#011]',
            );
        } finally {
            $this->restoreEnv($restored);
        }
    }

    public function testExistingPrivateDirIsHonouredAndUntouched(): void
    {
        $vault = $this->makeVault(0o700);
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => $this->dir]);
        try {
            $before = fileperms($vault) & 0o777;

            self::assertSame($vault, Config::dir());
            self::assertSame($vault, Config::dir(), 'resolution is idempotent on a trusted dir');
            self::assertSame($before, fileperms($vault) & 0o777, 'a trusted dir is neither re-created nor chmod-ed');
        } finally {
            $this->restoreEnv($restored);
            @rmdir($vault);
        }
    }

    public function testWorldWritableVaultDirFailsClosedNeverSilentlyTrusted(): void
    {
        $vault = $this->makeVault(0o777);
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => $this->dir]);
        try {
            $refused = false;
            try {
                Config::dir();
            } catch (\RuntimeException $e) {
                $refused = true;
                self::assertStringContainsString('group/world-writable', $e->getMessage());
                self::assertStringContainsString(
                    "chmod 700 {$vault}",
                    $e->getMessage(),
                    'the refusal carries its remedy',
                );
            }
            self::assertTrue(
                $refused,
                'a group/world-writable vault root must abort, never be used [#011]',
            );
            self::assertSame(0o777, fileperms($vault) & 0o777, 'abort must not rewrite the anomaly out of sight');
        } finally {
            $this->restoreEnv($restored);
            @chmod($vault, 0o700);
            @rmdir($vault);
        }
    }

    public function testGroupWritableVaultDirFailsClosed(): void
    {
        $vault = $this->makeVault(0o720);
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => $this->dir]);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/group\/world-writable/');

            Config::dir();
        } finally {
            $this->restoreEnv($restored);
            @rmdir($vault);
        }
    }

    public function testVaultPathOccupiedByFileKeepsTheWriteDoorSemantics(): void
    {
        mkdir($this->dir, 0o700, true);
        $occupied = $this->dir . '/phlix';
        file_put_contents($occupied, 'i am a file');
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => $this->dir]);
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://x')],
            activeServerId: 's1',
        );
        try {
            // Resolution deliberately passes an occupied path through; the
            // write door convicts with the long-standing mkdir message so
            // failure-injection semantics stay intact [#011].
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/Cannot create config directory/');

            $config->save();
        } finally {
            $this->restoreEnv($restored);
            @unlink($occupied);
        }
    }

    public function testResolutionNeverCreatesTheDirectory(): void
    {
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => $this->dir]);
        try {
            $vault = Config::dir();
            self::assertSame($this->dir . '/phlix', $vault);
            self::assertFalse(file_exists($vault), 'dir() is a resolver; creation belongs to the write doors');
        } finally {
            $this->restoreEnv($restored);
        }
    }

    /**
     * [review console__shell #023] on the Linux venue the honest cross-platform
     * law is: trailing separators of EITHER family are trimmed from the root
     * and every boundary is exactly one DIRECTORY_SEPARATOR.
     */
    public function testUserProfileSeparatorNormalisation(): void
    {
        foreach (['', '/', '\\', '/\\', '\\/'] as $trailing) {
            $profile = $this->dir . '/profile-' . bin2hex(random_bytes(3)) . $trailing;
            $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => null, 'HOME' => null, 'USERPROFILE' => $profile]);
            try {
                $expected = rtrim($profile, '/\\')
                    . DIRECTORY_SEPARATOR . '.config'
                    . DIRECTORY_SEPARATOR . 'phlix';

                self::assertSame($expected, Config::dir(), "trailing '{$trailing}' must join to exactly one separator");
                self::assertSame($expected . DIRECTORY_SEPARATOR . 'config.json', Config::path());
                self::assertSame($expected . DIRECTORY_SEPARATOR . 'token.json', TokenStore::default()->path());
                self::assertStringNotContainsString('//', Config::dir());
                self::assertStringNotContainsString('\\', Config::dir());
            } finally {
                $this->restoreEnv($restored);
            }
        }
    }

    public function testDefaultPathSaveDoorConvictsWorldWritableVault(): void
    {
        $vault = $this->makeVault(0o777);
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => $this->dir]);
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://x')],
            activeServerId: 's1',
        );

        try {
            // Default-path save: the door resolves through dir(), so the
            // faked anchor cannot bypass the gate [review console__shell #011].
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/group\/world-writable/');

            $config->save();
        } finally {
            $this->restoreEnv($restored);
            @chmod($vault, 0o700);
            @rmdir($vault);
        }
    }

    public function testDefaultTokenStoreDoorConvictsWorldWritableVault(): void
    {
        $vault = $this->makeVault(0o777);
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => $this->dir]);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/group\/world-writable/');

            TokenStore::default();
        } finally {
            $this->restoreEnv($restored);
            @chmod($vault, 0o700);
            @rmdir($vault);
        }
    }

    /**
     * [review console__shell r1 MINOR-1]: the boot log sinks are NOT
     * credential doors. A world-writable vault must degrade them to the
     * silence their docblocks promise (stderr stays PHP's fallback) while
     * the real doors — TokenStore::default() here — keep refusing.
     */
    public function testWorldWritableVaultKeepsTheBootSinkSilentAndDoorsRefusing(): void
    {
        $vault = $this->makeVault(0o777);
        $restored = $this->fakeEnv(['XDG_CONFIG_HOME' => $this->dir]);
        $sinkBefore = ini_get('error_log');

        try {
            // App::redirectErrorLogOffTty is the callable twin of the
            // bin/phlix boot sink (whose belt the next test pins by source
            // shape — bin/phlix runs main on include, no in-process call).
            $sink = new \ReflectionMethod(App::class, 'redirectErrorLogOffTty');
            $sink->setAccessible(true);
            $sink->invoke(null);

            $this->assertSame(
                $sinkBefore,
                ini_get('error_log'),
                'a refused vault must leave the sink untouched — never block boot [screens-007 + #011]'
            );

            try {
                TokenStore::default();
                $this->fail('the vault trust gate must still refuse a world-writable root');
            } catch (\RuntimeException $refusal) {
                $this->assertMatchesRegularExpression('/group\/world-writable/', $refusal->getMessage());
            }
        } finally {
            $this->restoreEnv($restored);
            @chmod($vault, 0o700);
            @rmdir($vault);
        }
    }

    /** Structural twin pin: the bin/phlix boot sink carries the same belt. */
    public function testTheBinBootSinkCarriesTheSameBelt(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/phlix');

        $bodyAt = strpos($source, 'function phlixBootErrorLogSink(): void');
        $this->assertIsInt($bodyAt, 'the boot sink definition must exist [screens-007]');

        $tryAt = strpos($source, 'try {', $bodyAt);
        $resolveAt = strpos($source, "Config::dir() . '/logs'", $bodyAt);
        $catchAt = strpos($source, 'catch (\\Throwable) {', $bodyAt);

        $this->assertNotFalse($tryAt, 'the sink must belt Config::dir() resolution [#011]');
        $this->assertNotFalse($resolveAt, 'the sink still roots at Config::dir() [screens-007]');
        $this->assertNotFalse($catchAt, 'a refusing vault must degrade to silence, not an uncaught throw [#011]');
        $this->assertLessThan($resolveAt, $tryAt, 'the belt must WRAP the resolution');
        $this->assertLessThan($catchAt, $resolveAt, 'the resolution must sit inside the try');
    }

    /** mkdir a sub-dir of the scratch root at an exact mode (mask-real). */
    private function makeVault(int $mode): string
    {
        $previous = umask(0o000);
        @mkdir($this->dir, 0o700, true);
        $vault = $this->dir . '/phlix';
        @mkdir($vault, $mode, false);
        umask($previous);

        return $vault;
    }

    /**
     * @param array<string,string|null> $vars null value unsets the variable
     *
     * @return array<string,string|null> previous values (null = was unset)
     */
    private function fakeEnv(array $vars): array
    {
        $previous = [];
        foreach ($vars as $name => $value) {
            $before = getenv($name);
            $previous[$name] = $before === false ? null : $before;
            $value === null ? putenv($name) : putenv($name . '=' . $value);
        }

        return $previous;
    }

    /** @param array<string,string|null> $previous */
    private function restoreEnv(array $previous): void
    {
        foreach ($previous as $name => $value) {
            $value === null ? putenv($name) : putenv($name . '=' . $value);
        }
    }
}
