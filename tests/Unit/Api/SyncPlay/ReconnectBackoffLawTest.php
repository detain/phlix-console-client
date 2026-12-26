<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\HubRelayConsumer;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\WorkermanEventBridge;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Timer;

/**
 * The one backoff law both SyncPlay transports must ride (finding
 * console-playback-047, step S-playback-039).
 *
 * Before this step each transport hand-rolled `base * 2 ** n` beside the
 * vendor sugar-async {@see \SugarCraft\Async\Backoff} that already owns the
 * primitive. These pins prove the adoption from the OUTSIDE: both ladders
 * arm the vendor ceiling schedule `base * 2^(n-1)` — 1s, 2s, 4s, 8s, 16s —
 * on a scripted clock, so no test spends wall clock and no rung is asserted
 * from a private constant. The rung COUNTS stay each class's own budget;
 * only the delay law moved upstream.
 *
 * The two seats are deliberately driven through different schedulers, which
 * is the point: {@see SyncPlayService} owns a React loop seam, while
 * {@see HubRelayConsumer} arms through Workerman's static Timer facade. The
 * hub seat therefore runs on a real {@see WorkermanEventBridge} over the
 * same {@see FakeClockLoop}, the production watch path in miniature — a rung
 * that never reaches the fake proves the facade routing broke, not just the
 * arithmetic.
 */
final class ReconnectBackoffLawTest extends TestCase
{
    /** The vendor ceiling schedule both seats must reproduce from 1.0s base. */
    private const EXPECTED_LADDER = [1.0, 2.0, 4.0, 8.0, 16.0];

    protected function tearDown(): void
    {
        // Never leak the process-wide Timer facade onto other suites.
        $this->writeTimerEvent(null);
        parent::tearDown();
    }

    public function testSyncPlayServiceLadderArmsTheVendorCeilingSchedule(): void
    {
        $clock = new FakeClockLoop();
        $connections = [];
        $service = new SyncPlayService(
            new ApiClient('https://srv', (new FakeTransport())->json(200, self::joinEnvelope())),
            $clock,
            static function (string $url) use (&$connections): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $connections[] = $connection;

                return $connection;
            },
        );

        $service->joinRoom('sp_cca927fbf4ba11f9')->then(null, static fn (Throwable $e): null => null);
        self::assertCount(1, $connections, 'the join dialed the first socket');

        for ($rung = 1; $rung <= SyncPlayService::MAX_RECONNECT_ATTEMPTS; $rung++) {
            self::closeConnection(end($connections));
            $clock->fireNextOneShot();
        }

        self::assertSame(
            self::EXPECTED_LADDER,
            $clock->oneShotDelays,
            'the syncplay ladder must arm the vendor Backoff ceiling schedule, doubling from 1.0s',
        );
        self::assertSame(0, $clock->pendingOneShotCount(), 'every armed rung fired — none left pending');
    }

    public function testHubRelayLadderArmsTheVendorCeilingScheduleThroughTheWorkermanFacade(): void
    {
        $clock = new FakeClockLoop();
        $this->installTimerFacade($clock);

        $connections = [];
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (): void {
            },
            connectionFactory: static function (string $url) use (&$connections): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $connections[] = $connection;

                return $connection;
            },
        );

        $consumer->open();
        self::assertCount(1, $connections, 'open() dialed the first socket');

        for ($rung = 1; $rung <= HubRelayConsumer::MAX_RECONNECT_ATTEMPTS; $rung++) {
            self::closeConnection(end($connections));
            self::assertSame(
                1,
                $clock->pendingOneShotCount(),
                sprintf('exactly one hub-relay rung may be armed at a time (before firing rung %d)', $rung),
            );
            $clock->fireNextOneShot();
            self::assertCount(
                $rung + 1,
                $connections,
                'firing the previous rung dialed the next socket through the bridge',
            );
        }

        self::assertSame(
            self::EXPECTED_LADDER,
            $clock->oneShotDelays,
            'the hub-relay ladder must arm the same vendor Backoff schedule as the syncplay seat',
        );

        // Budget spent: the next drop is terminal, not a sixth rung.
        self::closeConnection(end($connections));
        self::assertSame(
            self::EXPECTED_LADDER,
            $clock->oneShotDelays,
            'exhaustion arms no sixth rung',
        );
    }

    /**
     * The two seats must not merely each be right — they must be the SAME
     * law. Both schedules are read off scripted clocks and compared to each
     * other, which is what the finding actually convicted (two hand-rolled
     * copies of one formula, free to drift).
     */
    public function testBothTransportsShareOneIdenticalSchedule(): void
    {
        $syncPlay = $this->driveSyncPlayLadder();
        $hubRelay = $this->driveHubRelayLadder();

        self::assertSame(
            $syncPlay,
            $hubRelay,
            'the syncplay and hub-relay reconnect ladders must be one law, not two copies',
        );
        self::assertSame(self::EXPECTED_LADDER, $syncPlay);
    }

    // ---- harness ---------------------------------------------------------

    /** @return list<float> every one-shot delay the syncplay seat armed */
    private function driveSyncPlayLadder(): array
    {
        $clock = new FakeClockLoop();
        $connections = [];
        $service = new SyncPlayService(
            new ApiClient('https://srv', (new FakeTransport())->json(200, self::joinEnvelope())),
            $clock,
            static function (string $url) use (&$connections): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $connections[] = $connection;

                return $connection;
            },
        );

        $service->joinRoom('sp_cca927fbf4ba11f9')->then(null, static fn (Throwable $e): null => null);

        for ($rung = 1; $rung <= SyncPlayService::MAX_RECONNECT_ATTEMPTS; $rung++) {
            self::closeConnection(end($connections));
            $clock->fireNextOneShot();
        }

        return $clock->oneShotDelays;
    }

    /** @return list<float> every one-shot delay the hub-relay seat armed */
    private function driveHubRelayLadder(): array
    {
        $clock = new FakeClockLoop();
        $this->installTimerFacade($clock);

        $connections = [];
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (): void {
            },
            connectionFactory: static function (string $url) use (&$connections): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $connections[] = $connection;

                return $connection;
            },
        );

        $consumer->open();

        for ($rung = 1; $rung <= HubRelayConsumer::MAX_RECONNECT_ATTEMPTS; $rung++) {
            self::closeConnection(end($connections));
            $clock->fireNextOneShot();
        }

        return $clock->oneShotDelays;
    }

    /**
     * Route Workerman's static Timer facade onto the fake loop through the
     * production bridge, the same pairing App boot installs for `watch`.
     */
    private function installTimerFacade(FakeClockLoop $clock): void
    {
        $bridge = new WorkermanEventBridge($clock);
        Timer::init($bridge);
    }

    /** Invoke a stand-in socket's onClose exactly as Workerman would. */
    private static function closeConnection(AsyncTcpConnection $connection): void
    {
        /** @var \Closure $onClose */
        $onClose = $connection->onClose;
        $onClose($connection);
    }

    private function writeTimerEvent(?object $event): void
    {
        (new ReflectionProperty(Timer::class, 'event'))->setValue(null, $event);
    }

    /** @return array<string,mixed> */
    private static function joinEnvelope(): array
    {
        return json_decode(<<<'JSON'
        {"success": true, "group": {"group_id": "sp_cca927fbf4ba11f9", "group_name": "Movie Night", "member_count": 1, "members": {"member_host": {"id": "member_host", "name": "Host One", "is_host": true, "joined_at": 1788300111}}, "host_id": "member_host", "current_media_id": null, "current_media_duration": 0, "playback_position": 0, "playback_state": "stopped", "queue": [], "created_at": 1788300111, "last_activity_at": 1788300111}}
        JSON, true, 512, JSON_THROW_ON_ERROR);
    }
}
