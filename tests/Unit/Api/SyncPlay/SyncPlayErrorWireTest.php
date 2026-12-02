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
}
