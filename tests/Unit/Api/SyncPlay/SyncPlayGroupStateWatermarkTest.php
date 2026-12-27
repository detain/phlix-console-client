<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use Phlix\Shared\Relay\SyncPlayDialect;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;

/**
 * SPEC §10.1 per-room GROUP_STATE watermark (finding phlix-console-once-010,
 * step S-cononce-010).
 *
 * Before this step handleGroupState never read the envelope `timestamp`, kept
 * no high-water mark (zero 'watermark' hits repo-wide), and never compared
 * `group.group_id` to the live room — so a replayed or in-flight-late
 * group_state folded the room backwards silently. The cure gates the fold on
 * three §10.1 legs:
 *
 *  1. room identity — a group_state naming a DIFFERENT room than the mirror
 *     is ignored whole (zero side effects: no your_id adoption, no roster
 *     diff, no repaint);
 *  2. late frame — a trusted stamp more than the 2000 ms clock-step
 *     tolerance behind adjusted-now is skipped (logged);
 *  3. replay — a trusted stamp more than the tolerance below the room's
 *     high-water is skipped (logged). The watermark survives disconnects and
 *     re-scopes per room; equal and within-tolerance-older stamps adopt, and
 *     absent/untrusted stamps on either side always adopt — absence is not
 *     evidence of staleness.
 *
 * Frames ride the real receive path (handleMessage → handleGroupState), the
 * idiom the §9.2 identity pins established; the skip legs are pinned on both
 * sides (a skip that also convicted fresh frames reddens the adopt pins).
 */
final class SyncPlayGroupStateWatermarkTest extends TestCase
{
    private const ROOM = 'sp_watermark_room';

    private FakeTransport $transport;

    private FakeClockLoop $clock;

    /** @var list<RecordingConnection> */
    private array $connections = [];

    private SyncPlayService $service;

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

    private function closeLive(): void
    {
        $connection = end($this->connections);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        /** @var \Closure $onClose */
        $onClose = $connection->onClose;
        $onClose($connection);
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function dispatch(array $frame): void
    {
        $handle = new \ReflectionMethod($this->service, 'handleMessage');
        $handle->invoke($this->service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    private function nowMs(): int
    {
        return (int) (microtime(true) * 1000);
    }

    /**
     * A wire-shaped group_state for $roomId carrying $position and, when
     * $stampMs is given, an envelope timestamp — the shape both honest
     * producers mint (server Messages::frame / hub canonicalFrame stamp
     * microtime-ms at emit; GroupState::getState always names the group).
     *
     * @return array<string, mixed>
     */
    private function groupState(
        int $position,
        ?int $stampMs = null,
        string $roomId = self::ROOM,
        array $extra = [],
    ): array {
        $frame = [
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'protocol_version' => 1,
            'group' => $extra + [
                'group_id' => $roomId,
                'host_id' => 'member_host',
                'members' => ['member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true]],
                'playback_position' => $position,
            ],
        ];

        if ($stampMs !== null) {
            $frame['timestamp'] = $stampMs;
        }

        return $frame;
    }

    private function position(): int
    {
        $property = new \ReflectionProperty(SyncPlayService::class, 'playbackPosition');

        return $property->getValue($this->service);
    }

    /**
     * Run $body with error_log pointed at a scratch file and hand back
     * everything it wrote (the sink-capture idiom of the 084 probe).
     */
    private function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-cononce010-');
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

    // ---- leg 2: late frames against adjusted-now ------------------------------

    public function testLateFrameIsSkippedAndLogged(): void
    {
        $this->join();
        $this->connectLive();

        $events = 0;
        $this->service->onGroupState(static function () use (&$events): void {
            $events++;
        });

        $t = $this->nowMs();
        $this->dispatch($this->groupState(1000, $t));
        self::assertSame(1000, $this->position(), 'precondition: the fresh fold adopts');
        self::assertSame(1, $events);

        // A frame minted a minute ago is backlog, not state: skipped, logged,
        // and the room keeps the fresher fold.
        $sink = $this->captureErrorLog(function () use ($t): void {
            $this->dispatch($this->groupState(2000, $t - 60_000));
        });

        self::assertSame(1000, $this->position(), 'a state older than adjusted-now minus the tolerance must not fold');
        self::assertSame(1, $events, 'the refused frame repaints nothing');
        self::assertStringContainsString('refused as stale', $sink, 'the skip is logged, never dark');
    }

    public function testWithinToleranceLateFrameStillAdopts(): void
    {
        $this->join();
        $this->connectLive();

        $t = $this->nowMs();
        $this->dispatch($this->groupState(1000, $t));

        // 1500 ms behind adjusted-now is inside the clock-step tolerance —
        // the drop is a strict magnitude comparison, never a blanket one.
        $this->dispatch($this->groupState(2000, $t - 1_500));

        self::assertSame(2000, $this->position(), 'a within-tolerance refresh adopts');
    }

    // ---- leg 3: replay behind the per-room high-water -------------------------

    public function testReplayBehindWatermarkIsSkippedEvenWhenFreshAgainstTheClock(): void
    {
        $this->join();
        $this->connectLive();

        $events = 0;
        $this->service->onGroupState(static function () use (&$events): void {
            $events++;
        });

        $t = $this->nowMs();
        // A stamp 10 s ahead of this client's clock (server-clock lead, or the
        // leading edge of a step): passes the adjusted-now leg, sets the
        // high-water at t+10000.
        $this->dispatch($this->groupState(1000, $t + 10_000));
        self::assertSame(1, $events);

        // A replay stamped at plain "now" is FRESH against leg 2 but 10 s
        // behind the room's high-water: the watermark is what convicts it.
        $sink = $this->captureErrorLog(function () use ($t): void {
            $this->dispatch($this->groupState(2000, $t));
        });

        self::assertSame(1000, $this->position(), 'the replay must not rewind the room');
        self::assertSame(1, $events, 'the refused replay repaints nothing');
        self::assertStringContainsString('refused as a replay', $sink);

        // A frame beyond the tolerance behind the watermark but still ahead
        // of nothing... honest fresh state outranks the surviving watermark.
        $this->dispatch($this->groupState(3000, $t + 30_000));
        self::assertSame(3000, $this->position(), 'fresh state always outranks a surviving watermark');
        self::assertSame(2, $events);
    }

    public function testEqualStampRefreshesAdoptAndTheWatermarkFollowsDown(): void
    {
        $this->join();
        $this->connectLive();

        $events = 0;
        $this->service->onGroupState(static function () use (&$events): void {
            $events++;
        });

        $t = $this->nowMs();
        $this->dispatch($this->groupState(1000, $t + 5_000));
        // Same-millisecond refreshes are real on ms clocks: EQUAL adopts.
        $this->dispatch($this->groupState(2000, $t + 5_000));
        // And the watermark FOLLOWS every adopted trusted stamp in both
        // directions — a sustained server clock step moves the guard with
        // the clock instead of freezing the room behind a stale epoch.
        $this->dispatch($this->groupState(3000, $t + 4_000));
        self::assertSame(3, $events, 'equal and within-tolerance-older stamps adopt');
        self::assertSame(3000, $this->position());

        // The slot now sits at t+4000: a replay 5 s below THAT is refused,
        // proving the downward-follow re-scoped the guard.
        $this->captureErrorLog(function () use ($t): void {
            $this->dispatch($this->groupState(4000, $t - 1_000));
        });
        self::assertSame(3, $events, 'the downward-moved watermark still convicts older replays');
        self::assertSame(3000, $this->position());
    }

    // ---- trust law: absence is never evidence ---------------------------------

    public function testAbsentOrUntrustedStampsAlwaysAdopt(): void
    {
        $this->join();
        $this->connectLive();

        $events = 0;
        $this->service->onGroupState(static function () use (&$events): void {
            $events++;
        });

        $t = $this->nowMs();
        $this->dispatch($this->groupState(1000, $t + 10_000));
        // Absent stamp: adopts, and the watermark is untouched by it.
        $this->dispatch($this->groupState(2000, null));
        // Out-of-band (1e18 has no honest epoch-ms producer), non-int and
        // below-floor stamps are untrusted — the same lane as absent.
        $this->dispatch($this->groupState(3000, 10_000_000_000_000_000));
        $stringStamp = $this->groupState(4000, $t);
        $stringStamp['timestamp'] = '1771000000000';
        $this->dispatch($stringStamp);
        $this->dispatch($this->groupState(5000, 500));

        self::assertSame(5, $events, 'an untrusted stamp on either side adopts — absence is not evidence of staleness');
        self::assertSame(5000, $this->position());

        // The slot still holds t+10000 (untrusted folds never move it): a
        // trusted replay below it is still refused.
        $this->captureErrorLog(function () use ($t): void {
            $this->dispatch($this->groupState(6000, $t));
        });
        self::assertSame(5, $events);
        self::assertSame(5000, $this->position(), 'the untrusted frames folded position but never the guard');
    }

    // ---- the watermark is connection-scoped-surviving, room-scoped ------------

    public function testWatermarkSurvivesDisconnectAndRejoinOfTheSameRoom(): void
    {
        $this->join();
        $this->connectLive();

        $events = 0;
        $this->service->onGroupState(static function () use (&$events): void {
            $events++;
        });

        $t = $this->nowMs();
        $this->dispatch($this->groupState(1000, $t + 10_000));

        // The stale backlog IN FLIGHT across a reconnect IS the convicted
        // class, so the slot must NOT reset on disconnect.
        $this->closeLive();
        $this->join();

        $sink = $this->captureErrorLog(function () use ($t): void {
            $this->dispatch($this->groupState(2000, $t + 1_000));
        });
        self::assertSame(1000, $this->position(), 'a replay racing the reconnect must not rewind the rejoined room');
        self::assertSame(1, $events);
        self::assertStringContainsString('refused as a replay', $sink, 'the watermark survived the drop');

        // Honest fresh state on the new connection outranks it.
        $this->dispatch($this->groupState(3000, $t + 30_000));
        self::assertSame(3000, $this->position());
        self::assertSame(2, $events);
    }

    public function testStaleStampForADifferentRoomIsNotTheConvictedClass(): void
    {
        $this->join(self::ROOM);
        $this->connectLive();

        $t = $this->nowMs();
        $this->dispatch($this->groupState(1000, $t + 10_000));

        // Room switch through the lawful door: drop, rejoin the OTHER room.
        $this->closeLive();
        $this->join('sp_other_room');

        $events = 0;
        $this->service->onGroupState(static function () use (&$events): void {
            $events++;
        });

        // Same low stamp the first room's watermark would convict — but the
        // slot is scoped to the last adopted room, so it adopts and moves.
        $this->dispatch($this->groupState(2000, $t + 1_000, 'sp_other_room'));
        self::assertSame(1, $events, 'a stamp for a DIFFERENT room adopts, moving the slot');
        self::assertSame(2000, $this->position());

        // And the slot now guards the NEW room: a replay below it is refused.
        $this->captureErrorLog(function () use ($t): void {
            $this->dispatch($this->groupState(3000, $t - 5_000, 'sp_other_room'));
        });
        self::assertSame(1, $events);
        self::assertSame(2000, $this->position());
    }

    // ---- leg 1: room identity --------------------------------------------------

    public function testForeignRoomGroupStateIsIgnoredWithZeroSideEffects(): void
    {
        $this->join();
        $this->connectLive();

        $placeholderId = $this->service->getMemberId();
        self::assertStringStartsWith('console-', $placeholderId, 'precondition: identity not yet adopted');

        $events = 0;
        $this->service->onGroupState(static function () use (&$events): void {
            $events++;
        });

        $t = $this->nowMs();
        // A group_state naming a room this client never joined — with a
        // juicy envelope-level your_id and a fresh roster. It must fold
        // NOTHING (the gate runs before the identity-adoption leg).
        $foreign = $this->groupState(9_000_000, $t, 'sp_not_my_room', ['playback_state' => 'playing']);
        $foreign['your_id'] = 'stolen-identity';
        $sink = $this->captureErrorLog(function () use ($foreign): void {
            $this->dispatch($foreign);
        });

        self::assertSame(0, $events, 'a foreign-room state repaints nothing');
        self::assertSame($placeholderId, $this->service->getMemberId(), 'a foreign-room ack must not adopt identity');
        self::assertSame([], $this->service->getMembers(), 'a foreign-room roster must not land');
        self::assertSame(0, $this->position(), 'the foreign playhead must not fold');
        self::assertStringContainsString('other than the current one', $sink);

        // The refused frame also never touched the watermark slot: an honest
        // fresh fold for the LIVE room right after adopts normally.
        $this->dispatch($this->groupState(1000, $t + 2_000));
        self::assertSame(1, $events);
        self::assertSame(1000, $this->position());
    }

    public function testFrameWithoutGroupIdIsNotAnIdentitySignal(): void
    {
        $this->join();
        $this->connectLive();

        $events = 0;
        $this->service->onGroupState(static function () use (&$events): void {
            $events++;
        });

        // Older/ack-shaped producers omit the id leg: absence is not a
        // mismatch, and §10.2's recovery law needs the fold to land.
        $frame = $this->groupState(1000, $this->nowMs());
        unset($frame['group']['group_id']);
        $this->dispatch($frame);

        self::assertSame(1, $events, 'a group_state without a group_id adopts');
        self::assertSame(1000, $this->position());
    }
}
