<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;

/**
 * [S-console-once-39] handlePlaybackCommand's default arm (finding
 * phlix-console-once-048).
 *
 * The inbound-command mapper used to fold ANY unrecognized envelope type
 * into a 'play' command. The dispatcher guards the trio today (only
 * play/pause/seek route here), so the misroute was latent — but a widened
 * dispatch arm or a new call site would have turned junk frames into a play
 * the local player obeys. The cure mirrors the dispatcher's own default arm:
 * unknown actions are dropped, never silently — one error_log line names the
 * type — and non-string junk stays out of the log via the same is_string
 * belt the dispatcher carries.
 *
 * The unknown-type legs must reflection-invoke handlePlaybackCommand
 * directly: feeding such a frame through handleMessage would land on the
 * DISPATCHER's default arm first and never exercise this method's guard at
 * all. The trio leg rides the real receive path so the mapping law stays
 * pinned end-to-end, the same idiom as SyncPlayPlaybackCommandSelfEchoTest.
 */
final class SyncPlayPlaybackCommandDefaultArmTest extends TestCase
{
    private const PEER_ID = '019c5b1f-someone-elses-id';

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

    /**
     * Reach the mapper past the dispatcher's trio guard — the whole point of
     * the belt is what happens if some future route ever does widen.
     *
     * @param array<string, mixed> $message
     */
    private function invokeHandler(SyncPlayService $service, array $message): void
    {
        $handle = new \ReflectionMethod($service, 'handlePlaybackCommand');
        $handle->invoke($service, $message);
    }

    /**
     * @param list<SyncPlayPlaybackCommand> $received
     */
    private function collect(SyncPlayService $service, array &$received): void
    {
        $service->onPlaybackCommand(static function (SyncPlayPlaybackCommand $cmd) use (&$received): void {
            $received[] = $cmd;
        });
    }

    /**
     * Run $body with error_log pointed at a scratch file; return what landed.
     * Same capture idiom as the errorHandler pin in SyncPlayServiceTest.
     */
    private function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-pca-');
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

    public function testTheKnownTrioStillMapToTheirOwnActions(): void
    {
        $service = $this->service();

        // LW-044 grouped-delivery law (S-cononce-011): the trio is room-scoped
        // and a session-less client refuses it at the dispatch guard, so this
        // end-to-end mapping pin runs inside a room — otherwise it would pass
        // vacuously on an empty $received. The two direct-invoke legs below
        // bypass the dispatcher on purpose and need no room.
        (new \ReflectionProperty(SyncPlayService::class, 'session'))->setValue(
            $service,
            new SyncPlaySession('room-1', 'https://srv'),
        );

        $received = [];
        $this->collect($service, $received);

        $trio = [
            SyncPlayDialect::TYPE_PLAYBACK_PLAY,
            SyncPlayDialect::TYPE_PLAYBACK_PAUSE,
            SyncPlayDialect::TYPE_PLAYBACK_SEEK,
        ];
        foreach ($trio as $frameType) {
            $this->dispatch($service, [
                'type' => $frameType,
                'group_id' => 'room-1',
                'member_id' => self::PEER_ID,
                'position' => 4000,
                'server_time' => 1700000000000,
            ]);
        }

        self::assertSame(
            ['play', 'pause', 'seek'],
            array_map(static fn (SyncPlayPlaybackCommand $cmd): string => $cmd->type, $received),
            'the explicit PLAY arm keeps the trio riding end-to-end — the fix must not mute a real command'
        );
    }

    public function testUnknownActionTypeDropsAndLogs(): void
    {
        $service = $this->service();

        $received = [];
        $this->collect($service, $received);

        $written = $this->captureErrorLog(function () use ($service): void {
            $this->invokeHandler($service, [
                'type' => 'syncplay_playback_slow',
                'group_id' => 'room-1',
                'member_id' => self::PEER_ID,
                'position' => 4000,
            ]);
        });

        self::assertSame(
            [],
            $received,
            'an off-vocabulary command must never be misrouted into a play the local player obeys [S-console-once-39]'
        );
        self::assertStringContainsString(
            'SyncPlay playback command carries no known action type: syncplay_playback_slow',
            $written,
            'dropped, never silently — the S-playback-02 doctrine names the type'
        );
    }

    public function testNonStringTypeDropsWithoutLogNoise(): void
    {
        $service = $this->service();

        $received = [];
        $this->collect($service, $received);

        $written = $this->captureErrorLog(function () use ($service): void {
            $this->invokeHandler($service, [
                'type' => 42,
                'group_id' => 'room-1',
            ]);
        });

        self::assertSame([], $received, 'a non-string type is no command either — nothing reaches the player');
        self::assertSame(
            '',
            $written,
            'the is_string belt keeps blind mixed out of the log line, same posture as the dispatcher default arm'
        );
    }
}
