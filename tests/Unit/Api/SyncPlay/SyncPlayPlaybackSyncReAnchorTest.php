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

/**
 * S-playback-04 (finding phlix-console-playback-002, SPEC §4.2/§5): the
 * inbound `syncplay_playback_sync` echo RE-ANCHORS with the §5
 * adjusted-position formula instead of folding the raw sampled position.
 *
 * The echo is the group's LIVE anchor — SPEC §9.1 S294 names it "the only
 * re-anchor source" for a host — and it pairs `position` with `server_time`,
 * the as-of instant the formula interpolates from. A raw fold re-anchors to
 * where the group WAS when the server sampled, so every consumption drags
 * the anchor back by one report cadence: rubber-band posture against the
 * group clock. The advance law mirrors the command path's:
 *
 *  - trustworthy stamp (§4 delivery bands: >= 1e12 ms verbatim = hub shape;
 *    [1e9, 4e9) x1000 = :8097 UNIX-seconds shape) AND is_playing === true
 *    -> position + synchronized elapsed * driftRate;
 *  - paused -> HELD verbatim ("interpolate ONLY while playing", §5);
 *  - absent / junk / out-of-band stamp -> verbatim (absence is legal per
 *    §4.2 and M-SYNCPLAY-12; interpolation from a bogus magnitude is the
 *    mis-seek this law exists to kill — the unconverted-seconds leg below
 *    would interpolate ~57 years of phantom elapsed time);
 *  - negative elapsed floors at 0 (§5 MUST): a future stamp holds the
 *    commanded position, never rewinds through the content.
 *
 * The service's TimeSync runs on the real clock (no fake-wall-clock seam
 * exists here), so stamps are minted by reading the service's own
 * synchronized time off a REPORT frame it just wrote — the advance is then
 * pinned with honest sub-second bands around the known offset. The
 * offset cancels between the two readings; elapsed is the real time between
 * them plus the deliberate lead.
 *
 * Harness is the SyncPlayPlaybackSyncTest mirror (join/your_id adoption,
 * framed dispatch, production ping seeding of one accepted sample); the
 * stamp-less goldens there stay verbatim by this design and prove unmoved.
 */
final class SyncPlayPlaybackSyncReAnchorTest extends TestCase
{
    /** The id the server adopts for this member via `your_id` (SPEC §4.1). */
    private const SELF_ID = 'member_reanchor04';

    private const GROUP = 'sp_9a04reanchor0001';

    /** Deliberate lead between the minted stamp and the echo's as-of instant. */
    private const LEAD_MS = 45_000;

    /** Same-content echo position every advance leg starts from. */
    private const P = 400_000;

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
     * Join and adopt the server-assigned id (SPEC §4.1 your_id law) before
     * the socket dials, exactly as the echo suite's fixture plumbing.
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
     * Seed one accepted sync sample the honest way (production ping tick,
     * pong answered with the client_time read back off the socket bytes).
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
        $this->assertSame(SyncPlayDialect::TYPE_TIME_PING, $decoded['type'] ?? null);
        $this->assertIsInt($decoded['client_time'] ?? null);

        $stamp = $decoded['client_time'];
        $this->dispatch([
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 20,
        ]);
    }

    /**
     * Every playback_sync frame the service has written to the socket.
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
     * Mint the service's own synchronized-now (ms) by firing a real report
     * and reading the `server_time` leg it just stamped through
     * TimeSync::getSynchronizedTime(). Any later consumption evaluates its
     * elapsed against the SAME clock and the SAME offset, so the offset
     * cancels and elapsed = lead + real time between the two readings.
     */
    private function syncNowMs(): int
    {
        $before = count($this->reportFrames());
        $this->assertTrue($this->service->reportPosition(1, true), 'a connected, sync-ready member may report');
        $frames = $this->reportFrames();
        $this->assertCount($before + 1, $frames, 'the report wrote exactly one frame');
        $stamp = $frames[$before]['server_time'] ?? null;
        $this->assertIsInt($stamp, 'a sync-ready report must carry an int-ms server_time');
        $this->assertGreaterThanOrEqual(1_000_000_000_000, $stamp, 'the stamp must be epoch-MS magnitude');

        return $stamp;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function playbackSyncFrame(array $fields): array
    {
        return array_merge(['type' => SyncPlayDialect::TYPE_PLAYBACK_SYNC], $fields);
    }

    // ------------------------------------------------------------------
    // The advance conviction (red at parent: raw fold anchors at P).
    // ------------------------------------------------------------------

    public function testStampedPlayingEchoAdvancesAnchorBySynchronizedElapsed(): void
    {
        $this->join();
        $this->connect();
        $this->seedSyncSample();

        $syncNow = $this->syncNowMs();
        $this->dispatch($this->playbackSyncFrame([
            'position' => self::P,
            'is_playing' => true,
            'server_time' => $syncNow - self::LEAD_MS,
        ]));

        $anchor = $this->service->getPlaybackPosition();
        self::assertGreaterThanOrEqual(
            self::P + self::LEAD_MS,
            $anchor,
            'SPEC §5: an echo whose as-of instant predates consumption by 45s must re-anchor AHEAD, not to where the group was'
        );
        self::assertLessThanOrEqual(
            self::P + self::LEAD_MS + 300,
            $anchor,
            'the advance is the synchronized elapsed only (real ms between the two clock readings is a handful) — no phantom interpolation'
        );
    }

    public function testSecondsStampedEchoIsNormalizedNotInterpolatedFromNineteenSeventy(): void
    {
        $this->join();
        $this->connect();
        $this->seedSyncSample();

        $syncNow = $this->syncNowMs();
        // The :8097 producer shape (server oracle SyncPlayManager echo:
        // `'server_time' => time()`): epoch SECONDS. Interpolating it as ms
        // would read the stamp as 1970 and mint ~57 years of elapsed.
        $seconds = intdiv($syncNow, 1000) - intdiv(self::LEAD_MS, 1000);
        $this->dispatch($this->playbackSyncFrame([
            'position' => self::P,
            'is_playing' => true,
            'server_time' => $seconds,
        ]));

        $anchor = $this->service->getPlaybackPosition();
        // x1000-normalized elapsed ∈ [45000, 45999] + real ms between readings
        // (seconds truncation adds up to a second of headroom).
        self::assertGreaterThanOrEqual(self::P + self::LEAD_MS, $anchor, 'the seconds-band stamp must normalize x1000 and advance');
        self::assertLessThan(self::P + self::LEAD_MS + 2_000, $anchor, 'conversion honesty upper bound: seconds treated as raw ms would advance by ~1.79e12, not ~45s');
    }

    public function testOwnIdStampedEchoAdvancesToo(): void
    {
        $this->join();
        $this->connect();
        $this->seedSyncSample();

        $syncNow = $this->syncNowMs();
        // SPEC §9.1 S294: echo suppression is COMMANDS-only — a stamped
        // frame carrying my own id (the host's re-anchor source) advances
        // under the same law as a foreign one.
        $this->dispatch($this->playbackSyncFrame([
            'position' => self::P,
            'is_playing' => true,
            'member_id' => self::SELF_ID,
            'server_time' => $syncNow - self::LEAD_MS,
        ]));

        $anchor = $this->service->getPlaybackPosition();
        self::assertGreaterThanOrEqual(self::P + self::LEAD_MS, $anchor, 'own-id echo is consumed AND re-anchored — suppression does not reach playback_sync');
        self::assertLessThanOrEqual(self::P + self::LEAD_MS + 300, $anchor);
    }

    public function testNudgeUnicastPositionAnchorsUnderTheSameLaw(): void
    {
        $this->join();
        $this->connect();
        $this->seedSyncSample();

        $nudges = [];
        $this->service->onNudge(static function (float $rate) use (&$nudges): void {
            $nudges[] = $rate;
        });

        $syncNow = $this->syncNowMs();
        $frame = $this->playbackSyncFrame([
            'position' => self::P,
            'is_playing' => true,
            'member_id' => self::SELF_ID,
            'server_time' => $syncNow - self::LEAD_MS,
        ]);
        $frame['nudge'] = ['suggested_rate' => 1.05, 'drift_ms' => 2400, 'direction' => 'behind'];
        $this->dispatch($frame);

        self::assertSame([1.05], $nudges, 'the nudge leg is untouched by the re-anchor law');
        $anchor = $this->service->getPlaybackPosition();
        self::assertGreaterThanOrEqual(self::P + self::LEAD_MS, $anchor, 'a directed nudge carries the group anchor too (§4.2 shape) — it folds under the same advance law');
        self::assertLessThanOrEqual(self::P + self::LEAD_MS + 300, $anchor);
    }

    // ------------------------------------------------------------------
    // The hold legs: playing-gate, absence, junk, future floor.
    // ------------------------------------------------------------------

    public function testPausedEchoHoldsAnchorVerbatim(): void
    {
        $this->join();
        $this->connect();
        $this->seedSyncSample();

        $syncNow = $this->syncNowMs();
        $this->dispatch($this->playbackSyncFrame([
            'position' => 500_000,
            'is_playing' => false,
            'server_time' => $syncNow - self::LEAD_MS,
        ]));

        self::assertSame(
            500_000,
            $this->service->getPlaybackPosition(),
            'SPEC §5 consumer law (the command path pause arm already obeys): interpolate ONLY while playing — a paused echo HOLDs the position it carries'
        );
        self::assertSame('paused', $this->service->getPlaybackState());
    }

    public function testAbsentStampFoldsVerbatimLikeGroupState(): void
    {
        $this->join();
        $this->connect();
        $this->seedSyncSample();

        $this->dispatch($this->playbackSyncFrame(['position' => 600_000, 'is_playing' => true]));

        self::assertSame(
            600_000,
            $this->service->getPlaybackPosition(),
            '§4.2 + M-SYNCPLAY-12: absence is legal — no as-of instant, no interpolation, verbatim fold (the existing stamp-less goldens keep this exact shape)'
        );
    }

    public function testJunkStampIsNotTrustworthyAndFoldsVerbatim(): void
    {
        $this->join();
        $this->connect();
        $this->seedSyncSample();

        // Out-of-band (relative uptime), above the epoch-ms ceiling, below
        // both bands, non-int: none of these are as-of instants.
        // Interpolating from them is the mis-seek the §4 band law exists to
        // kill.
        $this->dispatch($this->playbackSyncFrame(['position' => 610_000, 'is_playing' => true, 'server_time' => 999]));
        self::assertSame(610_000, $this->service->getPlaybackPosition(), 'a stamp under the epoch bands is junk — verbatim');

        $this->dispatch($this->playbackSyncFrame(['position' => 620_000, 'is_playing' => true, 'server_time' => 5_000_000_000_000_000]));
        self::assertSame(620_000, $this->service->getPlaybackPosition(), 'a far-future magnitude has no honest epoch-ms producer — the S-playback-013 ceiling refuses it and the position folds verbatim');

        $this->dispatch($this->playbackSyncFrame(['position' => 630_000, 'is_playing' => true, 'server_time' => 'soon']));
        self::assertSame(630_000, $this->service->getPlaybackPosition(), 'a non-int stamp fails the §4.2 int law — verbatim');
    }

    public function testFutureStampedEchoFloorsAtTheCommandedPosition(): void
    {
        $this->join();
        $this->connect();
        $this->seedSyncSample();

        $syncNow = $this->syncNowMs();
        $this->dispatch($this->playbackSyncFrame([
            'position' => self::P,
            'is_playing' => true,
            'server_time' => $syncNow + self::LEAD_MS,
        ]));

        self::assertSame(
            self::P,
            $this->service->getPlaybackPosition(),
            'NEGATIVE-ELAPSED FLOOR (SPEC §5 MUST): a future-landing stamp holds the commanded position — never rewinds the playhead through the content'
        );
    }

    public function testAdvanceLawKeysOnStampTrustNotSyncReadiness(): void
    {
        $this->join();
        $this->connect();

        // No seedSyncSample(): the advance law keys on STAMP TRUST, not on
        // sync-readiness — with zero samples offset is 0 and driftRate 1.0,
        // so the elapsed interpolated off the raw local clock is still the
        // real wall time. The band bound is what matters: the raw fold
        // anchored AT P.
        $localNowMs = (int) floor(microtime(true) * 1000);
        $this->dispatch($this->playbackSyncFrame([
            'position' => self::P,
            'is_playing' => true,
            'server_time' => $localNowMs - self::LEAD_MS,
        ]));

        $anchor = $this->service->getPlaybackPosition();
        self::assertGreaterThanOrEqual(self::P + self::LEAD_MS, $anchor, 'unsynced does not mean unanchored — a trustworthy stamp advances off the raw clock too');
        self::assertLessThanOrEqual(self::P + self::LEAD_MS + 300, $anchor);
    }
}
