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
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use Workerman\Connection\AsyncTcpConnection;

/**
 * [S-playback-16] The leave door must land wherever the socket is.
 *
 * Before this step the REST leave ({@see ApiClient::leaveSyncPlayGroup()})
 * had zero callers: a leave while the reconnect ladder held the session —
 * or after exhaustion (S-playback-06) — cancelled only local timers while
 * the server kept the membership as a ghost member forever (finding
 * phlix-console-playback-004, QA R-005). These pins hold all three shapes:
 * connected leaves go out over the socket with NO extra REST call; dead-
 * socket leaves fall back to exactly one REST POST …/leave; and a service
 * that never joined touches nothing.
 */
final class SyncPlayLeaveRoomTest extends TestCase
{
    private const GROUP_ID = 'sp_cca927fbf4ba11f9';

    protected function setUp(): void
    {
        T::reset();
    }

    protected function tearDown(): void
    {
        T::reset();
    }

    public function testConnectedLeaveGoesOverTheSocketWithNoRestCall(): void
    {
        $harness = $this->createHarness();
        $harness['join']();
        $socket = $harness['connections'][0];
        $harness['connect']($socket);

        self::assertSame([30.0, 5.0], $harness['clock']->periodicDelays, 'a live room carries the 30s time-sync ping and the 5s position report [S-console-once-32]');

        $harness['service']->leaveRoom();

        self::assertFalse($harness['service']->isInRoom());
        $leave = json_decode((string) ($socket->sent[1] ?? ''), true);
        self::assertSame(
            SyncPlayDialect::TYPE_GROUP_LEAVE,
            $leave['type'] ?? null,
            'the goodbye frame rides the live socket'
        );
        self::assertSame(self::GROUP_ID, $leave['group_id'] ?? null);
        self::assertSame([30.0, 5.0], $harness['clock']->cancelledDelays, 'leave cancels the ping and the position report [S-console-once-32]');
        self::assertSame(0, $harness['clock']->pendingOneShotCount());
        self::assertSame([], $harness['clock']->pendingPeriodics, 'the timer count returns to baseline');
        self::assertSame(1, $socket->closeCalls);
        self::assertSame(1, $harness['transport']->requestCount(), 'a socket-carried leave must NOT also fire the REST fallback');
    }

    public function testLeaveWhileLadderArmedFallsBackToRestLeaveExactlyOnce(): void
    {
        $harness = $this->createHarness();
        $harness['join']();
        $socket = $harness['connections'][0];
        $harness['connect']($socket);

        // Drop the live socket: the ladder arms rung one and connected flips false.
        $harness['closeLive']();
        self::assertSame(1, $harness['clock']->pendingOneShotCount(), 'the drop armed exactly one reconnect rung');

        $harness['service']->leaveRoom();

        self::assertFalse($harness['service']->isInRoom());
        self::assertSame(0, $harness['clock']->pendingOneShotCount(), 'the intentional leave cancels the armed rung');
        self::assertSame([false], $harness['disconnects'], 'only the accidental drop echoed before the leave');

        $leave = $this->leaveRequest($harness['transport']);
        self::assertNotNull($leave, 'the dead socket must not swallow the goodbye');
        self::assertSame('POST', $leave['method']);
        self::assertStringEndsWith('/api/v1/syncplay/groups/' . rawurlencode(self::GROUP_ID) . '/leave', $leave['url']);
        self::assertStringNotContainsString('?token=', $leave['url'], 'the retired query carrier must not reappear on the fallback');
    }

    public function testLeaveBeforeTheDialCompletedFallsBackToRestLeave(): void
    {
        $harness = $this->createHarness();
        $harness['join']();
        // onWebSocketConnect never fires: the REST half resolved, the socket is still dialing.

        $harness['service']->leaveRoom();

        self::assertFalse($harness['service']->isInRoom());
        $socket = $harness['connections'][0];
        self::assertSame([], $socket->sent, 'no frame can ride a socket that never completed the handshake');
        self::assertSame(1, $socket->closeCalls, 'the abandoned dial is still closed out');

        $leave = $this->leaveRequest($harness['transport']);
        self::assertNotNull($leave, 'a mid-dial leave must reach the server over REST');
        self::assertStringEndsWith('/leave', $leave['url']);
    }

    public function testSendThrowingSocketFallsBackToRestLeave(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        // A dial whose WRITE path dies: every send throws after the handshake
        // (broken-pipe era). Mirrors the wire-shape harness's anonymous sink —
        // RecordingConnection is final, so this thrower lives here.
        $connection = new class extends AsyncTcpConnection {
            public bool $throwNow = false;

            /** @var list<string> */
            public array $sent = [];

            public int $closeCalls = 0;

            public function __construct()
            {
                // Skips parent — no socket, no DNS, no event loop.
            }

            public function send(mixed $sendBuffer, bool $raw = false): bool|null
            {
                if ($this->throwNow) {
                    throw new \RuntimeException('broken pipe');
                }

                $this->sent[] = (string) $sendBuffer;

                return true;
            }

            public function connect(): void
            {
            }

            public function close(mixed $data = null, bool $raw = false): void
            {
                $this->closeCalls++;
            }

            public function destroy(): void
            {
            }
        };

        $service = new SyncPlayService(new ApiClient('https://srv', $transport), $clock, static function (string $url) use ($connection): AsyncTcpConnection {
            return $connection;
        });

        $transport->json(200, self::joinEnvelope());
        $service->joinRoom(self::GROUP_ID)->then(null, static fn (): null => null);

        /** @var \Closure $onConnect */
        $onConnect = $connection->onWebSocketConnect;
        $onConnect($connection);

        // The room is live; NOW the write path dies.
        $connection->throwNow = true;

        $service->leaveRoom();

        self::assertFalse($service->isInRoom());
        $leave = $this->leaveRequest($transport);
        self::assertNotNull($leave, 'a thrown goodbye must be carried by the REST door');
        self::assertStringEndsWith('/leave', $leave['url']);
        self::assertSame(1, $connection->closeCalls, 'the thrown-through socket is still closed out');
    }

    public function testSendReturningFalseFallsBackToRestLeave(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        // A dial that accepts the handshake but drops the write: send() answers
        // false once the room is live (write-buffer-full era) — the goodbye never
        // left this process even though nothing threw. Same sink shape as the
        // thrower above; RecordingConnection is final, so it lives here too.
        $connection = new class extends AsyncTcpConnection {
            public bool $falseNow = false;

            /** @var list<string> */
            public array $sent = [];

            public int $closeCalls = 0;

            public function __construct()
            {
                // Skips parent — no socket, no DNS, no event loop.
            }

            public function send(mixed $sendBuffer, bool $raw = false): bool|null
            {
                if ($this->falseNow) {
                    return false;
                }

                $this->sent[] = (string) $sendBuffer;

                return true;
            }

            public function connect(): void
            {
            }

            public function close(mixed $data = null, bool $raw = false): void
            {
                $this->closeCalls++;
            }

            public function destroy(): void
            {
            }
        };

        $service = new SyncPlayService(new ApiClient('https://srv', $transport), $clock, static function (string $url) use ($connection): AsyncTcpConnection {
            return $connection;
        });

        $transport->json(200, self::joinEnvelope());
        $service->joinRoom(self::GROUP_ID)->then(null, static fn (): null => null);

        /** @var \Closure $onConnect */
        $onConnect = $connection->onWebSocketConnect;
        $onConnect($connection);

        // The room is live; NOW the write path starts answering false.
        $connection->falseNow = true;

        $service->leaveRoom();

        self::assertFalse($service->isInRoom());
        $leave = $this->leaveRequest($transport);
        self::assertNotNull($leave, 'a dropped goodbye (send() === false) must be carried by the REST door');
        self::assertStringEndsWith('/leave', $leave['url']);
        self::assertSame(2, $transport->requestCount(), 'join + exactly one REST goodbye, no more');
        self::assertSame(1, $connection->closeCalls, 'the false-returning socket is still closed out');
    }

    public function testLeaveWithoutRoomTouchesNothing(): void
    {
        $harness = $this->createHarness();

        $harness['service']->leaveRoom();

        self::assertFalse($harness['service']->isInRoom());
        self::assertSame(0, $harness['transport']->requestCount(), 'no session, no REST goodbye');
        self::assertSame(0, count($harness['connections']), 'no session, no socket ever dialed');
    }

    /**
     * [S-cononce-030, finding phlix-console-once-035] SPEC §10.1's
     * intended-membership latch rides the REAL doors: leaveRoom() disarms
     * before its group_leave ships, so an echo of the room just left that is
     * still in flight server-side is refused whole — zero writes, no
     * repaint — and every explicit join/create re-arms before its dispatch,
     * making the next fresh state adoptable again. The drop paths (onClose,
     * the dead ladder) never disarm: §10.2's recovery law makes the next
     * fresh group_state the only resume path, and it must adopt.
     */
    public function testPostLeaveEchoIsRefusedWholeAndTheNextJoinReArms(): void
    {
        $harness = $this->createHarness();
        $harness['join']();
        $socket = $harness['connections'][0];
        $harness['connect']($socket);

        $service = $harness['service'];
        $states = 0;
        $service->onGroupState(static function () use (&$states): void {
            $states++;
        });

        // Live room: a group_state adopts (position 4000 lands).
        $this->dispatchGroupState($service, 4000);
        self::assertSame(1, $states);
        self::assertSame(4000, $service->getPlaybackPosition());

        // Voluntary leave. The socket handlers are silenced by the teardown,
        // so the in-flight echo rides the receive path directly — the same
        // handleMessage the still-wired leg of a drop would drive.
        $service->leaveRoom();
        $echo = $this->captureErrorLog(static function () use ($service): void {
            (new \ReflectionMethod($service, 'handleMessage'))->invoke(
                $service,
                json_encode(self::groupStateFrame(99_000), JSON_THROW_ON_ERROR),
            );
        });

        self::assertStringContainsString('SyncPlay group_state refused after leave', $echo, 'the refusal is never dark (S-playback-02 law)');
        self::assertSame(1, $states, 'the refused echo fired no repaint');
        self::assertSame(0, $service->getPlaybackPosition(), 'leave cleared the room; the refused echo wrote nothing back');

        // The ONLY way back to adoption is an explicit join: re-armed at the
        // call site, the byte-identical frame is lawful again.
        $harness['join']();
        $socket2 = $harness['connections'][1];
        $harness['connect']($socket2);
        $this->dispatchGroupState($service, 99_000);
        self::assertSame(2, $states, 'the re-join re-armed the latch');
        self::assertSame(99_000, $service->getPlaybackPosition());
    }

    /**
     * The disarm rides the CALL, not the send: a goodbye whose write throws
     * (broken-pipe era) still leaves the latch disarmed — the caller asked to
     * leave either way, and an echo arriving behind a failed send is exactly
     * the class the latch exists to refuse.
     */
    public function testALeaveWithAThrowingGoodbyeStillDisarmsTheLatch(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        $connection = new class extends AsyncTcpConnection {
            public bool $throwNow = false;

            /** @var list<string> */
            public array $sent = [];

            public function __construct()
            {
                // Skips parent — no socket, no DNS, no event loop.
            }

            public function send(mixed $sendBuffer, bool $raw = false): bool|null
            {
                if ($this->throwNow) {
                    throw new \RuntimeException('broken pipe');
                }

                $this->sent[] = (string) $sendBuffer;

                return true;
            }

            public function connect(): void
            {
            }

            public function close(mixed $data = null, bool $raw = false): void
            {
            }

            public function destroy(): void
            {
            }
        };

        $service = new SyncPlayService(new ApiClient('https://srv', $transport), $clock, static function (string $url) use ($connection): AsyncTcpConnection {
            return $connection;
        });

        $transport->json(200, self::joinEnvelope());
        $service->joinRoom(self::GROUP_ID)->then(null, static fn (): null => null);
        /** @var \Closure $onConnect */
        $onConnect = $connection->onWebSocketConnect;
        $onConnect($connection);

        $connection->throwNow = true;
        $service->leaveRoom();

        $echo = $this->captureErrorLog(static function () use ($service): void {
            (new \ReflectionMethod($service, 'handleMessage'))->invoke(
                $service,
                json_encode(self::groupStateFrame(50_000), JSON_THROW_ON_ERROR),
            );
        });
        self::assertStringContainsString('SyncPlay group_state refused after leave', $echo, 'the thrown goodbye must not leave the latch armed');
        self::assertSame(0, $service->getPlaybackPosition(), 'the refused echo adopts nothing');
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function dispatchGroupState(SyncPlayService $service, int $position): void
    {
        $capture = $this->captureErrorLog(static function () use ($service, $position): void {
            (new \ReflectionMethod($service, 'handleMessage'))->invoke(
                $service,
                json_encode(self::groupStateFrame($position), JSON_THROW_ON_ERROR),
            );
        });
        self::assertSame('', $capture, 'an adopted state never touches the sink');
    }

    /**
     * @return array<string, mixed>
     */
    private static function groupStateFrame(int $position): array
    {
        return [
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => [
                'group_id' => self::GROUP_ID,
                'host_id' => 'member_host',
                'members' => ['member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true]],
                'playback_position' => $position,
            ],
        ];
    }

    /**
     * Run $body with error_log pointed at a scratch file and hand back what
     * it wrote (the ErrorLogSinkSanitizeProbeTest shape).
     */
    private function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-cononce-030-');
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

    /** @return array{method:string,url:string,headers:array<string,string>,body:string}|null */
    private function leaveRequest(FakeTransport $transport): ?array
    {
        foreach ($transport->requests as $request) {
            if (str_ends_with($request['url'], '/leave')) {
                return $request;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     service: SyncPlayService,
     *     clock: FakeClockLoop,
     *     transport: FakeTransport,
     *     connections: list<RecordingConnection>,
     *     disconnects: list<bool>,
     *     join: \Closure,
     *     connect: \Closure,
     *     closeLive: \Closure,
     * }
     */
    private function createHarness(): array
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        /** @var list<RecordingConnection> $connections */
        $connections = [];
        $service = new SyncPlayService(new ApiClient('https://srv', $transport), $clock, static function (string $url) use (&$connections): AsyncTcpConnection {
            $connection = new RecordingConnection();
            $connections[] = $connection;

            return $connection;
        });

        /** @var list<bool> $disconnects */
        $disconnects = [];
        $service->onDisconnect(static function (bool $wasReconnecting) use (&$disconnects): void {
            $disconnects[] = $wasReconnecting;
        });

        $join = static function () use ($transport, $service): void {
            $transport->json(200, self::joinEnvelope());

            $service->joinRoom(self::GROUP_ID)->then(null, static fn (): null => null);
        };

        $connect = static function (RecordingConnection $connection): void {
            /** @var \Closure $onConnect */
            $onConnect = $connection->onWebSocketConnect;
            $onConnect($connection);
        };

        $closeLive = static function () use (&$connections): void {
            /** @var AsyncTcpConnection $connection */
            $connection = end($connections);
            /** @var \Closure $onClose */
            $onClose = $connection->onClose;
            $onClose($connection);
        };

        return [
            'service' => $service,
            'clock' => $clock,
            'transport' => $transport,
            'connections' => &$connections,
            'disconnects' => &$disconnects,
            'join' => $join,
            'connect' => $connect,
            'closeLive' => $closeLive,
        ];
    }

    /** @return array<string, mixed> */
    private static function joinEnvelope(): array
    {
        return json_decode(<<<'JSON'
        {"success": true, "group": {"group_id": "sp_cca927fbf4ba11f9", "group_name": "Movie Night", "member_count": 1, "members": {"member_host": {"id": "member_host", "name": "Host One", "is_host": true, "joined_at": 1788300111}}, "host_id": "member_host", "current_media_id": null, "current_media_duration": 0, "playback_position": 0, "playback_state": "stopped", "queue": [], "created_at": 1788300111, "last_activity_at": 1788300111}}
        JSON, true, 512, JSON_THROW_ON_ERROR);
    }
}
