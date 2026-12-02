<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Api\Dto\SyncPlayGroup;
use Phlix\Console\Ui\SyncPlayModal;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;

/**
 * [phlix-console-shell-012, 034] The rooms list draws cursor 0 ('Create new
 * room') plus rooms 1..min(count, MAX_ROOMS_SHOWN=8); everything past that is
 * only announced through the '+N more' row. The cursor used to clamp at
 * count+1, so with more than eight public rooms Enter selected a room the
 * user never saw — and on a three-room list it parked on a phantom ninth
 * position that named no drawn row at all. Both movers now share the one
 * window law (the up()-side $maxCursor local was dead: consumed here).
 *
 * 034 half: the width floor max(MIN_WIDTH, min(cols-8, MAX_WIDTH)) let the
 * 30-cell minimum win over a 12-col terminal, painting past the edge. The
 * overlay-fit clamp caps every box at cols-2.
 */
final class SyncPlayModalWindowingTest extends TestCase
{
    /** Rendered rooms window, mirrored from the private MAX_ROOMS_SHOWN. */
    private const VISIBLE_ROOMS = 8;

    /**
     * @return list<SyncPlayGroup>
     */
    private static function rooms(int $count): array
    {
        return array_map(
            static fn (int $i): SyncPlayGroup => new SyncPlayGroup(
                id: "room-$i",
                name: "Room $i",
                isPublic: true,
                memberCount: 1,
            ),
            range(1, $count),
        );
    }

    private static function background(int $cols, int $rows): string
    {
        return str_repeat(str_repeat(' ', $cols) . "\n", $rows);
    }

    public function testCursorNeverWalksPastTheRenderedRoomWindow(): void
    {
        $modal = SyncPlayModal::open(self::rooms(12), 80, 24);

        for ($press = 0; $press < 30; $press++) {
            $modal = $modal->down();
        }

        self::assertSame(
            self::VISIBLE_ROOMS,
            $modal->cursor(),
            'twelve rooms exist but only eight are drawn: the cursor stops on the last drawn row',
        );
    }

    public function testEnterOnTheClampedCursorSelectsARoomThatIsOnScreen(): void
    {
        $modal = SyncPlayModal::open(self::rooms(12), 80, 24);

        for ($press = 0; $press < 30; $press++) {
            $modal = $modal->down();
        }

        [, $roomId] = $modal->select();

        $plain = Ansi::strip($modal->render(self::background(80, 24)));

        self::assertSame('room-8', $roomId, 'the deepest reachable pick is the eighth rendered room');
        self::assertStringContainsString('Room 8', $plain, 'the selected row is actually drawn');
        self::assertStringNotContainsString(
            'Room 9',
            $plain,
            'un-drawn rooms stay announced-only through the more-row',
        );
    }

    public function testCursorStopsOnTheLastRoomWhenTheWholeListIsDrawn(): void
    {
        $modal = SyncPlayModal::open(self::rooms(3), 80, 24);

        for ($press = 0; $press < 10; $press++) {
            $modal = $modal->down();
        }

        self::assertSame(3, $modal->cursor(), 'three rooms plus create-at-zero: no phantom fourth position');
        [, $roomId] = $modal->select();
        self::assertSame('room-3', $roomId, 'Enter on the last drawn room joins it, not nothing');
    }

    public function testUpDownFormAWindowAndTheCreateRowIsTheFloor(): void
    {
        $modal = SyncPlayModal::open(self::rooms(12), 80, 24)->down();

        self::assertSame(1, $modal->cursor());
        self::assertSame(0, $modal->up()->cursor());
        self::assertSame(0, $modal->up()->up()->cursor(), 'zero is "Create new room" — never negative');
    }

    public function testModalWidthNeverExceedsANarrowTerminal(): void
    {
        $modal = SyncPlayModal::open(self::rooms(3), 12, 20);

        self::assertLessThanOrEqual(
            10,
            $modal->dims()['width'],
            'the 30-cell floor used to paint past a 12-col screen; cols-2 is the overlay-fit cap',
        );
    }
}
