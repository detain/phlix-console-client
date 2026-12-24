<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Screen\RowMemoized;
use PHPUnit\Framework\TestCase;

/**
 * [S-screens-053/phlix-console-screens-055] the RowMemoized memo must stay
 * bounded: a table body rebuilds its whole visible window every frame, so the
 * trait counts frame passes, evicts entries untouched outside the window plus
 * a small overscan grace, and drops every superseded entry when rowsVersion
 * bumps. Eviction must never change a rendered row — an evicted row is an
 * ordinary memo miss that rebuilds byte-identical output, which is exactly
 * what the five consumer tables (watch/hosts/peers and the album/chapter
 * cell tables) keep rendering.
 */
final class RowMemoizedTest extends TestCase
{
    private const VIEWPORT = 14;

    /** The steady-state bound: the window plus the two-pass eviction grace. */
    private const BOUND = self::VIEWPORT + 2;

    public function testALongScrollNeverGrowsTheMemoPastWindowPlusGrace(): void
    {
        $host = new RowMemoizedPaintHost();

        for ($start = 0; $start + self::VIEWPORT <= 1000; $start++) {
            $host->paintLines(RowMemoizedPaintHost::window($start, self::VIEWPORT));
        }

        self::assertSame(1000, $host->rowBuildCount(), 'a monotonic scroll builds each of the 1000 rows exactly once');
        self::assertSame(self::BOUND, $host->rowMemoCount(), 'the memo holds the visible window plus the eviction grace — not 1000 dead rows');
    }

    public function testScrollingBackOneRowStaysMemoServed(): void
    {
        $host = new RowMemoizedPaintHost();
        $host->paintLines(RowMemoizedPaintHost::window(0, self::VIEWPORT));
        $host->paintLines(RowMemoizedPaintHost::window(1, self::VIEWPORT));
        $host->paintLines(RowMemoizedPaintHost::window(2, self::VIEWPORT));
        $built = $host->rowBuildCount();

        $host->paintLines(RowMemoizedPaintHost::window(1, self::VIEWPORT));

        self::assertSame($built, $host->rowBuildCount(), 'a step back lands inside the overscan grace — nothing rebuilt');
    }

    public function testEvictionNeverChangesRenderedRows(): void
    {
        $host = new RowMemoizedPaintHost();
        $first = $host->paintLines(RowMemoizedPaintHost::window(0, self::VIEWPORT));

        for ($start = 200; $start <= 210; $start++) {
            $host->paintLines(RowMemoizedPaintHost::window($start, self::VIEWPORT));
        }

        self::assertLessThanOrEqual(self::BOUND, $host->rowMemoCount(), 'the jump evicted the scrolled-away head');

        $after = $host->paintLines(RowMemoizedPaintHost::window(0, self::VIEWPORT));

        self::assertSame($first, $after, 'an evicted row rebuilds byte-identical: eviction is invisible to the frame');
    }

    public function testAVersionBumpDropsEverySupersededEntry(): void
    {
        $host = new RowMemoizedPaintHost();
        $host->paintLines(RowMemoizedPaintHost::window(0, self::VIEWPORT));

        $host->bumpDataVersion();
        $second = $host->paintLines(RowMemoizedPaintHost::window(0, self::VIEWPORT));

        self::assertSame(2 * self::VIEWPORT, $host->rowBuildCount(), 'the bump invalidates the window: exactly one rebuild pass');
        self::assertSame(self::VIEWPORT, $host->rowMemoCount(), 'no superseded-version entry survives the bump — the memo is the new window alone');
        self::assertSame('line r0 v1', $second[0], 'the rebuilt row carries the new version');
    }

    public function testTheCellsPathSharesTheBoundedMemo(): void
    {
        $host = new RowMemoizedPaintHost();

        for ($start = 0; $start <= 100; $start++) {
            $host->paintCells(RowMemoizedPaintHost::window($start, self::VIEWPORT));
        }

        self::assertSame(100 + self::VIEWPORT, $host->rowBuildCount(), 'each of the 114 scrolled-over rows is built exactly once');
        self::assertSame(self::BOUND, $host->rowMemoCount(), 'cell views are evicted by the same window+grace law');
    }
}

/**
 * Minimal table-screen host for the trait's unit pins: it paints a window of
 * row lines and a window of cell lists exactly the way the five consumer
 * screens do — the whole visible window, in order, every frame, keyed by the
 * data version. Lives beside its only consumer, out of any autoloadable
 * namespace, the pattern the tests/ phpcs ruleset carves out for doubles.
 */
final class RowMemoizedPaintHost
{
    use RowMemoized;

    /**
     * Paint one frame's window of row LINES (the HubListWindow idiom).
     *
     * @param list<int> $window visible row indexes, in paint order
     *
     * @return list<string>
     */
    public function paintLines(array $window): array
    {
        $lines = [];
        foreach ($window as $index) {
            $lines[] = $this->memoRowLine(
                'r' . $index,
                $this->rowsVersion . ':' . $index,
                fn (): string => sprintf('line r%d v%d', $index, $this->rowsVersion),
            );
        }

        return $lines;
    }

    /**
     * Paint one frame's window of CELL lists (the album/chapter table idiom).
     *
     * @param list<int> $window visible row indexes, in paint order
     *
     * @return list<list<string>>
     */
    public function paintCells(array $window): array
    {
        $rows = [];
        foreach ($window as $index) {
            $rows[] = $this->memoRowCells(
                'c' . $index,
                $this->rowsVersion . ':' . $index,
                fn (): array => ['c' . (string) $index, 'v' . (string) $this->rowsVersion],
            );
        }

        return $rows;
    }

    /** Stand-in for the consumers' clone-mutate on a fresh payload. */
    public function bumpDataVersion(): void
    {
        $this->rowsVersion++;
    }

    /** @return list<int> */
    public static function window(int $start, int $count): array
    {
        $window = [];
        for ($i = 0; $i < $count; $i++) {
            $window[] = $start + $i;
        }

        return $window;
    }
}
