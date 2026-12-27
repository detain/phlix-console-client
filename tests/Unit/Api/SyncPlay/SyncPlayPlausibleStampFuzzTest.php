<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayControlResult;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\TimeSync;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;

/**
 * S-playback-013 (findings phlix-console-playback-016/-017): implausible
 * `server_time` and `playback_position` stamps must die at the admission
 * boundary, never inside the arithmetic.
 *
 * Pre-fix the TIME_PONG leg was gated only by `is_int` plus the §5 RTT
 * sanity, and a group_state playhead only by `is_int` — so a buggy or
 * hostile producer's 1e18 / 2^62 stamp passed every gate:
 *  - the pong rode into the estimator and the weighted-mean offset left the
 *    int range, where computeOffset's `(int) floor()` is the UB truncation
 *    the finding names and the strict-typed `getSynchronizedTime(): int`
 *    TypeErrors into every stamping caller — the throw path ABOVE the pump
 *    (reportPosition and the play/pause/seek trio);
 *  - the position was adopted verbatim, the playhead consumer seeks the
 *    anchor past EOF, and the vendor clamps the target to the end of
 *    content — one frame force-ends the stream and poisons every later
 *    member-sourced elapsed delta.
 *
 * The cures pinned here:
 *  1. TIME_PONG admission adds an epoch-window band (local ± MAX_OFFSET_MS,
 *     10 years) before the estimator is touched;
 *  2. computeOffset clamps the aggregate into ± MAX_OFFSET_MS as the
 *     estimator's last line (reachable through any lane that bypasses 1);
 *  3. group_state `playback_position` outside [0, duration+slack) — or
 *     above the epoch-ms ceiling while duration is unknown — folds to 0;
 *  4. the playback_sync / command-DTO stamp normalization gained the
 *     matching EPOCH_MS_CEIL so a wild epoch-scale value lands in the same
 *     untrusted lane as junk (verbatim fold, no interpolation).
 */
final class SyncPlayPlausibleStampFuzzTest extends TestCase
{
    private const GROUP = 'sp_cca927fbf4ba11f9';

    /** The finding's headline shapes: 1e18 and 2^62. */
    private const WILD_1E18 = 1_000_000_000_000_000_000;

    private const WILD_2P62 = 4_611_686_018_427_387_904;

    private SyncPlayService $service;

    private FakeClockLoop $clock;

    private FakeTransport $transport;

    /** @var list<RecordingConnection> */
    private array $connections = [];

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->clock = new FakeClockLoop();
        $this->connections = [];

        $this->service = new SyncPlayService(
            new ApiClient('https://srv.example', $this->transport),
            $this->clock,
            function (string $url): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $this->connections[] = $connection;

                return $connection;
            },
        );
    }

    // ---- harness plumbing (mirrors SyncPlayPongValidationTest) --------------

    private function join(): void
    {
        $this->transport->json(200, self::joinEnvelope());
        $this->service->joinRoom(self::GROUP)->then(null, static fn (): null => null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function joinEnvelope(): array
    {
        return json_decode(<<<'JSON'
        {
          "success": true,
          "group": {
            "group_id": "sp_cca927fbf4ba11f9",
            "group_name": "Movie Night",
            "member_count": 1,
            "members": {
              "member_host": {"id": "member_host", "name": "Host One", "is_host": true, "joined_at": 1788300111}
            },
            "host_id": "member_host",
            "current_media_id": null,
            "current_media_duration": 0,
            "playback_position": 0,
            "playback_state": "stopped",
            "queue": [],
            "created_at": 1788300111,
            "last_activity_at": 1788300111
          }
        }
        JSON, true, 512, JSON_THROW_ON_ERROR);
    }

    private function connectLive(): RecordingConnection
    {
        $connection = end($this->connections);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        /** @var \Closure $onConnect */
        $onConnect = $connection->onWebSocketConnect;
        $onConnect($connection);

        return $connection;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function dispatch(array $frame): void
    {
        (new \ReflectionMethod($this->service, 'handleMessage'))
            ->invoke($this->service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    private function timeSync(): TimeSync
    {
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($this->service);
        self::assertInstanceOf(TimeSync::class, $timeSync);

        return $timeSync;
    }

    private function outstandingSlot(): ?int
    {
        $slot = (new \ReflectionProperty(SyncPlayService::class, 'lastPingSendTime'))->getValue($this->service);
        self::assertTrue($slot === null || is_int($slot));

        return $slot;
    }

    /** Fire the 30s ping periodic and return the wire client_time it wrote. */
    private function firePingTick(): int
    {
        $timers = array_values(array_filter(
            $this->clock->pendingPeriodics,
            static fn ($timer): bool => $timer->getInterval() === 30.0,
        ));
        self::assertNotEmpty($timers, 'the ping periodic must be armed at the 30s cadence');

        $connection = end($this->connections);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        $before = count($connection->sent);

        ($timers[array_key_first($timers)]->getCallback())($timers[array_key_first($timers)]);

        self::assertCount($before + 1, $connection->sent, 'the tick must write exactly one frame');
        $decoded = json_decode((string) $connection->sent[$before], true);
        self::assertIsArray($decoded);
        self::assertSame(SyncPlayDialect::TYPE_TIME_PING, $decoded['type'] ?? null);
        self::assertIsInt($decoded['client_time'] ?? null);

        return $decoded['client_time'];
    }

    /** Seed one ACCEPTED sample through the honest round trip. */
    private function seedSample(): int
    {
        $stamp = $this->firePingTick();

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 5000,
        ]);
        self::assertSame(1, $this->timeSync()->getSampleCount(), 'precondition: the honest round trains the clock');

        return $stamp;
    }

    /** Adopt identity + host truth through the real GROUP_STATE path. */
    private function adoptHostIdentity(): void
    {
        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'your_id' => 'member_host',
            'group' => [
                'host_id' => 'member_host',
                'members' => ['member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true]],
            ],
        ]);
        self::assertTrue($this->service->isHost(), 'precondition: host truth adopted');
    }

    // ---- (1) TIME_PONG epoch-window band --------------------------------------

    /**
     * @return array<string, array{0: int}>
     */
    public static function wildPongStampProvider(): array
    {
        return [
            '1e18' => [self::WILD_1E18],
            '2^62' => [self::WILD_2P62],
            'PHP_INT_MAX' => [PHP_INT_MAX],
            'PHP_INT_MIN' => [PHP_INT_MIN],
        ];
    }

    #[DataProvider('wildPongStampProvider')]
    public function testPongWithEpochWildServerTimeIsRefusedWhole(int $wild): void
    {
        // The echo matches and the RTT gate would pass (t3 === t2, so the
        // server gap leg cancels) — pre-fix this exact frame entered the
        // window and the aggregate left the int range.
        $this->join();
        $this->connectLive();
        $stamp = $this->firePingTick();

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $wild,
        ]);

        self::assertSame(0, $this->timeSync()->getSampleCount(), 'a stamp >10y from the local clock has no honest producer — refused');
        self::assertSame(0, $this->timeSync()->getOffset(), 'the estimator stays untrained, never poisoned');
        self::assertNull($this->outstandingSlot(), 'the matched pong still frees its slot (reference ordering law)');
    }

    public function testHonestPongStillFlowsThroughTheBand(): void
    {
        // The band must not be a wall: the seeded +5s server lead (the shape
        // every other SyncPlay test uses) sails through.
        $this->join();
        $this->connectLive();
        $this->seedSample();

        self::assertGreaterThan(4000, $this->timeSync()->getOffset());
    }

    // ---- (2) the pump survives a poisoned-attempt stream ----------------------

    public function testNoTypeerrorThroughThePumpAfterWildPongFrames(): void
    {
        // Pre-fix conviction: the accepted wild stamp made
        // getSynchronizedTime():int overflow into a float return — the
        // strict_types TypeError that killed every stamping caller. With
        // the band, the wild frames are refused, the honest round trains
        // the clock, and every stamp leg below stays a finite int.
        $this->join();
        $this->connectLive();
        $this->adoptHostIdentity();

        foreach (self::wildPongStampProvider() as $case) {
            $stamp = $this->firePingTick();
            $this->dispatch([
                'type' => SyncPlayDialect::TYPE_TIME_PONG,
                'client_time' => $stamp,
                'server_time' => $case[0],
            ]);
            // Then an honest round on a fresh ping: the clock keeps training
            // sample by sample — the wild frames added nothing.
            $stamp = $this->firePingTick();
            $this->dispatch([
                'type' => SyncPlayDialect::TYPE_TIME_PONG,
                'client_time' => $stamp,
                'server_time' => $stamp + 5000,
            ]);
        }
        self::assertSame(
            count(self::wildPongStampProvider()),
            $this->timeSync()->getSampleCount(),
            'exactly one accepted sample per wild-case round — the wild pongs never entered the window',
        );

        $localMs = $this->timeSync()->nowMs();

        // The report + command trio are the finding's stamping callers.
        self::assertTrue($this->service->reportPosition(30_000, true), 'the report leg reaches the socket');
        self::assertSame(SyncPlayControlResult::SENT, $this->service->sendPlay(30_000));
        self::assertSame(SyncPlayControlResult::SENT, $this->service->sendPause(30_000));
        self::assertSame(SyncPlayControlResult::SENT, $this->service->sendSeek(100, 30_000));
        $adjusted = $this->service->getAdjustedPlaybackPosition(30_000, $localMs - 1000);

        self::assertIsInt($adjusted);
        $synchronized = null;
        $connection = end($this->connections);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        foreach ($connection->sent as $raw) {
            $frame = json_decode((string) $raw, true);
            if (!is_array($frame) || !array_key_exists('server_time', $frame)) {
                continue;
            }
            self::assertIsInt($frame['server_time'], 'every stamped frame carries an int, never a float-overflow TypeError');
            self::assertLessThan(
                TimeSync::MAX_OFFSET_MS + 60_000,
                abs($frame['server_time'] - $localMs),
                'the synchronized stamp stays within a decade of the local clock',
            );
            $synchronized = $frame['server_time'];
        }
        self::assertIsInt($synchronized, 'precondition: at least one stamped frame was written');
    }

    // ---- (3) computeOffset clamp — the estimator's last line -------------------

    public function testComputeOffsetClampsAWildWindowFromTheEstimatorSide(): void
    {
        // Bypasses the service band on purpose: the clamp must hold however
        // the sample got in (the advisory lane, a future caller). rtt 100
        // passes §5 admission, so the estimator itself must refuse to
        // aggregate past the plausibility bound.
        $sync = new TimeSync(static fn (): int => 1000);

        self::assertTrue($sync->addSample(0, PHP_INT_MAX, PHP_INT_MAX, 100), 'rtt is honest; only the stamp is wild');
        self::assertSame(TimeSync::MAX_OFFSET_MS, $sync->getOffset(), 'the aggregate clamps at the ±10y bound, never UB-truncates');
        self::assertSame(1000 + TimeSync::MAX_OFFSET_MS, $sync->getSynchronizedTime(), 'the int return stays in range — no TypeError');
    }

    public function testComputeOffsetClampsTheNegativeWildSide(): void
    {
        $sync = new TimeSync(static fn (): int => 1000);

        // PHP_INT_MIN - 0 - 50 OVERFLOWS the int into a float inside
        // addSample — exactly the value the (int) floor cast would truncate
        // without the clamp.
        self::assertTrue($sync->addSample(0, PHP_INT_MIN, PHP_INT_MIN, 100));
        self::assertSame(-TimeSync::MAX_OFFSET_MS, $sync->getOffset());
        self::assertSame(1000 - TimeSync::MAX_OFFSET_MS, $sync->getSynchronizedTime());
    }

    // ---- (4) group_state playback_position band --------------------------------

    /**
     * @return array<string, array{0: int}>
     */
    public static function wildPositionProvider(): array
    {
        return [
            '1e18' => [self::WILD_1E18],
            '2^62' => [self::WILD_2P62],
            'PHP_INT_MAX' => [PHP_INT_MAX],
            'negative' => [-5_000],
        ];
    }

    #[DataProvider('wildPositionProvider')]
    public function testGroupStateWildPositionFoldsToZero(int $wild): void
    {
        // The seek-to-EOF kill: an epoch-scale magnitude adopted verbatim is
        // a seek past the end of content, which the vendor clamps to EOF —
        // the stream force-ends on one frame. No honest playhead is measured
        // at these magnitudes, so the junk leg folds to 0 (top of content).
        // A merely over-duration anchor is a different class and CLAMPS to
        // the duration instead — see the clamp rows below (SPEC §4 state-
        // fold alignment, finding phlix-console-once-039, S-cononce-030).
        $this->join();
        $this->connectLive();

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => [
                'host_id' => 'member_host',
                'members' => [],
                'current_media_duration' => 600_000,
                'playback_position' => $wild,
            ],
        ]);

        self::assertSame(0, $this->service->getPlaybackPosition(), 'a junk magnitude or a negative leg folds to 0, never adopted');
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function positionClampProvider(): array
    {
        return [
            'just past the slack window clamps to duration' => [630_000, 600_000],
            'far past duration clamps to duration' => [5_000_000, 600_000],
            'negative clamps to the floor' => [-5_000, 0],
        ];
    }

    /**
     * SPEC §4 "State-fold alignment (LW-042)": the group_state fold applies
     * the position bounds with CLAMPS, not the old fold-to-zero. A beyond-
     * duration anchor lands at the end of content — honest UX where a
     * rewind to the top throws the member off the group anchor; the slack
     * window (report-cadence projection) is never painted onto the clamp.
     */
    #[DataProvider('positionClampProvider')]
    public function testGroupStatePositionClampsIntoZeroToDuration(int $sent, int $expected): void
    {
        $this->join();
        $this->connectLive();

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => [
                'host_id' => 'member_host',
                'members' => [],
                'current_media_duration' => 600_000,
                'playback_position' => $sent,
            ],
        ]);

        self::assertSame($expected, $this->service->getPlaybackPosition(), 'acceptance: a group_state position is clamped to [0, duration]');
    }

    public function testGroupStatePositionBeyondDurationButInsideSlackSurvives(): void
    {
        // The band must not reject honest overshoot: the server projects
        // the broadcast position ahead of the last sample by roughly a
        // report cadence, so duration+slack-1 is still an honest anchor.
        $this->join();
        $this->connectLive();

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => [
                'host_id' => 'member_host',
                'members' => [],
                'current_media_duration' => 600_000,
                'playback_position' => 629_999,
            ],
        ]);
        self::assertSame(629_999, $this->service->getPlaybackPosition(), 'inside the slack window the anchor is adopted verbatim');

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => [
                'host_id' => 'member_host',
                'members' => [],
                'current_media_duration' => 600_000,
                'playback_position' => 630_000,
            ],
        ]);
        self::assertSame(600_000, $this->service->getPlaybackPosition(), 'the upper bound is strict: [0, duration+slack); past it the fold CLAMPS to the duration (S-cononce-030), not to zero');
    }

    public function testGroupStateHonestPositionWithUnknownDurationSurvives(): void
    {
        // duration 0 (unknown) falls back to the absolute epoch-ms ceiling,
        // so a 12.5-hour content anchor is still honest.
        $this->join();
        $this->connectLive();

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => [
                'host_id' => 'member_host',
                'members' => [],
                'current_media_duration' => 0,
                'playback_position' => 45_000_000,
            ],
        ]);

        self::assertSame(45_000_000, $this->service->getPlaybackPosition(), 'no duration means no duration bound — only the epoch ceiling applies');
    }

    // ---- (5) the DTO / wire-stamp normalization gained its ceiling ------------

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function stampCeilingProvider(): array
    {
        return [
            'epoch-ms below the ceiling trusted verbatim' => [3_999_999_999_999, 3_999_999_999_999],
            'epoch-ms at the ceiling untrusted' => [4_000_000_000_000, 0],
            '1e18 untrusted' => [self::WILD_1E18, 0],
            '2^62 untrusted' => [self::WILD_2P62, 0],
            'PHP_INT_MAX untrusted' => [PHP_INT_MAX, 0],
        ];
    }

    #[DataProvider('stampCeilingProvider')]
    public function testCommandStampBandGainsTheEpochMsCeiling(int $raw, int $expected): void
    {
        // The floor-only band TRUSTED a wild epoch-scale stamp verbatim;
        // the ceiling puts it in the same untrusted lane as junk, so the
        // consumer adopts the position without interpolating against a
        // 1e18 as-of instant.
        $command = SyncPlayPlaybackCommand::fromArray([
            'type' => 'play',
            'position' => 30_000,
            'server_time' => $raw,
        ]);

        self::assertSame($expected, $command->timestamp);
        self::assertSame(30_000, $command->position, 'the position leg is untouched by the stamp gate');
    }
}
