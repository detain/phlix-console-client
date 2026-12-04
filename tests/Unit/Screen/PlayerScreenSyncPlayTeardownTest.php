<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use Workerman\Connection\AsyncTcpConnection;

/**
 * [S-playback-16] The screen owns the watch group; exits and the explicit
 * leave control must actually close the door.
 *
 * Finding phlix-console-playback-004: PlayerScreen::teardown() only stopped
 * the inner player, while App::openPlayer builds a FRESH SyncPlayService per
 * player. Every pop / Esc / advanceTo / quit of a live player therefore
 * orphaned an open WebSocket plus its 30s time-sync ping and reconnect
 * ladder (the timer closures capture the service, so it never GCs) — and the
 * server kept counting a member who was gone. QA R-005 added: the REST leave
 * had zero callers, so a leave over a dead socket never reached the server.
 * These pins hold the cure: teardown leaves the group (socket frame when
 * live, REST exactly once when dead, nothing when never joined), and the
 * `L` key dispatches the same goodbye on the live model with the mirror
 * reset. Red-on-parent: teardown never called leaveRoom and `L` fell through
 * to the inner player.
 */
final class PlayerScreenSyncPlayTeardownTest extends TestCase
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

    public function testTeardownOverALiveSocketLeavesAndTearsTimersBackToBaseline(): void
    {
        $harness = $this->createHarness();
        $harness['join']();
        $socket = $harness['connections'][0];
        $harness['connect']($socket);

        self::assertSame(2, count($harness['clock']->pendingPeriodics), 'precondition: the 30s ping and the 5s position report are live');

        $harness['screen']->teardown();

        self::assertFalse($harness['service']->isInRoom(), 'exiting the screen leaves the group');
        $leave = json_decode((string) ($socket->sent[1] ?? ''), true);
        self::assertSame(
            SyncPlayDialect::TYPE_GROUP_LEAVE,
            $leave['type'] ?? null,
            'the goodbye rides the live socket'
        );
        self::assertSame('sp_cca927fbf4ba11f9', $leave['group_id'] ?? null);
        self::assertSame(0, $harness['clock']->pendingOneShotCount(), 'no reconnect rung survives the exit');
        self::assertSame([], $harness['clock']->pendingPeriodics, 'the ping timer returns to baseline');
        self::assertSame(1, $socket->closeCalls, 'the WebSocket is closed by the exit');
        self::assertNull($socket->onMessage);
        self::assertNull($socket->onClose, 'the departing socket is silenced — exits echo nothing');
        self::assertSame(1, $harness['transport']->requestCount(), 'a socket-carried exit must not double-send the REST leave');
    }

    public function testTeardownFallsBackToRestLeaveWhenTheSocketIsDead(): void
    {
        $harness = $this->createHarness();
        $harness['join']();
        // The REST half resolved; the socket never completed its handshake.

        $harness['screen']->teardown();

        self::assertFalse($harness['service']->isInRoom());
        $socket = $harness['connections'][0];
        self::assertSame([], $socket->sent, 'nothing was ever sent on a socket that never connected');
        self::assertSame(1, $socket->closeCalls, 'the abandoned dial is closed out');

        $leave = $this->leaveRequest($harness['transport']);
        self::assertNotNull($leave, 'the dead-socket exit must still leave server-side');
        self::assertSame('POST', $leave['method']);
        self::assertStringEndsWith('/api/v1/syncplay/groups/' . rawurlencode(self::GROUP_ID) . '/leave', $leave['url']);
    }

    public function testTeardownOfAScreenThatNeverJoinedTouchesNothing(): void
    {
        $harness = $this->createHarness();

        $harness['screen']->teardown();
        // Belt: teardown is idempotent, the second pass stays silent too.
        $harness['screen']->teardown();

        self::assertFalse($harness['service']->isInRoom());
        self::assertSame(0, $harness['transport']->requestCount(), 'solo playback exits cost no REST traffic');
        self::assertSame(0, count($harness['connections']), 'solo playback exits dial no socket');
    }

    public function testLeaveControlDispatchesTheGoodbyeAndResetsTheMirror(): void
    {
        $harness = $this->createHarness();
        $harness['join']();
        $socket = $harness['connections'][0];
        $harness['connect']($socket);

        // Mirror the joined state the modal flow would have shown.
        $model = $harness['screen'];
        $ref = new \ReflectionClass(PlayerScreen::class);
        $nameProp = $ref->getProperty('syncPlayRoomName');
        $nameProp->setAccessible(true);
        $nameProp->setValue($model, 'Movie Night');
        $countProp = $ref->getProperty('syncPlayMemberCount');
        $countProp->setAccessible(true);
        $countProp->setValue($model, 3);

        [$after] = $model->update(new KeyMsg(KeyType::Char, 'l'));

        self::assertFalse($harness['service']->isInRoom(), 'the leave control dispatches the goodbye');
        $leave = json_decode((string) ($socket->sent[1] ?? ''), true);
        self::assertSame(SyncPlayDialect::TYPE_GROUP_LEAVE, $leave['type'] ?? null);
        self::assertNull($after->syncPlayRoomName(), 'the overlay mirror clears on the live model');
        self::assertSame(0, $after->syncPlayMemberCount());
        self::assertSame(Lang::t('syncplay.status_not_in_group'), $after->syncPlayStatus());
        self::assertSame(1, $harness['transport']->requestCount(), 'the live-socket control path does not fire the REST door');
    }

    public function testLeaveControlWhileTheLadderHoldsTheSessionFallsBackToRest(): void
    {
        $harness = $this->createHarness();
        $harness['join']();
        $socket = $harness['connections'][0];
        $harness['connect']($socket);
        $harness['closeLive']();

        self::assertSame(1, $harness['clock']->pendingOneShotCount(), 'precondition: the drop armed exactly one rung');

        [$after] = $harness['screen']->update(new KeyMsg(KeyType::Char, 'L'));

        self::assertFalse($harness['service']->isInRoom());
        self::assertSame(0, $harness['clock']->pendingOneShotCount(), 'the control cancels the ladder — no reconnect after a wanted goodbye');
        $leave = $this->leaveRequest($harness['transport']);
        self::assertNotNull($leave, 'the dead-socket control path carries the goodbye over REST');
        self::assertStringEndsWith('/leave', $leave['url']);
        self::assertNull($after->syncPlayRoomName());
    }

    public function testLeaveControlOutsideARoomIsAnHonestNoop(): void
    {
        $harness = $this->createHarness();

        [$after, $cmd] = $harness['screen']->update(new KeyMsg(KeyType::Char, 'l'));

        self::assertSame($harness['screen'], $after, 'no room, no transition');
        self::assertNull($cmd);
        self::assertSame(0, $harness['transport']->requestCount(), 'the no-op must not knock on the REST door');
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
     *     screen: PlayerScreen,
     *     service: SyncPlayService,
     *     clock: FakeClockLoop,
     *     transport: FakeTransport,
     *     connections: list<RecordingConnection>,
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
        $api = new ApiClient('https://srv', $transport);
        $service = new SyncPlayService($api, $clock, static function (string $url) use (&$connections): AsyncTcpConnection {
            $connection = new RecordingConnection();
            $connections[] = $connection;

            return $connection;
        });

        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
        ]);
        $playerFactory = static fn (string $url, int $cols, int $rows): \SugarCraft\Video\Player => throw new \RuntimeException('unused');
        $screen = new PlayerScreen($item, 'https://srv', $api, $playerFactory, $service);

        $join = static function () use ($transport, $service): void {
            $transport->json(200, self::joinEnvelope());

            $service->joinRoom(self::GROUP_ID)->then(null, static fn (): null => null);
        };

        $connect = static function (RecordingConnection $connection): void {
            /** @var \Closure $onConnect */
            $onConnect = $connection->onConnect;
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
            'screen' => $screen,
            'service' => $service,
            'clock' => $clock,
            'transport' => $transport,
            'connections' => &$connections,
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
