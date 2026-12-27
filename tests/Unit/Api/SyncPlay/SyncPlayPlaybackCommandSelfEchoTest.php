<?php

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
 * SPEC §9.1 self-echo suppression pins (finding phlix-console-once-045).
 *
 * The direct :8097 server answers the host's own playback command by send-
 * ing the frame back to the sender socket BEFORE broadcasting to the rest
 * of the group (phlix-server SyncPlayManager.php:1164 direct send, :1167
 * broadcast-with-exclusion), so an inbound PLAY/PAUSE/SEEK whose
 * server-stamped `member_id` equals THIS connection's adopted identity is
 * an echo of a command the local player already executed. Applying it a
 * second time re-seeks the host away from wherever it has since drifted —
 * the visible rubber-band. The @phlix/syncplay library suppresses these
 * echoes in handlePlayback/handleSeek; the console lacked the leg until
 * now.
 *
 * The discriminator is only meaningful against the server-assigned id, so
 * these pins ride the S-console-once-29 identity adoption (your_id) and
 * drive the real receive path (handleMessage -> dispatch ->
 * handlePlaybackCommand) with wire-shaped frames, the same idiom as
 * SyncPlayYourIdAdoptionTest. Red before the cure by design.
 *
 * Suppression keys on `member_id`, which is safe only because the server
 * overwrites any self-asserted sender id with the authenticated one on
 * rebroadcast (SPEC §9 item 3, S289) — the same dependency the library
 * documents. That is a reason to trust the match, not to widen it: only a
 * present string equal to the adopted identity drops a frame.
 */
final class SyncPlayPlaybackCommandSelfEchoTest extends TestCase
{
    private const MY_ID = '019c5b1f-my-server-stamped-id';
    private const PEER_ID = '019c5b1f-someone-elses-id';

    private function service(): SyncPlayService
    {
        $service = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));

        // LW-044 grouped-delivery law (S-cononce-011): the command trio is
        // room-scoped — a session-less client refuses these frames at the
        // dispatch guard before §9.1 is ever reached. Every pin here is a
        // in-room echo scenario, so the service carries a room; without it
        // the "not applied" legs would pass vacuously at the guard.
        (new \ReflectionProperty(SyncPlayService::class, 'session'))->setValue(
            $service,
            new SyncPlaySession('room-1', 'https://srv'),
        );

        return $service;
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
     * Adopt the server-stamped identity exactly as the create/join ack does
     * (the S-console-once-29 path); the echo discriminator compares against
     * this value.
     */
    private function adoptIdentity(SyncPlayService $service): void
    {
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'your_id' => self::MY_ID,
            'group' => [
                'host_id' => self::MY_ID,
                'members' => [
                    self::MY_ID => ['id' => self::MY_ID, 'name' => 'Me', 'is_host' => true],
                ],
            ],
        ]);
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

    public function testTheDtoParsesTheSenderIdFromTheWireFrame(): void
    {
        $command = SyncPlayPlaybackCommand::fromArray([
            'type' => SyncPlayDialect::TYPE_PLAYBACK_PLAY,
            'member_id' => self::MY_ID,
            'position' => 5000,
            'server_time' => 1700000000000,
        ]);

        self::assertSame(
            self::MY_ID,
            $command->memberId,
            'the frame member_id must survive the parse boundary — it is the echo discriminator',
        );
    }

    public function testTheDtoMemberIdIsEmptyWhenTheFrameCarriesNone(): void
    {
        $command = SyncPlayPlaybackCommand::fromArray([
            'type' => 'play',
            'position' => 5000,
            'server_time' => 1700000000000,
        ]);

        self::assertSame(
            '',
            $command->memberId,
            'absent sender id is the empty string — never a null leaking into the comparison',
        );
    }

    public function testTheDtoSanitizesTheSenderIdAtParse(): void
    {
        // Ingest law (C22/M-CONSOLE-33 lineage): no raw server string enters
        // service state. Sanitizing here also keeps the comparison symmetric
        // with how the adopted your_id is stored (S-console-once-29), so a
        // genuine echo always matches and hostile text never does.
        $command = SyncPlayPlaybackCommand::fromArray([
            'type' => 'play',
            'member_id' => "user\x1b[31m-1",
            'position' => 1,
            'server_time' => 2,
        ]);

        self::assertStringNotContainsString("\x1b", $command->memberId);
    }

    public function testTheToArrayRoundTripCarriesTheSenderId(): void
    {
        $command = SyncPlayPlaybackCommand::fromArray([
            'type' => 'play',
            'member_id' => self::MY_ID,
            'position' => 5000,
            'server_time' => 1700000000000,
        ]);

        self::assertSame(
            ['type' => 'play', 'position' => 5000, 'timestamp' => 1700000000000, 'member_id' => self::MY_ID],
            $command->toArray(),
        );
    }

    public function testOwnEchoedPlayIsNotApplied(): void
    {
        $service = $this->service();
        $this->adoptIdentity($service);

        $received = [];
        $this->collect($service, $received);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_PLAYBACK_PLAY,
            'group_id' => 'room-1',
            'member_id' => self::MY_ID,
            'position' => 5000,
            'server_time' => 1700000000000,
        ]);

        self::assertCount(
            0,
            $received,
            'SPEC §9.1: a PLAY stamped with this connections own adopted id is an echo of an already-executed command',
        );
    }

    public function testPeersPlayIsStillApplied(): void
    {
        $service = $this->service();
        $this->adoptIdentity($service);

        $received = [];
        $this->collect($service, $received);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_PLAYBACK_PLAY,
            'group_id' => 'room-1',
            'member_id' => self::PEER_ID,
            'position' => 5000,
            'server_time' => 1700000000000,
        ]);

        self::assertCount(1, $received, 'a command from anyone else must never be suppressed');
        self::assertSame(5000, $received[0]->position, 'and must arrive fully parsed');
    }

    public function testOwnEchoedPauseIsNotApplied(): void
    {
        $service = $this->service();
        $this->adoptIdentity($service);

        $received = [];
        $this->collect($service, $received);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_PLAYBACK_PAUSE,
            'group_id' => 'room-1',
            'member_id' => self::MY_ID,
            'position' => 5000,
            'server_time' => 1700000000000,
        ]);

        self::assertCount(0, $received, 'the PAUSE arm shares the play law');
    }

    public function testOwnEchoedSeekIsNotApplied(): void
    {
        $service = $this->service();
        $this->adoptIdentity($service);

        $received = [];
        $this->collect($service, $received);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_PLAYBACK_SEEK,
            'group_id' => 'room-1',
            'member_id' => self::MY_ID,
            'to_position' => 9000,
            'server_time' => 1700000000000,
        ]);

        self::assertCount(
            0,
            $received,
            'the SEEK arm shares the play law — the re-seek rubber-band is the symptom',
        );
    }

    public function testFrameWithoutASenderIdIsApplied(): void
    {
        $service = $this->service();
        $this->adoptIdentity($service);

        $received = [];
        $this->collect($service, $received);

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_PLAYBACK_PLAY,
            'group_id' => 'room-1',
            'position' => 4000,
            'server_time' => 1700000000000,
        ]);

        self::assertCount(
            1,
            $received,
            'an absent member_id cannot equal the own identity — suppression is an exact match, not a default drop',
        );
    }

    public function testSuppressionOnlyMatchesTheAdoptedIdentity(): void
    {
        $service = $this->service();

        $received = [];
        $this->collect($service, $received);

        // No adoption frame: memberId is still the fabricated console-*
        // placeholder, so a server-stamped id it never equals must apply.
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_PLAYBACK_PLAY,
            'group_id' => 'room-1',
            'member_id' => self::MY_ID,
            'position' => 6000,
            'server_time' => 1700000000000,
        ]);

        self::assertCount(
            1,
            $received,
            'the discriminator is the adopted your_id (S-once-29) — nothing else is suppressed',
        );
    }
}
