<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SPEC §4 delivery-policy timestamp normalization at the DTO boundary
 * (finding phlix-console-once-044, step S-console-once-36).
 *
 * SyncPlayPlaybackCommand used to read `timestamp ?? server_time` straight
 * into an "milliseconds" field with no scale decision. The :8097 wire is
 * not uniform: playhead frames carry epoch-millisecond stamps, but the
 * legacy `server_time` spelling on some paths is epoch-SECONDS (the same
 * ambiguity SPEC §4 resolves at parse time, and the one once-34 already
 * pins for the time_sync advisory). A seconds-scale stamp stored as if it
 * were milliseconds is read by the §5 adjusted-position law as an elapsed
 * gap of ~1.7e12 ms — a fifty-five-year forward mis-seek on every adopted
 * command.
 *
 * SPEC §4 law, applied verbatim at this boundary:
 *  - raw >= 1e12                    → epoch-ms, trusted verbatim;
 *  - 1e9 <= raw < 4e9 (LW-050 band) → epoch-seconds, converted x1000;
 *  - any other finite stamp         → untrusted, lands in the same lane
 *    as absent (0), because the consumer treats 0 as "no as-of stamp"
 *    and adopts the position verbatim instead of injecting an epoch-scale
 *    elapsed term.
 *
 * Red before the cure by design: each dataset is exactly the value the
 * old raw pass-through would have kept.
 */
final class SyncPlayPlaybackCommandTimestampTest extends TestCase
{
    /**
     * @return array<string, array{0: int|string, 1: int}>
     */
    public static function stampScaleProvider(): array
    {
        return [
            'epoch-ms trusted verbatim' => [1_700_000_000_000, 1_700_000_000_000],
            'epoch-ms just over the floor' => [1_000_000_000_000, 1_000_000_000_000],
            'epoch-seconds converted x1000' => [1_700_000_000, 1_700_000_000_000],
            'epoch-seconds at the LW-050 floor' => [1_000_000_000, 1_000_000_000_000],
            'epoch-seconds at the LW-050 ceiling leg' => [3_999_999_999, 3_999_999_999_000],
            'junk band above seconds window is untrusted' => [5_000_000_000, 0],
            'relative ms uptime stamp is untrusted' => [123_456, 0],
            'zero is absent' => [0, 0],
            'negative is untrusted' => [-5_000, 0],
        ];
    }

    /**
     * @param int|string $raw     the wire value under `server_time`
     * @param int        $expected the normalized millisecond field
     */
    #[DataProvider('stampScaleProvider')]
    public function testServerTimeStampIsNormalizedByEpochMagnitudeLaw(int|string $raw, int $expected): void
    {
        $command = SyncPlayPlaybackCommand::fromArray([
            'type' => 'play',
            'position' => 30_000,
            'server_time' => $raw,
        ]);

        self::assertSame(
            $expected,
            $command->timestamp,
            'the DTO boundary applies the SPEC §4 epoch-magnitude rule — no seconds-scale value is ever stored as if it were milliseconds',
        );
    }

    public function testExplicitTimestampKeyGoesThroughTheSameLaw(): void
    {
        $command = SyncPlayPlaybackCommand::fromArray([
            'type' => 'seek',
            'to_position' => 60_000,
            'timestamp' => 1_700_000_000,
        ]);

        self::assertSame(1_700_000_000_000, $command->timestamp, 'the `timestamp` spelling is normalized identically to `server_time`');
        self::assertSame(60_000, $command->position, 'position is untouched — playhead frames are already milliseconds per SPEC §4');
    }

    public function testAbsentStampLandsInTheUntrustedLane(): void
    {
        $command = SyncPlayPlaybackCommand::fromArray(['type' => 'play', 'position' => 25_000]);

        self::assertSame(0, $command->timestamp, 'no stamp means 0, which the §5 consumer reads as "adopt verbatim"');
    }

    /**
     * The 55-year skew regression pin: feeding the seconds-scale stamp
     * through the §5 adjustment law with the OLD raw storage would add
     * (now_ms - 1_700_000_000) ms ≈ 1.78e12 ms of phantom elapsed time.
     * With the boundary fixed, the adjusted-position input is a true
     * millisecond instant and any sane clock-adjacent stamp yields at most
     * a few hundred ms of advance.
     */
    public function testSecondsLegFeedsTheAdjustedPositionWithoutEpochSkew(): void
    {
        // A :8097 seconds-scale stamp of 1_700_000_001 (epoch s) at a group
        // "now" of 1_700_000_001_500 ms is a same-instant ~0.5s-old snapshot.
        // The DTO must convert it to 1_700_000_001_000 ms (x1000), so the §5
        // elapsed is 500 ms and the 30_000 ms anchor advances to 30_500.
        // Reading the raw value as ms would put elapsed near 54 YEARS out.
        $nowMs = 1_700_000_001_500;
        $command = SyncPlayPlaybackCommand::fromArray([
            'type' => 'play',
            'position' => 30_000,
            'server_time' => 1_700_000_001,
        ]);

        self::assertSame(1_700_000_001_000, $command->timestamp, 'seconds stamp is normalized to ms at the boundary');

        $elapsed = max(0, $nowMs - $command->timestamp);
        $adjusted = (int) ($command->position + $elapsed);

        self::assertSame(30_500, $adjusted, 'a half-second-old seconds-scale stamp advances the playhead by 500 ms, not by fifty-four years');
        self::assertLessThan(60_000, $adjusted);
    }
}
