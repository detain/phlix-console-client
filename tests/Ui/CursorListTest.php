<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Screen\RailStack;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\CursorList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * [review console-screens-034 / phlix-console-client__screens::S-screens-032]
 * the cursor-list seam, tested directly — the behavioral conviction for the
 * lists themselves lives in tests/Screen/ListCursorViewportTest.
 *
 * The finding was that "keep the selected row visible" was answered per screen,
 * in four copies of one paint loop plus two width dialects, so an edge case
 * fixed on one list stayed broken on the others. These pins hold the seam's
 * three laws (label budget, viewport, paint) and the two laws Browse's rail
 * stack now borrows (edge slide, overscan), which is the whole point: the
 * screen-side numbers below are the ones the migrated lists compose with, and
 * the RailStack assertions prove the rail family reaches the SAME law rather
 * than a re-forked one.
 */
final class CursorListTest extends TestCase
{
    /** @return array<string, array{0: int, 1: int, 2: int}> */
    public static function provideLabelBudgets(): array
    {
        return [
            // interior cols-4, cursor 2: the bare list row.
            'a bare cursor row pays cols-6' => [60, 0, 54],
            'the same law at the Collections width' => [14, 0, 8],
            // The recommendation card leads its own '★ ' beside the cursor.
            'a second prefix pays cols-8' => [40, 2, 32],
            // Favorites/WatchHistory bill their meta tail through this seam too.
            'a 24-cell meta tail pays cols-30' => [40, 24, 10],
            'the same tail at the wide end' => [80, 24, 50],
        ];
    }

    #[DataProvider('provideLabelBudgets')]
    public function testTheLabelBudgetBillsTheInteriorTheCursorAndTheTail(int $cols, int $trailingCells, int $expected): void
    {
        self::assertSame($expected, CursorList::labelBudget($cols, $trailingCells));
    }

    /**
     * The floor is the divergence this seam deletes: two of the four lists cut
     * `cols-6` floored, the other two subtracted bare, so a narrow terminal
     * handed Width a negative budget and every name came back empty. One law,
     * always floored.
     */
    public function testTheLabelBudgetNeverGoesNegative(): void
    {
        self::assertSame(1, CursorList::labelBudget(6));
        self::assertSame(1, CursorList::labelBudget(4, 24));
        self::assertSame(1, CursorList::labelBudget(0, 0));
    }

    /** @return array<string, array{0: int, 1: int, 2: int, 3: int}> */
    public static function provideViewports(): array
    {
        return [
            // Chrome::bodyHeight(24) is 16; the "\n\n" lead costs 2.
            'the plain list window' => [24, CursorList::LEAD_ROWS, 1, 14],
            'a gated branch shrinks it' => [24, CursorList::GATED_ROWS, 1, 12],
            // Poster cards print a title + meta line.
            'two lines per entry halves it' => [24, CursorList::LEAD_ROWS, 2, 7],
            'a degenerate budget floors at one' => [8, CursorList::GATED_ROWS, 1, 1],
        ];
    }

    #[DataProvider('provideViewports')]
    public function testTheViewportSizesThePanelMinusTheLead(int $rows, int $hiddenRows, int $rowsPerItem, int $expected): void
    {
        self::assertSame($expected, CursorList::rowsFor($rows, $hiddenRows, $rowsPerItem));
    }

    public function testRowsForIsTheViewportLawOverChromeBodyHeight(): void
    {
        // The trait hands the seam a terminal height; the seam must not invent a
        // second chrome budget behind Chrome's back.
        foreach ([8, 24, 40] as $rows) {
            self::assertSame(
                CursorList::viewport(Chrome::bodyHeight($rows), CursorList::GATED_ROWS, 1),
                CursorList::rowsFor($rows, CursorList::GATED_ROWS),
            );
        }
    }

    /**
     * The paint contract in one sentence: the returned lines are exactly the
     * window ListWindow prescribes, and exactly one of them wears the ▶.
     */
    public function testPaintWindowsTheFullListAndPrefixesTheCursorRow(): void
    {
        $items = range(0, 39);
        $viewport = 14;

        foreach ([0, 3, 20, 39] as $selected) {
            $lines = CursorList::paint($items, $selected, $viewport, static fn (int $n): string => 'row-' . $n);
            $offset = CursorList::offset(count($items), $selected, $viewport);

            self::assertCount($viewport, $lines, 'the window is exactly the viewport deep');
            self::assertSame(
                array_map(static fn (int $n): string => '  row-' . $n, range($offset, $offset + $viewport - 1)),
                array_map(
                    static fn (string $line): string => str_replace(CursorList::CURSOR, CursorList::BLANK, $line),
                    $lines,
                ),
                'the painted rows are the windowed items, in order',
            );

            $cursorLines = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, CursorList::CURSOR)));
            self::assertCount(1, $cursorLines, "selection {$selected} painted a window with " . count($cursorLines) . ' cursors');
            self::assertSame(CursorList::CURSOR . 'row-' . $selected, $cursorLines[0], 'the cursor rides the selected row');
        }
    }

    /**
     * The paint loop used to be re-typed per branch (plain, delete prompt,
     * create overlay, clear-all) — four copies on two of these screens. The
     * seam is the only place that law may exist: no list screen may compose a
     * '▶ ' prefix by hand any more.
     */
    public function testNoMigratedScreenReForksThePaintLoop(): void
    {
        $root = dirname(__DIR__, 2) . '/src/Screen/';

        foreach (
            [
                'FavoritesScreen.php',
                'CollectionsScreen.php',
                'PlaylistsScreen.php',
                'WatchHistoryScreen.php',
                'PlaylistDetailScreen.php',
                'RecommendationsScreen.php',
            ] as $name
        ) {
            $source = (string) file_get_contents($root . $name);
            self::assertStringNotContainsString(
                "=== \$this->selectedIndex ? '▶ ' : '  '",
                $source,
                "{$name} re-forks the cursor-prefix paint loop the seam owns [console-screens-034]",
            );
            self::assertStringNotContainsString(
                '[$visible, $offset] = $this->listWindow(',
                $source,
                "{$name} still unpacks a window tuple and paints it by hand",
            );
        }
    }

    /**
     * The rail stack and the lists now share one slide law. Browse's window is
     * paged (it slides on an edge) where a list centres, so the pin is on the
     * numbers, not on the call: the seam's slide must reproduce exactly the
     * scroll RailStack produces.
     */
    public function testTheRailWindowSlidesOnTheSeamLawNotAReFork(): void
    {
        // Window [4,5] of six at two rails per screen: the cursor walked off
        // the bottom edge, so the window stepped to it.
        $stack = RailStack::start()->move(5, 6, 2);
        self::assertSame([5, 4], [$stack->cursor(), $stack->scroll()]);
        self::assertSame(4, CursorList::slideTo(5, 0, 2), 'the seam slides the same distance');

        // An upward walk off the top edge pulls the window back to the cursor.
        self::assertSame(0, CursorList::slideTo(0, 4, 2));

        // A cursor already inside the window never moves it — that is what keeps
        // a resize that still fits from re-painting the page.
        self::assertSame(4, CursorList::slideTo(5, 4, 2));
        self::assertSame(4, CursorList::slideTo(4, 4, 2));

        $shrunk = $stack->reanchorTo(6, 1);
        self::assertSame([5, 5], [$shrunk->cursor(), $shrunk->scroll()], 'the re-anchor runs the same slide law');
    }

    public function testTheRailKeepWindowIsTheSeamOverscanWindow(): void
    {
        // One screen of overscan above and below, clamped to the set: the rail
        // keep-set and a list keep-set must answer identically.
        self::assertSame(CursorList::overscanWindow(6, 2, 2), RailStack::keepWindow(6, 2, 2));
        self::assertSame(CursorList::overscanWindow(6, 4, 2), RailStack::keepWindow(6, 4, 2));
        self::assertNull(RailStack::keepWindow(0, 0, 2), 'an empty set holds nothing');
        self::assertNull(RailStack::keepWindow(3, 5, 2), 'a window past the set holds nothing');
    }

    /**
     * The offset clamp is still ListWindow's, not a copy: the seam delegates, so
     * the table family and the list family cannot drift apart.
     */
    public function testTheOffsetDelegatesToTheSharedListWindowLaw(): void
    {
        foreach ([[40, 20, 14], [40, 39, 14], [5, 2, 14], [40, 99, 14], [40, 7, -5]] as [$count, $selected, $viewport]) {
            self::assertSame(
                \Phlix\Console\Ui\ListWindow::offset($count, $selected, $viewport),
                CursorList::offset($count, $selected, $viewport),
            );
        }
    }
}
