<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\TimeSync;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;

/**
 * S-console-once-35 (SPEC §10.1, findings phlix-console-once-041/043):
 * TIME_PONG round-trip validation, disconnect hygiene, and ping pacing.
 *
 * The pre-fix handler accepted ANY integer-legged pong: a mismatched echo,
 * a legless straggler, or a full cross-generation arrival fed the estimator
 * directly, while the periodic ping re-stamped its slot every tick regardless
 * of whether the previous round had ever resolved — so a dropped pong wedged
 * the round forever against a counter that also doubled as the echo subject.
 * Disconnect left the clock, the room mirror, and the roster pointing at a
 * dead connection.
 *
 * The law now mirrors the @phlix/syncplay reference client: a pong counts
 * only against the ONE outstanding ping, echoed and in the current
 * connection generation; a matched pong frees the slot; ticks are suppressed
 * while a round is in flight, with the MAX_ACCEPTABLE_RTT loss escape and the
 * backward-clock-step escape; every socket teardown bumps the generation,
 * resets the estimator, and invalidates the room/roster until a fresh
 * GROUP_STATE repopulates them.
 *
 * Stamps are never synthesized here: the outstanding client_time is read out
 * of the bytes the production tick wrote to the socket.
 */
final class SyncPlayPongValidationTest extends TestCase
{
    private const GROUP = 'sp_cca927fbf4ba11f9';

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

    // ---- harness plumbing ----------------------------------------------------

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
        self::assertTrue($slot === null || is_int($slot), 'the slot is null or an integer-ms stamp');

        return $slot;
    }

    private function setOutstandingSlot(?int $value): void
    {
        (new \ReflectionProperty(SyncPlayService::class, 'lastPingSendTime'))
            ->setValue($this->service, $value);
    }

    /**
     * Fire the 30s ping periodic. When the send is expected, return the
     * echoed client_time read from the LAST frame the tick wrote to the live
     * socket (production stamp — nothing synthesized). When the tick must be
     * suppressed, assert no new frame was written instead.
     */
    private function firePingTick(bool $expectSend = true): ?int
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

        if (!$expectSend) {
            self::assertCount($before, $connection->sent, 'a tick with a live round outstanding must write NOTHING');

            return null;
        }

        self::assertCount($before + 1, $connection->sent, 'the tick must end by writing exactly one frame');
        $decoded = json_decode((string) $connection->sent[$before], true);
        self::assertIsArray($decoded);
        self::assertSame(
            SyncPlayDialect::TYPE_TIME_PING,
            $decoded['type'] ?? null,
            'the written frame must be a time_ping'
        );
        self::assertIsInt($decoded['client_time'] ?? null, 'the ping must stamp an integer-ms client_time');

        return $decoded['client_time'];
    }

    /**
     * Seed one ACCEPTED sample through the honest round trip: production tick
     * → echo-matched pong. Returns the echoed stamp for follow-on frames.
     */
    private function seedSample(): int
    {
        $stamp = $this->firePingTick();
        self::assertIsInt($stamp);

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 5000,
        ]);
        self::assertSame(1, $this->timeSync()->getSampleCount(), 'the seeded round trip must land exactly one sample');

        return $stamp;
    }

    private function closeLive(): void
    {
        $connection = end($this->connections);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        /** @var \Closure $onClose */
        $onClose = $connection->onClose;
        $onClose($connection);
    }

    /**
     * Collect every PHP diagnostic raised while the callable runs.
     *
     * @param callable(): void $drive
     *
     * @return list<string>
     */
    private function collectDiagnostics(callable $drive): array
    {
        $diagnostics = [];
        set_error_handler(static function (int $severity, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;

            return true;
        });
        try {
            $drive();
        } finally {
            restore_error_handler();
        }

        return $diagnostics;
    }

    // ---- (a) echo validation: mismatched/absent drops the sample -------------

    public function testEchoMatchedPongIsTheOnlyShapeThatFeedsTheClock(): void
    {
        // Lane-flow complement (convicts a dead handler): the honest round
        // trip still lands its sample.
        $this->join();
        $this->connectLive();
        $stamp = $this->seedSample();

        self::assertGreaterThan(4000, $this->timeSync()->getOffset(), 'the fed clock carries the 5s server lead');
        self::assertNull($this->outstandingSlot(), 'a matched pong frees its slot');
    }

    public function testPongWithMismatchedEchoDropsTheSampleAndLeavesTheSlotAlive(): void
    {
        // Finding phlix-console-once-041: the old handler never compared the
        // echo to anything — the bogus pong below POISONED the clock, and no
        // genuine pong could ever be told apart from it.
        $this->join();
        $this->connectLive();
        $stamp = $this->firePingTick();
        self::assertIsInt($stamp);

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp + 7,
            'server_time' => $stamp + 5000,
        ]);

        self::assertSame(0, $this->timeSync()->getSampleCount(), 'a mismatched echo must drop the sample');
        self::assertSame(
            $stamp,
            $this->outstandingSlot(),
            'a refused pong must NOT consume the live slot — its genuine pong may still arrive'
        );

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 5000,
        ]);
        self::assertSame(1, $this->timeSync()->getSampleCount(), 'the real pong of the same round still counts');
        self::assertNull($this->outstandingSlot());
    }

    public function testPongWithoutEchoDropsTheSampleWithoutWarnings(): void
    {
        // Acceptance leg (a) absent-side + the playback-014 wire-boundary law
        // kept at the LIVE shape: the missing leg is read `?? null` before any
        // type test — no warning surface, no coerced-zero sample.
        $this->join();
        $this->connectLive();
        $stamp = $this->firePingTick();
        self::assertIsInt($stamp);

        $diagnostics = $this->collectDiagnostics(function () use ($stamp): void {
            $this->dispatch(['type' => SyncPlayDialect::TYPE_TIME_PONG, 'server_time' => $stamp + 40]);
        });

        self::assertSame([], $diagnostics, 'an echoless pong must never surface Undefined array key warnings');
        self::assertSame(0, $this->timeSync()->getSampleCount(), 'an echoless pong must drop the sample');
    }

    public function testPongWithNoOutstandingPingIsDropped(): void
    {
        // Pre-fix this exact frame — integer legs, no round behind it —
        // fed the estimator (the zero-slot guard read `int 0` as a stamp).
        $this->join();
        $this->connectLive();

        $nowMs = (int) (microtime(true) * 1000);
        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $nowMs - 40,
            'server_time' => $nowMs - 20,
        ]);

        self::assertSame(0, $this->timeSync()->getSampleCount(), 'a pong with no live round is evidence about nothing');
    }

    public function testMatchedPongFreesTheSlotEvenWhenServerTimeIsAbsent(): void
    {
        // Reference ordering law: the slot releases on MATCH, before the
        // server_time gate — a matched-but-short pong must not wedge pacing.
        $this->join();
        $this->connectLive();
        $stamp = $this->firePingTick();
        self::assertIsInt($stamp);

        $this->dispatch(['type' => SyncPlayDialect::TYPE_TIME_PONG, 'client_time' => $stamp]);

        self::assertSame(0, $this->timeSync()->getSampleCount(), 'the short pong still feeds nothing');
        self::assertNull($this->outstandingSlot(), 'the matched echo freed the slot despite the missing server leg');
        self::assertIsInt($this->firePingTick(), 'the next tick goes out immediately — no wedge until the loss escape');
    }

    // ---- generation counter ---------------------------------------------------

    public function testStragglerFromADeadGenerationIsRefusedEvenOnEchoCollision(): void
    {
        // The integer-ms collision the SPEC warns about: a straggler whose
        // echo EQUALS the live slot must still die at the epoch gate, and it
        // must not consume the slot (the real pong follows) nor move the clock.
        $this->join();
        $this->connectLive();
        $this->closeLive();
        $this->clock->fireNextOneShot();
        $this->connectLive();

        $stamp = $this->firePingTick();
        self::assertIsInt($stamp);

        // Force the collision shape: the outstanding slot was armed in the
        // PREVIOUS generation while its echo matches.
        (new \ReflectionProperty(SyncPlayService::class, 'pingEpoch'))
            ->setValue($this->service, -1);

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 5000,
        ]);

        self::assertSame(
            0,
            $this->timeSync()->getSampleCount(),
            'a cross-generation pong must be refused even when the echo matches'
        );
        self::assertSame(
            $stamp,
            $this->outstandingSlot(),
            'the epoch refusal leaves the live slot for its genuine pong'
        );

        // Re-arm the round in the CURRENT generation (the production tick
        // would set pingEpoch = connectionEpoch): the same echo now flows.
        $connectionEpoch = (new \ReflectionProperty(SyncPlayService::class, 'connectionEpoch'))
            ->getValue($this->service);
        (new \ReflectionProperty(SyncPlayService::class, 'pingEpoch'))
            ->setValue($this->service, $connectionEpoch);

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 5000,
        ]);
        self::assertSame(
            1,
            $this->timeSync()->getSampleCount(),
            'once the stamp is re-armed in the current generation the round flows'
        );
    }

    // ---- (c) ping pacing guard ------------------------------------------------

    public function testSecondPingIsSuppressedWhileOneIsOutstanding(): void
    {
        // Acceptance leg (c), the reference's timePingAllowed in flight arm.
        $this->join();
        $this->connectLive();

        $stamp = $this->firePingTick();
        self::assertIsInt($stamp);

        $this->firePingTick(false);
        $this->firePingTick(false);

        $connection = end($this->connections);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        self::assertSame(
            1,
            $this->countPingFrames($connection),
            'three ticks with one live round must write exactly one ping',
        );
    }

    public function testLostPingWindowEscapesThePacingGuard(): void
    {
        // An outstanding stamp older than MAX_ACCEPTABLE_RTT is treated as
        // LOST (its pong will never come) — pacing must not wedge forever.
        $this->join();
        $this->connectLive();
        $stamp = $this->firePingTick();
        self::assertIsInt($stamp);

        $this->setOutstandingSlot($stamp - TimeSync::MAX_ACCEPTABLE_RTT - 1);

        $replacement = $this->firePingTick();
        self::assertIsInt($replacement, 'the loss escape must let a fresh ping arm');
        self::assertGreaterThanOrEqual($stamp, $replacement, 'the new stamp is the current wall clock');
    }

    public function testBackwardClockStepDoesNotWedgePacing(): void
    {
        // Negative age (slot stamped in the "future" after a backward step)
        // lets the NEWEST send own the slot — verbatim reference arm.
        $this->join();
        $this->connectLive();
        $stamp = $this->firePingTick();
        self::assertIsInt($stamp);

        $this->setOutstandingSlot($stamp + 60_000);

        self::assertIsInt($this->firePingTick(), 'a future-dated stale slot must not silence every later tick');
    }

    private function countPingFrames(RecordingConnection $connection): int
    {
        $count = 0;
        foreach ($connection->sent as $raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && ($decoded['type'] ?? null) === SyncPlayDialect::TYPE_TIME_PING) {
                $count++;
            }
        }

        return $count;
    }

    // ---- (b) disconnect hygiene ------------------------------------------------

    public function testOnCloseResetsTheEstimatorAndInvalidatesRoomAndRoster(): void
    {
        // Acceptance leg (b): TimeSync::reset gains its first caller on the
        // socket-teardown path, and the room/roster mirror goes dark until a
        // fresh GROUP_STATE repopulates it.
        $this->join();
        $this->connectLive();

        // Adopt identity + host truth through the real GROUP_STATE path, then
        // seed one accepted sample through the real round trip.
        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'your_id' => 'member_self',
            'group' => [
                'host_id' => 'member_self',
                'members' => ['member_self' => ['id' => 'member_self', 'name' => 'Self', 'is_host' => true]],
            ],
        ]);
        self::assertTrue($this->service->isHost(), 'precondition: the ack adopted host truth');
        self::assertNotEmpty($this->service->getMembers(), 'precondition: the roster is populated');
        self::assertNotNull($this->service->getCurrentRoom(), 'precondition: the room mirror is populated');
        $this->seedSample();

        $this->closeLive();

        $timeSync = $this->timeSync();
        self::assertSame(0, $timeSync->getSampleCount(), 'onClose must clear every sample');
        self::assertSame(1.0, $timeSync->getDriftRate(), 'onClose must reset the drift rate');
        self::assertSame(0, $timeSync->getOffset(), 'onClose must zero the offset');
        self::assertNull($this->outstandingSlot(), 'onClose must drop the outstanding ping');
        self::assertNull($this->service->getCurrentRoom(), 'onClose must invalidate the room mirror');
        self::assertSame([], $this->service->getMembers(), 'onClose must invalidate the roster');
        self::assertFalse($this->service->isHost(), 'onClose must clear host truth');

        // Ladder law preserved: the session survives so the rung still re-joins
        // (the once-32 single-arm discipline keeps the ping timer ticking on
        // the NEW socket; the fresh generation validates its rounds).
        $this->clock->fireNextOneShot();
        $this->connectLive();
        $stamp = $this->firePingTick();
        self::assertIsInt($stamp, 'the surviving ping timer re-arms rounds on the new socket');
        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 5000,
        ]);
        self::assertSame(1, $timeSync->getSampleCount(), 'post-reconnect rounds belong to the new generation and flow');
    }

    public function testTimeSyncResetHasALiveCallerInTheService(): void
    {
        // Acceptance grep made executable: the reset() call site the finding
        // said never fired pre-fix (zero callers).
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/src/Api/SyncPlay/SyncPlayService.php');

        self::assertGreaterThanOrEqual(
            1,
            substr_count($source, '$this->timeSync->reset()'),
            'the service must actually call TimeSync::reset on its teardown path [S-console-once-35]',
        );
    }

    public function testIntentionalExitRunsTheSameHygieneAsSocketLoss(): void
    {
        // leaveRoom drives disconnectWebSocket, not onClose — the generation
        // boundary must exist on BOTH teardown paths or a rejoin on the same
        // instance inherits a stale clock.
        $this->join();
        $this->connectLive();
        $this->seedSample();

        $this->service->leaveRoom();

        self::assertSame(0, $this->timeSync()->getSampleCount(), 'leaving must not leave a live clock behind');
        self::assertNull($this->outstandingSlot(), 'leaving must drop any in-flight round');
        self::assertNull($this->service->getCurrentRoom(), 'leaving must invalidate the room mirror');
    }
}
