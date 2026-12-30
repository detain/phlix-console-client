<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Console\Api\SyncPlay\TimeSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the estate SyncPlay golden-vector corpus against this repo's
 * framing + clock-estimator classes (finding console-playback-046, step
 * S-playback-038).
 *
 * The corpus is the canonical one: `tests/fixtures/SyncPlayGoldenVectors.php`
 * is a byte-identical vendored copy of the SSOT fixture
 * `phlix-shared/tests/SyncPlay/__fixtures__/SyncPlayGoldenVectors.php`, and
 * the sha256 pin below is the SSOT's own value — so this file proves the
 * console answers the SAME frozen numbers as the canonical implementation,
 * and a quietly edited copy reddens here first. Every value was pinned
 * against the shipped console math at commit
 * `ad09d8d324063a6e56b82b7267316ac54dedc0fa` (post-S-playback-012/-013),
 * before the lift into `Phlix\Shared\SyncPlay\{Framing, TimeSync}`. The five
 * `S-playback-038 r2` timesync arms rode the fix round that cured the
 * precision regression the shared analyzer cure introduced — they pin the
 * integer-domain variance at 1e18 magnitudes, which is the input class every
 * original vector left untested (r2 major: no case combined a >2^53 magnitude
 * with a `stable` expectation, so "corpus re-green" could not fail on the
 * changed line). The console twin answers them because it never lost the
 * `(int)` domain; that is the parity this leg proves.
 *
 * This is the console leg of the tripwire the seat's Acceptance line asks
 * for ("golden-vector fixtures all three repos run"). The console classes
 * are still the interim twins the same Acceptance line names ("Console
 * interim: pin comments only") — delegation to the shared SSOT lands with
 * the release tag that carries the `SyncPlay/` namespace, see the pin
 * comment in `src/Api/SyncPlay/Framing.php` and `TimeSync.php`.
 */
#[CoversClass(Framing::class)]
#[CoversClass(TimeSync::class)]
final class SyncPlayGoldenVectorsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../fixtures/SyncPlayGoldenVectors.php';

    /**
     * sha256 of the frozen corpus — identical to the pin in the canonical
     * shared runner. The vectors are frozen data: a value that moves means
     * either the lift broke behavior or a repo found a genuine divergence,
     * and both go through the queue, never through a silent edit.
     */
    private const FIXTURE_SHA256 = '8b49461964d25066ebd12b4a1c1ceb228b131023a20999197c71328d94d522c5';

    public function testVendoredCorpusIsByteIdenticalToTheSsotFixture(): void
    {
        $hash = hash_file('sha256', self::FIXTURE);
        $this->assertIsString($hash);

        $this->assertSame(
            self::FIXTURE_SHA256,
            $hash,
            'The vendored golden-vector corpus diverged from the SSOT copy. Re-vendor it '
            . 'byte-for-byte from phlix-shared/tests/SyncPlay/__fixtures__/SyncPlayGoldenVectors.php '
            . '— a console-local edit to the shared law is exactly the drift class this file exists to catch.',
        );
    }

    public function testCorpusShapeCensusIsStable(): void
    {
        $vectors = self::load();

        $this->assertSame(
            ['constants', 'framing', 'timesync'],
            array_keys($vectors),
            'The corpus is exactly the three case groups every runner must interpret.',
        );
        $this->assertSame(
            ['framing', 'timesync'],
            array_keys($vectors['constants']),
            'The constants group covers exactly the two lifted classes.',
        );
        $this->assertCount(2, $vectors['constants']['framing']);
        $this->assertCount(8, $vectors['constants']['timesync']);
        $this->assertCount(24, $vectors['framing']);
        $this->assertCount(34, $vectors['timesync']);
    }

    public function testLawConstantsAreThePinnedValues(): void
    {
        $vectors = self::load();

        $this->assertSame($vectors['constants']['framing'], [
            'PROTOCOL_VERSION' => Framing::PROTOCOL_VERSION,
            'LEGACY_TYPE_ERROR' => Framing::LEGACY_TYPE_ERROR,
        ], 'Framing constant drift is the bug class this corpus exists to catch.');

        $this->assertSame($vectors['constants']['timesync'], [
            'OFFSET_SAMPLE_COUNT' => TimeSync::OFFSET_SAMPLE_COUNT,
            'MAX_ACCEPTABLE_RTT' => TimeSync::MAX_ACCEPTABLE_RTT,
            'STABILITY_VARIANCE_THRESHOLD' => TimeSync::STABILITY_VARIANCE_THRESHOLD,
            'DRIFT_CORRECTION_FACTOR' => TimeSync::DRIFT_CORRECTION_FACTOR,
            'DRIFT_RATE_MIN' => TimeSync::DRIFT_RATE_MIN,
            'DRIFT_RATE_MAX' => TimeSync::DRIFT_RATE_MAX,
            'MAX_OFFSET_MS' => TimeSync::MAX_OFFSET_MS,
            'TRAINED_SAMPLE_MAX_AGE_MS' => TimeSync::TRAINED_SAMPLE_MAX_AGE_MS,
        ], 'TimeSync constant drift is the bug class this corpus exists to catch.');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('framingCases')]
    public function testFramingVector(string $name, array $case): void
    {
        /** @var list<mixed> $args */
        $args = $case['args'];

        try {
            $actual = match ($case['op']) {
                'encode' => Framing::encode(self::msgArg($args[0])),
                'frame' => Framing::frame(self::strArg($args[0]), self::msgArg($args[1])),
                'decode' => Framing::decode(self::strArg($args[0])),
                'validate' => Framing::validateEnvelope(self::msgArg($args[0])),
                default => $this->fail('unknown framing op in the corpus: ' . var_export($case['op'], true)),
            };

            $this->assertFalse(
                array_key_exists('expectThrows', $case),
                "case '$name' must throw per the corpus but returned normally",
            );
            $this->assertSame($case['expect'], $actual, "case '$name'");
        } catch (\JsonException $e) {
            $this->assertTrue(
                array_key_exists('expectThrows', $case),
                "case '$name' must not throw but threw JsonException('" . $e->getMessage() . "')",
            );
            $this->assertSame($case['expectThrows'], $e->getMessage(), "case '$name' throw message");
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function framingCases(): iterable
    {
        foreach (self::load()['framing'] as $case) {
            $name = (string) $case['name'];
            yield str_replace(' ', '_', $name) => [$name, $case];
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('timesyncCases')]
    public function testTimesyncVector(string $name, array $case): void
    {
        $wall = self::intArg($case['wall']);
        $mono = self::intArg($case['mono']);
        $sync = new TimeSync(
            static function () use (&$wall): int {
                return $wall;
            },
            static function () use (&$mono): int {
                return $mono;
            },
        );

        /** @var list<array<string, mixed>> $ops */
        $ops = $case['ops'];
        foreach ($ops as $op) {
            /** @var list<mixed> $adv */
            $adv = $op['adv'];
            $wall += self::intArg($adv[0]);
            $mono += self::intArg($adv[1]);

            /** @var list<mixed> $args */
            $args = $op['args'];
            match ($op['op']) {
                'sample' => $sync->addSample(
                    self::intArg($args[0]),
                    self::intArg($args[1]),
                    self::intArg($args[2]),
                    self::intArg($args[3]),
                ),
                'ping' => $sync->stampPing(),
                'pong' => $sync->processPong(self::intArg($args[0]), self::intArg($args[1])),
                'advance' => null,
                'reset' => $sync->reset(),
                default => $this->fail('unknown timesync op in the corpus: ' . var_export($op['op'], true)),
            };
        }

        /** @var array<string, mixed> $e */
        $e = $case['expect'];
        $context = "case '$name'";

        if (array_key_exists('offset', $e)) {
            $this->assertSame(self::intArg($e['offset']), $sync->getOffset(), "$context offset");
        }
        if (array_key_exists('latency', $e)) {
            $this->assertSame(self::intArg($e['latency']), $sync->getLatency(), "$context latency");
        }
        if (array_key_exists('stable', $e)) {
            $this->assertSame(self::boolArg($e['stable']), $sync->isStable(), "$context stable");
        }
        if (array_key_exists('count', $e)) {
            $this->assertSame(self::intArg($e['count']), $sync->getSampleCount(), "$context count");
        }
        if (array_key_exists('drift', $e)) {
            $this->assertEqualsWithDelta(self::floatArg($e['drift']), $sync->getDriftRate(), 1e-9, "$context drift");
        }
        if (array_key_exists('trained', $e)) {
            $this->assertSame(self::boolArg($e['trained']), $sync->isTrained(), "$context trained");
        }
        if (array_key_exists('syncTime', $e)) {
            $this->assertSame(self::intArg($e['syncTime']), $sync->getSynchronizedTime(), "$context syncTime");
        }

        /** @var list<array<int, int>> $adjusted */
        $adjusted = $e['adjusted'] ?? [];
        foreach ($adjusted as $probe) {
            $this->assertSame(
                $probe[3],
                $sync->getAdjustedPosition($probe[0], $probe[1], $probe[2]),
                "$context adjusted({$probe[0]},{$probe[1]},{$probe[2]})",
            );
        }

        /** @var list<array<int, int>> $applied */
        $applied = $e['appliedDrift'] ?? [];
        foreach ($applied as $probe) {
            $this->assertSame(
                $probe[2],
                $sync->applyDriftCorrection($probe[0], $probe[1]),
                "$context appliedDrift({$probe[0]},{$probe[1]})",
            );
        }

        // Purity law (finding phlix-console-once-040): the projection
        // mutates NOTHING — the offset survives the probe calls.
        if ($applied !== [] && array_key_exists('offset', $e)) {
            $this->assertSame(self::intArg($e['offset']), $sync->getOffset(), "$context offset survives applyDriftCorrection");
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function timesyncCases(): iterable
    {
        foreach (self::load()['timesync'] as $case) {
            $name = (string) $case['name'];
            yield str_replace(' ', '_', $name) => [$name, $case];
        }
    }

    /**
     * @return array{constants: array{framing: array<string, mixed>, timesync: array<string, mixed>}, framing: list<array<string, mixed>>, timesync: list<array<string, mixed>>}
     */
    private static function load(): array
    {
        /** @var array{constants: array{framing: array<string, mixed>, timesync: array<string, mixed>}, framing: list<array<string, mixed>>, timesync: list<array<string, mixed>>} $vectors */
        $vectors = require self::FIXTURE;

        return $vectors;
    }

    /**
     * @return array<string, mixed>
     */
    private static function msgArg(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \RuntimeException('corpus case argument must be an array');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function strArg(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \RuntimeException('corpus case argument must be a string');
        }

        return $value;
    }

    private static function intArg(mixed $value): int
    {
        if (!is_int($value)) {
            throw new \RuntimeException('corpus case argument must be an int');
        }

        return $value;
    }

    private static function boolArg(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new \RuntimeException('corpus case argument must be a bool');
        }

        return $value;
    }

    private static function floatArg(mixed $value): float
    {
        if (is_int($value)) {
            return (float) $value;
        }
        if (!is_float($value)) {
            throw new \RuntimeException('corpus case argument must be numeric');
        }

        return $value;
    }
}
