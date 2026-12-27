<?php

/**
 * M-SYNCPLAY-12 on the COMMAND senders (finding console-once-002, step
 * phlix-console-client__once::S-cononce-002).
 *
 * reportPosition() already omits the `server_time` key entirely while the
 * TimeSync window holds zero accepted TIME_PONG samples (the model this
 * gate copies), but sendPlay/sendPause/sendSeek stamped
 * `getSynchronizedTime()` unconditionally — with an untrained estimator the
 * offset is 0, so the wire rode a bare local wall-clock read dressed up as
 * server-synchronized time, exactly the unsynchronized value the drift gate
 * must never swallow. Absence is legal (the server owns the missing stamp);
 * a fabricated stamp is not.
 *
 * Red before the cure by design: with zero samples the trio's frames still
 * carried the key, so the ABSENCE asserts below fail on the old shape.
 *
 * The sample is seeded the honest way (S-console-once-35 law, mirrored from
 * SyncPlayPlaybackSyncTest): fire the production 30s ping periodic, read the
 * client_time back off the socket bytes, and answer with a pong echoing
 * EXACTLY that stamp — never a synthesized quad.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayControlResult;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\TimeSync;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SyncPlayCommandStampGateTest extends TestCase
{
    private const ROOM_ID = 'sp_cca927fbf4ba11f9';

    private FakeTransport $transport;

    private FakeClockLoop $clock;

    private RecordingConnection $connection;

    private SyncPlayService $service;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->clock = new FakeClockLoop();
        $this->connection = new RecordingConnection();
        $this->service = new SyncPlayService(
            new ApiClient('https://srv', $this->transport),
            $this->clock,
            fn (string $url): RecordingConnection => $this->connection,
        );
    }

    /**
     * Golden-vector join envelope: one room whose host is `member_host`.
     *
     * @return array<string, mixed>
     */
    private static function joinEnvelope(): array
    {
        return [
            'success' => true,
            'group' => [
                'group_id' => self::ROOM_ID,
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
     * Connected AND hosted: join over the recording socket, flip through the
     * real onWebSocketConnect arm, then adopt identity over the live receive path with
     * your_id === host_id (once-29 law — the trio only reaches SENT through
     * the adopted host).
     */
    private function connectAsHost(): void
    {
        $this->transport->json(200, self::joinEnvelope());
        $this->service->joinRoom(self::ROOM_ID)->then(null, static fn (): null => null);

        $onConnect = $this->connection->onWebSocketConnect;
        self::assertIsCallable($onConnect, 'joining must install the connect handler');
        $onConnect($this->connection);

        $onMessage = $this->connection->onMessage;
        self::assertIsCallable($onMessage);
        $onMessage($this->connection, Framing::frame(SyncPlayDialect::TYPE_GROUP_STATE, [
            'group' => [
                'host_id' => 'member_host',
                'members' => [
                    'member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true],
                ],
            ],
            'your_id' => 'member_host',
        ]));

        self::assertTrue($this->service->isHost(), 'fixture must land on the adopted host path');
    }

    /**
     * Seed one ACCEPTED sync sample through the real message path: the
     * production 30.0s ping periodic writes the time_ping, its wire
     * client_time is read back off the socket bytes, and the pong echoes
     * exactly that stamp with a +20 ms server lead (RTT inside
     * TimeSync::MAX_ACCEPTABLE_RTT, so the sample is accepted).
     *
     * @return int the ping's client_time stamp — the round's origin
     */
    private function seedSyncSample(): int
    {
        $timers = array_values(array_filter(
            $this->clock->pendingPeriodics,
            static fn ($t): bool => $t->getInterval() === 30.0,
        ));
        self::assertNotEmpty($timers, 'the ping periodic must be armed at the 30s cadence');

        $before = count($this->connection->sent);
        foreach ($timers as $timer) {
            ($timer->getCallback())($timer);
        }

        self::assertCount($before + 1, $this->connection->sent, 'the tick must write exactly one ping frame');
        $decoded = json_decode((string) $this->connection->sent[$before], true);
        self::assertIsArray($decoded);
        self::assertSame(SyncPlayDialect::TYPE_TIME_PING, $decoded['type'] ?? null);
        self::assertIsInt($decoded['client_time'] ?? null, 'the ping must stamp an integer-ms client_time');

        $stamp = $decoded['client_time'];
        $onMessage = $this->connection->onMessage;
        self::assertIsCallable($onMessage);
        $onMessage($this->connection, Framing::frame(SyncPlayDialect::TYPE_TIME_PONG, [
            'client_time' => $stamp,
            'server_time' => $stamp + 20,
        ]));

        self::assertGreaterThan(0, $this->timeSync()->getSampleCount(), 'the round must train the clock');

        return $stamp;
    }

    private function timeSync(): TimeSync
    {
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($this->service);
        self::assertInstanceOf(TimeSync::class, $timeSync);

        return $timeSync;
    }

    /**
     * Send one host command and return its decoded frame.
     *
     * @return array<string, mixed>
     */
    private function sendAndDecode(string $verb): array
    {
        $before = count($this->connection->sent);
        $result = match ($verb) {
            'play' => $this->service->sendPlay(9000),
            'pause' => $this->service->sendPause(9000),
            default => $this->service->sendSeek(100, 9000),
        };

        self::assertSame(SyncPlayControlResult::SENT, $result, $verb . ' must reach the SENT arm');
        self::assertCount($before + 1, $this->connection->sent, 'exactly one frame per command');

        $frame = json_decode((string) $this->connection->sent[$before], true);
        self::assertIsArray($frame);

        return $frame;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function commandVerbProvider(): array
    {
        return [
            'play' => ['play'],
            'pause' => ['pause'],
            'seek' => ['seek'],
        ];
    }

    // ---- Arm 1: zero accepted samples — the key is ABSENT, not zero-stamped

    /**
     * M-SYNCPLAY-12: while the estimator holds no accepted sample, the
     * command frames must omit `server_time` ENTIRELY — the report leg
     * (reportPosition) has obeyed this since once-32; the trio must not ride
     * a bare local wall-clock read dressed up as synchronized time.
     */
    #[DataProvider('commandVerbProvider')]
    public function testCommandFrameOmitsServerTimeWhileNoSyncSampleExists(string $verb): void
    {
        $this->connectAsHost();
        self::assertSame(0, $this->timeSync()->getSampleCount(), 'the estimator starts untrained');

        $frame = $this->sendAndDecode($verb);

        self::assertArrayNotHasKey(
            'server_time',
            $frame,
            'M-SYNCPLAY-12: zero accepted samples means the KEY IS OMITTED — never a fabricated stamp'
        );
        $positionLeg = $verb === 'seek' ? 'to_position' : 'position';
        self::assertArrayHasKey($positionLeg, $frame, 'the payload legs still ride while the stamp leg is gated');
    }

    // ---- Arm 2: a sample exists — the synchronized time rides the frame

    /**
     * Once one TIME_PONG sample is accepted the stamp is the SYNCHRONIZED
     * time (clock + offset), not a raw local read: the seeded round leaves a
     * positive +10 ms offset, so the frame must sit ahead of the ping's own
     * client_time origin.
     */
    #[DataProvider('commandVerbProvider')]
    public function testCommandFrameCarriesSynchronizedTimeOnceASampleExists(string $verb): void
    {
        $this->connectAsHost();
        $stamp = $this->seedSyncSample();

        $frame = $this->sendAndDecode($verb);

        self::assertArrayHasKey('server_time', $frame, 'a trained estimator puts the stamp back on the wire');
        self::assertIsInt($frame['server_time']);
        self::assertGreaterThanOrEqual(
            $stamp + 10,
            $frame['server_time'],
            'the stamp is the synchronized time (local clock + seeded offset), never a zero-stamp'
        );
    }

    // ---- Preservation: the other command legs are untouched by the gate

    /**
     * The gate is only about `server_time`: group/member identity and the
     * position legs keep riding every command frame in both arms.
     */
    public function testGateTouchesOnlyTheStampLeg(): void
    {
        $this->connectAsHost();

        $play = $this->sendAndDecode('play');
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_PLAY, $play['type'] ?? null);
        self::assertSame(self::ROOM_ID, $play['group_id'] ?? null);
        self::assertSame('member_host', $play['member_id'] ?? null);
        self::assertSame(9000, $play['position'] ?? null);

        $seek = $this->sendAndDecode('seek');
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_SEEK, $seek['type'] ?? null);
        self::assertSame(100, $seek['from_position'] ?? null);
        self::assertSame(9000, $seek['to_position'] ?? null);
    }
}
