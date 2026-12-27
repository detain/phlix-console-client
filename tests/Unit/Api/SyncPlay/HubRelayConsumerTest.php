<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\SyncPlay\HubRelayConsumer;
use Phlix\Console\Api\SyncPlay\PendingPlayMediaCommand;
use Phlix\Console\Api\SyncPlay\WorkermanEventBridge;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Timer;

/**
 * Tests the hub-relay pending-command consumer (S298 — console half).
 *
 * Covers the parse boundary, the relay URL builder, and the dispatch point
 * (a delivered `pending_command` frame reaches the registered consumer
 * callback). The live-socket handshake is proven in the sandbox against the
 * real hub; these tests pin the pure logic without a socket.
 */
final class HubRelayConsumerTest extends TestCase
{
    protected function tearDown(): void
    {
        // Never leak the process-wide Timer facade onto other suites (the
        // auth-hint pin installs it; same discipline as
        // ReconnectBackoffLawTest).
        (new ReflectionProperty(Timer::class, 'event'))->setValue(null, null);
        parent::tearDown();
    }

    // ---- parsePendingCommandFrame -----------------------------------------

    public function testParsesValidPendingPlayMediaFrame(): void
    {
        $raw = json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv-123',
            'media_id' => 'media-456',
            'title' => 'Inception',
            'issued_at' => 1750000000,
            'source' => 'alexa',
        ], JSON_THROW_ON_ERROR);

        $command = HubRelayConsumer::parsePendingCommandFrame($raw);

        $this->assertInstanceOf(PendingPlayMediaCommand::class, $command);
        $this->assertSame('srv-123', $command->serverId);
        $this->assertSame('media-456', $command->mediaId);
        $this->assertSame('Inception', $command->title);
        $this->assertSame(1750000000, $command->issuedAt);
        $this->assertSame('alexa', $command->source);
    }

    public function testParseRejectsInvalidJson(): void
    {
        $this->assertNull(HubRelayConsumer::parsePendingCommandFrame('{not json'));
    }

    public function testParseRejectsNonObjectJson(): void
    {
        $this->assertNull(HubRelayConsumer::parsePendingCommandFrame('"just a string"'));
        $this->assertNull(HubRelayConsumer::parsePendingCommandFrame('[1,2,3]'));
    }

    public function testParseRejectsUnknownFrameType(): void
    {
        $raw = json_encode([
            'type' => 'room_state',
            'command' => 'play_media',
            'server_id' => 'srv',
            'media_id' => 'm',
            'title' => 'T',
        ], JSON_THROW_ON_ERROR);

        $this->assertNull(HubRelayConsumer::parsePendingCommandFrame($raw));
    }

    public function testParseRejectsNonPlayMediaCommand(): void
    {
        $raw = json_encode([
            'type' => 'pending_command',
            'command' => 'resume',
            'server_id' => 'srv',
            'media_id' => 'm',
            'title' => 'T',
        ], JSON_THROW_ON_ERROR);

        $this->assertNull(HubRelayConsumer::parsePendingCommandFrame($raw));
    }

    public function testParseRejectsMissingOrEmptyRequiredFields(): void
    {
        $base = [
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv',
            'media_id' => 'm',
            'title' => 'T',
        ];

        foreach (['server_id', 'media_id', 'title'] as $field) {
            $without = $base;
            unset($without[$field]);
            $this->assertNull(
                HubRelayConsumer::parsePendingCommandFrame(json_encode($without, JSON_THROW_ON_ERROR)),
                "frame without {$field} must be rejected",
            );

            $empty = $base;
            $empty[$field] = '';
            $this->assertNull(
                HubRelayConsumer::parsePendingCommandFrame(json_encode($empty, JSON_THROW_ON_ERROR)),
                "frame with empty {$field} must be rejected",
            );
        }
    }

    public function testParseRejectsMissingOrNonIntIssuedAt(): void
    {
        $base = [
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv',
            'media_id' => 'm',
            'title' => 'T',
        ];

        $without = [
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv',
            'media_id' => 'm',
            'title' => 'T',
        ];
        $this->assertNull(
            HubRelayConsumer::parsePendingCommandFrame(json_encode($without, JSON_THROW_ON_ERROR)),
            'frame without issued_at must be rejected',
        );

        $nonInt = $base;
        $nonInt['issued_at'] = 'yesterday';
        $this->assertNull(
            HubRelayConsumer::parsePendingCommandFrame(json_encode($nonInt, JSON_THROW_ON_ERROR)),
            'frame with non-int issued_at must be rejected',
        );
    }

    public function testParseDefaultsMissingSourceToUnknown(): void
    {
        $raw = json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv',
            'media_id' => 'm',
            'title' => 'T',
            'issued_at' => 1750000000,
        ], JSON_THROW_ON_ERROR);

        $command = HubRelayConsumer::parsePendingCommandFrame($raw);

        $this->assertInstanceOf(PendingPlayMediaCommand::class, $command);
        $this->assertSame('unknown', $command->source);
    }

    // ---- buildRelayUrl ----------------------------------------------------

    public function testBuildRelayUrlUsesWsAndHonorsBasePort(): void
    {
        // S-playback-10 (phlix-console-playback-046): the base authority is
        // preserved — a hub mapping its relay to its own port stays
        // representable instead of silently losing the port to 8804.
        $this->assertSame(
            'ws://hub.example.com:8800/syncplay/srv-123',
            HubRelayConsumer::buildRelayUrl('http://hub.example.com:8800', 'srv-123'),
        );
    }

    public function testBuildRelayUrlUsesWssForHttpsOrigin(): void
    {
        $this->assertSame(
            'wss://hub.example.com:8804/syncplay/srv-123',
            HubRelayConsumer::buildRelayUrl('https://hub.example.com', 'srv-123'),
        );
    }

    public function testBuildRelayUrlEncodesServerId(): void
    {
        $this->assertSame(
            'ws://hub.example.com:8804/syncplay/srv%20a%2Fb',
            HubRelayConsumer::buildRelayUrl('http://hub.example.com', 'srv a/b'),
        );
    }

    public function testBuildRelayUrlThrowsOnHostlessBase(): void
    {
        // S-playback-10 (phlix-console-playback-046): the silent `localhost`
        // fallback dialed a live bearer token at the wrong machine with no
        // signal. Fail loud — parity with SyncPlayService's hostless throw.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Hub relay URL has no host');

        HubRelayConsumer::buildRelayUrl('not a url', 'srv-123');
    }

    // ---- dispatch point ---------------------------------------------------

    public function testHandleFrameDispatchesParsedCommandToConsumer(): void
    {
        $received = null;
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$received): void {
                $received = $command;
            },
        );

        $raw = json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv-123',
            'media_id' => 'media-456',
            'title' => 'Dune',
            // Fresh within STALE_COMMAND_HORIZON_SECONDS: ingestion drops
            // stale frames, so dispatch-path fixtures must carry live ones.
            'issued_at' => time(),
            'source' => 'alexa',
        ], JSON_THROW_ON_ERROR);

        $this->invokeHandleFrame($consumer, $raw);

        $this->assertInstanceOf(PendingPlayMediaCommand::class, $received);
        $this->assertSame('media-456', $received->mediaId);
        $this->assertSame('Dune', $received->title);
    }

    public function testHandleFrameDropsUnknownFrames(): void
    {
        $received = null;
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$received): void {
                $received = $command;
            },
        );

        $this->invokeHandleFrame($consumer, json_encode([
            'type' => 'room_state',
            'room' => 'x',
        ], JSON_THROW_ON_ERROR));
        $this->invokeHandleFrame($consumer, 'garbage');

        $this->assertNull($received);
    }

    public function testConsumerErrorDoesNotEscapeHandleFrame(): void
    {
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (): void {
                throw new \RuntimeException('consumer exploded');
            },
        );

        $raw = json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv-123',
            'media_id' => 'm',
            'title' => 'T',
            'issued_at' => time(),
        ], JSON_THROW_ON_ERROR);

        // Must not throw — the socket's message handler survives consumer errors.
        // The swallowed failure is error_log'd now (playback-021), so route
        // the expected line into a scratch sink to keep the test output clean.
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-hr-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $this->invokeHandleFrame($consumer, $raw);
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }
        unlink($logFile);
        $this->addToAssertionCount(1);
    }

    /**
     * phlix-console-playback-021: a throwing pending-command handler must not
     * fail dark. One line (class + message) reaches error_log — the
     * sanctioned off-tty sink the S-playback-01 boot redirect routes to the
     * app log dir — and the handler still does not escape (socket contract).
     */
    public function testHandlerThrowIsErrorLoggedThroughTheRecordingSink(): void
    {
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (): void {
                throw new \RuntimeException('loader exploded');
            },
        );

        $raw = json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv-123',
            'media_id' => 'm',
            'title' => 'T',
            'issued_at' => time(),
        ], JSON_THROW_ON_ERROR);

        $logFile = tempnam(sys_get_temp_dir(), 'phlix-hr-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $this->invokeHandleFrame($consumer, $raw);
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        self::assertStringContainsString('Hub relay pending-command handler error', $written);
        self::assertStringContainsString('RuntimeException', $written);
        self::assertStringContainsString('loader exploded', $written);
    }

    /**
     * phlix-console-playback-059: a well-formed frame whose issued_at is
     * older than the documented horizon is a replay, not an instruction, and
     * is dropped at ingestion. Inside the horizon it dispatches, and a
     * slightly future issued_at (clock skew) is deliberately NOT rejected —
     * the rule governs only the stale side. All cases carry margins so a
     * one-second `time()` tick cannot flip an assertion.
     */
    public function testStaleIssuedAtFrameIsDroppedBeyondTheDocumentedHorizon(): void
    {
        $received = [];
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$received): void {
                $received[] = $command->mediaId;
            },
        );

        $frame = static fn (int $issuedAt): string => (string) json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv-123',
            'media_id' => 'media-' . $issuedAt,
            'title' => 'T',
            'issued_at' => $issuedAt,
        ], JSON_THROW_ON_ERROR);

        $now = time();

        // Beyond the horizon: dropped as a stale replay (margin so a
        // time() tick between fixture build and ingestion cannot flip it).
        $this->invokeHandleFrame(
            $consumer,
            $frame($now - HubRelayConsumer::STALE_COMMAND_HORIZON_SECONDS - 5),
        );
        self::assertSame([], $received, 'a frame beyond the horizon must never dispatch');

        // Comfortably fresh: dispatches (the horizon is the documented
        // strict `>` boundary, so a few seconds of skew inside it cannot
        // flip the case).
        $this->invokeHandleFrame($consumer, $frame($now - 5));
        self::assertCount(1, $received);

        // Future issued_at (clock skew): dispatched, not rejected.
        $this->invokeHandleFrame($consumer, $frame($now + 10));
        self::assertCount(2, $received);
    }

    /**
     * phlix-console-playback-063 (pinned as shipped): the substring
     * pre-filter only ACCELERATES rejection — it never replaces validation.
     * A frame lacking the literal is dropped without the full decode; a
     * non-command frame that carries the token INCIDENTALLY (e.g. a
     * room_state title naming it) still faces the complete shape validation
     * and is still dropped. Genuine command frames carry the literal as
     * produced by the hub's json_encode and keep dispatching (pinned by
     * testHandleFrameDispatchesParsedCommandToConsumer).
     */
    public function testPrefilterSkipsDecodeOnlyForFramesThatCannotParse(): void
    {
        $received = [];
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$received): void {
                $received[] = $command;
            },
        );

        // No token anywhere: fast-skip path.
        $this->invokeHandleFrame($consumer, json_encode([
            'type' => 'room_state',
            'room' => 'x',
        ], JSON_THROW_ON_ERROR));
        $this->invokeHandleFrame($consumer, 'garbage');

        // Token present but only incidentally: passes the pre-filter, dies
        // at the full parse (wrong type, then wrong command) — the filter
        // does not make the parser blind.
        $this->invokeHandleFrame($consumer, json_encode([
            'type' => 'room_state',
            'name' => 'pending_command is not this frame',
        ], JSON_THROW_ON_ERROR));
        $this->invokeHandleFrame($consumer, json_encode([
            'type' => 'pending_command',
            'command' => 'resume',
        ], JSON_THROW_ON_ERROR));

        self::assertSame([], $received, 'no non-pending_command frame may reach the dispatch point');
    }

    public function testNotOpenWithoutSocket(): void
    {
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (): void {
            },
        );

        $this->assertFalse($consumer->isOpen());
    }

    // ---- dial-site handler contract -----------------------------------------

    /**
     * Defense-in-depth pin mirroring SyncPlayServiceTest::
     * testDialInstallsLoggingErrorHandlerOnTheConnection (22faf00): every dialed
     * relay connection carries a logging errorHandler, so a throwing user
     * callback is logged by ConnectionInterface::error()
     * (ConnectionInterface.php:174-186) instead of the default funnel routing to
     * Worker::stopAll(250) — which on the interactive bridge feeds the
     * safeEcho/feof(null) swallow (Worker.php:2427) and the c28395e pump
     * watchdog, draining the relay lane.
     */
    public function testDialInstallsLoggingErrorHandlerOnTheConnection(): void
    {
        $connection = new RecordingConnection();
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command): void {
            },
            connectionFactory: static fn (string $url): AsyncTcpConnection => $connection,
        );

        $consumer->open();

        self::assertIsCallable($connection->errorHandler, 'dial must install a per-connection errorHandler');

        $logFile = tempnam(sys_get_temp_dir(), 'phlix-eh-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            ($connection->errorHandler)(new \RuntimeException('handler bug'));
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        self::assertStringContainsString(
            'Hub relay WS callback error: handler bug',
            $written,
            'the installed handler logs, it never funnels',
        );
    }

    public function testSupersededSocketDoesNotDispatchLateFrames(): void
    {
        $received = [];
        $statuses = [];
        $connections = [new RecordingConnection(), new RecordingConnection()];
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$received): void {
                $received[] = $command;
            },
            connectionFactory: static function (string $url) use (&$connections): AsyncTcpConnection {
                return array_shift($connections);
            },
            onStatusChange: static function (string $status) use (&$statuses): void {
                $statuses[] = $status;
            },
        );

        $consumer->open();
        $reflection = new \ReflectionProperty($consumer, 'socket');
        $old = $reflection->getValue($consumer);
        self::assertInstanceOf(AsyncTcpConnection::class, $old);
        // A late echo can still hold the closures captured before the swap.
        $lateMessage = $old->onMessage;
        $lateConnect = $old->onWebSocketConnect;
        $lateClose = $old->onClose;
        self::assertIsCallable($lateMessage);
        self::assertIsCallable($lateConnect);
        self::assertIsCallable($lateClose);
        $consumer->open();

        self::assertNull($old->onConnect, 'superseded socket must have no connect handler');
        self::assertNull($old->onWebSocketConnect, 'superseded socket must have no websocket-connect handler');
        self::assertNull($old->onMessage, 'superseded socket must have no message handler');
        self::assertNull($old->onError);
        self::assertNull($old->onClose);

        $statusesBefore = $statuses;
        $lateConnect($old);
        $lateMessage($old, (string) json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'payload' => ['media_id' => 'late'],
        ]));
        $lateClose($old);

        self::assertFalse($consumer->isOpen(), 'a stale websocket-connect must not mark the new socket open');
        self::assertSame($statusesBefore, $statuses, 'a stale echo emits no status change');
        self::assertSame([], $received);
    }

    public function testOnErrorAcceptsMixedMessageLikeVendor(): void
    {
        $connection = new RecordingConnection();
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command): void {
            },
            connectionFactory: static fn (string $url): AsyncTcpConnection => $connection,
        );
        $consumer->open();

        self::assertIsCallable($connection->onError);
        ($connection->onError)($connection, 1, null);
        ($connection->onError)($connection, 2, ['x']);
        $this->addToAssertionCount(1);
    }

    /**
     * phlix-console-playback-051 (S-playback-043): the vendor callback shape
     * {@see SyncPlayService}'s own onError arm documents may deliver a
     * STRING code (a WebSocket close code arrives as text), and this class
     * runs under strict_types — an `int $code` parameter would TypeError
     * inside the pump for one late error echo. The handler takes
     * int|string; it uses nothing today, so the widened signature IS the
     * contract.
     */
    public function testOnErrorAcceptsStringCloseCodeLikeVendor(): void
    {
        $connection = new RecordingConnection();
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command): void {
            },
            connectionFactory: static fn (string $url): AsyncTcpConnection => $connection,
        );
        $consumer->open();

        self::assertIsCallable($connection->onError);

        // The string close code — the shape that TypeErrors an `int $code`
        // under strict_types — then the int shapes already pinned above.
        ($connection->onError)($connection, '1005', null);
        ($connection->onError)($connection, 0, 'x');
        $this->addToAssertionCount(1);
    }

    /**
     * phlix-console-playback-058 (S-playback-043): the freshness horizon was
     * one-sided, so a far-future `issued_at` passed it and churned the
     * dedupe window. A stamp beyond now + {@see
     * HubRelayConsumer::FUTURE_ISSUED_AT_GRACE_SECONDS} is now refused at
     * ingestion BEFORE the dedupe guard — the idempotence map never sees the
     * triple — while a slightly future stamp (hub/client clock skew inside
     * the grace) still dispatches (that skew case stays pinned by
     * testStaleIssuedAtFrameIsDroppedBeyondTheDocumentedHorizon). Scripted
     * clock (console-api-045): the offsets are stated numbers, never
     * wall-clock drift.
     */
    public function testFarFutureIssuedAtIsRefusedWithoutDedupeChurn(): void
    {
        $received = [];
        $now = 1_750_000_000;
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$received): void {
                $received[] = $command->mediaId;
            },
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $frame = static fn (int $issuedAt): string => (string) json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv-123',
            'media_id' => 'media-' . $issuedAt,
            'title' => 'T',
            'issued_at' => $issuedAt,
        ], JSON_THROW_ON_ERROR);

        // Beyond the grace: refused, and refused on every echo — no answer,
        // and no stamp in the dedupe map either (the churn the finding
        // convicted).
        $farFuture = $frame($now + HubRelayConsumer::FUTURE_ISSUED_AT_GRACE_SECONDS + 5);
        $this->invokeHandleFrame($consumer, $farFuture);
        $this->invokeHandleFrame($consumer, $farFuture);

        self::assertSame([], $received, 'a far-future issued_at must never dispatch');

        $map = new ReflectionProperty($consumer, 'answeredCommands');
        self::assertSame(
            0,
            $map->getValue($consumer)->size(),
            'a frame refused by the future ceiling must not stamp the dedupe window',
        );

        // Inside the grace: dispatched — the ceiling governs only the
        // far-future side, a few seconds of skew is normal.
        $this->invokeHandleFrame($consumer, $frame($now + HubRelayConsumer::FUTURE_ISSUED_AT_GRACE_SECONDS - 5));
        self::assertCount(1, $received, 'a stamp inside the grace is clock skew, not a forged future');
    }

    /**
     * phlix-console-playback-078 (S-playback-043): a throwing token provider
     * used to map to a null token in total silence, so the reconnect ladder
     * ticked invisibly and the terminal `exhausted` status said nothing
     * about auth. The catch arm now error_logs the class — one line, class
     * only (never the message, which can carry token material), sanitized
     * and length-bounded per console-playback-084 — so an exhausted ladder
     * carries an auth hint in the log. The ladder contract is unchanged:
     * the failure stays reconnectable, arming one rung on the Timer facade
     * without dialing.
     */
    public function testThrowingTokenProviderIsErrorLoggedWithTheClass(): void
    {
        $clock = new FakeClockLoop();
        Timer::init(new WorkermanEventBridge($clock));

        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static function (): ?string {
                throw new \RuntimeException('mint refused');
            },
            onPendingCommand: static function (): void {
            },
        );

        $logFile = tempnam(sys_get_temp_dir(), 'phlix-hr-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $consumer->open();
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        self::assertStringContainsString('Hub relay token provider error', $written);
        self::assertStringContainsString('RuntimeException', $written);
        self::assertStringNotContainsString(
            'mint refused',
            $written,
            'the provider message never reaches the sink — only the class',
        );
        self::assertSame(1, $clock->pendingOneShotCount(), 'the failure stays reconnectable: one rung armed');
    }

    /**
     * The ladder law, driven through the scheduler seam (finding
     * console-playback-030, step S-playback-024): the vendor ceiling
     * schedule 1s, 2s, 4s, 8s, 16s, one rung armed at a time, and a terminal
     * `exhausted` that arms nothing after the budget is spent. Before the
     * seam this path was reachable only by rewriting the process-wide
     * `Timer` facade's private event property; the rung timings were asserted
     * nowhere and the docblock promise beside them had no teeth.
     */
    public function testLadderArmsTheCeilingScheduleAndEndsInOneLoudExhausted(): void
    {
        $harness = $this->createLadderHarness();
        $harness['consumer']->open();

        self::assertCount(1, $harness['connections'], 'open() dialed the first socket');

        for ($rung = 1; $rung <= HubRelayConsumer::MAX_RECONNECT_ATTEMPTS; $rung++) {
            $this->closeSocket($harness['connections'][$rung - 1]);
            self::assertSame(
                1,
                $harness['pendingCount'](),
                sprintf('exactly one rung may be armed at a time (before firing rung %d)', $rung),
            );
            $harness['fireNext']();
            self::assertSame(
                $rung + 1,
                count($harness['connections']),
                sprintf('firing rung %d dialed the next socket', $rung),
            );
        }

        self::assertSame(
            [1.0, 2.0, 4.0, 8.0, 16.0],
            $harness['delays'],
            'the hub-relay ladder must double from 1.0s on the vendor ceiling schedule',
        );
        self::assertSame(0, $harness['pendingCount'](), 'every armed rung fired — none left pending');
        self::assertSame([], $harness['cancelled'], 'the natural ladder never cancels a rung');

        // Budget spent: the next drop is terminal, not a sixth rung.
        $this->closeSocket($harness['connections'][count($harness['connections']) - 1]);

        self::assertSame([1.0, 2.0, 4.0, 8.0, 16.0], $harness['delays'], 'exhaustion arms no sixth rung');
        self::assertSame(0, $harness['pendingCount'](), 'exhaustion leaves nothing armed to fire');
        self::assertSame(
            ['closed', 'exhausted'],
            array_slice($harness['statuses'], -2),
            'the terminal verdict is the last closed followed by exactly one exhausted',
        );
        self::assertSame(
            1,
            count(array_filter(
                $harness['statuses'],
                static fn (string $status): bool => $status === 'exhausted',
            )),
            'exhausted is emitted once for the whole ladder, never once per rung',
        );
    }

    /**
     * A measured open resets the budget, so the next failure waits 1.0s
     * again rather than resuming where the dead ladder left off — the
     * documented "calling open() again restarts the ladder from a fresh
     * budget" law, pinned on the rung timings the seam now exposes.
     */
    public function testSuccessfulReconnectResetsTheBudgetSoTheNextLadderStartsAtOneSecond(): void
    {
        $harness = $this->createLadderHarness();
        $harness['consumer']->open();

        $this->closeSocket($harness['connections'][0]);
        $harness['fireNext']();
        $this->closeSocket($harness['connections'][1]);
        $harness['fireNext']();

        self::assertCount(3, $harness['connections']);
        $successSocket = $harness['connections'][2];
        $onConnect = $successSocket->onWebSocketConnect;
        self::assertIsCallable($onConnect, 'the ladder dial installs the handshake handler');
        $onConnect($successSocket);

        self::assertContains('open', $harness['statuses'], 'the 101 is surfaced as open');
        self::assertSame([], $harness['cancelled'], 'a successful handshake cancels nothing');

        $this->closeSocket($successSocket);

        self::assertSame(
            [1.0, 2.0, 1.0],
            $harness['delays'],
            'the measured open reset the budget — the next failure waits 1.0s again',
        );
    }

    /**
     * `close()` must stop the ladder, not merely report that it did: the
     * armed rung is cancelled through the seam's own token, so no dial can
     * fire after the caller asked for the socket to stop. This is the law
     * the raw timer id made unobservable from a test.
     */
    public function testCloseCancelsTheArmedRungSoNothingDialsAfterwards(): void
    {
        $harness = $this->createLadderHarness();
        $harness['consumer']->open();

        $this->closeSocket($harness['connections'][0]);
        self::assertSame(1, $harness['pendingCount'](), 'the drop armed exactly one rung');

        $harness['consumer']->close();

        self::assertSame([1.0], $harness['cancelled'], 'close() cancels the outstanding rung');
        self::assertSame([1.0], $harness['cancelAttempts'], 'exactly one cancel was asked for — the live rung');
        self::assertSame(0, $harness['pendingCount'](), 'nothing is left armed after close()');
        self::assertFalse($harness['consumer']->isOpen());
        self::assertSame(
            'closed',
            $harness['statuses'][count($harness['statuses']) - 1],
            'the caller-initiated close is the last status the UI sees',
        );

        // The budget the rung had already spent is reset with the rest, so a
        // later open() starts a whole ladder rather than resuming a dead one.
        $harness['consumer']->open();
        $this->closeSocket($harness['connections'][count($harness['connections']) - 1]);

        self::assertSame(
            [1.0, 1.0],
            $harness['delays'],
            'the re-open restarted the ladder at 1.0s instead of resuming the cancelled rung',
        );
    }

    /**
     * A re-`open()` while a rung is armed must cancel it: two concurrent
     * ladders would dial twice. Pinned beside the close() arm because the
     * two share the seam's single cancel token.
     */
    public function testReopenCancelsTheArmedRungOfThePreviousLadder(): void
    {
        $harness = $this->createLadderHarness();
        $harness['consumer']->open();

        $this->closeSocket($harness['connections'][0]);
        self::assertSame(1, $harness['pendingCount']());

        $harness['consumer']->open();

        self::assertSame([1.0], $harness['cancelled'], 'a restart cancels the outstanding rung');
        self::assertSame(0, $harness['pendingCount'](), 'the cancelled rung is gone, not re-armed');
        self::assertCount(2, $harness['connections'], 'the restart dialed exactly one new socket');
        self::assertSame(
            [1.0],
            $harness['delays'],
            'the restart itself arms nothing — the new socket has not dropped yet',
        );
    }

    /**
     * S-playback-004's throw path, now reachable: a dial that throws
     * SYNCHRONOUSLY inside the ladder callback must be caught by the rung,
     * surface exactly one `exhausted` and one class-only log line, spend no
     * further rung, and leave the consumer alive enough that the caller's
     * next `open()` dials again. "Bridge alive" is the whole point of the
     * guard — the throw must not reach the pump the TUI runs on.
     */
    public function testThrowingDialInsideTheRungEndsTheLadderWithoutEscaping(): void
    {
        $dials = 0;
        $connections = [];
        $harness = $this->createLadderHarness(static function () use (&$dials, &$connections): AsyncTcpConnection {
            $dials++;
            if ($dials === 2) {
                throw new \RuntimeException('dial exploded');
            }
            $connection = new RecordingConnection();
            $connections[] = $connection;

            return $connection;
        });

        $harness['consumer']->open();
        self::assertCount(1, $connections, 'the initial dial built its socket');

        $this->closeSocket($connections[0]);
        self::assertSame(1, $harness['pendingCount'](), 'the drop armed rung 1');

        $logFile = tempnam(sys_get_temp_dir(), 'phlix-hr-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            // Must not throw: the rung is the boundary the guard was added at.
            $harness['fireNext']();
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        self::assertStringContainsString('Hub relay reconnect error: RuntimeException', $written);
        self::assertStringNotContainsString(
            'dial exploded',
            $written,
            'the message can carry the relay URL — only the class reaches the sink',
        );
        self::assertSame([1.0], $harness['delays'], 'the terminal rung spends no further budget');
        self::assertSame(0, $harness['pendingCount'](), 'the fired rung cleared its own cancel token');
        self::assertSame(
            ['reconnecting', 'exhausted'],
            array_slice($harness['statuses'], -2),
            'the rung announced its dial and the throw landed on the terminal status — '
            . 'the drop-arming reconnecting is the one before it',
        );
        self::assertSame(
            1,
            count(array_filter(
                $harness['statuses'],
                static fn (string $status): bool => $status === 'exhausted',
            )),
            'a throwing dial emits exactly one exhausted, never a second one per spent rung',
        );

        // The rung cleared its token before dialing, so the post-exhaustion
        // close has nothing to cancel — not even a stray ask against a dead
        // one-shot id, which in production would hand Timer::del() an
        // arbitrary number and could tear down an unrelated vendor timer.
        $harness['consumer']->close();
        self::assertSame(
            [],
            $harness['cancelAttempts'],
            'close() after a fired rung performs no cancel at all — the rung cleared its own token',
        );

        // Bridge alive: the caller restarts the whole ladder and it dials.
        $harness['consumer']->open();
        self::assertCount(2, $connections, 'open() after exhaustion dialed again');
        self::assertSame(
            'connecting',
            $harness['statuses'][count($harness['statuses']) - 1],
            'the restarted ladder reports its fresh dial',
        );
    }

    /**
     * The dedupe window driven the way production drives it: through the
     * socket's own onMessage wiring with a scripted clock, so the double
     * fan-out delivery of one voice command answers once and the same triple
     * re-admits after the window. The pure-logic leg lives in
     * HubRelayDedupeTest; this one pins that the LIVE handler chain —
     * identity guard, pre-filter, horizons, window, dispatch — agrees.
     */
    public function testDuplicateTripleOverTheLiveSocketAnswersOnceInsideTheWindow(): void
    {
        $now = 1_750_000_000;
        $received = [];
        $connection = new RecordingConnection();
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$received): void {
                $received[] = $command->mediaId;
            },
            connectionFactory: static fn (string $url): AsyncTcpConnection => $connection,
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $consumer->open();
        $onMessage = $connection->onMessage;
        self::assertIsCallable($onMessage, 'the dialed socket carries the message handler');

        $frame = (string) json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => 'srv-123',
            'media_id' => 'media-1',
            'title' => 'Dune',
            'issued_at' => $now,
            'source' => 'alexa',
        ], JSON_THROW_ON_ERROR);

        $onMessage($connection, $frame);
        $onMessage($connection, $frame);

        self::assertSame(
            ['media-1'],
            $received,
            'a double fan-out inside the window loads the title once',
        );

        $now += HubRelayConsumer::DUPLICATE_COMMAND_WINDOW_SECONDS + 5;
        $onMessage($connection, $frame);

        self::assertSame(
            ['media-1', 'media-1'],
            $received,
            'the same triple re-admits once the window has expired',
        );
    }

    /**
     * Invoke a stand-in socket's onClose exactly as Workerman would
     * (TcpConnection.php:1180 hands it the connection).
     */
    private function closeSocket(AsyncTcpConnection $connection): void
    {
        /** @var \Closure $onClose */
        $onClose = $connection->onClose;
        self::assertIsCallable($onClose, 'the dialed socket carries a close handler before the drop');
        $onClose($connection);
    }

    /**
     * Scripted scheduler + recording sockets for the ladder pins: every rung
     * arming is captured as a (delay, fire/cancel) pair, so the whole
     * reconnect ladder runs on stated numbers with no wall clock and no
     * process-wide `Timer` facade. The default arm of the seam — the real
     * facade — stays pinned by ReconnectBackoffLawTest and by
     * testThrowingTokenProviderIsErrorLoggedWithTheClass, both of which
     * construct the consumer WITHOUT a scheduler and read the rungs off a
     * bridge installed over the same fake loop.
     *
     * @return array{
     *     consumer: HubRelayConsumer,
     *     connections: list<RecordingConnection>,
     *     statuses: list<string>,
     *     delays: list<float>,
     *     cancelled: list<float>,
     *     cancelAttempts: list<float>,
     *     pendingCount: \Closure(): int,
     *     fireNext: \Closure(): void,
     * }
     */
    private function createLadderHarness(?\Closure $connectionFactory = null): array
    {
        /** @var list<RecordingConnection> $connections */
        $connections = [];
        /** @var list<string> $statuses */
        $statuses = [];
        /** @var list<float> $delays */
        $delays = [];
        /** @var list<float> $cancelled */
        $cancelled = [];
        /**
         * Every cancel the consumer ASKED for, live rung or not — the shape
         * that convicts a rung which forgets to clear its own token: firing a
         * rung must leave nothing behind for close() to cancel.
         *
         * @var list<float> $cancelAttempts
         */
        $cancelAttempts = [];
        /** @var array<int, \Closure(): void> $pending */
        $pending = [];
        $nextId = 0;

        $scheduler = static function (
            float $delay,
            \Closure $rung,
        ) use (
            &$pending,
            &$delays,
            &$cancelled,
            &$cancelAttempts,
            &$nextId,
        ): \Closure {
            $delays[] = $delay;
            $id = ++$nextId;
            $pending[$id] = $rung;

            return static function () use (&$pending, &$cancelled, &$cancelAttempts, $id, $delay): void {
                $cancelAttempts[] = $delay;
                if (!isset($pending[$id])) {
                    // Already fired: the ask is recorded, the cancel is not.
                    return;
                }
                unset($pending[$id]);
                $cancelled[] = $delay;
            };
        };

        $factory = $connectionFactory ?? static function () use (&$connections): AsyncTcpConnection {
            $connection = new RecordingConnection();
            $connections[] = $connection;

            return $connection;
        };

        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (): void {
            },
            onStatusChange: static function (string $status) use (&$statuses): void {
                $statuses[] = $status;
            },
            connectionFactory: $factory,
            scheduler: $scheduler,
        );

        $pendingCount = static function () use (&$pending): int {
            return count($pending);
        };
        $fireNext = static function () use (&$pending): void {
            $id = array_key_first($pending);
            if ($id === null) {
                throw new \LogicException('HubRelayConsumerTest: no armed rung to fire.');
            }
            $rung = $pending[$id];
            unset($pending[$id]);
            $rung();
        };

        return [
            'consumer' => $consumer,
            'connections' => &$connections,
            'statuses' => &$statuses,
            'delays' => &$delays,
            'cancelled' => &$cancelled,
            'cancelAttempts' => &$cancelAttempts,
            'pendingCount' => $pendingCount,
            'fireNext' => $fireNext,
        ];
    }

    /**
     * Invoke the private handleFrame() handler (same convention as
     * SyncPlayServiceTest's reflection access).
     */
    private function invokeHandleFrame(HubRelayConsumer $consumer, string $raw): void
    {
        $reflection = new \ReflectionClass($consumer);
        $method = $reflection->getMethod('handleFrame');
        $method->invoke($consumer, $raw);
    }
}
