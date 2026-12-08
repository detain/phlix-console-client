<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * composer.json declares the truth it ships on [review console__devops #4,
 * #6 / console__srphp #6 / CU-044]:
 *
 *  - the extensions the runtime paths depend on are REQUIRED, not ambient:
 *    `json_decode`/`json_encode` pervade the API layer — and ext-json has
 *    been CORE (always enabled, not disable-able) since PHP 8.0, so its
 *    declaration is redundant-by-design documentation of that codec
 *    pervasiveness, not a capability gate [forward correction of the
 *    "became a disable-able package in 8.4" rationale first shipped with
 *    CU-044 — see the dated CHANGELOG correction entry], while the
 *    SIGINT/TERM teardown that promises "don't orphan ffplay/ffmpeg
 *    children" is the pcntl_signal family (App.php). ext-pcntl is
 *    composer-enforced (soft only in PHAR) [CON-S13 / CON-14]: the hard
 *    require stays, every requirements doc site says exactly that, and the
 *    function_exists() guards only exist so a PHAR — which skips composer's
 *    platform check — degrades instead of fataling (pinned in
 *    RuntimeRequirementsDocsTest, whose census now reads this file's
 *    require block too). ext-curl stays deliberately undeclared — its
 *    doctor probe is loud by design.
 *  - the polyfill `replace` stays EXPLICIT and paired with the ceiling:
 *    on php ^8.3 every polyfilled symbol is core truth, and `replace` is the
 *    dedupe verb — unlike the former `provide` (phlix-console-once-054
 *    migration), it also keeps the no-op symfony/polyfill-php8x packages out
 *    of the install closure instead of merely claiming the capability. The
 *    entry is load-bearing at root level: league/commonmark requires
 *    symfony/polyfill-php80, and without the root claim a real no-op polyfill
 *    must re-enter the production closure to satisfy it (measured, not
 *    theorized). It is also the reason humbug/box was RETIRED from the
 *    composer graph (master CI sweep 2026-12-08): box 4.7.x unconditionally
 *    replaces the same php80/81/82 virtuals, two replacers of one virtual
 *    cannot coexist in a locked graph, and every dev-inclusive composer
 *    install of the tip failed with the collision. The box BINARY is supplied
 *    by setup-php `tools:` (build.yml) and, for local runs, by the PATH /
 *    pinned-download ladder (BuildPharScriptGuardTest). The lock-level guard
 *    below pins box absent from both install sections.
 *  - the optional capabilities stay machine-readable via `suggest`
 *    (phlix-console-once-055): ext-curl, ext-posix, ext-ffi and the
 *    ffmpeg/ffplay/mpv PATH tools the doctor reports, never re-promoted to
 *    hard requires (the require block above stays the enforcement surface;
 *    a name in both places is a double signal — pinned below).
 *  - the PHP constraint is CEILINGED (^8.3): the tested family is 8.3/8.4/
 *    8.5 against a dev-master dependency chain whose reproducibility rests
 *    on the lock; an unpinned future major would satisfy a bare '>=8.3'.
 *  - the estate SyncPlay SSOT rides the PRODUCTION require set and the lock's
 *    production closure (S-playback-14, finding phlix-console-playback-011):
 *    src/Api/SyncPlay types every wire frame through
 *    Phlix\Shared\Relay\SyncPlayDialect, and CI installs `--no-dev`, so a
 *    dev-only or absent shared entry breaks the shipped client — and dropping
 *    the dependency entirely re-invites the local constant transcription
 *    that step deleted.
 *  - every CI job that runs `composer install` declares the extensions the
 *    require set now enforces — a missing ext fails the install, not the
 *    runtime.
 */
final class ComposerHygieneTest extends TestCase
{
    public static function testTheDeclaredRuntimeExtensionsAreRequired(): void
    {
        $require = self::composerJson()['require'] ?? null;
        self::assertIsArray($require);

        foreach (['ext-json', 'ext-pcntl'] as $extension) {
            self::assertArrayHasKey(
                $extension,
                $require,
                "{$extension} is on a runtime path and must be declared, not ambient "
                . '(ext-pcntl: composer-enforced, soft only in PHAR — dropping it means rotating '
                . 'RuntimeRequirementsDocsTest and all five requirements sites, never silently)'
            );
            self::assertSame('*', $require[$extension]);
        }
    }

    public static function testThePolyfillReplaceIsTheExactLoadBearingClaim(): void
    {
        $composer = self::composerJson();
        self::assertArrayNotHasKey(
            'provide',
            $composer,
            'the php8x entries are a REPLACE (dedupe: the no-op polyfills stay out of the closure) — '
            . 'a bare provide re-introduces the false capability signal (phlix-console-once-054)'
        );
        $replace = $composer['replace'] ?? null;
        self::assertIsArray(
            $replace,
            'the root replace is not decoration: without it, league/commonmark\'s symfony/polyfill-php80 '
            . 'requirement pulls the real no-op polyfill package back into the production closure'
        );
        self::assertSame(
            ['symfony/polyfill-php80', 'symfony/polyfill-php81', 'symfony/polyfill-php82'],
            array_keys($replace),
            'the claim covers exactly the php8x polyfills and nothing else'
        );
    }

    public static function testTheOptionalCapabilitiesAreSuggestedNotRequired(): void
    {
        $composer = self::composerJson();
        $suggest = $composer['suggest'] ?? null;
        self::assertIsArray($suggest, 'suggest is the machine-readable channel for the README capability prose');

        $names = array_keys($suggest);
        sort($names);
        self::assertSame(
            ['ext-curl', 'ext-ffi', 'ext-posix', 'ffmpeg', 'ffplay', 'mpv'],
            $names,
            'the suggestion set is exactly the optional capabilities the doctor reports '
            . '(bin/phlix extension/tool lists) — ext-curl, ext-posix, ext-ffi, ffmpeg/ffplay/mpv'
        );
        foreach ($suggest as $name => $reason) {
            self::assertIsString($reason);
            self::assertNotSame('', trim($reason), "suggest entry {$name} needs its reason");
        }

        // Double signal: a hard-required extension must never also sit in suggest.
        foreach (array_keys($composer['require']) as $required) {
            if (str_starts_with((string) $required, 'ext-')) {
                self::assertArrayNotHasKey($required, $suggest);
            }
        }
    }

    public static function testTheBoxToolingStaysOutOfTheComposerGraph(): void
    {
        $lock = self::composerLock();
        $prodNames = array_map(static fn (array $package): string => (string) $package['name'], $lock['packages']);
        $devNames = array_map(
            static fn (array $package): string => (string) $package['name'],
            $lock['packages-dev'] ?? []
        );

        self::assertNotContains(
            'humbug/box',
            $prodNames,
            'box in packages = its tooling tree rode into the production closure '
            . '(phlix-console-once-050 vendor purity)'
        );
        self::assertNotContains(
            'humbug/box',
            $devNames,
            'box must stay retired: 4.7.x replaces symfony/polyfill-php80 exactly like the root '
            . 'dedupe claim, and that double-replace made every dev-inclusive composer install of '
            . 'the lock fail (master CI red era, cured 2026-12-08). The box binary is a workflow '
            . 'tool (setup-php `tools:`) or a pinned download, not a composer package.'
        );
    }

    public static function testThePhpConstraintIsCeiled(): void
    {
        $require = self::composerJson()['require'] ?? null;
        self::assertIsArray($require);
        self::assertSame(
            '^8.3',
            $require['php'] ?? null,
            'a bare >=8.3 admits untested majors against a dev-master chain; ^8.3 ceilings at <9.0'
        );
    }

    public static function testEveryInstallingCiJobDeclaresPcntl(): void
    {
        $workflows = glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml');
        self::assertIsArray($workflows);
        self::assertGreaterThan(0, count($workflows), 'no workflows to audit — wrong venue');

        foreach ($workflows as $path) {
            $lines = file($path);
            self::assertIsArray($lines);
            foreach ($lines as $number => $line) {
                $trimmed = trim($line);
                if (!str_starts_with($trimmed, 'extensions:')) {
                    continue;
                }
                $declared = array_map('trim', explode(',', substr($trimmed, strlen('extensions:'))));
                self::assertContains(
                    'pcntl',
                    $declared,
                    basename($path) . ':' . ($number + 1) . ' sets up PHP for a job that runs composer install; '
                    . 'composer.json requires ext-pcntl (composer-enforced; soft only in PHAR), '
                    . 'so an install here without it fails'
                );
            }
        }
    }

    public static function testTheSyncPlaySsotRidesTheProductionRequireSet(): void
    {
        $require = self::composerJson()['require'] ?? null;
        self::assertIsArray($require);

        $constraint = $require['detain/phlix-shared'] ?? null;
        self::assertIsString(
            $constraint,
            'the SyncPlay wire vocabulary is the estate SSOT Phlix\Shared\Relay\SyncPlayDialect and '
            . 'src/Api/SyncPlay imports it on the live send/dispatch path (S-playback-14): the package '
            . 'must stay in the production require set — removing it re-invites the console-local '
            . 'Messages transcription the step deleted (finding phlix-console-playback-011)'
        );
        self::assertMatchesRegularExpression(
            '/^\^\d/',
            $constraint,
            'a caret range keeps the SSOT on the estate update channel — one composer update carries a '
            . 'server-side type rename into this consumer instead of surfacing it as a runtime mismatch'
        );

        // The import binds at runtime, so the lock must agree with the claim:
        // shared belongs in the production closure, not packages-dev — CI runs
        // `composer install --no-dev`, where a dev-only entry fatalities on boot.
        $prodNames = array_map(static fn (array $package): string => (string) $package['name'], self::composerLock()['packages']);
        self::assertContains(
            'detain/phlix-shared',
            $prodNames,
            'shared present in the lock\'s dev closure only would pass local runs and break every --no-dev install'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function composerJson(): array
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/composer.json');
        self::assertIsString($raw, 'composer.json unreadable — wrong venue');
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, 'composer.json is not valid JSON');

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return array{packages: array<int, array<string, mixed>>, packages-dev?: array<int, array<string, mixed>>}
     */
    private static function composerLock(): array
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/composer.lock');
        self::assertIsString($raw, 'composer.lock unreadable — wrong venue');
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, 'composer.lock is not valid JSON');
        self::assertArrayHasKey('packages', $decoded, 'composer.lock has no production package list');

        /** @var array{packages: array<int, array<string, mixed>>, packages-dev?: array<int, array<string, mixed>>} $decoded */
        return $decoded;
    }
}
