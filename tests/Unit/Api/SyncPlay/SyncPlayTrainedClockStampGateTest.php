<?php

/**
 * M-SYNCPLAY-12 raised to the TRAINED-clock predicate + honest send
 * outcomes (findings phlix-console-playback-014/015/067, step
 * phlix-console-client__playback::S-playback-012).
 *
 * 014: the four outbound stampers gated `server_time` on
 * `getSampleCount() > 0` alone, and `getSampleAgeMs()` had ZERO consumers —
 * so after a sleep, a frozen timer tab or a silently dead sync lane the
 * senders kept stamping a fossil offset with full confidence. A fossil
 * stamp anchors the room to a skew nobody has re-measured: the same lie as
 * an untrained one. TimeSync::isTrained() now answers the one question the
 * senders ask — sample accepted AND young enough — and all four senders
 * (reportPosition + the play/pause/seek trio) omit the key when it says no.
 *
 * 015: the trio wrote the frame and returned SENT without ever reading
 * `send()`'s bool — a dead half-open socket reported success while the
 * group never heard. The trio now honours the write: anything but `true`
 * (false, or null from a partial write / the null-connection `?->`) returns
 * the new SEND_FAILED outcome. Red before the cure by design: against the
 * old unconditional `return SENT` the SEND_FAILED asserts below fail.
 *
 * The sample is seeded the honest way (S-console-once-35 law, mirrored
 * from SyncPlayCommandStampGateTest): the estimator is swapped for a
 * TimeSync over SCRIPTED clocks so the age leg is pinned exactly, never
 * raced against hrtime.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Console\Api\SyncPlay\SyncPlayControlResult;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\TimeSync;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use Workerman\Connection\AsyncTcpConnection;

final class SyncPlayTrainedClockStampGateTest extends TestCase
{
    private const ROOM_ID = 'sp_cca927fbf4ba11f9';

    /** Wall/mono origin for the scripted estimator clock. */
    private const CLOCK_MS = 1_788_300_111_000;

    protected function tearDown(): void
    {
        T::reset();

        parent::tearDown();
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

    /**
     * A TimeSync over one scripted clock shared with the test, so the age
     * leg is a plain variable the arms move past the bound exactly.
     *
     * @return array{TimeSync, \Closure(int): void} estimator and its clock advancer
     */
    private function scriptedSync(): array
    {
        $ms = self::CLOCK_MS;
        $clock = static function () use (&$ms): int {
            return $ms;
        };
        $advance = static function (int $by) use (&$ms): void {
            $ms += $by;
        };

        return [new TimeSync($clock, $clock), $advance];
    }

    private function installSync(SyncPlayService $service, TimeSync $sync): void
    {
        (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->setValue($service, $sync);
    }

    /**
     * @return array{service: SyncPlayService, connection: RecordingConnection}
     */
    private function connectAsHost(): array
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            $clock,
            static fn (string $url): RecordingConnection => $connection,
        );

        $transport->json(200, self::joinEnvelope());
        $service->joinRoom(self::ROOM_ID)->then(null, static fn (): null => null);

        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect);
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

        return ['service' => $service, 'connection' => $connection];
    }

    /**
     * Seed one accepted sample into the scripted estimator (rtt 0 quad —
     * the same accepted-shape TimeSyncTest drives).
     */
    private function seedFreshSample(TimeSync $sync): void
    {
        self::assertTrue($sync->addSample(0, 100, 100, 0), 'the quad must be accepted');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function commandVerbProvider(): array
    {
        return [
            'play' => ['play'],
            'pause' => ['pause'],
            'seek' => ['seek'],
        ];
    }

    // ---- TimeSync::isTrained() — the predicate itself ---------------------

    public function testIsTrainedIsFalseOnAnEmptyWindow(): void
    {
        [$sync] = $this->scriptedSync();

        self::assertFalse($sync->isTrained(), 'zero samples: nothing vouches for the clock');
    }

    public function testIsTrainedIsTrueWhileTheNewestSampleIsInsideTheBound(): void
    {
        [$sync, $advance] = $this->scriptedSync();
        $this->seedFreshSample($sync);

        $advance(TimeSync::TRAINED_SAMPLE_MAX_AGE_MS);

        self::assertTrue(
            $sync->isTrained(),
            'the bound is inclusive: an age of exactly TRAINED_SAMPLE_MAX_AGE_MS is still trained',
        );
    }

    public function testIsTrainedIsFalseOnceTheNewestSampleAgesPastTheBound(): void
    {
        [$sync, $advance] = $this->scriptedSync();
        $this->seedFreshSample($sync);

        $advance(TimeSync::TRAINED_SAMPLE_MAX_AGE_MS + 1);

        self::assertFalse(
            $sync->isTrained(),
            'one ms past the bound and the offset is a fossil — the clock no longer vouches',
        );
        self::assertGreaterThan(
            0,
            $sync->getSampleCount(),
            'the window itself still holds the sample — isTrained is a policy read, not a purge',
        );
    }

    public function testTrainedBoundIsTwoHeartbeatIntervals(): void
    {
        // The bound is the reference client's degrade policy: two 30.0 s
        // TIME_SYNC heartbeats (UNANSWERED_PING_DEGRADE_THRESHOLD = 2,
        // phlix-syncplay src/client.ts). Pinning the number keeps a future
        // retune of either side visible from both.
        self::assertSame(60_000, TimeSync::TRAINED_SAMPLE_MAX_AGE_MS);
    }

    // ---- 014: a stale sample means the key is ABSENT on all four senders --

    #[DataProvider('commandVerbProvider')]
    public function testCommandFrameOmitsServerTimeWhileTheSampleIsStale(string $verb): void
    {
        $harness = $this->connectAsHost();
        [$sync, $advance] = $this->scriptedSync();
        $this->installSync($harness['service'], $sync);
        $this->seedFreshSample($sync);
        $advance(TimeSync::TRAINED_SAMPLE_MAX_AGE_MS + 1);

        $before = count($harness['connection']->sent);
        $result = match ($verb) {
            'play' => $harness['service']->sendPlay(9000),
            'pause' => $harness['service']->sendPause(9000),
            default => $harness['service']->sendSeek(100, 9000),
        };

        self::assertSame(SyncPlayControlResult::SENT, $result, 'the stale gate never silences the command itself');
        $frame = json_decode((string) $harness['connection']->sent[$before], true);
        self::assertIsArray($frame);
        self::assertArrayNotHasKey(
            'server_time',
            $frame,
            'M-SYNCPLAY-12 + playback-014: an aged sample means the KEY IS OMITTED — no fossil stamp',
        );
    }

    public function testPositionReportOmitsServerTimeWhileTheSampleIsStale(): void
    {
        $harness = $this->connectAsHost();
        [$sync, $advance] = $this->scriptedSync();
        $this->installSync($harness['service'], $sync);
        $this->seedFreshSample($sync);
        $advance(TimeSync::TRAINED_SAMPLE_MAX_AGE_MS + 1);

        self::assertTrue($harness['service']->reportPosition(9000, true), 'the report leg still dispatches');

        $frame = json_decode((string) end($harness['connection']->sent), true);
        self::assertIsArray($frame);
        self::assertArrayNotHasKey(
            'server_time',
            $frame,
            'playback-014 named the position stamps too — the report leg obeys the same trained predicate',
        );
    }

    #[DataProvider('commandVerbProvider')]
    public function testCommandFrameCarriesServerTimeWhileTheSampleIsFresh(string $verb): void
    {
        $harness = $this->connectAsHost();
        [$sync] = $this->scriptedSync();
        $this->installSync($harness['service'], $sync);
        $this->seedFreshSample($sync);

        $before = count($harness['connection']->sent);
        $result = match ($verb) {
            'play' => $harness['service']->sendPlay(9000),
            'pause' => $harness['service']->sendPause(9000),
            default => $harness['service']->sendSeek(100, 9000),
        };

        self::assertSame(SyncPlayControlResult::SENT, $result);
        $frame = json_decode((string) $harness['connection']->sent[$before], true);
        self::assertIsArray($frame);
        self::assertArrayHasKey('server_time', $frame, 'a fresh trained clock puts the stamp back on the wire');
        self::assertIsInt($frame['server_time']);
    }

    // ---- 015: a refused write names itself SEND_FAILED ---------------------

    /**
     * A socket whose send() answers exactly $outcome — the false-send and
     * null-send arms the old code discarded alike.
     */
    private function failingConnectionHarness(bool|null $sendOutcome): array
    {
        $connection = new class ($sendOutcome) extends AsyncTcpConnection {
            /** @var list<string> */
            public array $sent = [];

            public function __construct(private readonly bool|null $outcome)
            {
                // Skips parent — no socket, no DNS, no event loop.
            }

            public function send(mixed $sendBuffer, bool $raw = false): bool|null
            {
                $this->sent[] = (string) $sendBuffer;

                return $this->outcome;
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

        $transport = new FakeTransport();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );

        $transport->json(200, self::joinEnvelope());
        $service->joinRoom(self::ROOM_ID)->then(null, static fn (): null => null);

        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect);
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
        self::assertTrue($service->isHost());

        return ['service' => $service, 'connection' => $connection];
    }

    /**
     * @return array<string, array{0: bool|null}>
     */
    public static function refusedSendProvider(): array
    {
        return [
            'false — full buffer / closed-but-non-null socket' => [false],
            'null — partial write, not everything left this process' => [null],
        ];
    }

    #[DataProvider('refusedSendProvider')]
    public function testSendPlayReportsSendFailedWhenTheSocketRefusesTheWrite(bool|null $outcome): void
    {
        $harness = $this->failingConnectionHarness($outcome);
        $before = count($harness['connection']->sent);

        $result = $harness['service']->sendPlay(9000);

        self::assertSame(
            SyncPlayControlResult::SEND_FAILED,
            $result,
            'playback-015: the send bool is honoured, not discarded',
        );
        self::assertTrue($result->isRefusal());
        self::assertCount($before + 1, $harness['connection']->sent, 'the write was still attempted once');

        T::reset();
        T::setLocale('en');
        self::assertSame('Your command did not reach the watch group.', (string) $result->refusalMessage());
        self::assertSame(Lang::t('syncplay.send_failed'), $result->refusalMessage());
    }

    #[DataProvider('refusedSendProvider')]
    public function testSendPauseAndSendSeekReportSendFailedToo(bool|null $outcome): void
    {
        $harness = $this->failingConnectionHarness($outcome);

        self::assertSame(SyncPlayControlResult::SEND_FAILED, $harness['service']->sendPause(500));
        self::assertSame(SyncPlayControlResult::SEND_FAILED, $harness['service']->sendSeek(100, 200));
    }

    #[DataProvider('commandVerbProvider')]
    public function testAcceptedWriteStillReportsSent(string $verb): void
    {
        // Preservation pin: the `=== true` law must not turn successes into
        // failures — RecordingConnection answers true.
        $harness = $this->connectAsHost();

        $result = match ($verb) {
            'play' => $harness['service']->sendPlay(9000),
            'pause' => $harness['service']->sendPause(9000),
            default => $harness['service']->sendSeek(100, 9000),
        };

        self::assertSame(SyncPlayControlResult::SENT, $result);
        self::assertFalse($result->isRefusal());
        self::assertNull($result->refusalMessage(), 'success carries no refusal wording');
    }
}
