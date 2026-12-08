<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api;

use Phlix\Console\I18n\SyncPlayErrors;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use SugarCraft\Core\I18n\T;

/**
 * LW-090-b console error-code registry gate (wiring-clients I4 sibling).
 *
 * WHAT IT PINS: the console's SyncPlay wire-code map (`SyncPlayErrors::
 * CODE_KEYS`) is exactly the contracts registry's syncplay jurisdiction —
 * byte-anchored through a vendored copy of `@phlix/contracts`
 * `dist/error-codes.json` (`tests/fixtures/contracts-error-codes.json`,
 * the v0.5.7 artifact, registry UNMOVED through v0.5.7 so this is the
 * first and only vendor: zero re-vendor owed). Beside the route-manifest
 * gate (S405, same directory), the error-code half of the cascade trio
 * had NO vendored pin on console: before this commit a registry move
 * (added/retired syncplay code) would silently rot the localize() map.
 *
 * Laws, each reddening on its own drift class:
 * 1. INTEGRITY — the vendored artifact is byte-identical to the shipped
 *    contracts build (md5 of the v0.5.7 registry). Mutating any byte of
 *    the fixture reddens here; trio moves are OWNER-gated estate law.
 * 2. EQUALITY — the registry's `syncplay.*` family and the console's
 *    dotted CODE_KEYS are the SAME SET. A registry addition (new
 *    specialization the console must map) and a console-only dotted key
 *    (a code retired upstream) both redden; neither side may drift alone.
 * 3. CONTAINMENT — the mapped keys partition into three families and law 3
 *    pins each: (a) SCREAMING carriers (uppercase server literals) must be
 *    real registry codes — inventing a screaming mapping reddens here;
 *    (b) dotted keys are the registry syncplay.* family (law 2);
 *    (c) client-generated terminal codes are a CLOSED set — today exactly
 *    'reconnect_exhausted', emitted by SyncPlayService::attemptReconnect(),
 *    never a wire code by design [phlix-console-playback-017]. A fourth
 *    shape (or a new lowercase non-dotted key) falls outside every family
 *    and reddens the partition check.
 * 4. BEHAVIOR — every console-mapped wire code resolves through the real
 *    localize() path to a catalog line: never the debug-prose fallback,
 *    never empty, never the raw key render an absent catalog line
 *    produces ("phlix.*"). Dropping a CODE_KEYS row reddens law 2;
 *    dropping its catalog line reddens here.
 * 5. NON-VACUITY — a planted code that is in neither the registry nor the
 *    map must render the GENERIC catalog line and must NOT echo the server
 *    prose (the raw unknown-code passthrough to the display was closed by
 *    [S-playback-41 / phlix-console-playback-012]; the code/message pair
 *    is preserved on the log surface instead, which this law also pins),
 *    proving law 4's "never falls back" is a conviction and not a tautology.
 */
final class ContractsErrorCodesGateTest extends TestCase
{
    private const GATE_ID = 'lw090b-console-error-codes-gate-v1';

    private const FIXTURE_PATH = __DIR__ . '/../../fixtures/contracts-error-codes.json';

    /** Byte identity of @phlix/contracts dist/error-codes.json at tag v0.5.7 (trio HELD). */
    private const EXPECTED_MD5 = '5d1783a71a3c4e128b2021327cad3717';

    /** Registry code count measured in the v0.5.7 artifact (205-code era). */
    private const EXPECTED_CODE_COUNT = 205;

    /** Generator provenance named in the artifact's $comment. */
    private const EXPECTED_GENERATOR = 'scripts/emit-error-codes.mjs';

    /** A code that must exist in no law's crosshairs: the planted probe. */
    private const PLANTED_CODE = 'syncplay.planted_probe_x9';

    /**
     * Client-generated terminal codes — mapped by law (their precise reason
     * must not collapse into the generic line) yet deliberately ABSENT from
     * the contracts registry: nothing crosses the wire under them
     * [phlix-console-playback-017, SyncPlayService::attemptReconnect()].
     * Adding one here is deliberate work; a lowercase non-dotted CODE_KEYS
     * entry that skips this list reddens the law 3 partition.
     *
     * @var list<string>
     */
    private const CLIENT_GENERATED = ['reconnect_exhausted'];

    protected function setUp(): void
    {
        parent::setUp();
        T::reset();
    }

    protected function tearDown(): void
    {
        T::reset();
        parent::tearDown();
    }

    // ── law 1: integrity ───────────────────────────────────────────────

    public function testVendoredRegistryIsTheContractsArtifactByteIdentical(): void
    {
        $raw = (string) file_get_contents(self::FIXTURE_PATH);
        self::assertSame(
            self::EXPECTED_MD5,
            md5($raw),
            self::GATE_ID . ': vendored error-codes.json drifted from the @phlix/contracts v0.5.7 registry'
        );

        $decoded = self::registry();
        self::assertStringContainsString(self::EXPECTED_GENERATOR, $decoded['$comment']);
        self::assertCount(self::EXPECTED_CODE_COUNT, $decoded['codes']);

        $unique = array_unique($decoded['codes']);
        self::assertCount(self::EXPECTED_CODE_COUNT, $unique, 'registry codes must be pair-unique');
        self::assertGreaterThanOrEqual(1, self::syncplayFamily(), 'law 2 is vacuous without a syncplay family');
    }

    // ── law 2: set equality of the syncplay jurisdiction ───────────────

    public function testRegistrySyncplayFamilyEqualsTheMappedDottedCodes(): void
    {
        $registry = self::syncplayFamily();
        $mapped = self::mappedDottedCodes();

        self::assertSame(
            $registry,
            $mapped,
            self::GATE_ID . ': the console dotted wire-code set no longer equals the contracts'
            . ' syncplay.* family — missing: [' . implode(', ', array_diff($registry, $mapped))
            . '] extra: [' . implode(', ', array_diff($mapped, $registry)) . ']'
        );
    }

    // ── law 3: containment of the SCREAMING carriers ───────────────────

    public function testEveryMappedScreamingCarrierIsARegistryCode(): void
    {
        $registry = self::registry()['codes'];
        $foreign = [];
        foreach (self::mappedScreamingCodes() as $carrier) {
            if (!in_array($carrier, $registry, true)) {
                $foreign[] = $carrier;
            }
        }

        self::assertSame(
            [],
            $foreign,
            self::GATE_ID . ': SyncPlayErrors maps SCREAMING carriers the registry does not declare: '
            . implode(', ', $foreign)
        );
    }

    /**
     * The three-family partition [phlix-console-playback-017]: every mapped
     * key is a dotted registry twin, an uppercase SCREAMING carrier, or a
     * declared client-generated terminal code — and exactly the declared
     * client set is present. A fourth shape reddens here even though it
     * passes laws 2/3 individually.
     */
    public function testTheMappedKeysPartitionIntoTheThreeDeclaredFamilies(): void
    {
        $unclassified = array_values(array_filter(
            self::mappedWireCodes(),
            static fn (string $code): bool => !str_contains($code, '.')
                && !preg_match('/^[A-Z][A-Z0-9_]*$/', $code)
        ));
        sort($unclassified);

        self::assertSame(
            self::CLIENT_GENERATED,
            $unclassified,
            self::GATE_ID . ': CODE_KEYS keys outside the dotted and SCREAMING families must equal the '
            . 'declared client-generated set exactly [' . implode(', ', $unclassified)
            . '] — map a new code as a wire code or declare it in CLIENT_GENERATED with its origin.'
        );

        // The declared set must also stay honest: present in CODE_KEYS, and
        // deliberately absent from the registry (if it lands upstream it
        // becomes a wire code and must be reclassified, not double-listed).
        $registry = self::registry()['codes'];
        foreach (self::CLIENT_GENERATED as $clientCode) {
            self::assertArrayHasKey(
                $clientCode,
                self::codeKeys(),
                self::GATE_ID . ': CLIENT_GENERATED names ' . $clientCode . ' but CODE_KEYS dropped it'
            );
            self::assertNotContains(
                $clientCode,
                $registry,
                self::GATE_ID . ': ' . $clientCode . ' landed in the registry — it is a wire code now, reclassify'
            );
        }
    }

    // ── law 4: every mapped code resolves to its catalog line ──────────

    public function testEveryMappedWireCodeResolvesToACatalogLine(): void
    {
        T::setLocale('en');

        $leaks = [];
        foreach (self::mappedWireCodes() as $code) {
            $prose = 'debug prose for ' . $code;
            $text = SyncPlayErrors::localize($code, $prose);
            if ($text === $prose || $text === '' || str_starts_with($text, 'phlix.')) {
                $leaks[] = $code;
            }
        }

        self::assertSame(
            [],
            $leaks,
            self::GATE_ID . ': mapped wire codes did not render a real catalog line (missing CODE_KEYS'
            . ' row leaked prose; missing catalog key leaked the raw "phlix.*" render): ' . implode(', ', $leaks)
        );
    }

    // ── law 5: non-vacuity ─────────────────────────────────────────────

    public function testPlantedUnknownCodeFallsBackToTheGenericLineNotServerProse(): void
    {
        T::setLocale('en');

        self::assertFalse(in_array(self::PLANTED_CODE, self::registry()['codes'], true));
        self::assertNotContains(self::PLANTED_CODE, self::mappedWireCodes());

        // [S-playback-41 / phlix-console-playback-012] the display never
        // carries raw server prose: an unmapped code renders the GENERIC
        // catalog line while the code/message pair is preserved verbatim on
        // the log surface (the house error_log-redirect idiom).
        $prose = 'planted prose must never reach the display';
        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-lw090b-gate-log-');
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            $text = SyncPlayErrors::localize(self::PLANTED_CODE, $prose);
            $log = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
            unlink($logFile);
        }

        self::assertSame(
            'A sync error occurred.',
            $text,
            self::GATE_ID . ': the planted probe did not render the generic localized line — '
            . 'localize() is not discriminating'
        );
        self::assertStringNotContainsString($prose, $text, self::GATE_ID . ': server prose reached the display line');
        self::assertStringContainsString(self::PLANTED_CODE, $log, self::GATE_ID . ': the planted code vanished from the log surface');
        self::assertStringContainsString($prose, $log, self::GATE_ID . ': the planted prose vanished from the log surface');
    }

    // ── machinery ──────────────────────────────────────────────────────

    /**
     * @return array{'$comment': string, codes: list<string>}
     */
    private static function registry(): array
    {
        if (!is_file(self::FIXTURE_PATH)) {
            throw new RuntimeException('Vendored registry missing: ' . self::FIXTURE_PATH);
        }
        /** @var array{'$comment': string, codes: list<string>} $decoded */
        $decoded = json_decode((string) file_get_contents(self::FIXTURE_PATH), true, 512, JSON_THROW_ON_ERROR);
        return $decoded;
    }

    /** @return list<string> registry codes in the syncplay.* family, sorted. */
    private static function syncplayFamily(): array
    {
        $family = array_values(array_filter(
            self::registry()['codes'],
            static fn (string $code): bool => str_starts_with($code, 'syncplay.')
        ));
        sort($family);
        return $family;
    }

    /** @return array<string, string> wire code => catalog key (private const, by law here). */
    private static function codeKeys(): array
    {
        $reflection = new ReflectionClass(SyncPlayErrors::class);
        $keys = $reflection->getConstant('CODE_KEYS');
        if (!is_array($keys)) {
            throw new RuntimeException(self::GATE_ID . ': SyncPlayErrors::CODE_KEYS is gone or not an array.');
        }
        /** @var array<string, string> $keys */
        return $keys;
    }

    /** @return list<string> dotted (lowercase) wire codes the console maps, sorted. */
    private static function mappedDottedCodes(): array
    {
        $dotted = array_values(array_filter(
            array_keys(self::codeKeys()),
            static fn (string $code): bool => str_contains($code, '.')
        ));
        sort($dotted);
        return $dotted;
    }

    /** @return list<string> SCREAMING carriers the console maps, sorted. */
    private static function mappedScreamingCodes(): array
    {
        $screaming = array_values(array_filter(
            array_keys(self::codeKeys()),
            static fn (string $code): bool => !str_contains($code, '.')
                && preg_match('/^[A-Z][A-Z0-9_]*$/', $code) === 1
        ));
        sort($screaming);
        return $screaming;
    }

    /** @return list<string> every wire code the console maps, sorted. */
    private static function mappedWireCodes(): array
    {
        $all = array_keys(self::codeKeys());
        sort($all);
        return $all;
    }
}
