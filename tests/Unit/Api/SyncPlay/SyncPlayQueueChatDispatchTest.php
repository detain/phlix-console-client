<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\TimeSync;
use Phlix\Console\Msg\SyncPlayRoomContextMsg;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Msg;

/**
 * Dispatch regressions for the once-dark inbound vocabulary [finding
 * phlix-console-once-034]: PLAYBACK_QUEUE, CHAT_MESSAGE, CHAT_TYPING and
 * GROUP_LIST used to fall through to the default arm and die on the log
 * while the fixed TypeScript client (@phlix/syncplay) handled them. Each
 * type now reaches a real arm; the default arm keeps naming only the types
 * that are STILL dark.
 */
final class SyncPlayQueueChatDispatchTest extends TestCase
{
    /**
     * @param array<string, mixed> $frame
     */
    private function dispatch(SyncPlayService $service, array $frame): string
    {
        return $this->dispatchRaw($service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    private function dispatchRaw(SyncPlayService $service, string $raw): string
    {
        return $this->captureErrorLog(static function () use ($service, $raw): void {
            $handle = new \ReflectionMethod($service, 'handleMessage');
            $handle->invoke($service, $raw);
        });
    }

    private function service(): SyncPlayService
    {
        $service = new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));

        // LW-044 grouped-delivery law (S-cononce-011): PLAYBACK_QUEUE is one
        // of the five room-scoped fan-outs a session-less client refuses
        // whole. Every test in this file opens with a group_state roster —
        // they are room scenarios by construction — so the service under
        // test carries the room the frames belong to. Without this the queue
        // legs would die at the dispatch guard and pass vacuously.
        (new \ReflectionProperty(SyncPlayService::class, 'session'))->setValue(
            $service,
            new SyncPlaySession('room-1', 'https://srv'),
        );

        return $service;
    }

    /**
     * A group_state ack whose roster is exactly the given member map.
     *
     * @param array<string, array<string, mixed>> $members
     * @return array<string, mixed>
     */
    private function groupState(array $members, string $hostId = 'm1'): array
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
     * Roster with Alice (m1) and, optionally, Bob (m2).
     *
     * @return array<string, array<string, mixed>>
     */
    private function roster(bool $withBob = false): array
    {
        $members = ['m1' => ['id' => 'm1', 'name' => 'Alice', 'is_host' => true]];
        if ($withBob) {
            $members['m2'] = ['id' => 'm2', 'name' => 'Bob', 'is_host' => false];
        }

        return $members;
    }

    private function captureErrorLog(callable $drive): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-once-27-');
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

    public function testTheFourOnceDarkTypesReachHandlersNotTheDefaultArm(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster()));

        $contextEvents = 0;
        $service->onRoomContext(function () use (&$contextEvents): void {
            $contextEvents++;
        });

        $written = $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_PLAYBACK_QUEUE,
            'queue' => [['media_id' => 'a'], ['media_id' => 'b']],
        ]);
        $written .= $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_MESSAGE,
            'member_id' => 'm1',
            'message' => 'hello world',
        ]);
        $written .= $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'm1',
            'is_typing' => true,
        ]);
        $written .= $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_GROUP_LIST,
            'groups' => [[], [], []],
            'count' => 3,
        ]);

        self::assertStringNotContainsString(
            'SyncPlay inbound frame type has no handler',
            $written,
            'handled types must never reach the default-arm log'
        );
        self::assertSame(2, $service->getQueueCount());
        self::assertSame(['sender' => 'Alice', 'message' => 'hello world'], $service->getLatestChat());
        self::assertSame(1, $service->getChatCount());
        self::assertSame(['Alice'], $service->getTypingNames());
        self::assertSame(3, $service->getGroupListCount());
        self::assertSame(4, $contextEvents, 'every handled frame must fire the room-context callback once');
    }

    public function testHostileChatLegsAreSanitizedOnWrite(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster()));

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_MESSAGE,
            'member_id' => "\x07evil",
            'message' => "\x1b[31mred\x1b[0m",
        ]);

        $chat = $service->getLatestChat();
        self::assertNotNull($chat);
        self::assertStringNotContainsString(chr(27), $chat['message'], 'ANSI must not reach the stored leg');
        self::assertStringNotContainsString(chr(7), $chat['sender'], 'BEL must not reach the stored sender');
        self::assertStringContainsString('red', $chat['message']);
    }

    public function testChatWithoutTextLegIsNotSurfaced(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster()));

        $contextEvents = 0;
        $service->onRoomContext(function () use (&$contextEvents): void {
            $contextEvents++;
        });

        $written = $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_MESSAGE,
            'member_id' => 'm1',
        ]);

        self::assertStringNotContainsString('has no handler', $written);
        self::assertSame(0, $service->getChatCount(), 'an empty chat must not be counted');
        self::assertNull($service->getLatestChat());
        self::assertSame(0, $contextEvents, 'a chat frame with nothing to show must not repaint');
    }

    public function testTypingSetPrunesWithRosterDiff(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster(true)));

        $left = [];
        $service->onMemberLeft(function (string $memberId) use (&$left): void {
            $left[] = $memberId;
        });

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'm2',
            'is_typing' => true,
        ]);
        self::assertSame(['Bob'], $service->getTypingNames());

        // Bob vanishes from the roster: his live indicator must die with him.
        $this->dispatch($service, $this->groupState($this->roster(false)));

        self::assertSame(['m2'], $left);
        self::assertSame([], $service->getTypingNames(), 'a lost member must not strand a typing indicator');
    }

    public function testTypingFalseClearsTheIndicator(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster()));

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'm1',
            'is_typing' => true,
        ]);
        self::assertSame(['Alice'], $service->getTypingNames());

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'm1',
            'is_typing' => false,
        ]);
        self::assertSame([], $service->getTypingNames());
    }

    /**
     * SPEC §4.3's consumer duty (finding phlix-console-once-040, step
     * S-cononce-030): "Typing has no protocol-level cleanup floor" — a
     * member whose socket drops mid-typing sends no `false`, and nothing
     * fabricates one. Consumers MUST expire a stale indicator locally on a
     * few-second timer per typer, reset by each `true`. This is the local
     * TTL: the indicator survives up to TYPING_TTL_MS after its last `true`
     * and is gone at the TTL, with no wire leg to clear it. The clock is the
     * service's own synchronized seam, driven through an injected TimeSync.
     */
    public function testTypingIndicatorExpiresAtTheLocalTtlWithoutAnyWireClear(): void
    {
        $nowMs = 1_788_300_000_000;
        $service = $this->serviceWithClock($nowMs);
        $this->dispatch($service, $this->groupState($this->roster()));

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'm1',
            'is_typing' => true,
        ]);
        self::assertSame(['Alice'], $service->getTypingNames());

        // One ms inside the window: still typing.
        $nowMs += SyncPlayService::TYPING_TTL_MS - 1;
        self::assertSame(['Alice'], $service->getTypingNames(), 'inside the TTL the indicator survives');

        // The TTL elapses and the typer never sent `false` (its socket died):
        // the local sweep expires it — the read path is the safety net.
        $nowMs += 1;
        self::assertSame([], $service->getTypingNames(), 'at the TTL the stale indicator is expired locally — SPEC §4.3 names no wire cleanup leg');
    }

    /**
     * Each `true` RE-ARMS the window (SPEC §4.3: "reset by each true"), so a
     * continuous typist never blinks out mid-sentence: three frames spaced
     * just under the TTL each extend the indicator's life.
     */
    public function testEachTypingTrueResetsTheExpiryWindow(): void
    {
        $nowMs = 1_788_300_000_000;
        $service = $this->serviceWithClock($nowMs);
        $this->dispatch($service, $this->groupState($this->roster()));

        $typing = static fn (): array => [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'm1',
            'is_typing' => true,
        ];

        $this->dispatch($service, $typing());
        $nowMs += SyncPlayService::TYPING_TTL_MS - 100;
        $this->dispatch($service, $typing());
        $nowMs += SyncPlayService::TYPING_TTL_MS - 100;

        self::assertSame(
            ['Alice'],
            $service->getTypingNames(),
            'the re-armed stamp outruns the elapsed window: a typist that keeps sending stays live',
        );

        // Silence from here expires the (last re-armed) indicator.
        $nowMs += SyncPlayService::TYPING_TTL_MS;
        self::assertSame([], $service->getTypingNames(), 'once it goes silent, the last reset is what it ages from');
    }

    /**
     * The sweep also runs on the INBOUND path, so the MAX_TYPING_MEMBERS cap
     * is evaluated against the live set: a full map of expired typists frees
     * its slots for a fresh one instead of dropping the newcomer at a bound
     * nothing still occupies.
     */
    public function testTheCapIsCountedAfterTheSweep(): void
    {
        $nowMs = 1_788_300_000_000;
        $service = $this->serviceWithClock($nowMs);

        // Seed the map to its cap with typists that never re-assert.
        $this->seedTypingToCap($service);
        self::assertCount(SyncPlayService::MAX_TYPING_MEMBERS, $service->getTypingNames());

        // A brand-new id at the cap is dropped while every slot is live.
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'fresh-1',
            'is_typing' => true,
        ]);
        self::assertCount(
            SyncPlayService::MAX_TYPING_MEMBERS,
            $service->getTypingNames(),
            'at the cap a new id is dropped (S-playback-014 law preserved)',
        );

        // Age every seeded entry past the TTL (fresh-1 was never added), then
        // the same new id lands: the sweep ran before the cap test.
        $nowMs += SyncPlayService::TYPING_TTL_MS;
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'fresh-1',
            'is_typing' => true,
        ]);
        self::assertSame(
            ['fresh-1'],
            $service->getTypingNames(),
            'expired entries free their cap slots before the bound is judged',
        );
    }

    /**
     * @param int $nowMs the mutable clock the injected TimeSync reads by reference
     */
    private function serviceWithClock(int &$nowMs): SyncPlayService
    {
        $service = $this->service();
        (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->setValue(
            $service,
            new TimeSync(static function () use (&$nowMs): int {
                return $nowMs;
            }),
        );

        return $service;
    }

    /**
     * Fill the typing map to MAX_TYPING_MEMBERS with distinct live ids (the
     * roster wash is bypassed by dispatching the frames with no group_state
     * roster — the cap leg accepts any string member_id between frames).
     */
    private function seedTypingToCap(SyncPlayService $service): void
    {
        for ($i = 0; $i < SyncPlayService::MAX_TYPING_MEMBERS; $i++) {
            $this->dispatch($service, [
                'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
                'member_id' => 'typer-' . $i,
                'is_typing' => true,
            ]);
        }
    }

    public function testMalformedLegsKeepCoherentState(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster()));

        $written = $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_PLAYBACK_QUEUE, 'queue' => 'nope']);
        self::assertSame(0, $service->getQueueCount(), 'a non-array queue reads as empty, never a crash');

        $written .= $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_GROUP_LIST, 'count' => '7']);
        self::assertSame(0, $service->getGroupListCount(), 'a string count is not an int count; absent groups stay 0');

        $written .= $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => ['m1'],
            'is_typing' => true,
        ]);
        self::assertSame([], $service->getTypingNames(), 'an array member_id is absent, not hostile');

        $written .= $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'm1',
            'is_typing' => 'yes',
        ]);
        self::assertSame([], $service->getTypingNames(), 'the flag is a bool; a truthy string must not mark typing');

        self::assertStringNotContainsString('has no handler', $written);
    }

    public function testClearRoomContextResetsRoomLegsAndKeepsBrowseCount(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster()));
        $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_PLAYBACK_QUEUE, 'queue' => [['media_id' => 'a']]]);
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_MESSAGE,
            'member_id' => 'm1',
            'message' => 'hi',
        ]);
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_TYPING,
            'member_id' => 'm1',
            'is_typing' => true,
        ]);
        $this->dispatch($service, ['type' => SyncPlayDialect::TYPE_GROUP_LIST, 'count' => 5]);

        $clear = new \ReflectionMethod($service, 'clearRoomContext');
        $clear->invoke($service);

        self::assertSame(0, $service->getQueueCount());
        self::assertSame(0, $service->getChatCount());
        self::assertNull($service->getLatestChat());
        self::assertSame([], $service->getTypingNames());
        self::assertSame(5, $service->getGroupListCount(), 'the browse-scoped group count survives a room reset');
    }

    public function testTheRoomContextCarrierIsAPayloadlessMsg(): void
    {
        $msg = new SyncPlayRoomContextMsg();

        self::assertInstanceOf(Msg::class, $msg);
        self::assertSame(
            [],
            (new \ReflectionClass($msg))->getProperties(),
            'the carrier is a pure repaint signal — payload lives in the service getters'
        );
    }

    public function testWireMemberNameIsPreferredOverTheRoster(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster()));

        // Both carriers stamp member_name (SPEC §4.3, server/hub chat
        // broadcasts) — a pre-roster chat must show the wire name, not the id.
        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_MESSAGE,
            'member_id' => 'm1',
            'member_name' => 'Mallory',
            'message' => 'hi from the wire',
        ]);

        self::assertSame(
            ['sender' => 'Mallory', 'message' => 'hi from the wire'],
            $service->getLatestChat(),
            'the on-wire member_name outranks the roster display name'
        );
    }

    public function testEmptyMemberNameFallsBackToRosterThenSanitizedId(): void
    {
        $service = $this->service();
        $this->dispatch($service, $this->groupState($this->roster()));

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_MESSAGE,
            'member_id' => 'm1',
            'member_name' => '',
            'message' => 'empty name leg',
        ]);
        $emptyName = $service->getLatestChat();
        self::assertNotNull($emptyName);
        self::assertSame('Alice', $emptyName['sender'], 'an empty wire name must not mask the roster name');

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_MESSAGE,
            'member_id' => 'm9',
            'message' => 'no name leg at all',
        ]);
        $noName = $service->getLatestChat();
        self::assertNotNull($noName);
        self::assertSame('m9', $noName['sender'], 'roster-unknown sender falls back to the sanitized id');

        $this->dispatch($service, [
            'type' => SyncPlayDialect::TYPE_CHAT_MESSAGE,
            'member_id' => 'm1',
            'member_name' => "\x1b[31mGrim",
            'message' => 'hostile name leg',
        ]);
        $hostile = $service->getLatestChat();
        self::assertNotNull($hostile);
        self::assertStringNotContainsString(chr(27), $hostile['sender'], 'ANSI must not reach the stored wire name');
        self::assertStringContainsString('Grim', $hostile['sender']);
    }
}
