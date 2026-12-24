<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;

/**
 * Wire-contract regressions for syncplay_error frames.
 *
 * Bug 1: this fork typed error frames 'error' while the server emits
 * 'syncplay_error' (phlix-server src/Session/SyncPlay/Messages.php:149),
 * so every server error frame was silently dropped.
 * Bug 2: handleError read `code` before `error_code`; SPEC.md read-order
 * doctrine is `error_code` first, `code` as legacy fallback.
 *
 * Frames here are built with literal wire strings, not constants, so the
 * test fails if a constant drifts from the contract again.
 */
final class SyncPlayErrorWireTest extends TestCase
{
    /**
     * @param array<string, mixed> $frame
     * @return array{0: string, 1: string}|null Code and message the callback received.
     */
    private function dispatch(SyncPlayService $service, array $frame): ?array
    {
        return $this->dispatchRaw($service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    /**
     * Drive the live entry point with exact wire text (json_encode cannot
     * produce every hostile shape — e.g. a float protocol_version literal).
     */
    private function dispatchRaw(SyncPlayService $service, string $raw): ?array
    {
        $received = null;
        $service->onError(function (string $code, string $message) use (&$received): void {
            $received = [$code, $message];
        });

        $handle = new \ReflectionMethod($service, 'handleMessage');
        $handle->invoke($service, $raw);

        return $received;
    }

    private function service(): SyncPlayService
    {
        return new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));
    }

    public function testServerErrorFrameIsNotDropped(): void
    {
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'NOT_IN_GROUP',
            'message' => 'Player is not in a group',
            'timestamp' => 1771000000,
        ]);

        self::assertNotNull($received);
        self::assertSame('NOT_IN_GROUP', $received[0]);
        self::assertSame('Player is not in a group', $received[1]);
    }

    public function testConstantsMirrorServerWireStrings(): void
    {
        self::assertSame('syncplay_error', SyncPlayDialect::TYPE_ERROR);
        self::assertSame('syncplay_info', SyncPlayDialect::TYPE_INFO);
        self::assertSame('syncplay_group_state', SyncPlayDialect::TYPE_GROUP_STATE);
        self::assertSame('syncplay_host_elect', SyncPlayDialect::TYPE_HOST_ELECT);
        self::assertSame('syncplay_time_sync', SyncPlayDialect::TYPE_TIME_SYNC);
        self::assertSame(1, Framing::PROTOCOL_VERSION);
    }

    public function testLegacyErrorTypeIsDispatchOnly(): void
    {
        self::assertSame('error', Framing::LEGACY_TYPE_ERROR);
        self::assertTrue(SyncPlayDialect::isValidType('syncplay_error'));
        self::assertFalse(SyncPlayDialect::isValidType('error'));
    }

    public function testErrorCodeKeyWinsOverCodeKey(): void
    {
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'NOT_HOST',
            'code' => 'STALE_LEGACY_CODE',
            'message' => 'Only the host may do that',
            'timestamp' => 1771000000,
        ]);

        self::assertNotNull($received);
        self::assertSame('NOT_HOST', $received[0]);
    }

    public function testLegacyCodeKeyIsUsedWhenErrorCodeAbsent(): void
    {
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'code' => 'JOIN_FAILED',
            'message' => 'Group is closed',
            'timestamp' => 1771000000,
        ]);

        self::assertNotNull($received);
        self::assertSame('JOIN_FAILED', $received[0]);
    }

    public function testMissingCodesFallBackToUnknown(): void
    {
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'message' => 'Odd frame',
            'timestamp' => 1771000000,
        ]);

        self::assertNotNull($received);
        self::assertSame('unknown', $received[0]);
        self::assertSame('Odd frame', $received[1]);
    }

    public function testMissingMessageIsPassedEmptyForUiLocalization(): void
    {
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'CREATE_FAILED',
            'timestamp' => 1771000000,
        ]);

        self::assertNotNull($received);
        self::assertSame('CREATE_FAILED', $received[0]);
        self::assertSame('', $received[1]);
    }

    public function testDeprecatedErrorEnvelopeStillReachesCallback(): void
    {
        // Connection::sendMessage() shape from the server's JSON-parse
        // failure and handler-error catch paths: {type:'error', data:{message}, timestamp}.
        $received = $this->dispatch($this->service(), [
            'type' => 'error',
            'data' => ['message' => 'Websocket authentication failed'],
            'timestamp' => 1771000000,
        ]);

        self::assertNotNull($received);
        self::assertSame('unknown', $received[0]);
        self::assertSame('Websocket authentication failed', $received[1]);
    }

    public function testPostFlipDottedTwinCodesPassThroughUnchanged(): void
    {
        // The Wave-2 flip sends the contracts registry's dotted twins on
        // error_code (src/errors.ts SYNCPLAY_ERROR_CODE_TWINS). The wire
        // layer must hand each dotted code to onError verbatim — dots and
        // all — so SyncPlayErrors can resolve it to its catalog line.
        $frames = [
            'syncplay.create_failed',
            'syncplay.join_failed',
            'syncplay.leave_failed',
        ];

        foreach ($frames as $code) {
            $received = $this->dispatch($this->service(), [
                'type' => 'syncplay_error',
                'protocol_version' => 1,
                'error_code' => $code,
                'message' => 'Coarse carrier prose',
                'timestamp' => 1771000000,
            ]);

            self::assertNotNull($received);
            self::assertSame($code, $received[0], "dotted twin '$code' must survive framing verbatim");
        }
    }

    /**
     * S-console-once-31 repin: the envelope law is pinned on the LIVE path.
     * `dispatch()` drives `SyncPlayService::handleMessage`, which now calls
     * `Framing::validateEnvelope` at entry. At the parent commit the validator
     * was dead code and the switch read no `protocol_version` at all, so every
     * refusal frame below reached the error callback — these tests are the
     * red-first conviction of the gate.
     */
    public function testFrameWithProtocolVersionBelowMineIsDropped(): void
    {
        // SRV-46 floor mirrored from the server's inbound guard: 0/negative
        // versions are as unsupported as future ones. Red at parent: dispatched.
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'protocol_version' => 0,
            'error_code' => 'NOT_IN_GROUP',
            'message' => 'Must never surface — stale pre-floor version',
            'timestamp' => 1771000000,
        ]);

        self::assertNull($received, 'a present protocol_version below the floor must be dropped, not dispatched');
    }

    public function testFrameWithProtocolVersionAboveMineIsDropped(): void
    {
        // Red at parent: dispatched.
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'protocol_version' => 2,
            'error_code' => 'NOT_IN_GROUP',
            'message' => 'Must never surface — future version',
            'timestamp' => 1771000000,
        ]);

        self::assertNull($received, 'a present protocol_version above the implemented version must be dropped');
    }

    public function testFrameWithNonIntegerProtocolVersionIsDropped(): void
    {
        // The server guard refuses `!is_int`. A string version survives the
        // array round-trip; a FLOAT one only exists as raw wire text
        // (json_encode of a PHP float emits an int literal here), so drive
        // the true float shape verbatim. Red at parent: dispatched.
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'protocol_version' => '1',
            'error_code' => 'NOT_IN_GROUP',
            'message' => 'Must never surface — string version',
            'timestamp' => 1771000000,
        ]);

        self::assertNull($received, 'a string protocol_version must be dropped');

        $received = $this->dispatchRaw($this->service(), '{"type":"syncplay_error","protocol_version":1.0,"error_code":"NOT_IN_GROUP","message":"Must never surface — float version","timestamp":1771000000}');

        self::assertNull($received, 'a float protocol_version must be dropped (is_int law)');
    }

    public function testFrameWithoutProtocolVersionStillDispatches(): void
    {
        // Tolerance arm (over-correction guard): an ABSENT version falls
        // through to the deprecated no-version lane, accepted exactly like
        // the server's BC lane. This frame must still reach the callback.
        $received = $this->dispatch($this->service(), [
            'type' => 'syncplay_error',
            'error_code' => 'NOT_IN_GROUP',
            'message' => 'Pre-1 build, no version stamped',
            'timestamp' => 1771000000,
        ]);

        self::assertNotNull($received, 'an absent protocol_version must fall through to the deprecated lane and dispatch');
        self::assertSame('NOT_IN_GROUP', $received[0]);
    }

    public function testDeprecatedEnvelopeExemptionSurvivesOnTheLivePath(): void
    {
        // The `{type,data}` legacy envelope is the server's BC shape and the
        // version law binds FLAT canonical frames only — even a future
        // version riding on a data envelope must not trip the exemption
        // (a blanket isset-gate would drop this live path).
        $received = $this->dispatch($this->service(), [
            'type' => 'error',
            'data' => ['message' => 'Websocket authentication failed'],
            'protocol_version' => 99,
            'timestamp' => 1771000000,
        ]);

        self::assertNotNull($received, 'the deprecated {type,data} lane must stay exempt from the version law');
        self::assertSame('unknown', $received[0]);
        self::assertSame('Websocket authentication failed', $received[1]);
    }

    public function testEnvelopeValidatorImplementsSpecReceiveLaw(): void
    {
        // Predicate table for the entry gate (SPEC §2 receive law arms).
        self::assertTrue(Framing::validateEnvelope([
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'NOT_AUTHENTICATED',
            'message' => 'Authentication required',
            'timestamp' => 1771000000,
        ]), 'a current-version canonical frame is receiveable');

        self::assertTrue(Framing::validateEnvelope(['type' => 'syncplay_error']));
        self::assertTrue(Framing::validateEnvelope([
            'type' => 'error',
            'data' => ['message' => 'x'],
            'protocol_version' => 99,
        ]), 'the {type,data} BC lane is exempt');

        self::assertFalse(Framing::validateEnvelope(['type' => 'syncplay_error', 'protocol_version' => 0]));
        self::assertFalse(Framing::validateEnvelope(['type' => 'syncplay_error', 'protocol_version' => -5]));
        self::assertFalse(Framing::validateEnvelope(['type' => 'syncplay_error', 'protocol_version' => 2]));
        self::assertFalse(Framing::validateEnvelope(['type' => 'syncplay_error', 'protocol_version' => '1']));
        self::assertFalse(Framing::validateEnvelope(['type' => 'syncplay_error', 'protocol_version' => 1.5]));

        // Frame-kind sanity: the dispatcher switch needs a string type.
        self::assertFalse(Framing::validateEnvelope(['protocol_version' => 1]));
        self::assertFalse(Framing::validateEnvelope(['type' => 7, 'protocol_version' => 1]));
    }

    public function testOutboundFramesStampIntegerProtocolVersion(): void
    {
        $decoded = Framing::decode(Framing::frame(SyncPlayDialect::TYPE_TIME_PING, ['client_time' => 1]));

        self::assertSame(SyncPlayDialect::TYPE_TIME_PING, $decoded['type']);
        self::assertSame(1, $decoded['protocol_version']);
    }

    /**
     * Read the live clock offset off the service's private TimeSync so the
     * time handlers' refusal (and their green complements) is observable
     * through the wire surface instead of by reaching into handler internals.
     */
    private function offsetOf(SyncPlayService $service): float
    {
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($service);
        self::assertInstanceOf(\Phlix\Console\Api\SyncPlay\TimeSync::class, $timeSync);

        return $timeSync->getOffset();
    }

    /**
     * Drive the callable with error_log pointed at a scratch sink and hand
     * back everything it wrote (the off-tty diagnostic channel pinned by
     * S-playback-01; same ini-capture shape SyncPlayServiceTest uses).
     *
     * @param callable(): void $drive
     */
    private function captureErrorLog(callable $drive): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-playback-02-');
        self::assertIsString($logFile);

        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            $drive();
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        return $written;
    }

    /**
     * Collect every PHP diagnostic raised while the callable runs (warnings
     * included), returning true from the handler so nothing reaches stderr.
     *
     * @return list<string>
     */
    private function collectDiagnostics(callable $drive): array
    {
        $diagnostics = [];

        set_error_handler(static function (int $severity, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;

            return true;
        });

        try {
            $drive();
        } finally {
            restore_error_handler();
        }

        return $diagnostics;
    }

    public function testTimePongMissingTimeLegsIsRefusedWithoutWarnings(): void
    {
        $service = $this->service();

        // playback-014: the old shape read is_int($message['client_time'])
        // directly, so a short pong emitted "Undefined array key" warnings
        // onto the TUI surface AND coerced the hole to 0 ms — processPong()
        // then sampled the epoch against the wall clock and pinned the
        // offset to a garbage value in the trillions. Refusal (handleHostElect
        // idiom, `?? null` before the type test) must produce neither.
        // S-console-once-35 adds an EARLIER gate — with no outstanding ping
        // these frames die at the slot check; the warning-free wire-boundary
        // law is asserted here and re-asserted at the LIVE shape (slot armed)
        // in SyncPlayPongValidationTest.
        $diagnostics = $this->collectDiagnostics(function () use ($service): void {
            $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_TIME_PONG, 'server_time' => 1_700_000_000_000]);
            $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_TIME_PONG, 'client_time' => 1_700_000_000_000]);
            $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_TIME_PONG]);
        });

        self::assertSame([], $diagnostics, 'a short pong must never surface Undefined array key warnings');
        self::assertSame(0.0, $this->offsetOf($service), 'a refused pong must leave the clock untouched');
    }

    public function testTimePongWithIntegerLegsStillFeedsTheClock(): void
    {
        $service = $this->service();

        // S-console-once-35: a pong now counts ONLY against the one
        // outstanding ping. The slot below holds exactly what the
        // production 30s tick stamps (integer-ms wall clock); the honest
        // wire round trip — echo read off the bytes the tick wrote — is
        // pinned end-to-end in SyncPlayPongValidationTest.
        $stamp = (int) (microtime(true) * 1000);
        (new \ReflectionProperty(SyncPlayService::class, 'lastPingSendTime'))->setValue($service, $stamp);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_TIME_PONG,
            'client_time' => $stamp,
            'server_time' => $stamp + 5000,
        ]);

        // processPong() measures against the real wall clock, so the exact
        // offset is rtt-sized noise around the 5000 ms server lead. With the
        // legs intact the lane must still flow — this complement convicts
        // any "refusal" that was really just a dead handler.
        self::assertGreaterThan(4000.0, $this->offsetOf($service));
    }

    public function testTimeSyncMissingOrNonIntegerLegsIsRefusedWithoutWarnings(): void
    {
        $service = $this->service();

        // Same playback-014 law on the server-initiated correction lane.
        // At the old code each frame below both warned (missing legs) or
        // poisoned deterministically: applyDriftCorrection(0, 400) drifts
        // the offset to -200.0, (1000, 0) drags it to +400.0, the string
        // leg coerces to 0 and lands on -100.0. Refusal keeps 0.0 exactly.
        $diagnostics = $this->collectDiagnostics(function () use ($service): void {
            $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_TIME_SYNC, 'client_time' => 400]);
            $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_TIME_SYNC, 'server_time' => 1000]);
            $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_TIME_SYNC]);
            $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_TIME_SYNC, 'server_time' => '1000', 'client_time' => 400]);
        });

        self::assertSame([], $diagnostics, 'a short sync frame must never surface Undefined array key warnings');
        self::assertSame(0.0, $this->offsetOf($service), 'a refused sync correction must leave the clock untouched');
    }

    public function testTimeSyncWithIntegerLegsProjectsWithoutJammingTheClock(): void
    {
        $service = $this->service();

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_TIME_SYNC,
            'server_time' => 1000,
            'client_time' => 400,
        ]);

        // S-console-once-33 (SPEC §5): the ported TimeSync retired the
        // jam-half residual this test used to pin (offset += drift * 0.5
        // dragged the clock by 300.0 — finding phlix-console-once-040).
        // S-console-once-34 landed the advisory lane: handleTimeSync now
        // consumes the offset_ms/drift_rate/is_stable legs, and THIS frame —
        // no advisory legs, seconds leg far below the LW-050 trust window —
        // is refused whole, leaving the ping-fed estimator untouched. (The
        // client_time leg it carries is inert: a live time_sync frame never
        // has one — SPEC §4.5, finding phlix-console-once-042.)
        self::assertSame(0.0, $this->offsetOf($service), 'a refused advisory must never move the offset');

        // Lane-flow complement (convicts a dead method without re-arming
        // the condemned mutation): the projection exists in the server
        // twin's pure form, and a driftless window answers with the target
        // time verbatim.
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($service);
        self::assertInstanceOf(\Phlix\Console\Api\SyncPlay\TimeSync::class, $timeSync);
        self::assertSame(1000, $timeSync->applyDriftCorrection(1000, 400), 'driftRate 1.0 projects the server time unchanged');
        self::assertSame(0.0, $this->offsetOf($service), 'the projection is pure — it never mutates the estimator');
    }

    public function testTimeSyncStableAdvisoryMovesTheClockByOffsetMs(): void
    {
        $service = $this->service();
        $offsetMs = 5000;

        // Live-shaped advisory, :8097 carrier: server_time is UNIX SECONDS
        // (SPEC §4's named unit exception). Built so the synthesized quad's
        // round trip stays inside the estimator's admission bound — the
        // seconds truncation leaves at most 999 ms of quantization slack and
        // the build-to-handler lag is the only remaining margin.
        $serverTimeSec = intdiv((int) (microtime(true) * 1000) + $offsetMs, 1000);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_TIME_SYNC,
            'server_time' => $serverTimeSec,
            'offset_ms' => $offsetMs,
            'latency_ms' => 20,
            'drift_rate' => 1.0,
            'is_stable' => true,
        ]);

        // The clock moved WITH the offset the advisory carried. Pre-fix this
        // frame shoved the offset by tens of millions of seconds (seconds
        // folded into ms-scale arithmetic — finding phlix-console-once-042),
        // and at the once-33 tip the handler refused it outright (absent
        // client_time leg) so the offset sat at 0.0. The bounds absorb the
        // quantization slack — offset = 5000 − intdiv(rtt, 2) with rtt in
        // [0, 1000] — mirroring the bounded style the pong complement uses
        // above, without re-arming the condemned jam mutation.
        $offset = $this->offsetOf($service);
        self::assertGreaterThan(4000.0, $offset, 'a stable advisory must land its offset_ms on the ported arithmetic');
        self::assertLessThanOrEqual(5000.0, $offset, 'the estimator must never apply more than the advisory claimed');
    }

    public function testTimeSyncAdvisoryQuadIsPinnedExactlyByTheScriptedClock(): void
    {
        $service = $this->service();

        // [S-playback-058, finding phlix-console-playback-079] The t4 leg of
        // the synthesized advisory quad must ride the estimator's own
        // now-seam. Pre-fix the call site read raw `microtime(true)*1000`
        // for t4, so a scripted clock could pin t1..t3 while the fourth
        // timestamp drifted with the real wall clock — rtt (and with it
        // offset and latency) stayed unpinable noise, and against a
        // historical scripted instant the raw t4 blew rtt past
        // MAX_ACCEPTABLE_RTT so the sample was REFUSED outright.
        $t4Ms = 1_700_000_004_200;
        $scripted = new \Phlix\Console\Api\SyncPlay\TimeSync(
            static fn (): int => $t4Ms,
            static fn (): int => 4242,
        );
        (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))
            ->setValue($service, $scripted);

        // The quad the handler must build: server_time is SECONDS and
        // $t4Ms + 800 is an exact second boundary, so t2 = t3 =
        // 1_700_000_005_000 verbatim, t1 = serverTimeMs - offset_ms =
        // 1_700_000_004_200 = the seam's t4 ⇒ rtt = 0, oneWay = 0,
        // offset = 800 — every leg a whole number the scripted clock alone
        // produced, with zero quantization slack.
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_TIME_SYNC,
            'server_time' => intdiv($t4Ms + 800, 1000),
            'offset_ms' => 800,
            'latency_ms' => 20,
            'drift_rate' => 1.0,
            'is_stable' => true,
        ]);

        self::assertSame(1, $scripted->getSampleCount(), 'the scripted quad must be accepted');
        self::assertSame(800, $scripted->getOffset(), 'rtt is exactly 0 — t4 rode the seam, not the wall');
        self::assertSame(0, $scripted->getLatency(), 'one-way latency is intdiv(rtt, 2) with rtt pinned to 0');
    }

    public function testTimeSyncMsScaleServerTimeIsRefusedNotFoldedIntoSeconds(): void
    {
        $service = $this->service();

        // §4 delivery policy LW-050: epoch SECONDS are trusted only within
        // [1e9, 4e9). A ms-scale stamp (the hub's unit — and any mislabelled
        // producer) sits outside the window, and the advisory is refused
        // whole rather than scale-divided into the estimator.
        $diagnostics = $this->collectDiagnostics(function () use ($service): void {
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_TIME_SYNC,
                'server_time' => 1_700_000_000_000,
                'offset_ms' => 5000,
                'is_stable' => true,
            ]);
        });

        self::assertSame([], $diagnostics, 'an out-of-window stamp must never surface warnings');
        self::assertSame(
            0.0,
            $this->offsetOf($service),
            'a refused scale-invalid advisory must leave the clock untouched',
        );
    }

    public function testTimeSyncUnstableAdvisoryLeavesTheClockUntouched(): void
    {
        $service = $this->service();
        $offsetMs = 5000;
        $serverTimeSec = intdiv((int) (microtime(true) * 1000) + $offsetMs, 1000);

        // Advisory honesty (SPEC §4.5, S-syncplay-09): the shipped server's
        // estimator feed is dead — offset_ms 0, latency_ms 0, drift_rate 1.0,
        // is_stable false — and those bytes are NOT sync knowledge. Even a
        // frame carrying a real offset must be refused while it cannot attest
        // stability: only this client's ping/pong measures its own clock.
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_TIME_SYNC,
            'server_time' => $serverTimeSec,
            'offset_ms' => $offsetMs,
            'latency_ms' => 0,
            'drift_rate' => 1.0,
            'is_stable' => false,
        ]);

        self::assertSame(0.0, $this->offsetOf($service), 'an unattested advisory must never touch the estimator');
    }

    public function testTimeSyncStaleAdvisoryIsRejectedByTheEstimator(): void
    {
        $service = $this->service();

        // Attested a full 30 s ago: the synthesized quad's round trip is
        // ~35,000 ms, far beyond TimeSync::MAX_ACCEPTABLE_RTT, so addSample()
        // itself denies the sample — the advisory path inherits the
        // estimator's admission law instead of growing a new staleness knob.
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_TIME_SYNC,
            'server_time' => time() - 30,
            'offset_ms' => 5000,
            'drift_rate' => 1.0,
            'is_stable' => true,
        ]);

        self::assertSame(0.0, $this->offsetOf($service), 'a stale advisory must not jam the clock either');
    }

    public function testTimeSyncNonIntegerAdvisoryLegsAreRefusedWithoutWarnings(): void
    {
        $service = $this->service();

        // The wire-boundary law on the NEW reads: a float offset_ms, a string
        // offset_ms, an int 1 standing in for is_stable (the old handler's
        // truthiness class), and a non-numeric drift leg each refuse the
        // frame whole — silently (no stderr onto the TUI) and immutably (no
        // clock movement). The seconds legs are LIVE-shaped on purpose: a
        // stale stamp would let a guard-stripped build hide behind the
        // estimator's rtt admission instead of convicting the shape check.
        $liveSec = intdiv((int) (microtime(true) * 1000) + 5000, 1000);
        $diagnostics = $this->collectDiagnostics(function () use ($service, $liveSec): void {
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_TIME_SYNC,
                'server_time' => $liveSec,
                'offset_ms' => 5000.5,
                'is_stable' => true,
            ]);
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_TIME_SYNC,
                'server_time' => $liveSec,
                'offset_ms' => '5000',
                'is_stable' => true,
            ]);
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_TIME_SYNC,
                'server_time' => $liveSec,
                'offset_ms' => 5000,
                'is_stable' => 1,
            ]);
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_TIME_SYNC,
                'server_time' => $liveSec,
                'offset_ms' => 5000,
                'drift_rate' => 'fast',
                'is_stable' => true,
            ]);
        });

        self::assertSame([], $diagnostics, 'malformed advisory legs must never surface warnings');
        self::assertSame(0.0, $this->offsetOf($service), 'malformed advisory legs must leave the clock untouched');
    }

    public function testFrameWithNoMatchingHandlerIsDroppedButNamedOnceInTheLog(): void
    {
        $service = $this->service();

        // playback-018's "dark drop" fold: an envelope the gate accepts but
        // the dispatcher has no arm for — a declared-but-unhandled vocabulary
        // member (syncplay_host_transfer) and a type this build has never
        // heard of — must each fall through to the default arm and log
        // exactly once, naming the type, while still being dropped (no
        // callbacks fire).
        $received = null;
        $written = $this->captureErrorLog(function () use ($service, &$received): void {
            $received = $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_HOST_TRANSFER, 'group_id' => 'g-1']);
            $received = $received ?? $this->dispatch($service, ['type' => 'syncplay_quantum_leap']);
        });

        self::assertNull($received, 'an unhandled frame must not surface on the error lane');
        self::assertSame(
            1,
            substr_count(
                $written,
                'SyncPlay inbound frame type has no handler: ' . SyncPlayDialect::TYPE_HOST_TRANSFER
            ),
            'the dropped host-transfer frame must be named exactly once'
        );
        self::assertSame(
            1,
            substr_count($written, 'SyncPlay inbound frame type has no handler: syncplay_quantum_leap'),
            'the dropped future frame must be named exactly once'
        );
        self::assertSame(2, substr_count($written, 'SyncPlay inbound frame type has no handler:'));
    }

    public function testHandledFrameTypesProduceNoDefaultArmLog(): void
    {
        $service = $this->service();

        // The default arm must stay vocabulary-scoped: frames that DO own a
        // handler travel the log-free lanes (their refusal diagnostics, if
        // any, belong to the handler under test, never to this gate).
        $written = $this->captureErrorLog(function () use ($service): void {
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_TIME_SYNC,
                'server_time' => 1000,
                'client_time' => 400,
            ]);
            $nowMs = (int) (microtime(true) * 1000);
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_TIME_PONG,
                'client_time' => $nowMs,
                'server_time' => $nowMs + 1,
            ]);
        });

        self::assertStringNotContainsString('type has no handler', $written);
    }

    public function testMalformedFrameIsDroppedButLoggedOnce(): void
    {
        $service = $this->service();

        // XPLAT fold (playback-018 family): the catch used to swallow the
        // decode throw into a bare return, so upstream garbage looked like
        // a dead room. Now it logs once, with the exception's own words —
        // and the raw frame bytes never reach the sink.
        $received = null;
        $written = $this->captureErrorLog(function () use ($service, &$received): void {
            $received = $this->dispatchRaw($service, '{not json at all');
        });

        self::assertNull($received, 'undecodable text must not fire the error lane');
        self::assertSame(1, substr_count($written, 'SyncPlay inbound frame undecodable:'));
        self::assertStringNotContainsString('{not json at all', $written, 'raw frame bytes must never reach the sink');
    }
}
