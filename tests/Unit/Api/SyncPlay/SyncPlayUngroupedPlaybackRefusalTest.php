<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use Phlix\Shared\Relay\SyncPlayDialect;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;

/**
 * SPEC LW-044 grouped-delivery law (finding phlix-console-once-011, step
 * S-cononce-011): the five syncplay_playback_* fan-outs (play/pause/seek/
 * sync/queue) are room-scoped — a client holding no group refuses them
 * WHOLE. Before this step the dispatch arms carried no session/currentRoom
 * check at all, and the class is reachable ungrouped: onError drops
 * `connected` while the onMessage closure stays wired until the
 * detachSocket ladder, so a post-leave in-flight (or forged) frame could
 * drive the local player and mint queue/overlay state for a room this
 * client is not in.
 *
 * The refusal is never dark (S-playback-02): the reason rides the
 * off-tty error_log sink. The LW-044 NAMED exceptions with honest
 * ungrouped producers — error, time_sync, time_pong, group_list, chat,
 * typing, host_elect, info — must keep processing outside a room, so
 * they are pinned here too; the in-room complements convict a guard that
 * over-reached into the live lane.
 *
 * Frames ride the real receive path (handleMessage via the reflection
 * seam the S-cononce-010 watermark pins established), on the same
 * FakeTransport/FakeClockLoop/RecordingConnection harness.
 */
final class SyncPlayUngroupedPlaybackRefusalTest extends TestCase
{
    private const ROOM = 'sp_lw044_room';

    private FakeTransport $transport;

    private FakeClockLoop $clock;

    /** @var list<RecordingConnection> */
    private array $connections = [];

    private SyncPlayService $service;

    /** @var list<SyncPlayPlaybackCommand> */
    private array $commands = [];

    private int $roomContextEvents = 0;

    private int $nudgeEvents = 0;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->clock = new FakeClockLoop();

        $this->service = new SyncPlayService(
            new ApiClient('https://srv.example', $this->transport),
            $this->clock,
            function (string $url): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $this->connections[] = $connection;

                return $connection;
            },
        );

        $this->commands = [];
        $this->roomContextEvents = 0;
        $this->nudgeEvents = 0;
        $this->service->onPlaybackCommand(function (SyncPlayPlaybackCommand $command): void {
            $this->commands[] = $command;
        });
        $this->service->onRoomContext(function (): void {
            $this->roomContextEvents++;
        });
        $this->service->onNudge(function (float $rate): void {
            $this->nudgeEvents++;
        });
    }

    // ---- harness plumbing ----------------------------------------------------

    private function join(string $roomId = self::ROOM): void
    {
        $this->transport->json(200, ['success' => true, 'group' => ['group_id' => $roomId]]);
        $this->service->joinRoom($roomId)->then(null, static fn (): null => null);

        self::assertSame($roomId, $this->service->getCurrentRoom()?->id, 'precondition: the join mirrored the room');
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
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function frame(string $type, array $extra = []): array
    {
        return ['type' => $type, 'protocol_version' => 1] + $extra;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function dispatch(array $frame): void
    {
        $handle = new \ReflectionMethod($this->service, 'handleMessage');
        $handle->invoke($this->service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    /**
     * Run $body with error_log pointed at a scratch file and hand back
     * everything it wrote (the sink-capture idiom of the 084 probe).
     */
    private function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-cononce011-');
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

    private function offsetOf(): float
    {
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($this->service);
        self::assertInstanceOf(\Phlix\Console\Api\SyncPlay\TimeSync::class, $timeSync);

        return $timeSync->getOffset();
    }

    // ---- refusal: the five room-scoped fan-outs outside a room ---------------

    public function testUngroupedPlaybackCommandsAreRefusedAndLogged(): void
    {
        self::assertFalse($this->service->isInRoom(), 'precondition: this client never joined');

        $sink = $this->captureErrorLog(function (): void {
            $this->dispatch($this->frame(SyncPlayDialect::TYPE_PLAYBACK_PLAY, ['position' => 4200]));
            $this->dispatch($this->frame(SyncPlayDialect::TYPE_PLAYBACK_PAUSE, ['position' => 4200]));
            $this->dispatch($this->frame(SyncPlayDialect::TYPE_PLAYBACK_SEEK, ['to_position' => 9000]));
        });

        self::assertSame([], $this->commands, 'an ungrouped client must drive its player with no room command');
        self::assertStringContainsString('refused without a current room', $sink, 'the refusal is logged, never dark');
        self::assertStringContainsString('syncplay_playback_play', $sink, 'the log names the refused type');
    }

    public function testUngroupedPlaybackSyncAndQueueAreRefusedWhole(): void
    {
        $sink = $this->captureErrorLog(function (): void {
            $this->dispatch($this->frame(SyncPlayDialect::TYPE_PLAYBACK_SYNC, [
                'position' => 9000,
                'is_playing' => true,
                'nudge' => ['suggested_rate' => 1.05],
            ]));
            $this->dispatch($this->frame(SyncPlayDialect::TYPE_PLAYBACK_QUEUE, [
                'queue' => [['media_id' => 'm1'], ['media_id' => 'm2'], ['media_id' => 'm3']],
            ]));
        });

        self::assertSame(0, $this->service->getPlaybackPosition(), 'a refused sync must fold no position');
        self::assertSame('stopped', $this->service->getPlaybackState(), 'a refused sync must fold no state');
        self::assertSame(1.0, $this->service->getPlaybackRate(), 'a refused nudge must move no rate');
        self::assertSame(0, $this->nudgeEvents, 'a refused nudge must reach no subscriber');
        self::assertSame(0, $this->service->getQueueCount(), 'a refused queue must mint no overlay depth');
        self::assertSame(0, $this->roomContextEvents, 'a refused frame must repaint nothing');
        self::assertStringContainsString('syncplay_playback_sync', $sink);
        self::assertStringContainsString('syncplay_playback_queue', $sink);
    }

    // ---- in-room complements: the guard must not over-reach -------------------

    public function testInRoomPlaybackCommandStillFlows(): void
    {
        $this->join();
        $this->connectLive();

        $this->dispatch($this->frame(SyncPlayDialect::TYPE_PLAYBACK_PAUSE, ['position' => 4200]));

        self::assertCount(1, $this->commands, 'a live room still obeys host commands');
        self::assertSame('pause', $this->commands[0]->type);
        self::assertSame(4200, $this->commands[0]->position);
    }

    public function testInRoomSyncAndQueueStillFlow(): void
    {
        $this->join();
        $this->connectLive();

        $this->dispatch($this->frame(SyncPlayDialect::TYPE_PLAYBACK_SYNC, [
            'position' => 5000,
            'is_playing' => false,
            'nudge' => ['suggested_rate' => 1.05],
        ]));
        $this->dispatch($this->frame(SyncPlayDialect::TYPE_PLAYBACK_QUEUE, [
            'queue' => [['media_id' => 'm1'], ['media_id' => 'm2']],
        ]));

        self::assertSame(5000, $this->service->getPlaybackPosition());
        self::assertSame('paused', $this->service->getPlaybackState());
        self::assertSame(2, $this->service->getQueueCount());
        self::assertSame(1, $this->nudgeEvents, 'the in-room nudge lane is untouched by the guard');
        self::assertSame(1.05, $this->service->getPlaybackRate());
    }

    // ---- LW-044 named exceptions keep their arms outside a room ---------------

    public function testErrorInfoHostElectArmsProcessWithoutRoom(): void
    {
        $errors = [];
        $this->service->onError(function (string $code, string $message) use (&$errors): void {
            $errors[] = [$code, $message];
        });
        $joined = 0;
        $this->service->onMemberJoined(function ($user) use (&$joined): void {
            $joined++;
        });
        $hostChanges = [];
        $this->service->onHostChanged(function (string $hostId) use (&$hostChanges): void {
            $hostChanges[] = $hostId;
        });

        $this->dispatch($this->frame(SyncPlayDialect::TYPE_ERROR, [
            'error_code' => 'NOT_IN_GROUP',
            'message' => 'Player is not in a group',
        ]));
        $this->dispatch($this->frame(SyncPlayDialect::TYPE_INFO, [
            'member_id' => 'peer-1',
            'member_name' => 'Peer One',
        ]));
        $this->dispatch($this->frame(SyncPlayDialect::TYPE_HOST_ELECT, [
            'elected_id' => 'peer-2',
        ]));

        self::assertSame(
            [['NOT_IN_GROUP', 'Player is not in a group']],
            $errors,
            'error has an honest ungrouped producer',
        );
        self::assertSame(1, $joined, 'the join announcement still rides outside a room (SPEC §4 named exception)');
        self::assertSame(['peer-2'], $hostChanges, 'host_elect stays live ungrouped (LW-047 fall-through)');
    }

    public function testChatTypingGroupListArmsProcessWithoutRoom(): void
    {
        $this->dispatch($this->frame(SyncPlayDialect::TYPE_CHAT_MESSAGE, [
            'member_id' => 'peer-1',
            'member_name' => 'Peer One',
            'message' => 'hello from the lobby',
        ]));
        $this->dispatch($this->frame(SyncPlayDialect::TYPE_CHAT_TYPING, [
            'member_id' => 'peer-1',
            'is_typing' => true,
        ]));
        $this->dispatch($this->frame(SyncPlayDialect::TYPE_GROUP_LIST, [
            'count' => 3,
        ]));

        self::assertSame(1, $this->service->getChatCount(), 'chat has honest ungrouped producers and still rides');
        self::assertSame(['peer-1'], $this->service->getTypingNames(), 'typing still rides outside a room');
        self::assertSame(3, $this->service->getGroupListCount(), 'group_list is browse-scoped, never room-scoped');
        self::assertSame(3, $this->roomContextEvents, 'each exception arm reached its handler');
    }

    public function testTimeSyncAndTimePongArmsProcessWithoutRoom(): void
    {
        // A pong is only evidence against the one outstanding ping — arm the
        // slot exactly as the 30s tick would (the S-console-once-35 shape the
        // wire tests already use), ungrouped: the clock lane must still flow.
        $stamp = (int) (microtime(true) * 1000);
        (new \ReflectionProperty(SyncPlayService::class, 'lastPingSendTime'))->setValue($this->service, $stamp);

        $this->dispatch($this->frame(SyncPlayDialect::TYPE_TIME_PONG, [
            'client_time' => $stamp,
            'server_time' => $stamp + 5000,
        ]));

        self::assertGreaterThan(4000.0, $this->offsetOf(), 'time_pong stays live outside a room');

        // A stable-attested :8097 advisory (seconds carrier, SPEC §4.5) must
        // move the clock too — same exception roster, ungrouped.
        $advisoryStamp = (int) (microtime(true) * 1000);
        $this->dispatch($this->frame(SyncPlayDialect::TYPE_TIME_SYNC, [
            'server_time' => intdiv($advisoryStamp + 7000, 1000),
            'offset_ms' => 7000,
            'latency_ms' => 20,
            'drift_rate' => 1.0,
            'is_stable' => true,
        ]));

        self::assertGreaterThan(4000.0, $this->offsetOf(), 'time_sync stays live outside a room');
    }
}
