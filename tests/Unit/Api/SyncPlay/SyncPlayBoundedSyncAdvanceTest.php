<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use Phlix\Shared\Relay\SyncPlayDialect;
use PHPUnit\Framework\TestCase;

/**
 * SPEC §5 advance-law input contract (finding phlix-console-once-012,
 * step S-cononce-012): the playback_sync fold must BOUND its correction
 * to the discontinuity the (position, server_time) pair actually explains.
 *
 * A `:8097`-seconds-arm stamp names the START of the second the position
 * was read, so `synchronizedNow - serverTime` is an upper bound inflated
 * by up to 999 ms per echo — the advance is floor-uncertain to ±1 s. A
 * correction no larger than that band plus the player's drift tolerance
 * cannot be told apart from the stamp's own inflation: the pair does not
 * explain it, and the consumer MUST drop it (error_log 'bounded drop')
 * rather than rubber-band the anchor forward. Beyond the band the jump is
 * explained and folds.
 *
 * The bound is deliberately coarse (arm-agnostic): the durable cure is
 * §4's producer-side same-instant fix (SPEC §5: "not a client-side
 * fudge"), and a correction inside the floor band is sub-tolerance noise
 * on either carrier — the hub's ms arm satisfies same-instant but an
 * advance this small still buys nothing the raw position does not.
 *
 * Before this step the fold applied `getAdjustedPlaybackPosition()`
 * verbatim on every trustworthy stamp — the inflated delta rode the
 * anchor AND the outbound reports, inviting the 0.9x server nudges that
 * pull the member back: sub-second correction churn of the class the law
 * exists to damp.
 *
 * The service's TimeSync runs on the real clock (no fake-wall seam here),
 * so the stamps are minted relative to `microtime`-ms: an unseeded
 * estimator has offset 0 and driftRate 1.0, and a seconds leg of
 * `intdiv(now - lead, 1000) * 1000` lands its elapsed in
 * [lead, lead + 999] — the band pins below are chosen with margin on both
 * sides of the ±(1000 + 2000) floor.
 */
final class SyncPlayBoundedSyncAdvanceTest extends TestCase
{
    /** The id the server adopts for this member via `your_id` (SPEC §4.1). */
    private const SELF_ID = 'member_bounded012';

    private const GROUP = 'sp_9a12bounded0001';

    /** Same-content echo position every leg starts from. */
    private const P = 400_000;

    /** Lead inside the floor band (1000 ms + 2000 ms tolerance): elapsed ∈ [1500, 2499+ε]. */
    private const WITHIN_LEAD_MS = 1_500;

    /** Lead beyond the floor band: elapsed ∈ [30000, 30999+ε]. */
    private const BEYOND_LEAD_MS = 30_000;

    private SyncPlayService $service;

    private FakeClockLoop $clock;

    private RecordingConnection $connection;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->clock = new FakeClockLoop();
        $connection = new RecordingConnection();
        $this->connection = $connection;
        $this->service = new SyncPlayService(
            new ApiClient('https://srv.example', $this->transport),
            $this->clock,
            static function (string $url) use ($connection): RecordingConnection {
                return $connection;
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function joinEnvelope(): array
    {
        return [
            'success' => true,
            'group' => [
                'group_id' => self::GROUP,
                'group_name' => 'Movie Night',
                'member_count' => 1,
                'members' => [
                    'member_host' => [
                        'id' => 'member_host',
                        'name' => 'Host One',
                        'is_host' => true,
                        'joined_at' => 1788300111,
                    ],
                ],
                'host_id' => 'member_host',
                'current_media_id' => null,
                'current_media_duration' => 0,
                'playback_position' => 0,
                'playback_state' => 'stopped',
                'queue' => [],
                'created_at' => 1788300111,
                'last_activity_at' => 1788300111,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function dispatch(array $frame): void
    {
        (new \ReflectionMethod($this->service, 'handleMessage'))
            ->invoke($this->service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    /** Join and adopt the server-assigned id, then dial (the re-anchor harness). */
    private function joinAndConnect(): void
    {
        $this->transport->json(200, self::joinEnvelope());
        $this->service->joinRoom(self::GROUP)->then(null, static fn (): null => null);

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'your_id' => self::SELF_ID,
            'group' => [
                'host_id' => 'member_host',
                'members' => [self::SELF_ID => ['id' => self::SELF_ID, 'name' => 'Drifter', 'is_host' => false]],
            ],
        ]);

        /** @var \Closure $onConnect */
        $onConnect = $this->connection->onWebSocketConnect;
        $onConnect($this->connection);
    }

    private function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * A :8097-shaped seconds-leg stamp whose x1000 normalization leaves
     * roughly $leadMs of elapsed time (never less, at most $leadMs + 999).
     */
    private function secondsStamp(int $leadMs): int
    {
        return intdiv($this->nowMs() - $leadMs, 1000);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function playbackSyncFrame(array $fields): array
    {
        return array_merge(['type' => SyncPlayDialect::TYPE_PLAYBACK_SYNC], $fields);
    }

    /**
     * Run $body with error_log pointed at a scratch file and hand back
     * everything it wrote (the sink-capture idiom of the 084 probe).
     */
    private function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-cononce012-');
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

    // ------------------------------------------------------------------
    // The within-floor drop (red at parent: the inflated delta folded).
    // ------------------------------------------------------------------

    public function testSecondsArmAdvanceWithinTheFloorHoldsTheRawPosition(): void
    {
        $this->joinAndConnect();

        $this->dispatch($this->playbackSyncFrame([
            'position' => self::P,
            'is_playing' => true,
            'server_time' => $this->secondsStamp(self::WITHIN_LEAD_MS),
        ]));

        self::assertSame(
            self::P,
            $this->service->getPlaybackPosition(),
            'SPEC §5: a :8097 advance inside the ±(1000 ms floor + tolerance) band is not '
            . 'explained by the pair — the correction is dropped and the raw position folds'
        );
    }

    public function testBoundedDropWritesItsNamedDiagnostic(): void
    {
        $this->joinAndConnect();

        $written = $this->captureErrorLog(function (): void {
            $this->dispatch($this->playbackSyncFrame([
                'position' => self::P,
                'is_playing' => true,
                'server_time' => $this->secondsStamp(self::WITHIN_LEAD_MS),
            ]));
        });

        self::assertStringContainsString(
            'bounded drop',
            $written,
            'the acceptance names the sink line: a skipped correction is logged, '
            . 'never silent (S-playback-02 dark-drop doctrine)'
        );
    }

    public function testWithinFloorDropKeepsTheStateAndNudgeLegs(): void
    {
        $this->joinAndConnect();

        $nudges = [];
        $this->service->onNudge(static function (float $rate) use (&$nudges): void {
            $nudges[] = $rate;
        });

        $frame = $this->playbackSyncFrame([
            'position' => self::P,
            'is_playing' => true,
            'server_time' => $this->secondsStamp(self::WITHIN_LEAD_MS),
        ]);
        $frame['nudge'] = ['suggested_rate' => 1.05, 'drift_ms' => 2400, 'direction' => 'behind'];
        $this->dispatch($frame);

        self::assertSame(
            self::P,
            $this->service->getPlaybackPosition(),
            'the drop bounds the POSITION correction only'
        );
        self::assertSame('playing', $this->service->getPlaybackState(), 'the state leg folds as always');
        self::assertSame([1.05], $nudges, 'the nudge leg is untouched by the position bound');
    }

    // ------------------------------------------------------------------
    // Two-sided pins: the bound must never over-reach the honest lanes.
    // ------------------------------------------------------------------

    public function testSecondsArmAdvanceBeyondTheFloorStillFolds(): void
    {
        $this->joinAndConnect();

        $written = $this->captureErrorLog(function (): void {
            $this->dispatch($this->playbackSyncFrame([
                'position' => self::P,
                'is_playing' => true,
                'server_time' => $this->secondsStamp(self::BEYOND_LEAD_MS),
            ]));
        });

        $anchor = $this->service->getPlaybackPosition();
        self::assertGreaterThanOrEqual(
            self::P + self::BEYOND_LEAD_MS,
            $anchor,
            'a 30 s jump is far past the ±1 s floor — the pair explains it and the advance applies'
        );
        self::assertLessThan(self::P + self::BEYOND_LEAD_MS + 2_000, $anchor);
        self::assertStringNotContainsString(
            'bounded drop',
            $written,
            'the justified advance must not be logged as a drop'
        );
    }

    public function testMsArmAdvanceWithinTheFloorIsHeldToo(): void
    {
        $this->joinAndConnect();

        $stampMs = $this->nowMs() - self::WITHIN_LEAD_MS;
        $written = $this->captureErrorLog(function () use ($stampMs): void {
            $this->dispatch($this->playbackSyncFrame([
                'position' => self::P,
                'is_playing' => true,
                'server_time' => $stampMs,
            ]));
        });

        self::assertSame(
            self::P,
            $this->service->getPlaybackPosition(),
            'the bound is the coarse floor the acceptance names, not an arm detector: a '
            . 'correction inside 1000 ms + tolerance is dropped on the ms carrier too (the '
            . 'durable cure is §4 producer-side)'
        );
        self::assertStringContainsString(
            'bounded drop',
            $written,
            'every real skip writes the diagnostic, whichever arm carried it'
        );
    }

    public function testPausedSecondsArmEchoHoldsVerbatimWithoutLogging(): void
    {
        $this->joinAndConnect();

        $written = $this->captureErrorLog(function (): void {
            $this->dispatch($this->playbackSyncFrame([
                'position' => self::P,
                'is_playing' => false,
                'server_time' => $this->secondsStamp(self::WITHIN_LEAD_MS),
            ]));
        });

        self::assertSame(
            self::P,
            $this->service->getPlaybackPosition(),
            'the playing gate already held this position verbatim before the bound existed'
        );
        self::assertStringNotContainsString(
            'bounded drop',
            $written,
            'no correction was attempted, so there is nothing to bound — the drop logs only real skips'
        );
    }
}
