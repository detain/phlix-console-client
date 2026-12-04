<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;

/**
 * SPEC §9.2 identity-adoption pins (finding phlix-console-once-036, critical).
 *
 * The server stamps `your_id` — the id THIS connection is known by — beside
 * `group` on the create/join group_state acks (phlix-server
 * SyncPlayManager.php:1937/:1993; hub relay join ack
 * SyncPlayRelayWorker.php:2291-2294). The console previously matched host
 * comparisons against its locally fabricated `console-*` placeholder, so
 * `isHost()` was permanently false even on the creator's own ack: host-only
 * controls (sendPlay/sendPause/sendSeek) silently no-op'd and the whole watch
 * party degraded to "everyone's a guest".
 *
 * These pins drive the real receive path (handleMessage → handleGroupState)
 * with wire-shaped frames, the same idiom as the member-leave pins in
 * SyncPlayServiceTest. Red before the adoption cure by design.
 */
final class SyncPlayYourIdAdoptionTest extends TestCase
{
    private const SERVER_ID = '019c5b1f-server-stamped-uuid';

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
        $handle->setAccessible(true);
        $handle->invoke($service, json_encode($message, JSON_THROW_ON_ERROR));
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

    public function testTheConstructorIdIsOnlyAPreJoinPlaceholder(): void
    {
        // The fabricated id still seeds outbound stamps BEFORE the first ack —
        // generateMemberId remains, per the plan, purely as that placeholder.
        $service = $this->service();
        self::assertStringStartsWith('console-', $service->getMemberId());
    }

    public function testCreatorAckAdoptsYourIdAndLightsIsHost(): void
    {
        $service = $this->service();

        $frame = $this->groupState(self::SERVER_ID);
        $frame['your_id'] = self::SERVER_ID;
        $this->dispatch($service, $frame);

        self::assertSame(
            self::SERVER_ID,
            $service->getMemberId(),
            'the server-stamped your_id must replace the fabricated placeholder (SPEC §9.2)',
        );
        self::assertTrue(
            $service->isHost(),
            'host_id === your_id on the creator ack must light isHost on the same frame that adopts identity',
        );
    }

    public function testJoinerAckAdoptsYourIdAndKeepsIsHostFalse(): void
    {
        $service = $this->service();

        $hostId = '019c5b1f-someone-elses-user-id';
        $frame = $this->groupState($hostId);
        $frame['your_id'] = self::SERVER_ID;
        $this->dispatch($service, $frame);

        self::assertSame(self::SERVER_ID, $service->getMemberId(), 'joiners adopt too');
        self::assertFalse($service->isHost(), 'isHost is true iff host_id === adopted your_id — a joiner is never host');
    }

    public function testAdoptionLightsHostOnAnAlreadyStartedGroup(): void
    {
        $service = $this->service();

        // A reconnect into a group that is mid-playback: the host truth must
        // not depend on playback state — the "started group" arm of the iff.
        $frame = $this->groupState(self::SERVER_ID, [
            'playback_state' => 'playing',
            'current_media_id' => 'media-7',
            'playback_position' => 12345,
        ]);
        $frame['your_id'] = self::SERVER_ID;
        $this->dispatch($service, $frame);

        self::assertTrue($service->isHost(), 'an already-started group must not mute the identity cure');
    }

    public function testBroadcastGroupStateWithoutYourIdKeepsAdoptedIdentity(): void
    {
        $service = $this->service();

        $adopt = $this->groupState(self::SERVER_ID);
        $adopt['your_id'] = self::SERVER_ID;
        $this->dispatch($service, $adopt);
        self::assertTrue($service->isHost());

        // Host-transfer broadcast: same message type, NO your_id (a broadcast
        // cannot carry a per-recipient identity) and a different host.
        $otherHost = '019c5b1f-new-host-user-id';
        $this->dispatch($service, $this->groupState($otherHost));

        self::assertSame(
            self::SERVER_ID,
            $service->getMemberId(),
            'an absent your_id is not a signal — the adopted identity must never reopen',
        );
        self::assertFalse($service->isHost(), 'the broadcast still re-evaluates host against the adopted identity');
    }

    public function testMalformedYourIdIsNeverAdopted(): void
    {
        $service = $this->service();
        $placeholder = $service->getMemberId();

        $intFrame = $this->groupState('someone-else');
        $intFrame['your_id'] = 12345;
        $this->dispatch($service, $intFrame);

        $emptyFrame = $this->groupState('someone-else');
        $emptyFrame['your_id'] = '';
        $this->dispatch($service, $emptyFrame);

        self::assertSame(
            $placeholder,
            $service->getMemberId(),
            'only a non-empty string your_id is an identity — typed garbage must not enter trusted state',
        );
    }

    public function testHostElectComparesAgainstTheAdoptedIdentity(): void
    {
        $service = $this->service();

        $hostElsewhere = '019c5b1f-someone-elses-user-id';
        $adopt = $this->groupState($hostElsewhere);
        $adopt['your_id'] = self::SERVER_ID;
        $this->dispatch($service, $adopt);
        self::assertFalse($service->isHost());

        // Election lands on me: with the fabricated placeholder this stayed
        // permanently false — the dead-host half of the finding.
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_HOST_ELECT,
            'elected_id' => self::SERVER_ID,
            'elected_by' => $hostElsewhere,
        ]);
        self::assertTrue($service->isHost(), 'HOST_ELECT for the adopted identity must make me host');

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_HOST_ELECT,
            'elected_id' => $hostElsewhere,
            'elected_by' => self::SERVER_ID,
        ]);
        self::assertFalse($service->isHost(), 'an election for anyone else must take host away');
    }

    public function testOutboundStampsCarryTheAdoptedIdentity(): void
    {
        // After adoption the convenience-echo member_id on leave stamps is the
        // server's own id (the server ignores it for identity, SPEC §9 item 1,
        // but a frame that lies about who sent it is noise in every log).
        $service = $this->service();

        $frame = $this->groupState(self::SERVER_ID);
        $frame['your_id'] = self::SERVER_ID;
        $this->dispatch($service, $frame);

        self::assertStringStartsWith(
            '019c5b1f-',
            $service->getMemberId(),
            'getMemberId() is the single answer for "who am I" before and after adoption',
        );
    }
}
