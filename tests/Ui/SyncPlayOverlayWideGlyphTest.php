<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\SyncPlayOverlay;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;

/**
 * [finding console-playback-033 / S-playback-027] The room overlay splices its
 * box into cols-exact frame rows, so the box is billed with the conservative
 * CU-054 cell measure (DisplayCells), not the vendor Width.
 *
 * The vendor scores ⏸ (U+23F8) and ▶ (U+25B6) as ONE cell while an emoji-aware
 * terminal renders them TWO. Before the cure the box width, the cell cut and
 * the preserved left leg were all vendor-measured, so a reserved glyph in a
 * room name (server data) or in the underlying frame line pushed the spliced
 * physical line past $cols — the border shifted right by one cell per reserved
 * glyph, and on the last row a DECAWM wrap scrolls the screen. These golden
 * frames pin every box line at EXACTLY $cols conservative cells.
 */
final class SyncPlayOverlayWideGlyphTest extends TestCase
{
    private const COLS = 40;

    /** @return list<string> */
    private static function lines(string $rendered): array
    {
        return explode("\n", Ansi::strip($rendered));
    }

    private static function base(int $rows): string
    {
        return implode("\n", array_fill(0, $rows, str_repeat('.', self::COLS)));
    }

    public function testReservedGlyphsInARoomNameNeverSpillTheFrame(): void
    {
        // '⏸' scores 1 vendor cell and 2 conservative cells: the vendor
        // measure used to size the box 3 cells short of what the terminal
        // actually paints, shifting the right border 3 columns past the frame.
        $rendered = SyncPlayOverlay::render(
            self::base(5),
            "Movie \u{23F8}\u{23F8}\u{23F8} Night",
            3,
            'Synced',
            self::COLS,
            5,
        );

        $lines = self::lines($rendered);
        // Box rows (top border, room, status, bottom border) ride cols-exact;
        // the untouched base tail may be shorter only if it was never painted.
        foreach (array_slice($lines, 0, 4) as $i => $line) {
            self::assertSame(
                self::COLS,
                DisplayCells::string($line),
                "box row {$i} must end its border in the last column: [{$line}]",
            );
        }
        foreach ($lines as $i => $line) {
            self::assertLessThanOrEqual(
                self::COLS,
                DisplayCells::string($line),
                "frame row {$i} spills the terminal: [{$line}]",
            );
        }
    }

    public function testReservedGlyphsInAChatLegNeverSpillTheFrame(): void
    {
        // The context legs (info + chat) ride the same box: a reserved glyph
        // there must widen the box under the conservative bill, not overrun it.
        $rendered = SyncPlayOverlay::render(
            self::base(6),
            'Movie Night',
            3,
            'Synced',
            self::COLS,
            6,
            null,
            false,
            "Queue \u{25B6} 2",
            "Chat \u{23F8} hi",
        );

        foreach (self::lines($rendered) as $i => $line) {
            self::assertLessThanOrEqual(
                self::COLS,
                DisplayCells::string($line),
                "frame row {$i} spills the terminal: [{$line}]",
            );
        }
    }

    public function testWideGlyphsInTheUnderlyingFrameDoNotSpillTheSplice(): void
    {
        // The preserved left leg is cut at $cols - $boxWidth cells too: base
        // rows of ⏸ occupy 2 cells each, so the vendor take of boxStartX
        // "columns" painted 2×boxStartX of them and shoved the box off-screen.
        $base = implode("\n", array_fill(0, 5, str_repeat("\u{23F8}", intdiv(self::COLS, 2))));
        $rendered = SyncPlayOverlay::render($base, 'Night', 2, 'Synced', self::COLS, 5);

        foreach (self::lines($rendered) as $i => $line) {
            self::assertLessThanOrEqual(
                self::COLS,
                DisplayCells::string($line),
                "frame row {$i} spills the terminal: [{$line}]",
            );
        }
    }

    public function testACjkStraddleAtAnOddBoxStartDoesNotHangTheSplice(): void
    {
        // [r1 cure / critical] Width::takeAnsi INCLUDES a straddling wide
        // cluster whole, so a CJK leg re-taken at its own budget is a fixed
        // point: the reservation loop used to spin forever and freeze the
        // client. Room 'Room' (2) bills inner 11, so boxWidth 15 lands the
        // box at boxStartX 25 — odd — and the 花 cluster straddles.
        $base = implode("\n", array_fill(0, 3, str_repeat('花', 30)));
        $rendered = SyncPlayOverlay::render($base, 'Room', 2, 'Synced', self::COLS, 3);

        foreach (self::lines($rendered) as $i => $line) {
            // The break accepts the pre-existing one-cell straddle overhang:
            // the leg comes back at 26 cells, one past its share, and the
            // composed row is at most cols + 1 — never a hang.
            self::assertLessThanOrEqual(
                self::COLS + 1,
                DisplayCells::string($line),
                "frame row {$i} blows the straddle allowance: [{$line}]",
            );
        }
    }

    public function testAReservedGlyphAndACjkStraddleTogetherDoNotHangTheSplice(): void
    {
        // The mixed fixed point: ⏸ (extra > 0) plus a straddling CJK tail.
        // The budget moves (cells - extra) yet takeAnsi returns the identical
        // string, so a break keyed on extra alone would still hang — the
        // guard must key on no-progress.
        $base = implode("\n", array_fill(0, 3, "\u{23F8}" . str_repeat('花', 12)));
        $rendered = SyncPlayOverlay::render($base, 'Room', 2, 'Synced', self::COLS, 3);

        foreach (self::lines($rendered) as $i => $line) {
            self::assertLessThanOrEqual(
                self::COLS + 1,
                DisplayCells::string($line),
                "frame row {$i} blows the straddle allowance: [{$line}]",
            );
        }
    }

    public function testTheAsciiFrameIsByteIdenticalToTheVendorMeasure(): void
    {
        // No reserved glyph anywhere means the conservative bill equals the
        // vendor's, so the golden ASCII box must not move a single byte.
        $rendered = SyncPlayOverlay::render(self::base(5), 'Movie Night', 3, 'Synced', self::COLS, 5);
        $lines = self::lines($rendered);

        // inner = Width('◉ Movie Night  (3)') = 18, boxWidth = 22, boxStartX = 18.
        self::assertSame(str_repeat('.', 18) . '┌' . str_repeat('─', 20) . '┐', $lines[0]);
        self::assertSame(str_repeat('.', 18) . '│ ◉ Movie Night  (3) │', $lines[1]);
        self::assertSame(str_repeat('.', 18) . '│   Synced           │', $lines[2]);
        self::assertSame(str_repeat('.', 18) . '└' . str_repeat('─', 20) . '┘', $lines[3]);
    }
}
