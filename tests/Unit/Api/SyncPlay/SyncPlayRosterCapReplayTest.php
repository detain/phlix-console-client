<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\SyncPlayUser;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\SyncPlayOverlay;
use Phlix\Shared\Relay\SyncPlayDialect;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Msg\WindowSizeMsg;

/**
 * Cap and roster-filter law for the two unbounded display maps
 * [findings phlix-console-playback-018/019, step S-playback-014].
 *
 * Before this step the members/typing arrays grew entry-for-entry from any
 * wire stream: an INFO frame blind-appended an unknown id, CHAT_TYPING
 * accepted any member_id, and a GROUP_STATE roster was adopted whatever
 * length it arrived with. A replay of hostile INFO/typing frames therefore
 * grew both maps without bound, and the player overlay imploded the whole
 * typing set into one painted line. The law now:
 *
 *  - member ARRIVAL belongs to GROUP_STATE alone, capped at
 *    {@see SyncPlayService::MAX_ROSTER_MEMBERS} (the server's own
 *    GroupState::MAX_MEMBERS ceiling — an honest producer cannot exceed it);
 *  - INFO only renames ids the roster already carries;
 *  - typing entries are capped at {@see SyncPlayService::MAX_TYPING_MEMBERS}
 *    at write time and re-intersected with the live roster on every
 *    group_state, so a roster-unknown leg cannot survive the next frame.
 *
 * Every frame here rides the real receive path (Framing::frame -> private
 * handleMessage), the shape S-playback-15 established for the dispatch pins,
 * so decode, the envelope gate and the handler all execute.
 */
final class SyncPlayRosterCapReplayTest extends TestCase
{
    protected function setUp(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    protected function tearDown(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    private function service(): SyncPlayService
    {
        return new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));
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
    private function groupState(array $members, string $hostId = 'm0'): array
    {
        return [
            'type' => SyncPlayDialect::TYPE_GROUP_STATE,
            'group' => [
                'host_id' => $hostId,
                'members' => $members,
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
     * @param positive-int $count
     * @return list<array<string, mixed>>
     */
    private function memberList(int $count): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = ['id' => 'm' . $i, 'name' => 'Member ' . $i, 'is_host' => $i === 0];
        }

        return $out;
    }

    public function testOversizedGroupStateRosterIsCappedAtTheNamedBound(): void
    {
        $service = $this->service();

        // 60 members: ten past the server's own ceiling — contract breach,
        // and the excess must never be adopted.
        $this->dispatch($service, $this->groupState($this->memberList(60)));

        $members = $service->getMembers();
        self::assertCount(SyncPlayService::MAX_ROSTER_MEMBERS, $members, 'the roster cap is the named constant, not an accident of the frame');
        $ids = array_map(static fn (SyncPlayUser $u): string => $u->sessionId, $members);
        self::assertSame('m0', $ids[0], 'the head of the roster is kept');
        self::assertSame('m' . (SyncPlayService::MAX_ROSTER_MEMBERS - 1), end($ids), 'exactly the cap-many leading entries survive');
    }

    public function testInfoFramesCannotAppendToTheRoster(): void
    {
        $service = $this->service();

        $joined = 0;
        $service->onMemberJoined(static function (SyncPlayUser $user) use (&$joined): void {
            $joined++;
        });

        // A replay of 200 hostile INFO frames with unique unknown ids: the
        // announcement still fires (display context), the roster does not
        // grow (state law).
        for ($i = 0; $i < 200; $i++) {
            $this->dispatch($service, $this->info('ghost' . $i, 'Ghost ' . $i));
        }

        self::assertSame([], $service->getMembers(), 'INFO is no longer a member-arrival source');
        self::assertSame(200, $joined, 'the join announcement leg is display context and still fires');
    }

    public function testTypingSetIsIntersectedWithTheLiveRosterOnGroupState(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState([
            ['id' => 'm1', 'name' => 'Alice', 'is_host' => true],
            ['id' => 'm2', 'name' => 'Bob', 'is_host' => false],
        ], 'm1'));

        $this->dispatch($service, $this->typing('m1'));
        // A ghost leg with an id no roster ever carried, plus a leg for a
        // member about to leave: both die at the next group_state.
        $this->dispatch($service, $this->typing('nope'));
        $this->dispatch($service, $this->typing('m2'));

        $this->dispatch($service, $this->groupState([
            ['id' => 'm1', 'name' => 'Alice', 'is_host' => true],
        ], 'm1'));

        self::assertSame(['Alice'], $service->getTypingNames(), 'typing entries survive only on the live roster');
    }

    public function testTypingSetIsCappedAtTheNamedBound(): void
    {
        $service = $this->service();

        // No group_state at all: the write-time cap belt must hold on its own
        // against a replay of unique-id typing frames.
        for ($i = 0; $i < 300; $i++) {
            $this->dispatch($service, $this->typing('typer' . $i));
        }

        $names = $service->getTypingNames();
        self::assertCount(SyncPlayService::MAX_TYPING_MEMBERS, $names, 'the live typing map is bounded by the named constant');

        // A known id re-asserting at the cap is an in-place update, never a
        // growth or a drop.
        $this->dispatch($service, $this->typing('typer0'));
        self::assertSame($names, $service->getTypingNames(), 'a re-asserted known id stays in place at the cap');
    }

    public function testHostileReplayRendersABoundedCleanOverlay(): void
    {
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
        ]);
        $api = new ApiClient('https://srv', new FakeTransport());
        $service = $this->service();
        $screen = new PlayerScreen(
            $item,
            'https://srv',
            $api,
            static fn (string $url, int $cols, int $rows): \SugarCraft\Video\Player => throw new \RuntimeException('Not used in this test'),
            $service,
        );

        // Seed a real 5-member roster through the wire path, then replay a
        // hostile stream: typing for every member plus 250 ghosts, and an
        // ANSI-payload INFO rename. The honest server re-broadcasts
        // group_state on every position report, so the flood ends on one —
        // and that frame must wash the ghosts out of the painted line.
        $this->dispatch($service, $this->groupState($this->memberList(5)));
        for ($i = 0; $i < 5; $i++) {
            $this->dispatch($service, $this->typing('m' . $i));
        }
        for ($i = 0; $i < 250; $i++) {
            $this->dispatch($service, $this->typing('ghost' . $i));
        }
        $this->dispatch($service, $this->info('m0', "\x1b[31mHostile\x1b[0m rename"));

        // The INFO rename reaches a KNOWN id in place, sanitized (the roster-
        // authority law's allowed leg), before the honest frame rebuilds.
        $renamed = $service->getMembers()[0] ?? null;
        self::assertNotNull($renamed);
        self::assertSame('Hostile rename', $renamed->displayName, 'a known-id INFO rename lands sanitized');
        self::assertStringNotContainsString("\x1b", $renamed->displayName);

        $this->dispatch($service, $this->groupState($this->memberList(5)));

        // One update() drains the queued repaints through the real handlers.
        [$next] = $screen->update(new WindowSizeMsg(80, 24));

        $infoProp = new \ReflectionProperty(PlayerScreen::class, 'syncPlayOverlayInfo');
        $overlayInfo = $infoProp->getValue($next);
        self::assertIsString($overlayInfo, 'the honest typing legs must still paint');
        self::assertStringNotContainsString("\x1b", $overlayInfo, 'no ANSI may reach the stored overlay line');
        self::assertStringNotContainsString("\x07", $overlayInfo);
        self::assertStringNotContainsString("\x7f", $overlayInfo);
        self::assertStringContainsString('Member 0', $overlayInfo, 'the honest roster names survive the flood');
        self::assertStringContainsString('Member 1', $overlayInfo, 'the honest roster names survive the flood');
        self::assertStringNotContainsString('ghost', $overlayInfo, 'a roster-unknown typing id must never paint');

        self::assertLessThanOrEqual(
            SyncPlayService::MAX_TYPING_MEMBERS,
            count($service->getTypingNames()),
            'the replayed typing stream is bounded',
        );
        self::assertCount(5, $service->getMembers(), 'the 5-member roster is intact');

        // The box itself: the real render seam, bounded vertically and clean
        // of terminal control bytes.
        $rendered = SyncPlayOverlay::render(
            str_repeat("....playback....\n", 23) . '....playback....',
            'Movie Night',
            $next->syncPlayMemberCount(),
            'Synced',
            60,
            24,
            null,
            false,
            $overlayInfo,
            null,
        );
        self::assertLessThanOrEqual(24, count(explode("\n", $rendered)), 'the overlay may never outgrow the terminal');
        foreach (["\x1b", "\x07", "\x7f", "\x00"] as $byte) {
            self::assertStringNotContainsString($byte, $rendered, 'rendered box must be terminal-inert');
        }
    }
}
