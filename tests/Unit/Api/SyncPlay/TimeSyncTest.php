<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\SyncPlay\TimeSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SPEC §5 time-sync arithmetic, ported verbatim from the shipped TypeScript
 * reference (`phlix-syncplay/src/time-sync.ts`) — finding
 * phlix-console-once-040.
 *
 * The worked-example vectors in SPEC.md §5 (ruling S-syncplay-13) are the
 * normative pins below: every row carries the expected acceptance, one-way
 * latency, per-sample offset (classical NTP theta, `t2 - t1 - oneWay` per the
 * `S-syncplay-01` sign ruling), and the aggregate offset/latency/stability
 * the window must read. The aggregates are NOT derivable from the per-sample
 * columns — a crushed divisor, a non-truncating halving, a `+` sign, a
 * relaxed stability boundary, or a drifted-in carry each misreads at least
 * one row, which is what makes these tables mutation teeth for the four
 * laws.
 */
final class TimeSyncTest extends TestCase
{
    // ------------------------------------------------------------------
    // §5 constants (the numbers the laws are spelled with)
    // ------------------------------------------------------------------

    public function testSpecConstantsAreVerbatim(): void
    {
        self::assertSame(5, TimeSync::OFFSET_SAMPLE_COUNT);
        self::assertSame(1000, TimeSync::MAX_ACCEPTABLE_RTT);
        self::assertSame(50, TimeSync::STABILITY_VARIANCE_THRESHOLD);
        self::assertSame(0.1, TimeSync::DRIFT_CORRECTION_FACTOR);
        self::assertSame(0.99, TimeSync::DRIFT_RATE_MIN);
        self::assertSame(1.01, TimeSync::DRIFT_RATE_MAX);
    }

    // ------------------------------------------------------------------
    // Worked-example table (SPEC.md §5): one quad per fresh instance —
    // for a single-row window the aggregate columns equal the
    // per-sample values (weighted mean of one = its offset truncated).
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: int, 1: int, 2: int, 3: int, 4: bool, 5: int, 6: int}>
     */
    public static function specVectorRows(): array
    {
        return [
            // vector      t1     t2     t3     t4   accepted offset latency
            'skew zero' => [1000, 1150, 1150, 1300, true, 0, 150],
            'odd rtt' => [1000, 1120, 1120, 1221, true, 10, 110],
            'negative offset' => [5000, 4900, 4900, 5040, true, -120, 20],
            'rtt zero accepted' => [2000, 2100, 2100, 2000, true, 100, 0],
            'rtt at ceiling' => [1000, 1900, 1900, 2000, true, 400, 500],
            'rtt over ceiling' => [0, 500, 500, 1001, false, 0, 0],
            'rtt negative' => [1000, 1100, 1100, 900, false, 0, 0],
            'server gap exceeds rtt' => [1000, 1100, 1300, 1150, false, 0, 0],
        ];
    }

    #[DataProvider('specVectorRows')]
    public function testSpecWorkedExampleVector(
        int $t1,
        int $t2,
        int $t3,
        int $t4,
        bool $accepted,
        int $offset,
        int $latency
    ): void {
        $sync = new TimeSync(static fn (): int => 1000);

        self::assertSame($accepted, $sync->addSample($t1, $t2, $t3, $t4));
        self::assertSame($accepted ? 1 : 0, $sync->getSampleCount(), 'a rejected quad must not enter the window');
        self::assertSame($offset, $sync->getOffset());
        self::assertSame($latency, $sync->getLatency());
        self::assertFalse($sync->isStable(), 'one sample is never stable (OFFSET_SAMPLE_COUNT floor)');
    }

    public function testSignLawSingleRow(): void
    {
        // The first table row is itself the sign-law conviction: with
        // t1=1000 t2=1150 oneWay=150 the classical theta is 0, while the
        // pre-ruling `t2 - t1 + oneWay` form reports 300 — a full rtt of
        // lead. SPEC §5 ruling S-syncplay-01.
        $sync = new TimeSync(static fn (): int => 1000);
        $sync->addSample(1000, 1150, 1150, 1300);

        self::assertSame(0, $sync->getOffset(), 'offset = t2 - t1 - oneWay (adding it to local time yields server time)');
    }

    // ------------------------------------------------------------------
    // Aggregate vectors (SPEC.md §5): exact window arithmetic.
    // ------------------------------------------------------------------

    public function testAggregateCrushVector(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);

        // Offsets (100, 110, 90, 105, 95) over RTTs (200, 100, 400, 50, 250).
        foreach (
            [
            [10000, 10200, 10200, 10200],
            [11000, 11160, 11160, 11100],
            [12000, 12290, 12290, 12400],
            [13000, 13130, 13130, 13050],
            [14000, 14220, 14220, 14250],
            ] as [$t1, $t2, $t3, $t4]
        ) {
            self::assertTrue($sync->addSample($t1, $t2, $t3, $t4));
        }

        // Weight sum 0.0415; weighted sum 4.305; 4.305 / 0.0415 = 103.73
        // -> 104. The server twin's legacy max(1, weightSum) divisor froze
        // at 1 for realistic RTTs and reported the raw weighted SUM instead
        // — the "offset crush" this law retires (a crushed port reads 4).
        self::assertSame(104, $sync->getOffset(), 'weighted mean over the REAL weight sum, never max(1, weightSum)');

        // Mean of rtt/2 over the five rows is exactly 100.
        self::assertSame(100, $sync->getLatency());

        // Population variance of (100, 110, 90, 105, 95) is exactly 50 —
        // the threshold is STRICT (`variance < 50`), so this window is NOT
        // stable. An inclusive comparison would call it stable.
        self::assertFalse($sync->isStable(), 'variance == STABILITY_VARIANCE_THRESHOLD is rejected, not accepted');
    }

    public function testAggregateSliceVector(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);

        foreach (
            [
            // 6th sample beyond the OFFSET_SAMPLE_COUNT window — an outlier
            // from before the window must be invisible to every aggregate.
            [9000, 19499, 19499, 10000],
            [15000, 15220, 15220, 15200],
            [16000, 16171, 16171, 16100],
            [17000, 17319, 17319, 17400],
            [18000, 18145, 18145, 18050],
            [19000, 19245, 19245, 19250],
            ] as [$t1, $t2, $t3, $t4]
        ) {
            self::assertTrue($sync->addSample($t1, $t2, $t3, $t4));
        }

        self::assertSame(6, $sync->getSampleCount());
        self::assertSame(120, $sync->getOffset(), 'the stale 9999-offset sample is outside the last-5 window');
        self::assertSame(100, $sync->getLatency());
        self::assertTrue($sync->isStable(), 'five in-window samples (120,121,119,120,120): variance 0.4 < 50');
    }

    public function testAggregateOddVector(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);

        foreach (
            [
            [20000, 20200, 20200, 20201],
            [21000, 21159, 21159, 21099],
            [22000, 22290, 22290, 22401],
            [23000, 23130, 23130, 23051],
            [24000, 24220, 24220, 24251],
            ] as [$t1, $t2, $t3, $t4]
        ) {
            self::assertTrue($sync->addSample($t1, $t2, $t3, $t4));
        }

        // RTTs are odd (201, 99, 401, 51, 251): oneWay = trunc(rtt/2) halves
        // each DOWN (100, 49, 200, 25, 125), yielding offsets
        // (100, 110, 90, 105, 95). The integer-halving law then lands the
        // weighted mean at 104. A port that kept the half-ms (100.5, 49.5,
        // 200.5, 25.5, 125.5) computes offsets (99.5, 109.5, 89.5, 104.5,
        // 94.5) and reads 103.24 -> 103, not 104.
        self::assertSame(104, $sync->getOffset(), 'oneWay = trunc(rtt/2) integer-ms, every row');
        self::assertSame(100, $sync->getLatency());
        self::assertFalse($sync->isStable(), 'same offsets as the crush vector: variance 50 fails the strict bound');
    }

    // ------------------------------------------------------------------
    // Rounding law: the JS reference rounds with Math.round semantics —
    // floor(x + 0.5), i.e. halves round TOWARD POSITIVE INFINITY. PHP's
    // round() breaks ties away from zero and would report -120 where the
    // reference reports -119.
    // ------------------------------------------------------------------

    public function testOffsetRoundsHalfUpNotAwayFromZero(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);

        // rtt 1 on both rows (weight 1/max(1,1) = 1.0 EXACT in binary),
        // oneWay trunc(1/2) = 0, so t2 = -120/-119 yield offsets -120 and
        // -119 — the mean is exactly -119.5, the tie the two rounding rules
        // disagree on.
        self::assertTrue($sync->addSample(0, -120, -120, 1));
        self::assertTrue($sync->addSample(0, -119, -119, 1));

        self::assertSame(-119, $sync->getOffset(), 'Math.round = floor(x + 0.5): -119.5 rounds UP, not away from zero');
    }

    // ------------------------------------------------------------------
    // Rolling buffer: at most 2 * OFFSET_SAMPLE_COUNT samples retained.
    // ------------------------------------------------------------------

    public function testWindowRollsOverAtTwiceSampleCount(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);

        for ($i = 0; $i < 11; $i++) {
            self::assertTrue($sync->addSample(0, 100, 100, 0));
        }

        self::assertSame(10, $sync->getSampleCount());
    }

    public function testStabilityFloorNeedsSampleCountEvenWithZeroVariance(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);

        // Four identical-offset samples: variance 0, but the floor of
        // OFFSET_SAMPLE_COUNT is not met yet.
        for ($i = 0; $i < 4; $i++) {
            self::assertTrue($sync->addSample(0, 100, 100, 0));
        }
        self::assertFalse($sync->isStable());

        self::assertTrue($sync->addSample(0, 100, 100, 0));
        self::assertTrue($sync->isStable(), 'five zero-variance samples clear the bound');
    }

    // ------------------------------------------------------------------
    // Drift law: window slope, recomputed fresh, clamped [0.99, 1.01].
    // ------------------------------------------------------------------

    public function testDriftIsWindowSlopeOverwrittenNotCarried(): void
    {
        $clockMs = 1000;
        // [S-playback-05] intervals read the monotonic leg now; the scripted
        // twin keeps both clocks in lockstep so these window-slope vectors
        // measure exactly what they measured before the finding-013 rewire.
        $clock = static function () use (&$clockMs): int {
            return $clockMs;
        };
        $sync = new TimeSync($clock, $clock);

        // Window slope 1: theta 50 at t=1000 -> theta 100 at t=2000 (both
        // rtt 0; timestamps 1.0/2.0 are exact doubles). offsetDelta/timeDelta
        // = 50 / 1s -> rate 1 + 0.1*50/1000 = 1.005 (inside the clamp band).
        self::assertTrue($sync->addSample(0, 50, 50, 0)); // rtt 0, theta 50
        self::assertSame(1.0, $sync->getDriftRate(), 'one sample: no slope, rate untouched');

        $clockMs = 2000;
        self::assertTrue($sync->addSample(0, 100, 100, 0)); // rtt 0, theta 100
        self::assertEqualsWithDelta(1.005, $sync->getDriftRate(), 1e-12);

        // Window slope 2: theta 100 again at t=3000 -> window (50 @1.0s,
        // 100 @2.0s, 100 @3.0s): slope (100-50)/2s = 25 ms/s -> rate 1.0025.
        // An EMA carrying the previous 1.005 would read ~1.00475; the
        // carry-free window slope reads 1.0025.
        $clockMs = 3000;
        self::assertTrue($sync->addSample(0, 100, 100, 0)); // rtt 0, theta 100
        self::assertEqualsWithDelta(1.0025, $sync->getDriftRate(), 1e-12);
    }

    public function testDriftClampsToCeiling(): void
    {
        $clockMs = 1000;
        $clock = static function () use (&$clockMs): int {
            return $clockMs;
        };
        // [S-playback-05] monotonic twin: the clamp scenario steps wall AND
        // interval together, exactly as a real drift observation would.
        $sync = new TimeSync($clock, $clock);

        self::assertTrue($sync->addSample(0, 100, 100, 0)); // rtt 0, theta 100
        $clockMs = 2000; // one second later
        self::assertTrue($sync->addSample(0, 100200, 100200, 0)); // rtt 0, theta 100200

        // slope 100100 ms/s -> raw rate 11.01 -> clamped hard at DRIFT_RATE_MAX.
        self::assertSame(1.01, $sync->getDriftRate());
    }

    public function testDriftClampsToFloor(): void
    {
        $clockMs = 1000;
        $clock = static function () use (&$clockMs): int {
            return $clockMs;
        };
        // [S-playback-05] monotonic twin (see ceiling rotation).
        $sync = new TimeSync($clock, $clock);

        self::assertTrue($sync->addSample(0, 100, 100, 0)); // rtt 0, theta 100
        $clockMs = 2000;
        self::assertTrue($sync->addSample(0, -99900, -99900, 0)); // rtt 0, theta -99900

        // slope -100000 ms/s -> raw rate -9.0, far below 1 -> clamped at DRIFT_RATE_MIN.
        self::assertSame(0.99, $sync->getDriftRate());
    }

    public function testDriftIgnoresNonPositiveTimeDelta(): void
    {
        $clockMs = 1000;
        $clock = static function () use (&$clockMs): int {
            return $clockMs;
        };
        // [S-playback-05] the guard now reads the monotonic leg — an
        // un-advanced interval clock is exactly the non-positive case the
        // law defends.
        $sync = new TimeSync($clock, $clock);

        self::assertTrue($sync->addSample(0, 100, 100, 0));
        // Same timestamp on the second sample: timeDelta 0 -> the guard
        // returns without touching the rate (a zero-division would NaN it).
        self::assertTrue($sync->addSample(0, 500, 500, 0));

        self::assertSame(1.0, $sync->getDriftRate());
    }

    // ------------------------------------------------------------------
    // Adjusted position: offset-corrected elapsed time scaled by drift,
    // floored at zero elapsed (SPEC §5 MUST).
    // ------------------------------------------------------------------

    public function testGetAdjustedPositionAdvancesBySynchronizedElapsed(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);
        $sync->addSample(0, 100, 100, 0); // rtt 0 -> offset 100, drift untouched

        // serverTime at now-1000: synchronized now is 1000+100=1100, elapsed
        // 1100-0-... syncNow(1100) - serverTime(0) = 1100 -> position
        // 5000 + 1100 * 1.0 = 6100.
        self::assertSame(6100, $sync->getAdjustedPosition(5000, 0, 1000));
    }

    public function testGetAdjustedPositionFloorsNegativeElapsed(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);
        $sync->addSample(0, 100, 100, 0); // offset 100 -> syncNow 1100

        // serverTime 5000 is in the future for the synchronized clock:
        // elapsed clamps to 0 BEFORE drift, so the position holds — a
        // future-landing stamp must never rewind the playhead.
        self::assertSame(5000, $sync->getAdjustedPosition(5000, 5000, 1000));
    }

    // ------------------------------------------------------------------
    // Legacy service surface (SyncPlayService edits are forbidden — the
    // ported class must keep its exact call shapes).
    // ------------------------------------------------------------------

    public function testProcessPongFeedsTheQuadThroughTheInternalClock(): void
    {
        // t4 = 1300: quad (1000, 1150, 1150, 1300) — the zero-offset row of
        // the worked-example table, reached through the ping/pong adapter.
        $sync = new TimeSync(static fn (): int => 1300);
        $sync->processPong(1000, 1150);

        self::assertSame(0, $sync->getOffset());
        self::assertSame(150, $sync->getLatency());
        self::assertSame(1, $sync->getSampleCount());
    }

    public function testProcessPongDiscardsAStalePongBeyondTheRttCeiling(): void
    {
        // A pong whose round took longer than MAX_ACCEPTABLE_RTT is corrupt
        // by §5's admission law and must not poison the window.
        $sync = new TimeSync(static fn (): int => 3300);
        $sync->processPong(1000, 1150); // rtt 2300 > 1000 -> rejected

        self::assertSame(0, $sync->getSampleCount());
        self::assertSame(0, $sync->getOffset());
    }

    public function testGetSynchronizedTimeAddsTheOffsetToTheInternalClock(): void
    {
        $sync = new TimeSync(static fn (): int => 1300);
        $sync->processPong(1000, 1450); // rtt 300, oneWay 150, offset 300

        self::assertSame(1300 + 300, $sync->getSynchronizedTime());
    }

    public function testApplyDriftCorrectionIsPureServerTwinProjection(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);

        self::assertSame(1000, $sync->applyDriftCorrection(1000, 400));
        // Purity: the estimator is untouched — the pre-port jam-half form
        // mutated the offset here (finding phlix-console-once-040).
        self::assertSame(0, $sync->getSampleCount());
        self::assertSame(0, $sync->getOffset());
        self::assertSame(1.0, $sync->getDriftRate());
    }

    public function testNoArgConstructionUsesTheWallClock(): void
    {
        $sync = new TimeSync();

        self::assertSame(0, $sync->getOffset());
        self::assertSame(1.0, $sync->getDriftRate());
        self::assertNull($sync->getSampleAgeMs());
    }

    public function testGetStatusCarriesTheReferenceFiveKeys(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);
        $sync->addSample(0, 100, 100, 0);

        $status = $sync->getStatus();
        ksort($status);

        self::assertSame(['driftRate', 'isStable', 'latency', 'offset', 'sampleCount'], array_keys($status));
        self::assertSame(100, $status['offset']);
        self::assertSame(0, $status['latency']);
        self::assertSame(1.0, $status['driftRate']);
        self::assertFalse($status['isStable']);
        self::assertSame(1, $status['sampleCount']);
    }

    // ------------------------------------------------------------------
    // Sample-age accessor (intervals on the monotonic clock, ms out
    // [S-playback-05, finding phlix-console-playback-013]).
    // ------------------------------------------------------------------

    public function testGetSampleAgeMsMeasuresTheMonotonicInterval(): void
    {
        $clockMs = 1000;
        $clock = static function () use (&$clockMs): int {
            return $clockMs;
        };
        $sync = new TimeSync($clock, $clock);

        self::assertNull($sync->getSampleAgeMs(), 'empty window has no age');

        $sync->addSample(0, 100, 100, 0);
        $clockMs = 3000;
        self::assertSame(2000, $sync->getSampleAgeMs(), 'age is the monotonic elapsed since ingest');
    }

    public function testGetSampleAgeMsClampsBackwardClockStepsAtZero(): void
    {
        $clockMs = 5000;
        $clock = static function () use (&$clockMs): int {
            return $clockMs;
        };
        $sync = new TimeSync($clock, $clock);
        $sync->addSample(0, 100, 100, 0);
        $clockMs = 3000; // a scripted backward step must clamp at 0 (the max(0,..) arm)

        self::assertSame(0, $sync->getSampleAgeMs());
    }

    // ------------------------------------------------------------------
    // reset() — public void, post-S-console-once-33 shape (the generation
    // counters ride S-once-35; nothing is invented here).
    // ------------------------------------------------------------------

    public function testResetClearsWindowAndDrift(): void
    {
        $clockMs = 1000;
        $clock = static function () use (&$clockMs): int {
            return $clockMs;
        };
        // [S-playback-05] monotonic twin — the 1.01 clamp this test proves
        // needs a 1-second ADVANCE on the interval clock, the very input the
        // wall-only construction no longer feeds.
        $sync = new TimeSync($clock, $clock);

        $sync->addSample(0, 100, 100, 0);
        $clockMs = 2000;
        $sync->addSample(0, 100200, 100200, 0); // clamped drift 1.01
        self::assertSame(1.01, $sync->getDriftRate());

        $sync->reset();

        self::assertSame(0, $sync->getSampleCount());
        self::assertSame(0, $sync->getOffset());
        self::assertSame(0, $sync->getLatency());
        self::assertFalse($sync->isStable());
        self::assertSame(1.0, $sync->getDriftRate());
        self::assertNull($sync->getSampleAgeMs());
    }

    // ------------------------------------------------------------------
    // S-playback-05: admission honesty + the monotonic ping anchor
    // (findings phlix-console-playback-003 / -013).
    // ------------------------------------------------------------------

    public function testTenZeroZeroPongFramesLeaveTheEstimatorUntrained(): void
    {
        // The QA screen-repro from finding -003: ten time_pong frames whose
        // legs folded nulls to zero drove the pre-port window to a -8.977e11
        // offset while claiming isStable. Estimator leg: with no live stamp
        // pair an (0,0) pong falls back to the wall clock, so the round
        // measures an epoch-sized RTT and MAX_ACCEPTABLE_RTT rejects every
        // frame — the window never grows, the aggregates stay untrained.
        $sync = new TimeSync();

        for ($i = 0; $i < 10; $i++) {
            $sync->processPong(0, 0);
        }

        self::assertSame(0, $sync->getSampleCount(), 'no (0,0) frame may enter the window');
        self::assertSame(0, $sync->getOffset(), 'the offset stays untrained, never -8.977e11');
        self::assertFalse($sync->isStable(), 'stability cannot be claimed from rejected frames');
    }

    public function testStampPingAnchorsTheRoundTripAcrossAWallClockStep(): void
    {
        $wallMs = 1000;
        $monoMs = 0;
        $sync = new TimeSync(
            static function () use (&$wallMs): int {
                return $wallMs;
            },
            static function () use (&$monoMs): int {
                return $monoMs;
            }
        );

        $stamp = $sync->stampPing();
        self::assertSame(1000, $stamp, 'the wire stamp is the WALL clock (SPEC §4.5 epoch-ms form)');

        // An NTP step lands between ping and pong while the monotonic leg
        // says the round really took 120 ms.
        $wallMs = 1000 + 31_536_000_000; // +1 year
        $monoMs = 120;
        $sync->processPong($stamp, 2000);

        // Anchored quad (1000, 2000, 2000, 1120): rtt 120 -> oneWay 60 ->
        // offset 2000 - 1000 - 60. The pre-anchor code fed the stepped wall
        // straight through: rtt ~1 year -> rejected -> ZERO samples, which
        // is the red-first conviction this test carries for finding -013.
        self::assertSame(1, $sync->getSampleCount(), 'the anchored round survives a year-long wall step');
        self::assertSame(60, $sync->getLatency(), 'the latency is the MONOTONIC half-round, not the stepped wall');
        self::assertSame(940, $sync->getOffset(), 'the offset leg stays wall-referenced');

        // The pair is consumed once: a duplicate echo falls back to the
        // (stepped) wall clock and the admission law rejects it.
        $sync->processPong($stamp, 2000);
        self::assertSame(1, $sync->getSampleCount(), 'a repeated stamp cannot re-anchor a consumed pair');
    }

    public function testResetClearsThePendingPingAnchor(): void
    {
        $wallMs = 1000;
        $monoMs = 0;
        $sync = new TimeSync(
            static function () use (&$wallMs): int {
                return $wallMs;
            },
            static function () use (&$monoMs): int {
                return $monoMs;
            }
        );

        $stamp = $sync->stampPing();
        $sync->reset();

        // A straggler pong matching the discarded stamp must fall back to
        // the wall clock, not to the pre-reset pair: with the pair alive the
        // round would read 9000 ms (rejected), cleared it reads the honest
        // 300 and is accepted.
        $wallMs = 1300;
        $monoMs = 9000;
        $sync->processPong($stamp, 1150);

        self::assertSame(1, $sync->getSampleCount(), 'reset() dropped the pair, so the round fell back to the wall');
        self::assertSame(150, $sync->getLatency());
    }
}
