<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Config\Config;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * [review console-screens-063 / S-screens-061] the platform-branch seed.
 *
 * The finding's third bullet: "TERM/platform branch assertions seeded where
 * divergence is real." Two halves, and the seat's own wording is the constraint
 * — SEED, where divergence is REAL, not invent a branch to test.
 *
 * Measured at this landing: `src/Screen/` carries ZERO platform branches. No
 * screen reads `PHP_OS`, `PHP_OS_FAMILY`, `DIRECTORY_SEPARATOR` or `TERM`; the
 * 106 files in that tree are pure terminal-model code, which is why the estate's
 * real platform divergence sits one layer below them in `Config` (the credential
 * vault's POSIX mode law) and in `Ui/Theme` (the terminal-capability ladder).
 *
 * So this file does two things:
 *
 *  1. {@see testNoScreenFileReadsThePlatform} — a census that KEEPS that
 *     measurement true. A screen that gains a platform branch gains a second
 *     render path that no Linux CI run ever executes: the branch's other side
 *     ships untested, which is precisely the class console-screens-063 was filed
 *     for. The red message tells whoever adds one to seed its mirror assertion in
 *     the same change, so the census is a door, not a wall.
 *  2. {@see testTheWindowsArmOfTheVaultTrustGateIsPinnedByShape} — the ONE
 *     divergence in the client that no executable test could reach before this
 *     file. `ConfigDirTrustTest` says so in its own docblock: "The Windows ACL
 *     skip leg and the foreign-owner leg cannot be fabricated by a non-root
 *     harness; both are pinned by code shape and honest docblocks instead." That
 *     promise was prose. Here it is a test: the skip arm must sit BEFORE the
 *     ownership and mode inspections, so a refactor that reorders them (or drops
 *     the arm and starts convicting Windows paths whose ACLs PHP cannot read)
 *     reddens on every venue, Linux included.
 *
 * The `Ui/Theme` TERM ladder is deliberately NOT re-seeded here:
 * `ThemeColorSuppressionTest` already asserts both sides of the real
 * divergence — `dumb`/`unknown` refuse to address a screen while an unset or
 * empty `TERM` boots colorless, and `PHX_TERMINAL` overrides the verdict in both
 * directions. A second copy of an assertion that exists is noise, and the seat
 * says seed where divergence is real, not everywhere.
 */
final class ScreenPlatformBranchSeedTest extends TestCase
{
    /**
     * The platform reads a screen must not make, as label => pattern. Each is a
     * real branch in this client today — in `Config`, in `DownloadService`, in
     * `Ui/Theme` — so a screen reaching for one is not hypothetical.
     *
     * The bare `PHP_OS` pattern carries a `(?!_)` guard because `PHP_OS_FAMILY`
     * CONTAINS it: without the guard one branch convicts twice, and the
     * planted-control below could not tell a working scanner from a sloppy one.
     */
    private const PLATFORM_READS = [
        'PHP_OS_FAMILY' => '/PHP_OS_FAMILY/',
        'PHP_OS' => '/PHP_OS(?!_)/',
        'DIRECTORY_SEPARATOR' => '/DIRECTORY_SEPARATOR/',
        "getenv('TERM')" => "/getenv\(\s*'TERM'\s*\)/",
        'getenv("TERM")' => '/getenv\(\s*"TERM"\s*\)/',
        'a $term branch' => '/str_starts_with\(\s*\$term/',
    ];

    /** Where screens live. */
    private const SCREEN_SOURCE = 'src/Screen';

    /**
     * Measured census of files under src/Screen at this landing: 106. The floor
     * keeps a walk that stops resolving from passing the scan below on nothing —
     * the non-vacuity idiom every estate census uses.
     */
    private const MIN_SCREEN_FILES = 90;

    public function testNoScreenFileReadsThePlatform(): void
    {
        $files = self::screenFiles();

        self::assertGreaterThanOrEqual(
            self::MIN_SCREEN_FILES,
            count($files),
            'the screen census collapsed — the platform scan below would pass on an empty list',
        );

        $violations = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            foreach (self::PLATFORM_READS as $label => $pattern) {
                if (preg_match($pattern, $source) === 1) {
                    $violations[] = basename($file) . ' reads ' . $label;
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            'a screen that branches on the platform has a render path no Linux CI run executes, '
            . 'and the other side of that branch ships untested [review console-screens-063]. '
            . 'If the divergence is real, seed its mirror assertion in the same change and add '
            . 'the site to this file\'s register: ' . implode('; ', $violations),
        );
    }

    /**
     * Non-vacuity control for the scanner above: the same string rule, run over a
     * snippet that mimics a screen branching on the OS family, must convict. A
     * scan narrowed until it finds nothing would keep the census green while real
     * branches multiplied.
     */
    public function testTheScannerConvictsAPlantedPlatformBranch(): void
    {
        $planted = <<<'PHP'
            <?php
            final class PlantedBranchingScreen
            {
                public function sep(): string
                {
                    return PHP_OS_FAMILY === 'Windows' ? '\\' : DIRECTORY_SEPARATOR;
                }
            }
            PHP;

        $found = [];
        foreach (self::PLATFORM_READS as $label => $pattern) {
            if (preg_match($pattern, $planted) === 1) {
                $found[] = $label;
            }
        }

        self::assertSame(
            ['PHP_OS_FAMILY', 'DIRECTORY_SEPARATOR'],
            $found,
            'the planted branch must convict on both reads it makes, and the bare PHP_OS pattern '
            . 'must not double-convict on the PHP_OS_FAMILY that contains it',
        );
    }

    /**
     * The other half of that guard: a screen reading bare `PHP_OS` (no `_FAMILY`)
     * must still convict, so the `(?!_)` exclusion cannot become a blind spot.
     */
    public function testTheScannerConvictsABarePhpOsRead(): void
    {
        $planted = <<<'PHP'
            <?php
            final class PlantedOsScreen
            {
                public function os(): string
                {
                    return PHP_OS;
                }
            }
            PHP;

        self::assertSame(1, preg_match(self::PLATFORM_READS['PHP_OS'], $planted));
        self::assertSame(0, preg_match(self::PLATFORM_READS['PHP_OS_FAMILY'], $planted));
    }

    /**
     * The skip arm, pinned by shape. `assertPrivateDir()` guards the credential
     * vault: on POSIX it refuses a directory owned by someone else or writable by
     * group/world; on Windows that law is fiction (PHP's chmod() only maps the
     * read-only attribute and fileowner() has no getmyuid() analogue to compare
     * against), so custody rests on the NTFS per-user ACL and the gate must step
     * aside rather than invent a verdict it cannot reach.
     *
     * Order is the whole contract: the early return has to sit BEFORE the
     * inspections. Reorder them and a Windows path starts throwing on a
     * fileperms() reading that means nothing there — a false refusal that locks a
     * user out of their own vault.
     */
    public function testTheWindowsArmOfTheVaultTrustGateIsPinnedByShape(): void
    {
        $source   = self::readRepoFile('src/Config/Config.php');
        $gateAt   = strpos($source, 'public static function assertPrivateDir(string $dir): void');
        self::assertIsInt($gateAt, 'assertPrivateDir() must keep the signature the doors call');

        $body = substr($source, $gateAt);
        $end  = strpos($body, "\n    }");
        self::assertNotFalse($end, 'the gate body must end at its closing brace');
        $body = substr($body, 0, $end);

        $skipAt   = strpos($body, "PHP_OS_FAMILY === 'Windows'");
        $ownerAt  = strpos($body, 'fileowner(');
        $permsAt  = strpos($body, 'fileperms(');

        self::assertIsInt(
            $skipAt,
            'the Windows skip arm vanished — the gate now judges a platform whose mode law '
            . 'PHP cannot read',
        );
        self::assertNotFalse($ownerAt, 'the ownership inspection must stay');
        self::assertNotFalse($permsAt, 'the mode inspection must stay');
        self::assertLessThan($ownerAt, $skipAt, 'the skip arm must precede the ownership inspection');
        self::assertLessThan($permsAt, $skipAt, 'the skip arm must precede the mode inspection');

        // And the arm must RETURN rather than merely test: a condition with no
        // early exit is the shape that reads as a guard and does nothing.
        self::assertMatchesRegularExpression(
            '/PHP_OS_FAMILY === \'Windows\'\s*\)\s*\{\s*return;/',
            $body,
            'the Windows arm must return, not just branch',
        );
    }

    /**
     * The other side of the same divergence, executed: on this (POSIX) venue the
     * gate is LIVE, not dead prose. A world-writable vault must still throw, so
     * the pin above cannot be satisfied by a gate that skips everywhere.
     */
    public function testThePosixArmActuallyConvictsOnThisVenue(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('the POSIX arm is the one under test; this venue is Windows');
        }

        $root  = sys_get_temp_dir() . '/phlix-platseed-' . bin2hex(random_bytes(6));
        $vault = $root . '/phlix';

        $previous = umask(0o000);
        @mkdir($vault, 0o777, true);
        umask($previous);

        if (!is_dir($vault)) {
            self::markTestSkipped('could not mint a world-writable directory on this venue');
        }

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageMatches('/group\/world-writable/');

            Config::assertPrivateDir($vault);
        } finally {
            @chmod($vault, 0o700);
            @rmdir($vault);
            @rmdir($root);
        }
    }

    /**
     * @return list<string> absolute paths of every .php file under src/Screen
     */
    private static function screenFiles(): array
    {
        $root = dirname(__DIR__, 3) . '/' . self::SCREEN_SOURCE;
        if (!is_dir($root)) {
            throw new RuntimeException(self::SCREEN_SOURCE . '/ is gone — the census has nothing to walk');
        }

        $files = glob($root . '/*.php') ?: [];
        foreach (glob($root . '/*/*.php') ?: [] as $nested) {
            $files[] = $nested;
        }

        sort($files);

        return $files;
    }

    private static function readRepoFile(string $relative): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        if ($contents === false) {
            throw new RuntimeException($relative . ' moved or was deleted; update ' . __CLASS__ . '.');
        }

        return $contents;
    }
}
