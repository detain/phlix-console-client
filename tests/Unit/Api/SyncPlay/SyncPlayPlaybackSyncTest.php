<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Video\Msg\TickMsg as VideoTickMsg;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Screen\PlayerScreen;

/**
 * S-console-once-32 (finding phlix-console-once-039, SPEC §4.2/§9 item 2):
 * `syncplay_playback_sync` is implemented BOTH directions on the console.
 *
 * Outbound (the report leg): a PLAYING member — not only the host — emits a
 * position report per the pinned cadence: `{group_id, member_id, position,
 * is_playing, server_time?}`. PAUSED members emit NONE (the group anchor
 * doesn't advance; a paused report is pure fan-out with no consumer). The
 * `server_time` key is OMITTED ENTIRELY while zero accepted TIME_PONG
 * samples exist (M-SYNCPLAY-12 — a missing stamp rides as absence, never a
 * fabricated zero), and joins the frame once sync is ready. The periodic
 * emit is driven by a fake clock: the tick fires the real closure and the
 * RecordingConnection proves the exact wire bytes.
 *
 * Inbound (the nudge leg): the server's ECHO broadcast (every member,
 * sender included, host-stamped, never carrying a nudge) must be CONSUMED
 * — position folds into the group anchor, is_playing into the room state —
 * and a DIRECTED nudge's `suggested_rate` lands as the local correction
 * rate inside the honest domain [0.9, 1.1] (the server's producer band;
 * GroupState NUDGE_RATE_STEP=0.1) — and a rate OUTSIDE that band is DROPPED
 * as fabricated, never clamped into it (SPEC §4.2, finding
 * phlix-console-once-038, step S-cononce-030: a clamped 2.0 would pretend
 * the server asked for 1.1). Self-echo suppression is a
 * COMMANDS-only law (§9.1 S294): a playback_sync frame whose member_id is
 * my own adopted id is consumed normally — for a host it is the only
 * re-anchor source. Non-numeric/NaN rates read as ABSENT (never applied,
 * never zeroed); a rateless echo NEVER resets a held correction (the
 * absence-of-reset is the open estate decision R-SP-W2-04 — the console
 * holds until the room identity changes).
 *
 * Per S297 the wire is pinned from the CONSOLE side with synthetic frames;
 * the server is a read-only oracle. The frames below match its shipped
 * producer shape (handlePlaybackSync echo + sendOutOfSyncNudge unicast).
 */
final class SyncPlayPlaybackSyncTest extends TestCase
{
    /** The id the server adopts for this member via `your_id` (SPEC §4.1). */
    private const SELF_ID = 'member_drift302';

    private const GROUP = 'sp_cca927fbf4ba11f9';

    private SyncPlayService $service;

    private FakeClockLoop $clock;

    private RecordingConnection $connection;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->clock = new FakeClockLoop();
        $connection = new RecordingConnection();
        $this->connection = $connection;
        $this->service = new SyncPlayService(
            new ApiClient('https://srv.example', $this->transport),
            $this->clock,
            self::connectionFactory($connection)
        );
    }

    /**
     * @return \Closure(string): mixed
     */
    private static function connectionFactory(RecordingConnection $connection): \Closure
    {
        return static function (string $url) use ($connection): RecordingConnection {
            return $connection;
        };
    }

    /**
     * The REST join envelope — same shape the teardown/your-id suites pin.
     *
     * @return array<string, mixed>
     */
    private static function joinEnvelope(): array
    {
        return [
            'success' => true,
            'group' => [
                'group_id' => self::GROUP,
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
     * Dispatch one inbound frame through the live handleMessage gate.
     *
     * @param array<string, mixed> $frame
     */
    private function dispatch(array $frame): void
    {
        (new \ReflectionMethod($this->service, 'handleMessage'))
            ->invoke($this->service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    /**
     * Adopt this member's server-assigned id BEFORE the socket dials, so
     * every later frame assertion can key on the stable identity (SPEC §4.1
     * your_id law, S-console-once-29 — already on master via the adoption
     * suite; replayed here as fixture plumbing only).
     */
    private function join(): void
    {
        $this->transport->json(200, self::joinEnvelope());
        $this->service->joinRoom(self::GROUP)->then(null, static fn (): null => null);

        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'your_id' => self::SELF_ID,
            'group' => [
                'host_id' => 'member_host',
                'members' => [self::SELF_ID => ['id' => self::SELF_ID, 'name' => 'Drifter', 'is_host' => false]],
            ],
        ]);
    }

    private function connect(): void
    {
        /** @var \Closure $onConnect */
        $onConnect = $this->connection->onWebSocketConnect;
        $onConnect($this->connection);
    }

    /**
     * Every playback_sync frame the service has written to the socket,
     * decoded — live reader (the RecordingConnection's sent list keeps
     * growing; snapshots taken at construction time would go stale).
     *
     * @return list<array<string, mixed>>
     */
    private function reportFrames(): array
    {
        $frames = [];
        foreach ($this->connection->sent as $raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && ($decoded['type'] ?? null) === SyncPlayDialect::TYPE_PLAYBACK_SYNC) {
                $frames[] = $decoded;
            }
        }

        return $frames;
    }

    /**
     * Fire the 5.0s position-report periodic (the ping is index 0: it is
     * armed first at the shared onWebSocketConnect site; the report is index 1).
     */
    private function fireReportTick(): void
    {
        $periodics = array_values(
            array_filter($this->clock->pendingPeriodics, static fn ($t): bool => $t->getInterval() === 5.0)
        );

        $this->assertNotEmpty($periodics, 'the position report must be armed at the 5s cadence');
        foreach ($periodics as $timer) {
            ($timer->getCallback())($timer);
        }
    }

    /**
     * Seed one accepted sync sample the honest way (S-console-once-35): the
     * production 30.0s ping tick stamps the outstanding slot and writes the
     * client_time the server echoes; the pong answers with EXACTLY that
     * stamp — read back off the socket bytes, never synthesized — because a
     * pong now counts only against its own outstanding ping. The +20 ms
     * server lead keeps the RTT inside TimeSync::MAX_ACCEPTABLE_RTT so the
     * sample is ACCEPTED. After it, getSampleCount() > 0 and the report leg
     * is sync-ready (M-SYNCPLAY-12 flips).
     */
    private function seedSyncSample(): void
    {
        $timers = array_values(
            array_filter($this->clock->pendingPeriodics, static fn ($t): bool => $t->getInterval() === 30.0)
        );
        $this->assertNotEmpty($timers, 'the ping periodic must be armed at the 30s cadence');

        $before = count($this->connection->sent);
        foreach ($timers as $timer) {
            ($timer->getCallback())($timer);
        }

        $this->assertCount($before + 1, $this->connection->sent, 'the tick must write exactly one ping frame');
        $decoded = json_decode((string) $this->connection->sent[$before], true);
        $this->assertIsArray($decoded);
        $this->assertSame(
            SyncPlayDialect::TYPE_TIME_PING,
            $decoded['type'] ?? null,
            'the written frame must be a time_ping'
        );
        $this->assertIsInt($decoded['client_time'] ?? null, 'the ping must stamp an integer-ms client_time');

        $stamp = $decoded['client_time'];
        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 20,
        ]);
    }

    /**
     * A playback_sync frame in its WIRE shape — flat top-level fields
     * (`position`/`is_playing`/`member_id` ride the envelope next to `type`,
     * exactly as the server's echo and the directed nudge produce them),
     * plus the optional `nudge` object on the unicast leg.
     *
     * @param array<string, mixed> $fields
     */
    private function playbackSyncFrame(array $fields, ?array $nudge = null): array
    {
        $frame = array_merge(['type' => SyncPlayDialect::TYPE_PLAYBACK_SYNC], $fields);
        if ($nudge !== null) {
            $frame['nudge'] = $nudge;
        }

        return $frame;
    }

    // ------------------------------------------------------------------
    // Acceptance grep: the type constant is now a LIVE wire citizen.
    // ------------------------------------------------------------------

    public function testPlaybackSyncTypeIsWiredIntoTheService(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/src/Api/SyncPlay/SyncPlayService.php');

        self::assertGreaterThanOrEqual(1, substr_count($source, 'TYPE_PLAYBACK_SYNC'), 'the S416-registered vocabulary must gain real senders/consumers in the service');
        self::assertStringContainsString('Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_SYNC', $source, 'the report leg frames the type outbound');
        self::assertStringContainsString('case SyncPlayDialect::TYPE_PLAYBACK_SYNC:', $source, 'the consume leg dispatches the type inbound');
    }

    // ------------------------------------------------------------------
    // Outbound: playing-only, cadence-driven, stamp-honest reports.
    // ------------------------------------------------------------------

    public function testPositionTimerArmsAtFiveSecondsAlongsideThePing(): void
    {
        $this->join();
        $this->connect();

        self::assertSame([30.0, 5.0], array_map(static fn ($t): float => $t->getInterval(), $this->clock->pendingPeriodics), 'the 30s ping and the 5s position report arm together at the shared onWebSocketConnect site');
    }

    public function testPlayingMemberEmitsAnExactMsReportPerTick(): void
    {
        $this->join();
        $this->connect();
        $this->service->setLocalPositionProvider(static fn (): array => [123450, true]);

        $this->fireReportTick();

        $frames = $this->reportFrames();
        self::assertCount(1, $frames, 'one tick, one report — the cadence is per-tick, not per-frame-burst');
        $frame = $frames[0];
        unset($frame['type'], $frame['protocol_version']);

        self::assertSame(
            ['group_id' => self::GROUP, 'member_id' => self::SELF_ID, 'position' => 123450, 'is_playing' => true],
            $frame,
            'the wire payload is exactly group_id/member_id/position/exact-ms is_playing — nothing else while sync is not ready'
        );
    }

    public function testPausedMemberEmitsNoReport(): void
    {
        $this->join();
        $this->connect();
        $this->service->setLocalPositionProvider(static fn (): array => [123450, false]);

        $this->fireReportTick();

        self::assertSame([], $this->reportFrames(), 'a paused member emits NONE — the group anchor does not advance while paused; a paused report is pure fan-out');
    }

    public function testStoppedRoomStateEmitsNoReportAndKeepsTheAnchor(): void
    {
        $this->join();
        $this->connect();

        // No provider: the room's own state feeds the report leg (group
        // anchor + playback state), exactly as handleGroupState folds it.
        $this->dispatch($this->playbackSyncFrame(['position' => 777000, 'is_playing' => false]));

        self::assertSame(777000, $this->service->getPlaybackPosition(), 'a state-only echo still folds the group anchor');
        $this->fireReportTick();
        self::assertSame([], $this->reportFrames(), 'not playing → no report — the folded pause must gate the emit leg');
    }

    public function testReportCarriesNoStampWhileSyncIsNotReadyAndTheStampAfter(): void
    {
        $this->join();
        $this->connect();

        self::assertTrue($this->service->reportPosition(5000, true), 'a plain MEMBER may report — the report is a state report, not a host command');

        $frames = $this->reportFrames();
        self::assertCount(1, $frames);
        self::assertArrayNotHasKey('server_time', $frames[0], 'M-SYNCPLAY-12: zero accepted samples means the KEY IS OMITTED — never a fabricated zero stamp');

        $this->seedSyncSample();
        self::assertTrue($this->service->reportPosition(6000, true));
        $frames = $this->reportFrames();
        self::assertCount(2, $frames);
        self::assertArrayHasKey('server_time', $frames[1], 'once a TIME_PONG sample is accepted the stamp rides the report');
        self::assertIsInt($frames[1]['server_time']);
    }

    public function testReportBeforeTheSocketIsLiveIsRefusedSilently(): void
    {
        $this->join();

        self::assertFalse($this->service->reportPosition(1000, true), 'no socket, no send — the report leg keeps the same live-link guard as the command leg');
        self::assertSame([], $this->reportFrames());
    }

    public function testProviderGarbageIsSkippedNotFabricated(): void
    {
        $this->join();
        $this->connect();
        $this->service->setLocalPositionProvider(static fn () => 'nonsense');

        $this->fireReportTick();

        self::assertSame([], $this->reportFrames(), 'an invalid provider shape (not [int,bool]) emits NOTHING — no zeroed stand-in position');
    }

    // ------------------------------------------------------------------
    // Inbound: echo consumption (fold legs).
    // ------------------------------------------------------------------

    public function testEchoFoldsPositionAndPlayingStateIntoRoomShape(): void
    {
        $this->join();
        $this->connect();

        $this->dispatch($this->playbackSyncFrame(['position' => 888000, 'is_playing' => true]));

        self::assertSame(888000, $this->service->getPlaybackPosition(), 'SPEC §4.2: the echo folds GROUP position into the room state');
        self::assertSame('playing', $this->service->getPlaybackState(), 'SPEC §4.2: is_playing folds too — that is what gates the report leg');

        // A position-less, playing-only echo must NOT zero the anchor.
        $this->dispatch($this->playbackSyncFrame(['is_playing' => true]));
        self::assertSame(888000, $this->service->getPlaybackPosition(), 'an absent position never overwrites a known anchor');

        // Non-integer position / non-bool is_playing fold as absent.
        $this->dispatch($this->playbackSyncFrame(['position' => 'soon', 'is_playing' => 'yes']));
        self::assertSame(888000, $this->service->getPlaybackPosition(), 'untrusted scalars fold as ABSENT (Sanitize::intOrNull law), never as zero');
    }

    public function testOwnIdFrameIsConsumedWithoutCommandStyleSuppression(): void
    {
        $this->join();
        $this->connect();

        $nudges = [];
        $this->service->onNudge(static function (float $rate) use (&$nudges): void {
            $nudges[] = $rate;
        });

        // SPEC §9.1 S294: self-echo suppression is COMMANDS-only. A
        // playback_sync whose member_id is MY OWN adopted id must still be
        // consumed (for a host it is the only re-anchor source).
        $this->dispatch($this->playbackSyncFrame(['position' => 900000, 'is_playing' => true, 'member_id' => self::SELF_ID]));
        self::assertSame(900000, $this->service->getPlaybackPosition(), 'own-id echo consumed — no command-frame suppression');

        $this->dispatch($this->playbackSyncFrame(['position' => 900000], ['suggested_rate' => 1.05, 'drift_ms' => 2400, 'direction' => 'behind']));
        self::assertSame([1.05], $nudges, 'own-id NUDGE consumed too — the server addresses the drifting member by their own id');
    }

    // ------------------------------------------------------------------
    // Inbound: nudge rate application + clamping (acceptance).
    // ------------------------------------------------------------------

    public function testNudgeAppliesSuggestedRateWithinTheHonestBand(): void
    {
        $this->join();
        $this->connect();

        $seen = 0;
        $this->service->onNudge(static function () use (&$seen): void {
            ++$seen;
        });

        $this->dispatch($this->playbackSyncFrame(['position' => 123000, 'is_playing' => true], ['suggested_rate' => 1.05]));

        self::assertSame(1.05, $this->service->getPlaybackRate(), 'acceptance: a directed nudge adjusts the local rate by suggested_rate');
        self::assertSame(1, $seen, 'the nudge event fires once per directed frame (the surface leg)');
        self::assertSame(123000, $this->service->getPlaybackPosition(), 'a NUDGE frame is ALSO a group-state frame — its position folds like the echo (§4.2 shape: the unicast carries the group anchor too)');
    }

    /**
     * @return array<string, array{0: float, 1: float, 2: int}>
     */
    public static function rateBandProvider(): array
    {
        return [
            'in band, untouched' => [1.05, 1.05, 1],
            'at the ceiling' => [1.1, 1.1, 1],
            'at the floor' => [0.9, 0.9, 1],
            'above the producer ceiling' => [1.5, 1.0, 0],
            'below the producer floor' => [0.2, 1.0, 0],
            'absurd high' => [5.0, 1.0, 0],
            'absurd negative' => [-3.0, 1.0, 0],
        ];
    }

    #[DataProvider('rateBandProvider')]
    public function testSuggestedRateOutsideTheHonestBandIsDroppedNotClamped(float $sent, float $expected, int $expectedFired): void
    {
        $this->join();
        $this->connect();

        $fired = 0;
        $this->service->onNudge(static function () use (&$fired): void {
            ++$fired;
        });

        $this->dispatch($this->playbackSyncFrame(['is_playing' => true], ['suggested_rate' => $sent]));

        self::assertSame($expected, $this->service->getPlaybackRate(), 'rates inside [0.9, 1.1] — the server producer band (GroupState NUDGE_RATE_STEP=0.1) — apply verbatim; anything outside is DROPPED as fabricated (the library nudgeRateOrUndefined law, finding phlix-console-once-038): the old accept-and-clamp arm folded a 2.0 into a 1.1 the server never minted');
        self::assertSame($expectedFired, $fired, 'a dropped rate fires no correction event');
    }

    public function testGarbageOrAbsentRateNeverFabricatesACorrection(): void
    {
        $this->join();
        $this->connect();

        $fired = 0;
        $this->service->onNudge(static function () use (&$fired): void {
            ++$fired;
        });

        // Pre-seed a legitimate rate so "absent" is distinguishable from a reset.
        $this->dispatch($this->playbackSyncFrame([], ['suggested_rate' => 1.07]));
        self::assertSame(1.07, $this->service->getPlaybackRate());

        $this->dispatch($this->playbackSyncFrame([], ['suggested_rate' => 'abc']));
        self::assertSame(1.07, $this->service->getPlaybackRate(), 'a non-numeric rate reads as ABSENT (library law) — never applied, never zeroed');

        // INF/NAN cannot ride json_encode; send the wire form a hostile peer
        // could: a raw string number that is not finite.
        $raw = '{"type":"' . SyncPlayDialect::TYPE_PLAYBACK_SYNC . '","group":{},"nudge":{"suggested_rate":1e999}}';
        (new \ReflectionMethod($this->service, 'handleMessage'))->invoke($this->service, $raw);
        self::assertSame(1.07, $this->service->getPlaybackRate(), 'a non-finite rate is dropped as fabricated, rate unchanged');

        $this->dispatch($this->playbackSyncFrame([], ['drift_ms' => 9999]));
        self::assertSame(1.07, $this->service->getPlaybackRate(), 'a nudge WITHOUT suggested_rate fabricates nothing (negOrUndefined law)');

        self::assertSame(1, $fired, 'exactly the honest 1.07 fired; the fabrications fired nothing');
    }

    public function testEchoNeverResetsAHeldCorrection(): void
    {
        $this->join();
        $this->connect();

        $this->dispatch($this->playbackSyncFrame([], ['suggested_rate' => 0.95]));
        self::assertSame(0.95, $this->service->getPlaybackRate());

        // The echo broadcast — rateless by construction — must NOT silently
        // re-time the member back to 1.0: the absence-of-reset decision is
        // the OPEN estate item R-SP-W2-04 ("no reset frame exists; the only
        // observable is absence of a nudge"). The console holds the last
        // directed correction until the room identity changes.
        $this->dispatch($this->playbackSyncFrame(['position' => 555000, 'is_playing' => true]));

        self::assertSame(0.95, $this->service->getPlaybackRate(), 'R-SP-W2-04 console stance: absence of nudge is NOT a reset signal — the correction holds across echoes (documented open point; the estate-wide MUST is un-ruled)');
        self::assertSame(555000, $this->service->getPlaybackPosition(), 'the echo still folds its group legs while holding the rate');
    }

    public function testRoomIdentityChangeResetsTheHeldCorrection(): void
    {
        $this->join();
        $this->connect();
        $this->dispatch($this->playbackSyncFrame([], ['suggested_rate' => 1.1]));
        self::assertSame(1.1, $this->service->getPlaybackRate());

        $this->service->leaveRoom();

        self::assertSame(1.0, $this->service->getPlaybackRate(), 'the correction authority is room-scoped: leaving resets the rate (the one lawful reset the service owns, per §4.2 hold-until-identity-change)');
    }

    public function testTimerIsCancelledOnLeaveAndNoReportFollows(): void
    {
        $this->join();
        $this->connect();
        $this->service->setLocalPositionProvider(static fn (): array => [4242, true]);

        $this->fireReportTick();
        self::assertCount(1, $this->reportFrames());

        $this->service->leaveRoom();

        self::assertSame([], $this->clock->pendingPeriodics, 'leave tears the report timer down with the ping — no orphan ticks keep firing');
        $this->transport->json(200, self::joinEnvelope());
        $this->service->joinRoom(self::GROUP)->then(null, static fn (): null => null);
        self::assertCount(1, $this->reportFrames(), 'between rooms (socket down) nothing new emits');
    }

    // ------------------------------------------------------------------
    // Screen surface (PlayerScreen): queue drain + honest status.
    // ------------------------------------------------------------------

    public function testScreenSurfacesANudgeAndResetOnLeave(): void
    {
        $this->join();
        $this->connect();

        $screen = new PlayerScreen(
            MediaItem::fromArray(['id' => 'm1', 'name' => 'Test Movie', 'type' => 'movie', 'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc']),
            'https://srv.example',
            new ApiClient('https://srv.example', new FakeTransport()),
            static fn (string $url, int $cols, int $rows) => throw new \RuntimeException('the screen must not build a video player on this path'),
            $this->service
        );

        // The provider registered by initSyncPlay reads the (still null)
        // surface — no player, nothing to report, no fabrication:
        $this->fireReportTick();
        $this->dispatch($this->playbackSyncFrame(['position' => 700000, 'is_playing' => true]));
        self::assertSame([], $this->reportFrames(), 'no player surface → no outbound report bytes even while playing (the true-playhead seam is honest about its absence)');

        $this->dispatch($this->playbackSyncFrame(['position' => 700000, 'is_playing' => true], ['suggested_rate' => 1.05]));

        // The queued nudge msg drains on the next update() pass; the raw
        // Lang status stays locale-neutral (the × decoration is a RENDER-time
        // concern of the overlay label helper, never the stored string).
        // The screen is an immutable Elm model: every assertion keys on the
        // RETURNED clone, never the pre-update instance.
        [$drained] = $screen->update(new VideoTickMsg());

        self::assertSame(1.05, $drained->syncPlayRate(), 'the directed nudge reaches the screen through the shared queue');
        self::assertStringNotContainsString('×', $drained->syncPlayStatus(), 'the STORED status stays the raw Lang string — tests and screenspace consumers key on it');

        [$afterLeave] = $drained->update(new KeyMsg(KeyType::Char, 'l'));

        self::assertSame(1.0, $afterLeave->syncPlayRate(), 'leaving the room resets the surface correction');
        self::assertSame(1.0, $this->service->getPlaybackRate(), 'and the service SSOT with it');
    }

    public function testFramingEncodesTheReportWithProtocolVersionEnvelope(): void
    {
        $raw = Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_SYNC, [
            'group_id' => self::GROUP,
            'member_id' => self::SELF_ID,
            'position' => 123450,
            'is_playing' => true,
        ]);
        $decoded = json_decode((string) $raw, true);

        self::assertIsArray($decoded);
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_SYNC, $decoded['type']);
        self::assertSame(Framing::PROTOCOL_VERSION, $decoded['protocol_version'], 'the report rides the SAME versioned envelope as every other console frame (S426 seam)');
        self::assertArrayNotHasKey('server_time', $decoded);
    }
}
