<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Console\Api\SyncPlay\Messages;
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
        $handle->setAccessible(true);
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
        self::assertSame('syncplay_error', Messages::TYPE_ERROR);
        self::assertSame('syncplay_info', Messages::TYPE_INFO);
        self::assertSame('syncplay_group_state', Messages::TYPE_GROUP_STATE);
        self::assertSame('syncplay_host_elect', Messages::TYPE_HOST_ELECT);
        self::assertSame('syncplay_time_sync', Messages::TYPE_TIME_SYNC);
        self::assertSame(1, Messages::PROTOCOL_VERSION);
    }

    public function testLegacyErrorTypeIsDispatchOnly(): void
    {
        self::assertSame('error', Messages::LEGACY_TYPE_ERROR);
        self::assertTrue(Messages::isValid('syncplay_error'));
        self::assertFalse(Messages::isValid('error'));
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
        $decoded = Framing::decode(Framing::frame(Messages::TYPE_TIME_PING, ['client_time' => 1]));

        self::assertSame(Messages::TYPE_TIME_PING, $decoded['type']);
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
        $diagnostics = $this->collectDiagnostics(function () use ($service): void {
            $this->dispatch($service, ['type' => Messages::TYPE_TIME_PONG, 'server_time' => 1_700_000_000_000]);
            $this->dispatch($service, ['type' => Messages::TYPE_TIME_PONG, 'client_time' => 1_700_000_000_000]);
            $this->dispatch($service, ['type' => Messages::TYPE_TIME_PONG]);
        });

        self::assertSame([], $diagnostics, 'a short pong must never surface Undefined array key warnings');
        self::assertSame(0.0, $this->offsetOf($service), 'a refused pong must leave the clock untouched');
    }

    public function testTimePongWithIntegerLegsStillFeedsTheClock(): void
    {
        $service = $this->service();
        $nowMs = (int) (microtime(true) * 1000);

        $this->dispatch($service, [
            'type' => Messages::TYPE_TIME_PONG,
            'client_time' => $nowMs,
            'server_time' => $nowMs + 5000,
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
            $this->dispatch($service, ['type' => Messages::TYPE_TIME_SYNC, 'client_time' => 400]);
            $this->dispatch($service, ['type' => Messages::TYPE_TIME_SYNC, 'server_time' => 1000]);
            $this->dispatch($service, ['type' => Messages::TYPE_TIME_SYNC]);
            $this->dispatch($service, ['type' => Messages::TYPE_TIME_SYNC, 'server_time' => '1000', 'client_time' => 400]);
        });

        self::assertSame([], $diagnostics, 'a short sync frame must never surface Undefined array key warnings');
        self::assertSame(0.0, $this->offsetOf($service), 'a refused sync correction must leave the clock untouched');
    }

    public function testTimeSyncWithIntegerLegsProjectsWithoutJammingTheClock(): void
    {
        $service = $this->service();

        $this->dispatch($service, [
            'type' => Messages::TYPE_TIME_SYNC,
            'server_time' => 1000,
            'client_time' => 400,
        ]);

        // S-console-once-33 (SPEC §5): the ported TimeSync retired the
        // jam-half residual this test used to pin (offset += drift * 0.5
        // dragged the clock by 300.0 — finding phlix-console-once-040).
        // The advisory lane must leave the ping-fed estimator untouched;
        // handleTimeSync's consumption of the offset_ms/drift_rate/is_stable
        // legs lands on this arithmetic in S-once-34, and until then the
        // service discards the projection's return value.
        self::assertSame(0.0, $this->offsetOf($service), 'an accepted advisory must never jam the offset');

        // Lane-flow complement (convicts a dead method without re-arming
        // the condemned mutation): the projection exists in the server
        // twin's pure form, and a driftless window answers with the target
        // time verbatim.
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($service);
        self::assertInstanceOf(\Phlix\Console\Api\SyncPlay\TimeSync::class, $timeSync);
        self::assertSame(1000, $timeSync->applyDriftCorrection(1000, 400), 'driftRate 1.0 projects the server time unchanged');
        self::assertSame(0.0, $this->offsetOf($service), 'the projection is pure — it never mutates the estimator');
    }

    public function testFrameWithNoMatchingHandlerIsDroppedButNamedOnceInTheLog(): void
    {
        $service = $this->service();

        // playback-018's "dark drop" fold: an envelope the gate accepts but
        // the dispatcher has no arm for — a declared-but-unhandled vocabulary
        // member (syncplay_chat) and a type this build has never heard of —
        // must each fall through to the default arm and log exactly once,
        // naming the type, while still being dropped (no callbacks fire).
        $received = null;
        $written = $this->captureErrorLog(function () use ($service, &$received): void {
            $received = $this->dispatch($service, ['type' => Messages::TYPE_CHAT_MESSAGE, 'message' => 'hello']);
            $received = $received ?? $this->dispatch($service, ['type' => 'syncplay_quantum_leap']);
        });

        self::assertNull($received, 'an unhandled frame must not surface on the error lane');
        self::assertSame(
            1,
            substr_count($written, 'SyncPlay inbound frame type has no handler: ' . Messages::TYPE_CHAT_MESSAGE),
            'the dropped chat frame must be named exactly once'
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
                'type' => Messages::TYPE_TIME_SYNC,
                'server_time' => 1000,
                'client_time' => 400,
            ]);
            $nowMs = (int) (microtime(true) * 1000);
            $this->dispatch($service, [
                'type' => Messages::TYPE_TIME_PONG,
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
