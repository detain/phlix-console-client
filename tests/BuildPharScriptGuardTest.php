<?php

/**
 * Guard for scripts/build-phar.sh — the documented one-command PHAR build.
 *
 * Three defect classes live in the pins below:
 *
 * 1. M-CONSOLE-24/28 (review console minors W-min20): the box-missing branch
 *    used to run `composer require --dev humbug/box` INSIDE the build,
 *    mutating the tracked composer.json/composer.lock as a side effect of
 *    compiling. The shipped shape resolves box by capability instead (PATH,
 *    then a pinned download to /tmp) and may never again carry a
 *    `composer require` invocation in executable code (comment prose naming
 *    the retired command is fine — this walk strips comments). The former
 *    middle arm — `composer install` of a declared humbug/box dev dependency
 *    — was retired in the 2026-12-08 CI sweep: box 4.7.x unconditionally
 *    replaces symfony/polyfill-php80, the same virtual the root polyfill
 *    dedupe claim in composer.json replaces, and two replacers of one virtual
 *    cannot coexist in a locked graph, so the dependency made every
 *    dev-inclusive composer install fail. The pins below forbid that arm's
 *    return and keep box OUT of the composer graph entirely.
 *
 * 2. phlix-console-once-051 [S-console-once-41]: the download arm used to
 *    fetch `releases/latest` — a MOVING artifact with no checksum. The
 *    shipped shape pins the release VERSION and the SHA256 of the binary and
 *    refuses to execute it on a digest mismatch; with the composer arm
 *    retired, the pinned download is the script's only self-service box
 *    source, so the version pin below holds it to the reviewed 4.7 lineage
 *    the digest was derived from.
 *
 * 3. phlix-console-once-050 [S-console-once-41]: box ships every vendor
 *    *.php it can see, and the historical bare compile ran against the
 *    project vendor tree — dev-ful by the ladder's own hand — so local
 *    builds distributed phpunit/phpstan/squizlabs code inside the PHAR
 *    while CI's `composer install --no-dev` posture stayed pure. The shipped
 *    shape compiles in build/phar-staging (freshly installed --no-dev,
 *    mirroring CI) behind an enumerated require-dev detector gate; these
 *    pins hold the gate in place and BEFORE both box compiles.
 *
 * Doctrine, per DiagnosticsCurlGuardTest: the census is DERIVED from the
 * script text and the composer manifest, never restated from prose; the
 * premises the ladder relies on are pinned against their sources of truth
 * (composer.json must NOT declare humbug/box — its replace entry collides
 * with the root polyfill dedupe claim; the fallback must address the reviewed
 * box lineage, or the digest pin and reality fork).
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BuildPharScriptGuardTest extends TestCase
{
    /** Source of truth: the PHAR build script. */
    private const SCRIPT_SOURCE = 'scripts/build-phar.sh';

    /** The single box compile call-site form counted across the script. */
    private const BOX_COMPILE_CALL = '"$BOX_BIN" compile';

    public function testTheScriptCarriesNoComposerRequireInvocation(): void
    {
        $code = self::executableCode();

        self::assertStringNotContainsString(
            'composer require',
            $code,
            self::SCRIPT_SOURCE . ': executable code invokes `composer require`, which mutates '
            . 'the tracked composer.json/composer.lock during a build (the M-CONSOLE-24/28 '
            . 'defect). Resolve box from PATH or from the pinned box.phar download fallback.'
        );
    }

    public function testTheBoxLadderResolvesByCapabilityWithoutMovingEndpoints(): void
    {
        $code = self::executableCode();

        // Every arm the box resolution relies on must be present: PATH, then
        // the last-resort pinned download landing OUTSIDE the repo. The
        // composer/vendor arms are retired (box is no longer declared — see
        // the header and testBoxIsRetiredFromTheComposerGraph), and their
        // return is convicted below: a dev-inclusive `composer install` inside
        // this script would once again try to materialize the box package that
        // collides with the root polyfill replace.
        self::assertStringContainsString(
            'command -v box',
            $code,
            self::SCRIPT_SOURCE . ': the PATH arm of the box ladder disappeared.'
        );
        self::assertStringNotContainsString(
            'composer install --no-interaction',
            $code,
            self::SCRIPT_SOURCE . ': the with-dev `composer install` box arm came back — the locked '
            . 'graph cannot install box alongside the root symfony/polyfill-php80 replace.'
        );
        self::assertStringNotContainsString(
            'vendor/bin/box',
            $code,
            self::SCRIPT_SOURCE . ': the vendor/bin/box resolution arm came back — box is no longer '
            . 'a declared composer package (replace collision with the root polyfill dedupe claim).'
        );
        self::assertStringContainsString(
            'BOX_BIN="/tmp/box.phar"',
            $code,
            self::SCRIPT_SOURCE . ': the fallback must download to /tmp, never into the repository.'
        );

        // The moving endpoint must never come back: `releases/latest` serves
        // different bytes over time, so a digest pin against it is rot by
        // design. The fallback must address an immutable release asset.
        self::assertStringNotContainsString(
            'releases/latest',
            $code,
            self::SCRIPT_SOURCE . ': the box.phar fallback points at the moving '
            . 'releases/latest endpoint again — the pinned download is the only '
            . 'supply-chain arm for box now, it must be immutable [review phlix-console-once-051].'
        );
    }

    public function testTheFallbackBoxIsVersionTaggedAndDigestPinned(): void
    {
        $code = self::executableCode();

        // Shape pins, not value echoes: the URL must carry a concrete release
        // tag and the digest constant a full sha256, so the mutation class
        // (unpin either side) reddens here while rotation stays a one-line edit.
        $urlMatches = [];
        $urlMatched = preg_match(
            '#^BOX_PHAR_URL="https://github\.com/box-project/box/releases/download/([^/"]+)/box\.phar"$#m',
            $code,
            $urlMatches
        );
        self::assertSame(
            1,
            $urlMatched,
            self::SCRIPT_SOURCE . ': the box.phar fallback URL is missing or not a '
            . 'version-tagged release asset download (BOX_PHAR_URL='
            . '"https://github.com/box-project/box/releases/download/<version>/box.phar").'
        );

        $digestMatches = [];
        $digestMatched = preg_match(
            '#^BOX_PHAR_SHA256="([0-9a-f]{64})"$#m',
            $code,
            $digestMatches
        );
        self::assertSame(
            1,
            $digestMatched,
            self::SCRIPT_SOURCE . ': BOX_PHAR_SHA256 must be a lowercase 64-hex digest pin '
            . '[review phlix-console-once-051].'
        );

        // The download must be VERIFIED before box is ever executed, and a
        // mismatch must hard-stop (the branch deletes the artifact and exits).
        $curlAt = strpos($code, 'curl -fsSL "$BOX_PHAR_URL"');
        $verifyAt = strpos($code, '$BOX_ACTUAL_SHA" != "$BOX_PHAR_SHA256');
        $chmodAt = strpos($code, 'chmod +x "$BOX_BIN"');
        self::assertNotFalse($curlAt, self::SCRIPT_SOURCE . ': the pinned curl download arm disappeared.');
        self::assertNotFalse($verifyAt, self::SCRIPT_SOURCE . ': no digest comparison follows the download — '
            . 'the pinned constant is decorative; the fetched binary is executed unpinned.');
        self::assertNotFalse($chmodAt, self::SCRIPT_SOURCE . ': the chmod arm disappeared — the '
            . 'download/use sequence the pin below is stated against has changed shape.');
        self::assertLessThan(
            $chmodAt,
            $verifyAt,
            self::SCRIPT_SOURCE . ': the digest check must gate the binary BEFORE it is made '
            . 'executable/run, not after.'
        );

        $refusalSlice = self::sliceFrom($code, '$BOX_ACTUAL_SHA" != "$BOX_PHAR_SHA256', $chmodAt);
        self::assertStringContainsString(
            'exit 1',
            $refusalSlice,
            self::SCRIPT_SOURCE . ': the digest-mismatch branch must fail loud.'
        );
        self::assertStringContainsString(
            'rm -f "$BOX_BIN"',
            $refusalSlice,
            self::SCRIPT_SOURCE . ': the digest-mismatch branch must remove the unverified artifact '
            . 'so the next run cannot execute it.'
        );
    }

    public function testThePinnedFallbackIsTheReviewedBoxLineage(): void
    {
        // box is no longer a declared composer package, so the pinned
        // download cannot be cross-checked against a manifest constraint —
        // it is pinned to the reviewed release the digest was derived from.
        $code = self::executableCode();

        $urlMatches = [];
        $urlShape = preg_match(
            '#^BOX_PHAR_URL="https://github\.com/box-project/box/releases/download/([^/"]+)/box\.phar"$#m',
            $code,
            $urlMatches
        );
        self::assertSame(
            1,
            $urlShape,
            self::SCRIPT_SOURCE . ': no pinned fallback URL to cross-check against the reviewed lineage.'
        );
        $fallbackVersion = (string) $urlMatches[1];

        self::assertMatchesRegularExpression(
            '/^\d+\.\d+\.\d+$/',
            $fallbackVersion,
            'the pinned box release tag must be a concrete major.minor.patch '
            . '(currently: ' . $fallbackVersion . ').'
        );
        self::assertSame(
            [4, 7],
            array_slice(array_map('intval', explode('.', $fallbackVersion)), 0, 2),
            'the pinned box fallback must stay on the reviewed 4.7 lineage; rotating the '
            . 'BOX_PHAR_URL version and re-deriving BOX_PHAR_SHA256 from the inspected '
            . 'artifact is the supported way to move it.'
        );
    }

    public function testTheCompileRunsAgainstADevFreeStagedTree(): void
    {
        $code = self::executableCode();

        // The structural fix [review phlix-console-once-050]: a staging tree
        // under the ignored build dir, compile inputs copied (composer files,
        // box.json, and exactly the box.json finder tiers), and its vendor
        // tier freshly installed WITHOUT dev.
        self::assertStringContainsString(
            'STAGING_DIR="$BUILD_DIR/phar-staging"',
            $code,
            self::SCRIPT_SOURCE . ': the staged pure compile tree disappeared — the bare '
            . 'project-tree compile ships whatever vendor happens to be installed.'
        );
        self::assertStringContainsString(
            'cp composer.json composer.lock box.json "$STAGING_DIR/"',
            $code,
            self::SCRIPT_SOURCE . ': the staging manifest/lock/box.json copy disappeared.'
        );
        self::assertStringContainsString(
            'cp -R bin src resources "$STAGING_DIR/"',
            $code,
            self::SCRIPT_SOURCE . ': the staging compile-inputs copy (bin, src, resources — '
            . 'exactly what box.json references) disappeared.'
        );
        self::assertStringContainsString(
            'composer install --no-dev --no-interaction --prefer-dist',
            $code,
            self::SCRIPT_SOURCE . ': the staged tree is no longer installed --no-dev '
            . '(the CI purity posture).'
        );

        // The vendor tier must NOT be copied from the project tree — that is
        // the leak path the finding named.
        self::assertStringNotContainsString(
            'cp -R vendor',
            $code,
            self::SCRIPT_SOURCE . ': copying the project vendor tier into staging would '
            . 're-open phlix-console-once-050 (dev code riding into the PHAR).'
        );

        // The enumerated dev detector: DERIVED census (require-dev names from
        // composer.json vs the staged vendor/composer/installed.json), hard
        // refusal on any offender, and an unparseable census is also a fail
        // (exit(2)) so the gate can never pass vacuously.
        self::assertStringContainsString(
            'assert_vendor_purity',
            $code,
            'The vendor purity gate disappeared.'
        );
        self::assertStringContainsString(
            'require-dev',
            $code,
            'The dev census is no longer derived from composer.json.'
        );
        self::assertStringContainsString(
            'installed.json',
            $code,
            'The dev census is no longer checked against vendor/composer/installed.json.'
        );

        $gateCall = strpos($code, 'assert_vendor_purity "$STAGING_DIR"');
        self::assertNotFalse(
            $gateCall,
            self::SCRIPT_SOURCE . ': the purity gate is not invoked on the staged tree.'
        );

        $gateDefinition = self::sliceFrom($code, 'assert_vendor_purity()', $gateCall);
        self::assertGreaterThanOrEqual(
            2,
            substr_count($gateDefinition, 'exit 1'),
            'assert_vendor_purity must hard-stop both on an unrunnable census and on enumerated offenders.'
        );
        self::assertStringContainsString(
            'exit(2)',
            $gateDefinition,
            'An unparseable census must fail, not pass vacuously.'
        );

        // Position law: the gate runs BEFORE the first box compile — and both
        // compiles execute inside the staged tree.
        $firstCompile = strpos($code, self::BOX_COMPILE_CALL);
        self::assertNotFalse($firstCompile, self::SCRIPT_SOURCE . ': no `"$BOX_BIN" compile` call-site found.');
        $stagedInstall = strpos($code, 'composer install --no-dev');
        $stagedCd = strpos($code, 'cd "$STAGING_DIR"');
        self::assertLessThan(
            $gateCall,
            $stagedInstall,
            'The --no-dev staged install must precede the purity gate it is asserted on.'
        );
        self::assertLessThan($firstCompile, $gateCall, 'The vendor purity gate must run BEFORE the first box compile.');
        self::assertLessThan($firstCompile, $stagedCd, 'The first box compile must run inside the staged tree.');
    }

    public function testTheBuildPostureIsFailLoud(): void
    {
        $code = self::executableCode();

        // Every gate in this script (digest verification, purity census,
        // reproducibility, PHAR --version) is load-bearing; muting arms would
        // silently un-pin the supply-chain design the guards above encode.
        foreach (['|| true', 'continue-on-error', 'set +e'] as $neuter) {
            self::assertStringNotContainsString(
                $neuter,
                $code,
                self::SCRIPT_SOURCE . ': executable code carries `' . $neuter . '` — '
                . 'a neutered gate is how digest/purity/reproducibility rot returns.'
            );
        }
    }

    public function testBoxIsRetiredFromTheComposerGraph(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(self::repoPath('composer.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertIsArray($manifest);
        self::assertArrayNotHasKey(
            'humbug/box',
            $manifest['require-dev'] ?? [],
            'composer.json must NOT declare humbug/box: box 4.7.x unconditionally replaces '
            . 'symfony/polyfill-php80, the same virtual the root polyfill dedupe claim replaces, '
            . 'and two replacers of one virtual cannot coexist in a locked graph — declaring box '
            . 'made every dev-inclusive composer install fail (master CI red era, cured 2026-12-08). '
            . 'The box BINARY comes from PATH (CI: setup-php tools) or the pinned download above.'
        );
        self::assertArrayNotHasKey(
            'humbug/box',
            $manifest['require'] ?? [],
            'box must never sit in the production require either — the staged --no-dev tree is '
            . 'what bakes into the PHAR (phlix-console-once-050 vendor purity).'
        );
    }

    /**
     * Pin of the box.json vendor-finder shape [review phlix-console-once-056,
     * step S-console-once-45; widened by review phlix-console-once-032, step
     * S-cononce-029]: the vendor tier ships *.php plus license texts
     * (LICENSE, COPYING and NOTICE globs), and a depth-0 project-root finder
     * adds the repo LICENSE — open-source redistribution must carry its
     * attributions.
     * Runtime data files (schema .json, .pem roots, ...) are still NOT
     * shipped; that purity trade-off stays deliberate and documented. The
     * census is DERIVED from box.json, never restated from prose: splitting a
     * pinned tier, dropping the license arm or the root finder, or widening a
     * name list beyond the documented set reddens exactly one named assertion
     * here, and the header note must stay present beside the shape — so any
     * further widening must be a conscious act that re-measures the entry
     * census and rotates this pin plus the scripts/build-phar.sh note in the
     * same commit.
     */
    public function testTheVendorTierShipsPhpPlusLicenseTextsAndTheConstraintIsDocumented(): void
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
            2,
            $vendor,
            'box.json is expected to carry exactly two vendor finders: the *.php code tier '
            . '[phlix-console-once-056] and the license-text tier [phlix-console-once-032]. '
            . 'A third arm would bypass the shape pins below.'
        );

        $arms = array_map(
            static fn (array $finder): array => array_values((array) ($finder['name'] ?? [])),
            $vendor
        );
        self::assertContains(
            ['*.php'],
            $arms,
            'The vendor *.php finder disappeared — the PHAR would ship zero dependency code.'
        );

        $licenseArm = null;
        foreach ($arms as $arm) {
            if (in_array('LICENSE*', $arm, true)) {
                $licenseArm = $arm;
            }
        }
        self::assertNotNull(
            $licenseArm,
            'The vendor license-text finder disappeared — the distributed PHAR must carry '
            . 'dependency attributions [review phlix-console-once-032, step S-cononce-029].'
        );
        sort($licenseArm);
        self::assertSame(
            ['COPYING*', 'LICENSE*', 'NOTICE*'],
            $licenseArm,
            'The vendor license finder ships exactly LICENSE*/COPYING*/NOTICE* '
            . '(phlix-console-once-032). Widening it beyond the documented inert-text set '
            . 're-opens the once-056 runtime-data constraint: rebuild, re-measure the entry '
            . 'census, rotate this pin, and update the scripts/build-phar.sh header note '
            . 'in the same commit.'
        );

        $root = array_values(array_filter(
            $box['finder'] ?? [],
            static fn (array $finder): bool => in_array('.', (array) ($finder['in'] ?? []), true)
        ));
        self::assertCount(
            1,
            $root,
            'box.json must carry exactly one project-root finder: the root LICENSE arm '
            . '[phlix-console-once-032].'
        );
        self::assertSame(
            ['LICENSE*'],
            array_values((array) ($root[0]['name'] ?? [])),
            'The root finder matches LICENSE* only — a broader root tier would sweep '
            . 'untracked tree files into the distributed PHAR.'
        );
        self::assertSame(
            ['== 0'],
            array_values((array) ($root[0]['depth'] ?? [])),
            'The root finder must stay depth-0: without the pin it recurses into vendor/ '
            . '(duplicating the license tier) and into build/ artifacts.'
        );

        // The pin guards the documented-constraint branch of the finding: the
        // shape is safe for consumers only while the build script header says
        // so. Check the raw script (the note lives in comments, which
        // executableCode() strips by design).
        $script = (string) file_get_contents(self::repoPath(self::SCRIPT_SOURCE));
        self::assertStringContainsString(
            'ships *.php plus license texts',
            $script,
            'The vendor finder shape is only safe while the constraint is '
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
     * Substring of $code from the first occurrence of $start up to (but not
     * including) the next occurrence of $end after it; fails loudly if either
     * anchor is absent so renames cannot silently widen or empty the slice.
     */
    private static function sliceFrom(string $code, string $start, int $end): string
    {
        $startAt = strpos($code, $start);
        if ($startAt === false || $startAt >= $end) {
            self::fail('slice anchor ' . $start . ' missing or not before the slice end.');
        }

        return substr($code, $startAt, $end - $startAt);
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
