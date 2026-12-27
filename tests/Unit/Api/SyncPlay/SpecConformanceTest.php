<?php

/**
 * SPEC §9/§10 golden-vector conformance layer (finding phlix-console-once-066,
 * step S-console-once-53).
 *
 * The wire contract for SyncPlay lives in ONE place — the versioned
 * phlix-syncplay SPEC.md — and every client either links the library that
 * implements it or hand-ports it. This class is the console's ported leg of
 * the "shared golden vectors" option adjudicated in
 * docs/dev/syncplay-port-convergence.md: each row below is a worked example
 * read ONLY from the SPEC text (section cited per vector), authored against
 * the console's real receive path (handleMessage → handler) or the pure
 * pacing/reset laws, never reverse-engineered from implementation.
 *
 * Not a replacement for the behavioral unit pins (SyncPlayYourIdAdoptionTest,
 * SyncPlayPongValidationTest, SyncPlayPlaybackCommandSelfEchoTest, …): those
 * pin the cure stories; this layer pins the CONTRACT text, so a future edit
 * that silently re-diverges the port from the SPEC reddens a row that names
 * its section. Vectors the SPEC mandates that the console port does NOT
 * implement are recorded honestly in the ledger below and in the ADR rather
 * than faked green or skipped — closing them is the follow-up decision.
 *
 * Vector ledger (SPEC.md @ the vendored checkout):
 *  §9 item 2   host-only COMMAND refusals + ungated member state report — HERE
 *  §9.2        ctor-id / stamped-id coupling truth table                — HERE
 *  §9.1        echo suppression is COMMAND-frames-only (S294)          — HERE
 *  §10.1 (1)   TimeSync.reset() restores the pristine estimator        — HERE
 *  §10.1 (1-3) generation loss drops all three stale pieces            — HERE
 *  §10.1 pace  outstanding-ping pacing / MAX_ACCEPTABLE_RTT loss escape — HERE
 *  §10.1 pong  the four-step pong ladder                               — HERE
 *  §4/§10.1    advisory stamp-trust legs (band, attestation, shape)    — HERE
 *  §10.2       recovery: fresh group_state is the only resume path     — HERE
 *  §10.1 latch post-leave intended-membership latch   — HERE (refusal arm
 *              in handleGroupState; the join-harness pin rides
 *              SyncPlayLeaveRoomTest, the re-arm legs the create/join doors)
 *  §3 dedupe   same-host host_elect replay is a whole no-op            — HERE
 *  §2 envelope refused envelope is logged, never dark                  — HERE
 *  §4.1 fold   group_state position clamps into [0, duration] — HERE
 *              (SyncPlayPlausibleStampFuzzTest)
 *  §4.2 nudge  out-of-band suggested_rate dropped, not clamped — HERE
 *              (SyncPlayPlaybackSyncTest)
 *  §4.3 typing indicators expire at the local TTL — HERE
 *              (SyncPlayQueueChatDispatchTest)
 *  §10.1 fold  stale-replay monotonic-stamp watermark — GAP (not ported;
 *              ADR row — this is the vectors-first guard's primary catch)
 *  §9.3        one-seat-per-identity last-wins — server-side law, no
 *              client leg (noted, never pinned here)
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayControlResult;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\TimeSync;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpecConformanceTest extends TestCase
{
    /**
     * Build a fresh service with no live socket. Handlers are driven through
     * handleMessage exactly as the wire drives them.
     */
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
        $handle->invoke($service, json_encode($message, JSON_THROW_ON_ERROR));
    }

    private function property(object $owner, string $name): \ReflectionProperty
    {
        $property = new \ReflectionProperty($owner, $name);

        return $property;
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

    // ------------------------------------------------------------------
    // SPEC §9 item 2 — the host-only set is play/pause/seek/queue/transfer;
    // playback_sync is NOT in it (member-permitted state report).
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostOnlyCommandProvider(): array
    {
        return [
            'play' => ['play'],
            'pause' => ['pause'],
            'seek' => ['seek'],
        ];
    }

    /**
     * SPEC §9 item 2: the three COMMAND senders this port exposes MUST refuse
     * by connection identity with the NOT_HOST outcome — and the identity gate
     * is evaluated BEFORE any transport gate (a never-connected, never-hosted
     * service answers NOT_HOST, not NOT_CONNECTED). queue/transfer have no
     * console sender (ADR row). The refusal set mirrors the producers':
     * server SyncPlayManager NOT_HOST arms, hub relay mirror.
     */
    #[DataProvider('hostOnlyCommandProvider')]
    public function testSpec9HostOnlyCommandsRefuseByConnectionIdentity(string $verb): void
    {
        $service = $this->service();
        $result = match ($verb) {
            'play' => $service->sendPlay(1000),
            'pause' => $service->sendPause(1000),
            default => $service->sendSeek(1000, 2000),
        };

        self::assertSame(
            SyncPlayControlResult::NOT_HOST,
            $result,
            'SPEC §9 item 2: ' . $verb . ' is host-only and the identity gate precedes the transport gate'
        );
        self::assertTrue($result->isRefusal());
    }

    /**
     * SPEC §9 item 2 (M-SYNCPLAY-17 correction): `syncplay_playback_sync`
     * sits OUTSIDE the host-only set — its client-side path has no NOT_HOST
     * arm at all. On identical state (member of a hosted room, socket down)
     * the command sender refuses with NOT_HOST while the state report is
     * gated only by transport.
     */
    public function testSpec9MemberStateReportCarriesNoHostArm(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState('u-host'));

        self::assertFalse($service->isHost(), 'this vector speaks as a member');
        self::assertSame(SyncPlayControlResult::NOT_HOST, $service->sendPlay(1000), 'commands gate on host identity');
        self::assertFalse(
            $service->reportPosition(1000, true),
            'SPEC §9 item 2: the report path has no host arm — it fails only on the absent socket'
        );
    }

    // ------------------------------------------------------------------
    // SPEC §9.2 — the ctor id is only a placeholder; local identity
    // decisions are meaningful only against the server-stamped your_id.
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: mixed, 1: bool, 2: bool}>
     */
    public static function identityAdoptionProvider(): array
    {
        return [
            'stamped host matches' => ['u-42', true, false],
            'stamped member differs' => ['u-7', false, false],
            'absent your_id keeps placeholder' => [null, false, true],
            'empty your_id never reopens' => ['', false, true],
            'non-string your_id is not a signal' => [42, false, true],
        ];
    }

    /**
     * SPEC §9.2 truth table: isHost is `host_id === adopted id`, and the only
     * adopted id that can light it is the server-stamped one. Absent/empty/
     * wrong-typed your_id leaves the fabricated placeholder sealed in
     * (mismatch = permanently-false host — mobile's dead-host class).
     *
     * @param mixed $yourId
     */
    #[DataProvider('identityAdoptionProvider')]
    public function testSpec92CtorIdMustEqualStampedIdentity(
        mixed $yourId,
        bool $expectHost,
        bool $expectPlaceholder
    ): void {
        $service = $this->service();
        $frame = $this->groupState('u-42');
        if ($yourId !== null) {
            $frame['your_id'] = $yourId;
        }
        $this->dispatch($service, $frame);

        self::assertSame($expectHost, $service->isHost());
        if ($expectPlaceholder) {
            self::assertStringStartsWith('console-', $service->getMemberId());
        } else {
            self::assertSame((string) $yourId, $service->getMemberId());
        }
    }

    // ------------------------------------------------------------------
    // SPEC §9.1 — self-echo suppression applies to COMMAND frames only;
    // the S294 echo of playback_sync MUST be consumed even by the host.
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: array<string, int>}>
     */
    public static function commandFrameProvider(): array
    {
        return [
            'play' => [SyncPlayDialect::TYPE_PLAYBACK_PLAY, ['position' => 1234]],
            'pause' => [SyncPlayDialect::TYPE_PLAYBACK_PAUSE, ['position' => 2222]],
            'seek' => [SyncPlayDialect::TYPE_PLAYBACK_SEEK, ['to_position' => 3333]],
        ];
    }

    /**
     * §9.1 COMMAND legs: after adopting the stamped id, a command frame
     * re-stamped with THIS connection's id is an echo of what the local
     * player already executed — dropped; a foreign id obeys; a frame with
     * NO member_id cannot equal anything and obeys fail-open.
     *
     * @param array<string, int> $payload
     */
    #[DataProvider('commandFrameProvider')]
    public function testSpec91EchoSuppressionCoversCommandFramesOnly(string $type, array $payload): void
    {
        $service = $this->service();

        // LW-044 grouped-delivery law (S-cononce-011): the command trio is
        // room-scoped and a session-less client refuses it at the dispatch
        // guard, so this §9.1 pin runs inside a room — otherwise the obey
        // legs would pass vacuously on an empty $applied.
        (new \ReflectionProperty(SyncPlayService::class, 'session'))->setValue(
            $service,
            new SyncPlaySession('room-1', 'https://srv'),
        );

        $adopted = 'u-42';
        $frame = $this->groupState($adopted);
        $frame['your_id'] = $adopted;
        $this->dispatch($service, $frame);

        $applied = [];
        $service->onPlaybackCommand(static function (SyncPlayPlaybackCommand $command) use (&$applied): void {
            $applied[] = $command;
        });

        $this->dispatch($service, ['type' => $type, ...$payload, 'member_id' => $adopted]);
        self::assertCount(0, $applied, 'SPEC §9.1: own re-stamped command echo must not double-apply');

        $this->dispatch($service, ['type' => $type, ...$payload, 'member_id' => 'u-9']);
        self::assertCount(1, $applied, 'SPEC §9.1: a foreign command obeys');

        $this->dispatch($service, ['type' => $type, ...$payload]);
        self::assertCount(2, $applied, 'SPEC §9.1: absent member_id fails open to obey, never a default drop');
    }

    /**
     * §9.1 S294 exception: the host MUST consume its own echoed
     * playback_sync (a one-member group's only re-anchor source). The frame
     * arrives stamped with the host id — suppression does not reach it.
     */
    public function testSpec91HostConsumesItsOwnEchoedStateReport(): void
    {
        $service = $this->service();

        // LW-044 grouped-delivery law (S-cononce-011): playback_sync is one
        // of the five room-scoped fan-outs refused by a session-less client,
        // so this S294 pin runs inside a room.
        (new \ReflectionProperty(SyncPlayService::class, 'session'))->setValue(
            $service,
            new SyncPlaySession('room-1', 'https://srv'),
        );

        $adopted = 'u-42';
        $frame = $this->groupState($adopted);
        $frame['your_id'] = $adopted;
        $this->dispatch($service, $frame);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_PLAYBACK_SYNC,
            'member_id' => $adopted,
            'position' => 9000,
            'is_playing' => true,
        ]);

        self::assertSame(9000, $service->getPlaybackPosition(), 'SPEC §9.1 (S294): own echoed sync lands');
        self::assertSame('playing', $service->getPlaybackState());
    }

    // ------------------------------------------------------------------
    // SPEC §10.1 — the transient state a disconnect invalidates.
    // ------------------------------------------------------------------

    /**
     * §10.1 item 1: reset() clears samples and restores driftRate 1.0 —
     * offsets/drift from a dead path must never ride into the next.
     */
    public function testSpec101TimeSyncResetRestoresThePristineEstimator(): void
    {
        $clock = 1_700_000_000_000;
        $sync = new TimeSync(static function () use (&$clock): int {
            return $clock;
        });

        self::assertTrue($sync->addSample($clock - 80, $clock, $clock, $clock - 40));
        $clock += 60_000;
        self::assertTrue($sync->addSample($clock - 80, $clock - 40, $clock - 40, $clock));
        self::assertGreaterThan(0, $sync->getSampleCount());

        $sync->reset();

        self::assertSame(0, $sync->getSampleCount());
        self::assertSame(0, $sync->getOffset());
        self::assertSame(0, $sync->getLatency());
        self::assertFalse($sync->isStable());
        self::assertSame(1.0, $sync->getDriftRate(), 'SPEC §10.1 item 1: drift returns to 1.0 with the window');
    }

    /**
     * §10.1 items 1-3 as one service-level vector: losing a connection
     * generation drops ALL three stale pieces — the estimator window, the
     * group membership view, and the outstanding ping — and bumps the
     * generation counter so an old pings's pong can never land.
     */
    public function testSpec101GenerationLossDropsAllThreeStalePieces(): void
    {
        $service = $this->service();
        $adopted = 'u-42';
        $frame = $this->groupState($adopted);
        $frame['your_id'] = $adopted;
        $this->dispatch($service, $frame);

        $timeSync = $this->property($service, 'timeSync')->getValue($service);
        self::assertInstanceOf(TimeSync::class, $timeSync);
        $nowMs = (int) (microtime(true) * 1000);
        self::assertTrue($timeSync->addSample($nowMs - 80, $nowMs, $nowMs, $nowMs - 40));

        $slot = $this->property($service, 'lastPingSendTime');
        $slot->setValue($service, $nowMs);
        $epoch = $this->property($service, 'connectionEpoch');
        $before = $epoch->getValue($service);

        $drop = new \ReflectionMethod($service, 'dropConnectionGeneration');
        $drop->invoke($service);

        self::assertSame(0, $timeSync->getSampleCount(), 'SPEC §10.1 item 1: samples die with the path');
        self::assertSame(1.0, $timeSync->getDriftRate());
        self::assertNull($slot->getValue($service), 'SPEC §10.1 item 3: the outstanding ping is dropped');
        self::assertSame($before + 1, $epoch->getValue($service), 'SPEC §10.1 item 3: generation counter bumped');
        self::assertNull($service->getCurrentRoom(), 'SPEC §10.1 item 2: membership view is vacated');
        self::assertSame([], $service->getMembers());
        self::assertFalse($service->isHost());
    }

    /**
     * @return array<string, array{0: ?int, 1: bool}>
     */
    public static function pingPacingProvider(): array
    {
        $now = 1_700_000_000_000;

        return [
            'no ping outstanding' => [null, true],
            'fresh ping' => [$now, false],
            'ping inside the loss window' => [$now - TimeSync::MAX_ACCEPTABLE_RTT + 1, false],
            'ping aged past MAX_ACCEPTABLE_RTT is lost' => [$now - TimeSync::MAX_ACCEPTABLE_RTT - 1, true],
            'backward clock step cannot wedge pacing' => [$now + 5000, true],
        ];
    }

    /**
     * SPEC §10.1 pacing law as a pure truth table: pingTime() with a ping
     * outstanding MUST be ignored; an unanswered ping older than
     * MAX_ACCEPTABLE_RTT can never seed a sample and is treated as lost,
     * freeing the next call to re-ping.
     */
    #[DataProvider('pingPacingProvider')]
    public function testSpec101OutstandingPingPacing(?int $outstanding, bool $expectAllowed): void
    {
        $method = new \ReflectionMethod(SyncPlayService::class, 'timePingAllowed');

        self::assertSame(
            $expectAllowed,
            $method->invoke(null, $outstanding, 1_700_000_000_000),
            'SPEC §10.1: pacing ignores pings while one is outstanding, escapes only via MAX_ACCEPTABLE_RTT age'
        );
    }

    /**
     * Arm a live ping slot on a fresh service at the wall-clock instant.
     *
     * @return array{0: SyncPlayService, 1: int, 2: int}
     */
    private function armedPing(): array
    {
        $service = $this->service();
        $nowMs = (int) (microtime(true) * 1000);
        $this->property($service, 'lastPingSendTime')->setValue($service, $nowMs);
        $generation = (int) $this->property($service, 'connectionEpoch')->getValue($service);
        $this->property($service, 'pingEpoch')->setValue($service, $generation);

        return [$service, $nowMs, $generation];
    }

    /**
     * @return array<string, array{0: array{echo: string, epoch: string,
     *     server_time: string, slot_freed: bool, sample: bool}}>
     */
    public static function pongLadderProvider(): array
    {
        return [
            'mismatched int echo leaves the slot alive' => [[
                'echo' => 'mismatch', 'epoch' => 'current', 'server_time' => 'present',
                'slot_freed' => false, 'sample' => false,
            ]],
            'absent echo is refused whole (this port\'s leg)' => [[
                'echo' => 'absent', 'epoch' => 'current', 'server_time' => 'present',
                'slot_freed' => false, 'sample' => false,
            ]],
            'stale-generation ping cannot retick' => [[
                'echo' => 'match', 'epoch' => 'stale', 'server_time' => 'present',
                'slot_freed' => false, 'sample' => false,
            ]],
            'matched pong frees the slot even without server_time' => [[
                'echo' => 'match', 'epoch' => 'current', 'server_time' => 'absent',
                'slot_freed' => true, 'sample' => false,
            ]],
            'matched current-generation pong seeds one sample' => [[
                'echo' => 'match', 'epoch' => 'current', 'server_time' => 'present',
                'slot_freed' => true, 'sample' => true,
            ]],
        ];
    }

    /**
     * SPEC §10.1 items 1-3 + §4 wire-boundary shape, as the four-step ladder
     * the reference client runs: (1) no outstanding ping — refuse; (2) the
     * echoed client_time must be an int equal to the outstanding stamp —
     * mismatch drops the sample and leaves the slot alive for the genuine
     * pong; (3) the ping must live in the current generation — a straggler
     * whose echo collides with the live slot still cannot retick a dead
     * clock; (4) a matched pong FREES the slot even when the server_time leg
     * is absent, and seeds the estimator only when it is present.
     *
     * Divergence note (ADR row "legacy echo-less pong"): SPEC §10.1 item 3
     * parenthetical keeps the pre-echo legacy shape valid WITHIN an epoch;
     * this port refuses a pong that omits client_time outright (its two
     * producers, phlix-server and phlix-hub, always echo). Pinned here as
     * refuse-and-slot-alive so the divergence is visible, not silent.
     *
     * @param array{echo: string, epoch: string, server_time: string, slot_freed: bool, sample: bool} $row
     */
    #[DataProvider('pongLadderProvider')]
    public function testSpec101PongLadder(array $row): void
    {
        [$service, $stamped, $generation] = $this->armedPing();
        if ($row['epoch'] === 'stale') {
            $this->property($service, 'pingEpoch')->setValue($service, $generation - 1);
        }

        $message = ['type' => SyncPlayDialect::TYPE_TIME_PONG];
        if ($row['echo'] === 'match') {
            $message['client_time'] = $stamped;
        } elseif ($row['echo'] === 'mismatch') {
            $message['client_time'] = $stamped + 1;
        }
        if ($row['server_time'] === 'present') {
            $message['server_time'] = $stamped + 40;
        }

        $before = $this->sampleCount($service);
        $this->dispatch($service, $message);

        $slotAlive = $this->property($service, 'lastPingSendTime')->getValue($service) !== null;
        self::assertSame($row['slot_freed'], !$slotAlive);
        self::assertSame($before + ($row['sample'] ? 1 : 0), $this->sampleCount($service));
    }

    /**
     * A stray pong with NO live slot must be refused before the estimator is
     * touched (SPEC §10.1 step 1): the straggler of a replaced round has no
     * subject to observe.
     */
    public function testSpec101StrayPongWithoutOutstandingPingIsRefused(): void
    {
        $service = $this->service();
        $nowMs = (int) (microtime(true) * 1000);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $nowMs,
            'server_time' => $nowMs + 10,
        ]);

        self::assertSame(0, $this->sampleCount($service));
    }

    private function sampleCount(SyncPlayService $service): int
    {
        $timeSync = $this->property($service, 'timeSync')->getValue($service);
        self::assertInstanceOf(TimeSync::class, $timeSync);

        return $timeSync->getSampleCount();
    }

    // ------------------------------------------------------------------
    // SPEC §4/§10.1 — the server clock-advisory carries trust legs.
    // ------------------------------------------------------------------

    /**
     * The probe legs are described by SPEC SENTINELS, not absolute clock
     * values: 'NOW' means "this second at dispatch time" and 'ALIGNED' means
     * "the offset_ms that lands the synthesized t1 on THIS millisecond".
     *
     * [CI-sweep-1208] The provider used to freeze $nowMs at collection time.
     * In a full-suite run the collection→dispatch gap exceeds the estimator's
     * MAX_ACCEPTABLE_RTT (1000 ms), so the advisory — correctly — read as a
     * stale round trip and was denied: the attested leg failed only inside
     * the big battery while passing in isolation. A trust-leg probe must
     * anchor its alignment to the clock that owns the dispatch, so the
     * service's own addSample call reads rtt ≈ 0 like any live frame. The
     * numeric literals below (500, 4_000_000_000) are deliberate off-band
     * constants: those legs test the shape gates, which run before any
     * round-trip arithmetic, so their expectation never rides the clock.
     *
     * @return array<string, array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: int}>
     */
    public static function advisoryTrustProvider(): array
    {
        return [
            'attested in-band advisory seeds one sample' => [
                'NOW', 'ALIGNED', null, true, 1,
            ],
            'unattested advisory is ignored (S-syncplay-09 honesty)' => [
                'NOW', 'ALIGNED', null, false, 0,
            ],
            'non-bool is_stable is refused whole' => [
                'NOW', 'ALIGNED', null, 'yes', 0,
            ],
            'server_time below the epoch band is refused' => [
                500, 0, null, true, 0,
            ],
            'server_time at the epoch ceiling is refused' => [
                4_000_000_000, 0, null, true, 0,
            ],
            'foreign drift_rate type marks the frame untrustworthy' => [
                'NOW', 'ALIGNED', 'banana', true, 0,
            ],
            'absent offset_ms is never coerced to zero' => [
                'NOW', null, null, true, 0,
            ],
        ];
    }

    /**
     * The seconds-band/trust/attestation legs the §10.1 stamp-trust law
     * borrows from §4: server_time must be an int inside [1e9, 4e9) SECONDS,
     * offset_ms an int, is_stable an honest bool; the client moves its clock
     * only on an ATTESTED advisory and lets the estimator's rtt admission
     * own the final deny.
     *
     * @param mixed $serverTime
     * @param mixed $offsetMs
     * @param mixed $driftRate
     * @param mixed $isStable
     */
    #[DataProvider('advisoryTrustProvider')]
    public function testSpec4AdvisoryTrustLegs(
        mixed $serverTime,
        mixed $offsetMs,
        mixed $driftRate,
        mixed $isStable,
        int $expectSamples
    ): void {
        $service = $this->service();

        // Resolve the clock sentinels against the DISPATCH-time clock (see
        // the provider note: a collection-time pin made the attested leg
        // age past the 1000 ms rtt admission inside a full battery).
        if ($serverTime === 'NOW' || $offsetMs === 'ALIGNED') {
            $nowMs = (int) (microtime(true) * 1000);
            $sec = intdiv($nowMs, 1000);
            if ($serverTime === 'NOW') {
                $serverTime = $sec;
            }
            if ($offsetMs === 'ALIGNED') {
                $offsetMs = $sec * 1000 - $nowMs;
            }
        }

        $message = ['type' => SyncPlayDialect::TYPE_TIME_SYNC];
        $message['server_time'] = $serverTime;
        if ($offsetMs !== null) {
            $message['offset_ms'] = $offsetMs;
        }
        if ($driftRate !== null) {
            $message['drift_rate'] = $driftRate;
        }
        $message['is_stable'] = $isStable;

        $this->dispatch($service, $message);

        self::assertSame(
            $expectSamples,
            $this->sampleCount($service),
            'SPEC §4/§10.1: untrusted advisory bytes never become sync knowledge'
        );
    }

    // ------------------------------------------------------------------
    // SPEC §10.2 — recovery sequence.
    // ------------------------------------------------------------------

    /**
     * §10.2: after the disconnect legs (§10.1 steps 1-3) the ONLY resume
     * path back into the room model is a FRESH group_state — nothing revives
     * the vacated view by itself. onDisconnect does NOT disarm adoption.
     */
    public function testSpec102FreshGroupStateIsTheOnlyResumePath(): void
    {
        $service = $this->service();
        $adopted = 'u-42';
        $frame = $this->groupState($adopted, ['playback_position' => 5000]);
        $frame['your_id'] = $adopted;
        $this->dispatch($service, $frame);
        self::assertTrue($service->isHost());

        $drop = new \ReflectionMethod($service, 'dropConnectionGeneration');
        $drop->invoke($service);
        self::assertFalse($service->isHost());
        self::assertSame([], $service->getMembers());

        // Nothing implicit revives the view…
        self::assertSame(0, $service->getMemberCount());

        // …a fresh group_state does, and re-adopts the stamped identity.
        $resumed = $this->groupState($adopted, ['playback_position' => 7000]);
        $resumed['your_id'] = $adopted;
        $this->dispatch($service, $resumed);

        self::assertTrue($service->isHost(), 'SPEC §10.2: re-join lands identity via the next fresh state');
        self::assertSame(7000, $service->getPlaybackPosition());
        self::assertGreaterThanOrEqual(1, $service->getMemberCount());
    }

    // ------------------------------------------------------------------
    // SPEC §10.1 "Post-leave echo" — the intended-membership latch
    // (finding phlix-console-once-035, step S-cononce-030).
    // ------------------------------------------------------------------

    /**
     * §10.1: a voluntary leaveGroup() is a stronger claim than item 2's
     * involuntary drop — while the latch is disarmed an inbound group_state
     * is refused WHOLE through the 'malformed' drop lane: zero writes to the
     * cached group and no onState, identity adoption, or host re-eval. The
     * ONLY way back to adoption is an explicit join re-arming the flag
     * (the leave/join call-site legs ride SyncPlayLeaveRoomTest; §10.2's
     * drop-then-adopt vector above is the "onDisconnect does NOT disarm"
     * leg — it would redden if the involuntary door learned to disarm).
     */
    public function testSpec101PostLeaveGroupStateEchoIsRefusedWhole(): void
    {
        $service = $this->service();

        $states = 0;
        $service->onGroupState(static function () use (&$states): void {
            $states++;
        });

        // Construction arms the latch: a server-pushed first state is a
        // legitimate adoption.
        $frame = $this->groupState('u-7', ['playback_position' => 4000]);
        $frame['group']['group_id'] = 'room-echo';
        $frame['your_id'] = 'u-7';
        $this->dispatch($service, $frame);
        self::assertSame(1, $states, 'armed: the first state adopts');
        self::assertSame(4000, $service->getPlaybackPosition());
        self::assertSame('u-7', $service->getMemberId());

        // Disarmed (what leaveRoom() does before its group_leave ships):
        // the in-flight echo of the room just left writes nothing.
        $this->property($service, 'wantsRoomMembership')->setValue($service, false);

        $late = $this->groupState('u-7', ['playback_position' => 99_000]);
        $late['group']['group_id'] = 'room-echo';
        $late['your_id'] = 'stranger-id';
        $this->dispatch($service, $late);

        self::assertSame(1, $states, 'a refused frame fires no onGroupState');
        self::assertSame(4000, $service->getPlaybackPosition(), 'a refused frame writes no position');
        self::assertSame('u-7', $service->getMemberId(), 'a refused frame adopts no identity');

        // Re-armed (what createRoom()/joinRoom() do before their dispatch):
        // the very same frame is lawful again.
        $this->property($service, 'wantsRoomMembership')->setValue($service, true);
        $this->dispatch($service, $late);
        self::assertSame(2, $states, 'an explicit re-join makes the next fresh state adoptable');
        self::assertSame(99_000, $service->getPlaybackPosition());
    }

    // ------------------------------------------------------------------
    // SPEC §3 "Known limits" — no frame-dedupe field, so announce-style
    // callbacks compare the frame's claim against cached state.
    // (finding phlix-console-once-036, step S-cononce-030)
    // ------------------------------------------------------------------

    public function testSpec3SameHostElectReplayIsAWholeNoOp(): void
    {
        $service = $this->service();

        /** @var list<string> $seen */
        $seen = [];
        $service->onHostChanged(static function (string $hostId) use (&$seen): void {
            $seen[] = $hostId;
        });

        $elect = ['type' => SyncPlayDialect::TYPE_HOST_ELECT, 'elected_id' => 'peer-9'];
        $this->dispatch($service, $elect);
        $this->dispatch($service, $elect);
        self::assertSame(
            ['peer-9'],
            $seen,
            'a duplicate election of the cached host is indistinguishable from a fresh event by any other means — handleHostElect announces only on a CHANGE (S-syncplay-41)',
        );

        // The GROUP_STATE host leg feeds the same cache: an election naming
        // the host the last fold already carried is a replay, not an event.
        $adopt = $this->groupState('gs-host');
        $adopt['your_id'] = 'me-1';
        $this->dispatch($service, $adopt);
        $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_HOST_ELECT, 'elected_id' => 'gs-host']);
        self::assertSame(['peer-9'], $seen, 'the fold cached gs-host as the host: the election of it fires nothing');

        // A changed election still fires.
        $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_HOST_ELECT, 'elected_id' => 'peer-10']);
        self::assertSame(['peer-9', 'peer-10'], $seen, 'a real host change keeps its announce');
    }

    // ------------------------------------------------------------------
    // SPEC §2 envelope law — the refusal is never dark (S-playback-02).
    // (finding phlix-console-once-037, step S-cononce-030)
    // ------------------------------------------------------------------

    public function testSpec2EnvelopeRefusalNamesTheFrameOnTheSink(): void
    {
        $service = $this->service();

        // An unknown protocol_version on a real type: refused whole, but the
        // sanctioned off-tty sink must name the offender — the old arm died
        // silently, so contract drift upstream was indistinguishable from
        // an idle room.
        $capture = $this->captureErrorLog(function () use ($service): void {
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_GROUP_STATE,
                'protocol_version' => 99,
                'group' => ['host_id' => 'x', 'members' => []],
            ]);
        });
        self::assertStringContainsString(
            'SyncPlay inbound frame refused by the envelope gate: syncplay_group_state',
            $capture,
            'the envelope drop must reach the error_log sink naming the refused type',
        );

        // A frame with no usable type leg logs its debug class, never a
        // blind mixed cast.
        $capture = $this->captureErrorLog(function () use ($service): void {
            $this->dispatch($service, ['protocol_version' => 1]);
        });
        self::assertStringContainsString(
            'SyncPlay inbound frame refused by the envelope gate: null',
            $capture,
        );
    }

    /**
     * Run $body with error_log pointed at a scratch file and hand back
     * everything it wrote (the ErrorLogSinkSanitizeProbeTest shape).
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
}
