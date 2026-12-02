<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Api\Dto\Chapter;
use Phlix\Console\Ui\ChapterList;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * [phlix-console-shell-012, 034] dims() caps the box at rows-4, but body()
 * laid out EVERY chapter row unbounded: past the cap the rows — including the
 * cursor's own row — were clipped off the canvas, so Down made "nothing"
 * happen and the selection vanished on long chapter lists. body() now windows
 * the visible slice around the cursor through the app-wide ListWindow offset
 * law (the same formula Table::scrollY uses).
 *
 * 034 half: max(MIN_WIDTH, min(cols-8, MAX_WIDTH)) let the 28-cell floor win
 * on terminals narrower than MIN_WIDTH+8, painting the box past the screen
 * edge; the overlay-fit clamp caps it at cols-2.
 */
final class ChapterListWindowingTest extends TestCase
{
    /**
     * @return list<Chapter>
     */
    private static function chapters(int $count): array
    {
        return array_map(
            static fn (int $i): Chapter => new Chapter(start: $i * 100.0, end: $i * 100.0 + 100.0, title: "Cap $i"),
            range(0, $count - 1),
        );
    }

    private static function background(int $cols, int $rows): string
    {
        return str_repeat(str_repeat(' ', $cols) . "\n", $rows);
    }

    public function testSelectedRowStaysInsideTheDrawnSliceOnALongList(): void
    {
        // Chapter 25 spans 2500..2600 — opening "inside" it pre-highlights row 25.
        $menu = ChapterList::open(self::chapters(30), 2550.0, 80, 12);

        self::assertSame(25, $menu->cursor());

        $plain = Ansi::strip($menu->render(self::background(80, 12)));

        self::assertStringContainsString(
            'Cap 25',
            $plain,
            'the cursor row must be inside the window, not clipped off-canvas',
        );
        self::assertStringNotContainsString('Cap 0', $plain, 'rows above the window stay scrolled out');
        self::assertStringNotContainsString('Cap 29', $plain, 'rows below the window stay scrolled out');
    }

    public function testCursorMovementRevealsRowsThatWereClipped(): void
    {
        $menu = ChapterList::open(self::chapters(30), 0.0, 80, 12);

        for ($press = 0; $press < 29; $press++) {
            $menu = $menu->down();
        }

        self::assertSame(29, $menu->cursor(), 'the cursor still stops on the last chapter');

        $plain = Ansi::strip($menu->render(self::background(80, 12)));

        self::assertStringContainsString('Cap 29', $plain, 'walking Down must never dead-stop outside the drawn slice');
        self::assertStringNotContainsString('Cap 0', $plain);
    }

    public function testAListThatFitsDrawsEveryRow(): void
    {
        $menu = ChapterList::open(self::chapters(4), 0.0, 80, 24);

        $plain = Ansi::strip($menu->render(self::background(80, 24)));

        foreach (['Cap 0', 'Cap 1', 'Cap 2', 'Cap 3'] as $label) {
            self::assertStringContainsString($label, $plain, 'no scrolling is invented when everything fits');
        }
        self::assertStringContainsString('▶', $plain, 'the selected row carries the marker');
    }

    public function testAnEmptyChapterListStillRendersTheFrame(): void
    {
        $menu = ChapterList::open([], 0.0, 80, 24);

        $plain = Ansi::strip($menu->render(self::background(80, 24)));

        self::assertStringContainsString('Chapters', $plain);
    }

    public function testBoxNeverPaintsPastANarrowTerminal(): void
    {
        $menu = ChapterList::open(self::chapters(5), 0.0, 10, 20);

        $widest = 0;
        foreach (explode("\n", Ansi::strip($menu->render(self::background(10, 20)))) as $line) {
            $widest = max($widest, Width::string($line));
        }

        self::assertLessThanOrEqual(10, $widest, 'the 28-cell floor used to exceed a 10-col screen entirely');
    }
}
