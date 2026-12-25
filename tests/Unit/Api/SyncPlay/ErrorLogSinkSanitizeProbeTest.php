<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\HubRelayConsumer;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\WorkermanEventBridge;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use Phlix\Console\Tests\Api\RecordingEventLoop;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Events\EventInterface;
use Workerman\Timer;
use Workerman\Worker;

/**
 * [S-playback-059, finding console-playback-084] Executed probes for the
 * error_log sinks the SyncPlay transport stack shares with hostile wire text.
 *
 * Off-tty error_log is the sanctioned diagnostic channel, but the sink can
 * inherit stderr — so a control-char-bearing frame type, exception message or
 * throwable dump reaching it unsanitized prints to the user's terminal. The
 * law this file pins: every cited arm runs the raw leg through
 * `Sanitize::untrustedForDisplay`, and the arms that interpolate a wire FIELD
 * additionally cut it to 96 chars (the shape S-playback-004 standardised
 * first). The bridge's two full-dump arms sanitize WITHOUT the bound: class,
 * message, file:line and stack are exactly the diagnostics that watchdog
 * exists to record, and WorkermanEventBridgeTest pins them whole.
 *
 * Each probe drives the REAL path — the live handleMessage dispatch, the
 * directly-invoked mapper arm, the installed per-connection errorHandler, the
 * installOnce-armed watchdog and the bare-bridge safeCall fallback — and
 * asserts on what error_log actually wrote to a file sink.
 */
final class ErrorLogSinkSanitizeProbeTest extends TestCase
{
    /** The 96-char cut every field-interpolating arm must deliver. */
    private const CUT = 96;

    private RecordingEventLoop $loop;

    private ?EventInterface $globalEventBefore = null;

    protected function setUp(): void
    {
        $this->globalEventBefore = Worker::$globalEvent;
        $this->loop = new RecordingEventLoop();

        // Isolate the process-wide Timer facade the way WorkermanEventBridgeTest
        // does: installOnce writes through it and a leak reroutes other tests.
        $this->writeTimerEvent(null);
    }

    protected function tearDown(): void
    {
        Worker::$globalEvent = $this->globalEventBefore;
        $this->writeTimerEvent(null);
    }

    private function writeTimerEvent(?EventInterface $event): void
    {
        $property = new ReflectionProperty(Timer::class, 'event');
        $property->setValue(null, $event);
    }

    /**
     * One hostile field exercising every injected class console-playback-084
     * names: SGR (ESC-[), BEL, NUL, DEL and overlength. Sanitized and cut to
     * 96 it is exactly 96 surviving 'A's; unbounded it would be 200+ bytes of
     * terminal traffic.
     */
    private static function hostile(): string
    {
        return "\x1b[31m" . str_repeat('A', 200) . "\x07\x00\x7f evil";
    }

    /** What {@see hostile()} must look like after the sanitizer + 96-char bound. */
    private static function hostileCut(): string
    {
        return str_repeat('A', self::CUT);
    }

    /**
     * Run $body with error_log pointed at a scratch file (the stderr-inherited
     * sink shape) and hand back everything it wrote.
     */
    private function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-059-');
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

    /**
     * Assert nothing in the capture can drive a terminal: no ESC, BEL, NUL,
     * DEL or raw-C1 introducer anywhere in what reached the sink.
     */
    private static function assertSinkInert(string $capture): void
    {
        foreach (["\x1b", "\x07", "\x00", "\x7f", "\x9b"] as $byte) {
            self::assertStringNotContainsString(
                $byte,
                $capture,
                'the error_log sink still carries terminal-control byte 0x' . bin2hex($byte),
            );
        }
    }

    /**
     * The logged field behind $prefix, up to the end of its line — the part
     * the sanitizer and the 96-char bound own.
     */
    private static function loggedField(string $capture, string $prefix): string
    {
        $at = strpos($capture, $prefix);
        self::assertIsInt($at, "expected a line prefixed '{$prefix}' to reach the sink");

        $field = substr($capture, $at + strlen($prefix));
        $eol = strpos($field, "\n");

        return $eol === false ? $field : substr($field, 0, $eol);
    }

    // ---- SyncPlayService dispatcher default arm (the live receive path) ----

    public function testDispatcherDefaultArmRendersHostileFrameTypeInertAndBounded(): void
    {
        $service = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));

        $handle = new ReflectionMethod($service, 'handleMessage');
        $capture = $this->captureErrorLog(static function () use ($handle, $service): void {
            $handle->invoke($service, json_encode(['type' => self::hostile()], JSON_THROW_ON_ERROR));
        });

        self::assertSinkInert($capture);
        self::assertSame(
            self::hostileCut(),
            self::loggedField($capture, 'SyncPlay inbound frame type has no handler: '),
            'the dropped type must reach the sink sanitized AND cut to 96 chars',
        );
    }

    // ---- SyncPlayService playback-command mapper arm ----

    public function testPlaybackCommandArmRendersHostileActionTypeInertAndBounded(): void
    {
        $service = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));

        $invoke = new ReflectionMethod($service, 'handlePlaybackCommand');
        $capture = $this->captureErrorLog(static function () use ($invoke, $service): void {
            $invoke->invoke($service, ['type' => self::hostile()]);
        });

        self::assertSinkInert($capture);
        self::assertSame(
            self::hostileCut(),
            self::loggedField($capture, 'SyncPlay playback command carries no known action type: '),
            'the off-vocabulary action type must reach the sink sanitized AND cut to 96 chars',
        );
    }

    // ---- SyncPlayService undecodable-frame arm ----

    public function testUndecodableFrameArmRendersClassAndMessageBounded(): void
    {
        $service = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));

        $handle = new ReflectionMethod($service, 'handleMessage');
        $capture = $this->captureErrorLog(static function () use ($handle, $service): void {
            $handle->invoke($service, '{not json at all');
        });

        self::assertSinkInert($capture);
        $field = self::loggedField($capture, 'SyncPlay inbound frame undecodable: ');
        self::assertStringStartsWith('JsonException: ', $field);
        // Each quoted leg is bounded to 96, so class(96) + ': ' + message(96)
        // is the honest ceiling on the field.
        self::assertLessThanOrEqual(
            self::CUT + 2 + self::CUT,
            strlen($field),
            'both quoted legs stay length-bounded',
        );
        self::assertStringNotContainsString('{not json at all', $capture, 'raw frame bytes never reach the sink');
    }

    // ---- HubRelayConsumer installed WS-callback errorHandler ----

    public function testHubRelayCallbackErrorHandlerRendersHostileMessageInertAndBounded(): void
    {
        $connection = new RecordingConnection();
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (): void {
            },
            connectionFactory: static fn (string $url): AsyncTcpConnection => $connection,
        );

        $consumer->open();
        self::assertIsCallable($connection->errorHandler);

        $capture = $this->captureErrorLog(static function () use ($connection): void {
            $handler = $connection->errorHandler;
            self::assertIsCallable($handler);
            $handler(new RuntimeException(self::hostile()));
        });

        self::assertSinkInert($capture);
        self::assertSame(
            self::hostileCut(),
            self::loggedField($capture, 'Hub relay WS callback error: '),
            'the relay handler message must reach the sink sanitized AND cut to 96 chars',
        );
    }

    // ---- WorkermanEventBridge watchdog (installOnce-armed, full dump) ----

    public function testBridgeWatchdogDumpsHostileThrowableInertWithDiagnosticsIntact(): void
    {
        Worker::$globalEvent = null;
        WorkermanEventBridge::installOnce($this->loop);

        $installed = Worker::$globalEvent;
        self::assertInstanceOf(WorkermanEventBridge::class, $installed);

        $hostile = self::hostile();
        $installed->repeat(0.01, static function () use ($hostile): void {
            throw new RuntimeException($hostile . ' BOOM ' . $hostile);
        });

        $loop = $this->loop;
        $capture = $this->captureErrorLog(static function () use ($loop): void {
            $loop->firePeriodic(0);
        });

        self::assertSinkInert($capture);
        self::assertStringContainsString('watchdog', $capture);
        // The bound must NOT eat the diagnostics: class, message words,
        // file:line and stack all still ride the sanitized dump.
        self::assertStringContainsString('RuntimeException', $capture);
        self::assertStringContainsString('BOOM', $capture);
        self::assertStringContainsString(__FILE__, $capture, 'file:line diagnostics survive sanitization');
        self::assertStringContainsString('Stack trace:', $capture);
    }

    // ---- WorkermanEventBridge bare safeCall fallback (full dump) ----

    public function testBridgeSafeCallFallbackLogsHostileThrowableInert(): void
    {
        $bridge = new WorkermanEventBridge($this->loop);

        $hostile = self::hostile();
        $bridge->repeat(0.5, static function () use ($hostile): void {
            throw new RuntimeException($hostile . ' FALLBACK_BOOM');
        });

        $loop = $this->loop;
        $capture = $this->captureErrorLog(static function () use ($loop): void {
            $loop->firePeriodic(0);
        });

        self::assertSinkInert($capture);
        self::assertStringContainsString('FALLBACK_BOOM', $capture);
        self::assertStringContainsString('RuntimeException', $capture);
        self::assertStringNotContainsString('watchdog', $capture, 'the bare bridge keeps its own fallback path');
    }
}
