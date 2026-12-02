<?php

/**
 * Guard against the M-CONSOLE-24/28 class (review console minors W-min20):
 * scripts/build-phar.sh — the documented one-command PHAR build — used to run
 * `composer require --dev humbug/box` inside its box-missing branch. That
 * MUTATES the tracked composer.json and composer.lock as a side effect of
 * building, dirtying the working tree of every developer (and any CI leg)
 * that ran the script on a checkout without box on PATH.
 *
 * The shipped shape resolves box by capability instead: PATH, then the
 * declared humbug/box dev dependency via a non-mutating `composer install`,
 * then a pinned-latest box.phar download to /tmp. The script may never again
 * carry a `composer require` invocation in executable code (comment prose
 * naming the retired command is fine — this walk strips comments).
 *
 * Doctrine, per DiagnosticsCurlGuardTest: the census is DERIVED from the
 * script text, never restated from prose; and the premises the ladder relies
 * on are pinned against their sources of truth (composer.json require-dev
 * must actually declare humbug/box, or the `composer install` arm is a lie).
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BuildPharScriptGuardTest extends TestCase
{
    /** Source of truth: the PHAR build script. */
    private const SCRIPT_SOURCE = 'scripts/build-phar.sh';

    public function testTheScriptCarriesNoComposerRequireInvocation(): void
    {
        $code = self::executableCode();

        self::assertStringNotContainsString(
            'composer require',
            $code,
            self::SCRIPT_SOURCE . ': executable code invokes `composer require`, which mutates '
            . 'the tracked composer.json/composer.lock during a build (the M-CONSOLE-24/28 '
            . 'defect). Resolve box from PATH, from `composer install` (declared dev '
            . 'dependency), or from the box.phar download fallback.'
        );
    }

    public function testTheBoxLadderIsInstallThenDownload(): void
    {
        $code = self::executableCode();

        // Every arm the box resolution relies on must be present: the declared
        // dev dependency gets installed non-mutatingly, its vendor bin is
        // re-checked, and the last-resort download lands OUTSIDE the repo.
        self::assertStringContainsString(
            'composer install',
            $code,
            self::SCRIPT_SOURCE . ': the non-mutating dev-dependency install arm disappeared.'
        );
        self::assertStringContainsString(
            'vendor/bin/box',
            $code,
            self::SCRIPT_SOURCE . ': the vendor/bin/box resolution arm disappeared.'
        );
        self::assertStringContainsString(
            'https://github.com/box-project/box/releases/latest/download/box.phar',
            $code,
            self::SCRIPT_SOURCE . ': the box.phar download fallback disappeared.'
        );
        self::assertStringContainsString(
            'BOX_BIN="/tmp/box.phar"',
            $code,
            self::SCRIPT_SOURCE . ': the fallback must download to /tmp, never into the repository.'
        );
    }

    public function testBoxIsADeclaredDevDependency(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(self::repoPath('composer.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertIsArray($manifest);
        self::assertArrayHasKey(
            'humbug/box',
            $manifest['require-dev'] ?? [],
            'composer.json must keep declaring humbug/box as a dev dependency: build-phar.sh '
            . 'resolves box through `composer install`, which only provides declared packages.'
        );
    }

    /**
     * Pin of the box.json vendor-finder shape [review phlix-console-once-056,
     * step S-console-once-45]: the vendor tier ships *.php only — a deliberate
     * purity trade-off documented in the scripts/build-phar.sh header. The
     * finding's measured state (1957 phar entries, zero vendor data files
     * loaded at runtime) is only preserved while the shape stays pinned AND the
     * header note stays present; either side drifting alone reddens this test,
     * so widening the finder must be a conscious act that re-measures the
     * entry census and updates the documentation in the same commit.
     */
    public function testTheVendorFinderIsPhpOnlyAndTheConstraintIsDocumented(): void
    {
        $box = json_decode(
            (string) file_get_contents(self::repoPath('box.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($box);

        $vendor = array_values(array_filter(
            $box['finder'] ?? [],
            static fn (array $finder): bool => in_array('vendor', (array) ($finder['in'] ?? []), true)
        ));
        self::assertCount(
            1,
            $vendor,
            'box.json is expected to carry exactly one vendor finder: a split tier '
            . 'would let a non-PHP arm bypass the shape pin below.'
        );

        $patterns = array_values((array) ($vendor[0]['name'] ?? []));
        sort($patterns);
        self::assertSame(
            ['*.php'],
            $patterns,
            'The box.json vendor finder ships *.php only (phlix-console-once-056). '
            . 'If a dependency needs data files inside the PHAR, widen the finder '
            . 'on purpose, rebuild, re-measure the 1957-entry census, rotate this '
            . 'pin, and update the scripts/build-phar.sh header note in the same commit.'
        );

        // The pin guards the documented-constraint branch of the finding: the
        // php-only shape is safe for consumers only while the build script
        // header says so. Check the raw script (the note lives in comments,
        // which executableCode() strips by design).
        $script = (string) file_get_contents(self::repoPath(self::SCRIPT_SOURCE));
        self::assertStringContainsString(
            'ships *.php only',
            $script,
            'The php-only vendor finder is only safe while the constraint is '
            . 'documented: the scripts/build-phar.sh header note disappeared.'
        );
    }

    /**
     * Pin of the box.json baked-check shape [review phlix-console-once-052,
     * step S-console-once-42]: box's requirements checker is derived from
     * composer.json require + the lock's ext needs (pcntl from the root
     * require, ffi transitively via sugarcraft/sugar-pty) and its stub
     * HARD-EXITS on a missing extension before src/App.php's
     * function_exists() guards can degrade — which made the documented
     * "`ext-pcntl` is composer-enforced (soft only in PHAR)" promise a lie.
     * humbug/box 4.7.1 has no per-extension exclusion (measured: no
     * `requirements` config key), so the honest lever is disabling the baked
     * check wholesale. Removing the key (box defaults the checker ON) or
     * flipping it back to true reddens this pin and forces a conscious
     * re-adjudication against the extension promise.
     */
    public function testBoxDoesNotBakeAPlatformCheckThatContradictsTheSoftPharPromise(): void
    {
        $box = json_decode(
            (string) file_get_contents(self::repoPath('box.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($box);

        self::assertArrayHasKey(
            'check-requirements',
            $box,
            'box.json must carry check-requirements EXPLICITLY: box defaults the baked requirements '
            . 'checker ON, and a baked .box/.requirements.php derived from composer includes ext-pcntl '
            . '(root require) and ext-ffi (lock, via sugarcraft/sugar-pty); the boot stub then '
            . 'hard-exits before the function_exists() guards in src/ can degrade them, making the '
            . 'documented "`ext-pcntl` is composer-enforced (soft only in PHAR)" promise false '
            . '[review phlix-console-once-052, step S-console-once-42].'
        );
        self::assertFalse(
            $box['check-requirements'],
            'box.json check-requirements was flipped back to true: humbug/box 4.7.1 offers no '
            . 'per-extension exclusion (measured — no `requirements` config key; the checker is '
            . 'baked whole or not at all), so keeping the soft-in-PHAR promise true requires the '
            . 'baked check disabled. If a future box can exclude single extensions, set the '
            . 'exclusion, rebuild, and rotate this pin plus the RuntimeRequirementsDocsTest pair '
            . 'in the same change [S-console-once-42].'
        );
    }

    public function testTheScriptWalkIsNotVacuous(): void
    {
        $code = self::executableCode();

        // Green-by-vacuity guard: the comment-stripping walk must still see
        // real script body (the ladder calls composer and curl).
        self::assertStringContainsString(
            'curl -fsSL',
            $code,
            self::SCRIPT_SOURCE . ': the executable-code walk lost the script body — '
            . 'the guard would pass vacuously.'
        );
    }

    /**
     * The script with full-line comments removed: `#` introducers (leading
     * whitespace allowed) and the shebang. Trailing `#` prose inside command
     * arguments is retained — no shipped line relies on it, and the stricter
     * the scan, the fewer false kills.
     *
     * @return non-empty-string
     */
    private static function executableCode(): string
    {
        $script = file_get_contents(self::repoPath(self::SCRIPT_SOURCE));
        if (!is_string($script)) {
            throw new RuntimeException('Unreadable ' . self::SCRIPT_SOURCE . ' — run from the repository root.');
        }

        $kept = [];
        foreach (explode("\n", $script) as $line) {
            if (preg_match('/^\s*(#|$)/', $line) === 1) {
                continue;
            }
            $kept[] = $line;
        }

        $code = implode("\n", $kept);
        if (trim($code) === '') {
            throw new RuntimeException(self::SCRIPT_SOURCE . ' parsed to empty executable code.');
        }

        return $code;
    }

    /**
     * Resolve a repository-root-relative path independent of the CWD PHPUnit
     * was launched from.
     */
    private static function repoPath(string $relative): string
    {
        $root = dirname(__DIR__);
        $path = $root . '/' . $relative;
        if (!is_file($path)) {
            throw new RuntimeException("Expected {$relative} to exist at {$path}.");
        }

        return $path;
    }
}
