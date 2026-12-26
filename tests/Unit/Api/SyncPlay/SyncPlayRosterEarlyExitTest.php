<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlayGroup;
use Phlix\Console\Api\Dto\SyncPlayUser;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use Phlix\Shared\Relay\SyncPlayDialect;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;

/**
 * Early-exit law for the GROUP_STATE roster rebuild [finding
 * phlix-console-playback-027, step S-playback-021].
 *
 * The server re-broadcasts group_state on every member position report
 * (SyncPlayService::POSITION_REPORT_INTERVAL_SECONDS), so the honest
 * steady state is the SAME id list arriving frame after frame. Before
 * this step every one of those frames reallocated the whole roster: an
 * array_map over the prior ids, a fromArray() per wire entry, a second
 * array_map, and a fresh SyncPlayGroup mirror — churn that can only ever
 * reproduce what the service already holds while membership is unchanged.
 * The cure: id-list equality against the prior roster short-circuits the
 * rebuild AND the group reallocation; the repaint callback and the
 * typing/roster wash still run on every frame.
 *
 * Two-sided pins, so the guard is neither a no-op nor a blanket skip:
 *  - identity pins (an always-rebuild mutation reddens them): a repeated
 *    identical group_state holds the SAME SyncPlayGroup object and the
 *    SAME SyncPlayUser DTO instances — no reallocation;
 *  - liveness pins (a blanket-skip mutation reddens them): a changed
 *    roster still rebuilds the group and fires the departure diff, the
 *    roster-unknown typing wash runs even on the early-exit arm, and the
 *    onGroupState repaint fires on every frame, skipped rebuild or not.
 *
 * Frames ride the real receive path (Framing::frame -> private
 * handleMessage), the shape S-playback-15 established for the dispatch
 * pins, so decode, the envelope gate and the handler all execute.
 */
final class SyncPlayRosterEarlyExitTest extends TestCase
{
    protected function setUp(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    protected function tearDown(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    /**
     * A joined service: the REST ack resolves synchronously through
     * FakeTransport, so currentRoom is mirrored before any frame is
     * dispatched (the group-object identity pins need a non-null room).
     */
    private function joinedService(): SyncPlayService
    {
        $transport = new FakeTransport();
        $transport->json(200, ['success' => true, 'group' => ['group_id' => 'r-1']]);

        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => new RecordingConnection(),
        );
        $service->joinRoom('r-1', new SyncPlayGroup('r-1', 'Movie Night', true, 1))
            ->then(null, static fn (): null => null);

        self::assertNotNull($service->getCurrentRoom(), 'the join must mirror the room before the pins run');

        return $service;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function dispatch(SyncPlayService $service, array $frame): void
    {
        $type = (string) ($frame['type'] ?? '');
        unset($frame['type']);

        $handle = new \ReflectionMethod($service, 'handleMessage');
        $handle->invoke($service, Framing::frame($type, $frame));
    }

    /**
     * @param list<array<string, mixed>> $members
     * @return array<string, mixed>
     */
    private function groupState(array $members, int $memberCount, string $hostId = 'm1'): array
    {
        return [
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => [
                'host_id' => $hostId,
                'members' => $members,
                'member_count' => $memberCount,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function typing(string $memberId, bool $isTyping = true): array
    {
        return [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => $memberId,
            'is_typing' => $isTyping,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function info(string $memberId, string $memberName): array
    {
        return [
            'type' => SyncPlayDialect::TYPE_INFO,
            'member_id' => $memberId,
            'member_name' => $memberName,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function steadyRoster(): array
    {
        return [
            ['id' => 'm1', 'name' => 'Alice', 'is_host' => true],
            ['id' => 'm2', 'name' => 'Bob', 'is_host' => false],
        ];
    }

    public function testRepeatedIdenticalGroupStateHoldsGroupAndRosterIdentity(): void
    {
        $service = $this->joinedService();

        $stateEvents = 0;
        $service->onGroupState(static function () use (&$stateEvents): void {
            $stateEvents++;
        });

        $frame = $this->groupState($this->steadyRoster(), 2);

        // First frame: [] vs [m1,m2] — membership changed, so this one
        // rebuilds, and the mirrored group picks up the wire count.
        $this->dispatch($service, $frame);
        $room = $service->getCurrentRoom();
        self::assertNotNull($room);
        self::assertSame(2, $room->memberCount, 'the rebuild arm still refreshes the count');
        $members = $service->getMembers();
        self::assertCount(2, $members);

        // Two more identical frames — the steady state the server drives
        // every position report. No reallocation: the SAME group object
        // and the SAME DTO instances must still be held afterwards. An
        // always-rebuild implementation fails both assertSame pins.
        $this->dispatch($service, $frame);
        $this->dispatch($service, $frame);

        self::assertSame($room, $service->getCurrentRoom(), 'an unchanged roster must not reallocate the SyncPlayGroup mirror');
        self::assertSame($members, $service->getMembers(), 'an unchanged roster must not reallocate the member DTOs');
        self::assertSame($members[0], $service->getMembers()[0], 'the held roster is instance-identical, not merely equal');
        self::assertSame(3, $stateEvents, 'the repaint callback fires on every group_state, early-exit arm included');
    }

    public function testChangedRosterStillRebuildsTheGroupAndFiresTheDepartureDiff(): void
    {
        $service = $this->joinedService();

        /** @var list<string> $left */
        $left = [];
        $service->onMemberLeft(static function (string $id) use (&$left): void {
            $left[] = $id;
        });

        $this->dispatch($service, $this->groupState($this->steadyRoster(), 2));
        $roomTwo = $service->getCurrentRoom();
        self::assertNotNull($roomTwo);

        // Growth: m3 joins — the id list differs, so the rebuild arm runs.
        $this->dispatch($service, $this->groupState(
            [...$this->steadyRoster(), ['id' => 'm3', 'name' => 'Cleo', 'is_host' => false]],
            3,
        ));
        $roomThree = $service->getCurrentRoom();
        self::assertNotNull($roomThree);
        self::assertNotSame($roomTwo, $roomThree, 'a changed roster must still reallocate the group mirror');
        self::assertSame(3, $roomThree->memberCount);
        self::assertCount(3, $service->getMembers());
        self::assertSame([], $left, 'no one left the growth frame');

        // Shrink: m2 and m3 are gone — rebuild, diff, count refresh.
        $this->dispatch($service, $this->groupState(
            [['id' => 'm1', 'name' => 'Alice', 'is_host' => true]],
            1,
        ));
        self::assertNotSame($roomThree, $service->getCurrentRoom(), 'the departure frame rebuilds too');
        self::assertSame(['m2', 'm3'], $left, 'the departure diff still fires on the rebuild arm');
        self::assertCount(1, $service->getMembers());
        self::assertSame(1, $service->getCurrentRoom()?->memberCount);
    }

    public function testUnchangedRosterStillWashesRosterUnknownTypingEntries(): void
    {
        $service = $this->joinedService();
        $frame = $this->groupState($this->steadyRoster(), 2);

        $this->dispatch($service, $frame);
        $this->dispatch($service, $this->typing('m1'));
        // A ghost leg seeded between two identical rosters: the early-exit
        // arm must still run the roster-authority wash, or a replayed
        // typing stream would paint forever on a stable membership.
        $this->dispatch($service, $this->typing('ghost'));

        $this->dispatch($service, $frame);

        self::assertSame(['Alice'], $service->getTypingNames(), 'the typing wash runs on the early-exit arm');
    }

    public function testWireRenameOnAnUnchangedRosterRidesInfoNotGroupState(): void
    {
        $service = $this->joinedService();

        $this->dispatch($service, $this->groupState($this->steadyRoster(), 2));
        // Same id list, drifted name leg: the id-list probe declares the
        // membership unchanged, so the group_state arm does not adopt the
        // rename — the accepted, documented cost of the early exit. The
        // rename channel is INFO (roster-authority law, S-playback-014).
        $this->dispatch($service, $this->groupState(
            [
                ['id' => 'm1', 'name' => 'Alice Renamed', 'is_host' => true],
                ['id' => 'm2', 'name' => 'Bob', 'is_host' => false],
            ],
            2,
        ));

        $held = $service->getMembers()[0] ?? null;
        self::assertInstanceOf(SyncPlayUser::class, $held);
        self::assertSame('m1', $held->sessionId);
        self::assertSame('Alice', $held->displayName, 'an unchanged id list keeps the held DTOs, rename leg included');

        $this->dispatch($service, $this->info('m1', 'Alice Renamed'));
        $renamed = $service->getMembers()[0] ?? null;
        self::assertSame('Alice Renamed', $renamed?->displayName, 'the INFO rename channel still renames a known id in place after the early exit');
    }
}
