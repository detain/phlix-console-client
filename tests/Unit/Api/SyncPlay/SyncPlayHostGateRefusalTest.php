<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayControlResult;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use Workerman\Connection\AsyncTcpConnection;

/**
 * Host-gate refusal + elected_id sanitize pins (findings
 * phlix-console-playback-001 critical, phlix-console-playback-050 low).
 *
 * 001: sendPlay/sendPause/sendSeek guarded `!isHost || !connected` with a
 * VOID return — indistinguishable from success, so a non-host pressing play
 * got invisible theater. The trio now returns SyncPlayControlResult with a
 * translated refusalMessage(). Red before the cure by design: against the
 * void trio the enum asserts fail on null.
 *
 * 050: handleHostElect forwarded the RAW elected_id to subscribers and
 * compared it against the sanitized adopted identity (once-29 stores
 * your_id through Sanitize::untrustedForDisplay) — an asymmetric compare
 * an upstream can both mis-render in the UI and dodge by terminal-control
 * round-trip. elected_id is now sanitized before compare and callback.
 *
 * Identity law carried from S-console-once-29 (75886e1) and
 * S-console-once-37 (43ad650): the server-stamped your_id REPLACES the
 * fabricated placeholder, and self-echoed playback commands are dropped —
 * these pins build ON that identity, never regress it (the host-path test
 * below only reaches SENT through your_id adoption).
 */
final class SyncPlayHostGateRefusalTest extends TestCase
{
    private const ROOM_ID = 'sp_cca927fbf4ba11f9';

    protected function tearDown(): void
    {
        // Mirrors LocaleCatalogsTest: never leave a pinned locale for the rest
        // of the suite process.
        T::reset();

        parent::tearDown();
    }

    private function service(): SyncPlayService
    {
        return new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));
    }

    /**
     * @param array<string, mixed> $message
     */
    private function dispatch(SyncPlayService $service, array $message): void
    {
        $handle = new \ReflectionMethod($service, 'handleMessage');
        $handle->setAccessible(true);
        $handle->invoke($service, json_encode($message, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function groupState(string $hostId, array $extra = []): array
    {
        return [
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => $extra + [
                'host_id' => $hostId,
                'members' => [
                    $hostId => ['id' => $hostId, 'name' => 'Host One', 'is_host' => true],
                ],
            ],
        ];
    }

    /**
     * Real create/join envelope (golden-vector shape, S414 law: the REAL
     * envelope bytes, never mocks-of-own-shape). This build joins as a
     * plain member — host_id is 'member_host', the console's fabricated
     * placeholder never matches, so isHost() is false until your_id adopts.
     *
     * @return array<string,mixed>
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
                    "member_host": {
                        "id": "member_host",
                        "name": "Host One",
                        "is_host": true,
                        "joined_at": 1788300111
                    }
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

    /**
     * Connected harness: join resolves over the recording socket and the
     * Workerman-shaped onConnect flips the service to connected, exactly as
     * the ladder pins in SyncPlayServiceTest drive it.
     *
     * @return array{service: SyncPlayService, connection: RecordingConnection}
     */
    private function connectedHarness(): array
    {
        $transport = new FakeTransport();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );

        $transport->json(200, self::joinEnvelope());
        $service->joinRoom(self::ROOM_ID)->then(null, static fn (): null => null);

        $onConnect = $connection->onConnect;
        self::assertIsCallable($onConnect, 'joining must install the connect handler');
        $onConnect($connection);

        return ['service' => $service, 'connection' => $connection];
    }

    /**
     * Adopt the server identity over the LIVE socket through the real
     * receive path (Framing-built GROUP_STATE with your_id === host_id).
     */
    private function adoptHost(RecordingConnection $connection): void
    {
        $onMessage = $connection->onMessage;
        self::assertIsCallable($onMessage);
        $onMessage($connection, Framing::frame(SyncPlayDialect::TYPE_GROUP_STATE, [
            'group' => [
                'host_id' => 'member_host',
                'members' => [
                    'member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true],
                ],
            ],
            'your_id' => 'member_host',
        ]));
    }

    // ---- 001: the host gate returns a typed, visible refusal --------------

    public function testNonHostSendPlaySurfacesATypedVisibleRefusal(): void
    {
        $harness = $this->connectedHarness();
        $before = count($harness['connection']->sent);

        $result = $harness['service']->sendPlay(1234);

        self::assertSame(
            SyncPlayControlResult::NOT_HOST,
            $result,
            'a non-host play must return the named refusal, not void theater',
        );
        self::assertTrue($result->isRefusal());

        T::reset();
        T::setLocale('en');
        self::assertSame(
            'Only the group host can do that.',
            $result->refusalMessage(),
            'the refusal carries a user-visible message resolved through the frozen catalog',
        );
        self::assertSame(Lang::t('syncplay.not_host'), $result->refusalMessage());
        self::assertNotSame('syncplay.not_host', Lang::t('syncplay.not_host'), 'the catalog really resolves the key');

        self::assertCount($before, $harness['connection']->sent, 'a refused command never touches the wire');
    }

    public function testNonHostSendPauseAndSendSeekCarryTheSameTypedGate(): void
    {
        $harness = $this->connectedHarness();
        $before = count($harness['connection']->sent);

        $paused = $harness['service']->sendPause(5678);
        $seeked = $harness['service']->sendSeek(100, 200);

        self::assertSame(SyncPlayControlResult::NOT_HOST, $paused);
        self::assertSame(SyncPlayControlResult::NOT_HOST, $seeked);

        T::reset();
        T::setLocale('en');
        self::assertSame('Only the group host can do that.', $paused->refusalMessage());
        self::assertSame('Only the group host can do that.', $seeked->refusalMessage());

        self::assertCount($before, $harness['connection']->sent, 'refused pause/seek never touch the wire');
    }

    public function testAdoptedHostSendPlayReportsSentAndFramesTheGroup(): void
    {
        $harness = $this->connectedHarness();
        $this->adoptHost($harness['connection']);
        self::assertTrue(
            $harness['service']->isHost(),
            'your_id adoption lights the host flag (once-29 law, never regressed)'
        );

        $before = count($harness['connection']->sent);
        $result = $harness['service']->sendPlay(9000);

        self::assertSame(SyncPlayControlResult::SENT, $result);
        self::assertFalse($result->isRefusal());
        self::assertNull($result->refusalMessage(), 'success carries no refusal wording');
        self::assertCount($before + 1, $harness['connection']->sent, 'the host command reaches the wire exactly once');

        $frame = json_decode($harness['connection']->sent[$before], true);
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_PLAY, $frame['type'] ?? null);
        self::assertSame('member_host', $frame['member_id'] ?? null, 'outbound stamps carry the adopted identity');
        self::assertSame(self::ROOM_ID, $frame['group_id'] ?? null);
        self::assertSame(9000, $frame['position'] ?? null);
    }

    public function testAdoptedHostSendPauseAndSeekFrameTheirPayloads(): void
    {
        $harness = $this->connectedHarness();
        $this->adoptHost($harness['connection']);
        $connection = $harness['connection'];

        self::assertSame(SyncPlayControlResult::SENT, $harness['service']->sendPause(500));
        $pause = json_decode(end($connection->sent), true);
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_PAUSE, $pause['type'] ?? null);
        self::assertSame(500, $pause['position'] ?? null);
        self::assertSame('member_host', $pause['member_id'] ?? null);

        self::assertSame(SyncPlayControlResult::SENT, $harness['service']->sendSeek(100, 200));
        $seek = json_decode(end($connection->sent), true);
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_SEEK, $seek['type'] ?? null);
        self::assertSame(100, $seek['from_position'] ?? null);
        self::assertSame(200, $seek['to_position'] ?? null);
    }

    public function testAdoptedHostWithoutALiveConnectionReportsNotConnected(): void
    {
        // A group_state ack adopted identity + host on a service whose socket
        // is down (post-disconnect, pre-ladder): the guard's second arm must
        // name itself too, not hide behind the old single void return.
        $service = $this->service();
        $adopt = $this->groupState('member_host');
        $adopt['your_id'] = 'member_host';
        $this->dispatch($service, $adopt);
        self::assertTrue($service->isHost());

        $result = $service->sendPause(10);

        self::assertSame(SyncPlayControlResult::NOT_CONNECTED, $result);

        T::reset();
        T::setLocale('en');
        self::assertSame('You are not in a watch group.', $result->refusalMessage());
        self::assertSame(Lang::t('syncplay.not_in_group'), $result->refusalMessage());
    }

    // ---- 050: elected_id is sanitized before compare and callback ---------

    public function testHostElectSanitizesElectedIdBeforeForwardingIt(): void
    {
        $service = $this->service();

        /** @var list<string> $seen */
        $seen = [];
        $service->onHostChanged(static function (string $newHostId) use (&$seen): void {
            $seen[] = $newHostId;
        });

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_HOST_ELECT,
            'elected_id' => "member\x07-one",
            'elected_by' => 'member_host',
        ]);

        self::assertSame(
            ['member-one'],
            $seen,
            'a BEL/bell injected into elected_id must never reach the subscriber verbatim',
        );
    }

    public function testHostElectCompareIsSanitizedOnBothSides(): void
    {
        // once-29 stores the adopted your_id sanitized; comparing the RAW
        // elected_id against it lets an upstream dodge (or force) the match
        // with terminal-control round-trip. Symmetric sanitize makes
        // "elected me" true iff the identities are equal in display form.
        $service = $this->service();

        $adopt = $this->groupState('someone-else');
        $adopt['your_id'] = 'host-42';
        $this->dispatch($service, $adopt);
        self::assertFalse($service->isHost());

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_HOST_ELECT,
            'elected_id' => "host\x1b[0m-42",
        ]);

        self::assertTrue(
            $service->isHost(),
            'the reset-injected form of my adopted identity must elect me, not slip past a raw compare',
        );
    }

    public function testIntegerElectedIdStillReachesSubscribersAsItsNumericString(): void
    {
        // Preservation pin: the existing int cast survives the sanitize cure.
        $service = $this->service();

        /** @var list<string> $seen */
        $seen = [];
        $service->onHostChanged(static function (string $newHostId) use (&$seen): void {
            $seen[] = $newHostId;
        });

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_HOST_ELECT,
            'elected_id' => 4242,
        ]);

        self::assertSame(['4242'], $seen);
    }

    public function testAbsentOrNullElectedIdNeverFiresTheHostCallback(): void
    {
        // Preservation pin: the `!== null` gate is untouched by the cure —
        // an election frame that carries no identity is not a signal.
        $service = $this->service();

        $fired = 0;
        $service->onHostChanged(static function (string $newHostId) use (&$fired): void {
            $fired++;
        });

        $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_HOST_ELECT, 'elected_by' => 'member_host']);
        $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_HOST_ELECT, 'elected_id' => null]);

        self::assertSame(0, $fired, 'no identity, no election event');
    }
}
