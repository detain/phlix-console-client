<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Ui\CursorList;

/**
 * The screen-facing half of the cursor-list seam [review console-screens-034].
 *
 * A ▶-cursor list that renders ALL its rows lets the content leaf clip the
 * tail: past the viewport the cursor walks into invisible rows, pressing Down
 * does nothing visible, and the rest of the list is unreachable (CU-047). The
 * cure is to window the list around the selection and paint only that slice.
 *
 * That law is owned once by {@see CursorList} — the viewport sizing, the offset
 * clamp and the cursor-prefix paint contract. This trait is the thin screen
 * shape over it: it reads the terminal height the {@see ResizesTo} seam
 * maintains and hands the seam the selection index, so a screen never
 * re-assembles a window and a paint loop by hand. A screen `use`s this trait
 * when it keeps private int $selectedIndex, a private list $items and a
 * private int $rows; the body asks for PAINTED ROWS and joins them.
 *
 * The behavioral law is pinned by tests/Screen/ListCursorViewportTest.
 */
trait WindowedList
{
    /**
     * The visible window of list entries as painted lines, cursor prefix
     * included — the rows the body joins, and nothing else.
     *
     * @template T
     * @param list<T> $items       the FULL list (one entry per item)
     * @param callable(T): string $render the screen's unprefixed row body
     * @param int $hiddenRows body lines the layout spends outside the list:
     *                        the "\n\n" lead costs 2 ({@see CursorList::LEAD_ROWS});
     *                        a gated branch — delete prompt, create overlay,
     *                        clear-all — spends 4 ({@see CursorList::GATED_ROWS})
     * @param int $rowsPerItem    screen lines each entry renders (poster
     *                            cards print a title + meta line = 2)
     * @return list<string>
     */
    private function listWindow(
        array $items,
        callable $render,
        int $hiddenRows = CursorList::LEAD_ROWS,
        int $rowsPerItem = 1,
    ): array {
        return CursorList::paint(
            $items,
            $this->selectedIndex,
            CursorList::rowsFor($this->rows, $hiddenRows, $rowsPerItem),
            $render,
        );
    }
}
