<?php

/**
 * PlayerScreen legs of step phlix-console-client__playback::S-playback-012
 * (findings phlix-console-playback-015/067).
 *
 * 067: the remote-command play/seek arms stamped the status line
 * 'Synced' unconditionally — a claim about MY clock that an untrained
 * (or fossil) estimator has no right to make. The badge now rides the
 * SAME trained-clock predicate the command senders gate server_time on
 * (SyncPlayService::isClockTrained()); an untrained clock honests the
 * line down to 'Syncing…' while the playhead adoption itself stays
 * untouched.
 *
 * 015: the trio's SEND_FAILED outcome (the service honours send()'s
 * bool now) used to die on the discard at the broadcast call sites —
 * the host saw a successful toggle the group never heard. A refused
 * send now rides back as an error toast carrying the outcome's
 * translated wording.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\TimeSync;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\PlayerReadyMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SyncPlayPlaybackCommandMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\FakeDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;
use Workerman\Connection\AsyncTcpConnection;

final class PlayerScreenSyncPlaySendSurfaceTest extends TestCase
{
    private const ROOM_ID = 'sp_cca927fbf4ba11f9';

    protected function setUp(): void
    {
        T::reset();
    }

    protected function tearDown(): void
    {
        T::reset();

        parent::tearDown();
    }

    private function item(): MediaItem
    {
        return MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
        ]);
    }

    /** @return list<RgbFrame> */
    private function frames(int $count): array
    {
        $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $frames[] = new RgbFrame(str_repeat("\x20\x30\x40", 64), 8, 8);
        }

        return $frames;
    }

    /** A playing inner seeded through the real PlayerReadyMsg path. */
    private function withPlayingInner(PlayerScreen $screen): PlayerScreen
    {
        $player = Player::fromDecoder(
            new FakeDecoder($this->frames(2401)),
            fps: 24.0,
            totalFrames: 2400,
            videoPath: '/fake',
            paused: true,
        );
        [$ready] = $screen->update(new PlayerReadyMsg($player));

        return $ready;
    }

    private function screenWith(SyncPlayService $service): PlayerScreen
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $playerFactory = static fn (string $url, int $cols, int $rows): Player
            => throw new \RuntimeException('not used');

        return new PlayerScreen($this->item(), 'https://srv', $api, $playerFactory, $service);
    }

    /**
     * A socket whose send() refuses the write with $outcome — the
     * half-open/partial arms the trio used to report as SENT.
     */
    private function failingConnection(bool|null $outcome): AsyncTcpConnection
    {
        return new class ($outcome) extends AsyncTcpConnection {
            /** @var list<string> */
            public array $sent = [];

            public function __construct(private readonly bool|null $refusal)
            {
                // Skips parent — no socket, no DNS, no event loop.
            }

            public function send(mixed $sendBuffer, bool $raw = false): bool|null
            {
                $this->sent[] = (string) $sendBuffer;

                return $this->refusal;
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
    }

    /**
     * Join the watch group as the adopted HOST over the given socket,
     * through the real wire path (the trio only reaches its send arm
     * through your_id adoption).
     */
    private function joinedAsHost(SyncPlayService $service, AsyncTcpConnection $connection): void
    {
        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect, 'joining must install the connect handler');
        $onConnect($connection);

        $onMessage = $connection->onMessage;
        self::assertIsCallable($onMessage);
        $onMessage($connection, Framing::frame(\Phlix\Shared\Relay\SyncPlayDialect::TYPE_GROUP_STATE, [
            'group' => [
                'host_id' => 'member_host',
                'members' => [
                    'member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true],
                ],
            ],
            'your_id' => 'member_host',
        ]));

        self::assertTrue($service->isHost(), 'fixture must land on the adopted host path');
    }

    /**
     * A service joined as host over a REFUSING socket: the transport
     * answers the join REST call, the socket answers every write $outcome.
     */
    private function hostScreenOverRefusingSend(bool|null $outcome): PlayerScreen
    {
        $transport = new FakeTransport();
        $transport->json(200, self::joinEnvelope());

        $connection = $this->failingConnection($outcome);
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );
        $service->joinRoom(self::ROOM_ID)->then(null, static fn (): null => null);

        $this->joinedAsHost($service, $connection);

        return $this->screenWith($service);
    }

    /**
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

    // ---- 015: the refused send surfaces as a toast ------------------------

    /**
     * @return array<string, array{0: bool|null}>
     */
    public static function refusedSendProvider(): array
    {
        return [
            'false' => [false],
            'null' => [null],
        ];
    }

    #[DataProvider('refusedSendProvider')]
    public function testHostSpaceToggleOverARefusedSendArmsTheFailureToast(bool|null $outcome): void
    {
        $screen = $this->withPlayingInner($this->hostScreenOverRefusingSend($outcome));
        self::assertTrue($screen->isPlaying(), 'sanity: the inner plays');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Space));

        self::assertNotNull($cmd, 'a refused broadcast must not vanish behind the local toggle');
        $msg = $cmd();
        // The Space path batches the inner's own follow-up tick with the
        // broadcast arm, so unwrap the batch and find the toast.
        $msgs = $msg instanceof BatchMsg
            ? array_map(static fn (\Closure $c): mixed => $c(), $msg->cmds)
            : [$msg];
        $toast = null;
        foreach ($msgs as $candidate) {
            if ($candidate instanceof ShowToastMsg) {
                $toast = $candidate;
            }
        }

        self::assertNotNull($toast, 'the host learns the group never heard the command');

        T::reset();
        T::setLocale('en');
        self::assertSame(
            Lang::t('syncplay.send_failed'),
            $toast->message,
            'the toast carries the outcome\'s translated refusal wording',
        );
    }

    public function testLocalToggleStillHappensWhenTheBroadcastIsLost(): void
    {
        $screen = $this->withPlayingInner($this->hostScreenOverRefusingSend(false));

        [$paused] = $screen->update(new KeyMsg(KeyType::Space));

        self::assertFalse($paused->isPlaying(), 'the host DID toggle; only the broadcast was lost');
    }

    public function testHostSpaceToggleOverALiveSendArmsNoToast(): void
    {
        // Preservation pin: the success arm rides nothing — the Space path
        // only ever returns the inner's own follow-up Cmd, never a toast.
        $transport = new FakeTransport();
        $transport->json(200, self::joinEnvelope());
        $connection = new class extends AsyncTcpConnection {
            /** @var list<string> */
            public array $sent = [];

            public function __construct()
            {
            }

            public function send(mixed $sendBuffer, bool $raw = false): bool|null
            {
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
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );
        $service->joinRoom(self::ROOM_ID)->then(null, static fn (): null => null);
        $this->joinedAsHost($service, $connection);

        $screen = $this->withPlayingInner($this->screenWith($service));
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Space));

        $msgs = $cmd === null ? [] : ($cmd() instanceof BatchMsg
            ? array_map(static fn (\Closure $c): mixed => $c(), $cmd()->cmds)
            : [$cmd()]);
        foreach ($msgs as $msg) {
            self::assertNotInstanceOf(ShowToastMsg::class, $msg, 'a delivered command surfaces nothing');
        }
    }

    // ---- 067: the 'Synced' badge rides the trained-clock predicate --------

    /**
     * @return array<string, array{0: string}>
     */
    public static function badgeVerbProvider(): array
    {
        return [
            'play' => ['play'],
            'seek' => ['seek'],
        ];
    }

    #[DataProvider('badgeVerbProvider')]
    public function testRemoteCommandBadgeHonestDownWhileTheClockIsUntrained(string $verb): void
    {
        // The default service never joined and never trained: the estimator
        // holds zero samples, so the arriving command may move the playhead
        // but has no right to claim MY clock is synced.
        $untrained = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));
        $screen = $this->withPlayingInner($this->screenWith($untrained));

        [$next] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand($verb, 10_000, 0),
        ));

        self::assertSame(
            Lang::t('syncplay.status_syncing'),
            $next->syncPlayStatus(),
            'playback-067: an untrained clock never earns the Synced badge',
        );
        self::assertNotSame(Lang::t('syncplay.status_synced'), $next->syncPlayStatus());
    }

    #[DataProvider('badgeVerbProvider')]
    public function testRemoteCommandBadgeReadsSyncedWhileTheClockIsTrained(string $verb): void
    {
        $service = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));
        $trained = new TimeSync(
            static fn (): int => 1_788_300_111_000,
            static fn (): int => 1_788_300_111_000,
        );
        self::assertTrue($trained->addSample(0, 100, 100, 0));
        (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->setValue($service, $trained);
        self::assertTrue($service->isClockTrained(), 'the fixture clock is trained');

        $screen = $this->withPlayingInner($this->screenWith($service));

        [$next] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand($verb, 10_000, 0),
        ));

        self::assertSame(
            Lang::t('syncplay.status_synced'),
            $next->syncPlayStatus(),
            'a trained clock still earns the badge — the gate honests, it never silences',
        );
    }

    #[DataProvider('badgeVerbProvider')]
    public function testRemoteCommandBadgeHonestDownOverAFossilSample(string $verb): void
    {
        // The freshness half of the predicate (playback-014): one accepted
        // sample aged past TRAINED_SAMPLE_MAX_AGE_MS describes a sync lane
        // silent longer than the heartbeat can excuse — no badge either.
        $service = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));
        $ms = 1_788_300_111_000;
        $clock = static function () use (&$ms): int {
            return $ms;
        };
        $sync = new TimeSync($clock, $clock);
        self::assertTrue($sync->addSample(0, 100, 100, 0));
        $ms += TimeSync::TRAINED_SAMPLE_MAX_AGE_MS + 1;
        (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->setValue($service, $sync);
        self::assertFalse($service->isClockTrained(), 'the fixture clock is a fossil');

        $screen = $this->withPlayingInner($this->screenWith($service));

        [$next] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand($verb, 10_000, 0),
        ));

        self::assertSame(
            Lang::t('syncplay.status_syncing'),
            $next->syncPlayStatus(),
            'a fossil offset is the same lie as an untrained one — the badge rides the same predicate',
        );
    }

    public function testRemotePauseArmIsUntouchedByTheBadgeGate(): void
    {
        // Preservation: the pause arm names the transport state, not the
        // clock — it keeps its 'Paused' line whatever the estimator holds.
        $untrained = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));
        $screen = $this->withPlayingInner($this->screenWith($untrained));

        [$next] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand('pause', 10_000, 0),
        ));

        self::assertSame(Lang::t('syncplay.status_paused'), $next->syncPlayStatus());
    }
}
