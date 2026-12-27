<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

/**
 * The cursor-list seam: a selection index in, painted window rows out
 * [review console-screens-034, phlix-console-client__screens::S-screens-032].
 *
 * Every ▶-cursor list answers the same three questions on every frame — how
 * wide may a row's label be, which slice of the list fits the panel, and what
 * prefix rides each row — and each list used to answer them for itself. Four
 * copies of the paint loop plus two width dialects (a floored cols-6 cut here,
 * an unfloored cols-30 cut there) is how the off-by-ones survived: a law
 * corrected in one screen stayed wrong in the others, and a fifth list would
 * have forked it again. Browse's rail stack carried the same family a third
 * way, with its own edge-slide window and its own poster keep-window.
 *
 * This class owns the contract. The centring clamp itself stays in
 * {@see ListWindow}, which every windowed family (plain lists, tables, chapter
 * lists, filter chips) already shares — this seam delegates to it rather than
 * re-deriving it, so the two window laws cannot drift.
 *
 * The screen-shaped half lives in {@see \Phlix\Console\Screen\WindowedList},
 * which reads a screen's $items/$selectedIndex/$rows and calls in here; the
 * rail half lives in {@see \Phlix\Console\Screen\RailStack}, which keeps its
 * cursor/scroll state and takes the slide and overscan laws from here.
 *
 * Pure integer and string math over data the caller already holds: no I/O, no
 * theme, no terminal.
 */
final class CursorList
{
    /** Cells the Chrome border spends: a content panel's interior is cols-4. */
    public const BORDER_CELLS = 4;

    /** Cells every cursor row spends in front of its label ('▶ ' or its blank twin). */
    public const CURSOR_CELLS = 2;

    /** The prefix painted on the selected row. */
    public const CURSOR = '▶ ';

    /** The prefix painted on every other row — same width, so columns cannot jog. */
    public const BLANK = '  ';

    /** Body rows the "\n\n" lead costs a list before its first row paints. */
    public const LEAD_ROWS = 2;

    /**
     * Body rows a gated branch spends above the list: the "\n\n" lead, the ⚠
     * prompt line and the cancel hint. The delete-prompt, create-overlay and
     * clear-all branches all bill this one number.
     */
    public const GATED_ROWS = 4;

    /**
     * Cells a cursor row's label may paint: the panel interior less the cursor
     * prefix, less whatever the same row composes AFTER the label (a meta
     * tail, a progress bar), floored at one so a degenerate layout still shows
     * the cursor's row instead of emptying every name in the list.
     *
     * The caller still cuts with the vendor scorer — {@see \SugarCraft\Core\Util\Width}
     * is the unit a bordered panel clips in [S-screens-058 r1 law]. This states
     * HOW MUCH, never HOW.
     *
     * @param int $cols          the terminal width Chrome frames
     * @param int $trailingCells cells the same row spends after the label
     */
    public static function labelBudget(int $cols, int $trailingCells = 0): int
    {
        return max(1, $cols - self::BORDER_CELLS - self::CURSOR_CELLS - $trailingCells);
    }

    /**
     * How many ITEMS the panel can show at once, given the terminal height the
     * {@see \Phlix\Console\Screen\ResizesTo} seam maintains.
     *
     * @param int $rows        the terminal's row count
     * @param int $hiddenRows  body rows spent outside the list (lead, prompt)
     * @param int $rowsPerItem screen lines one entry renders (poster cards = 2)
     */
    public static function rowsFor(int $rows, int $hiddenRows = self::LEAD_ROWS, int $rowsPerItem = 1): int
    {
        return self::viewport(Chrome::bodyHeight($rows), $hiddenRows, $rowsPerItem);
    }

    /**
     * The same viewport law over an already-measured body height — the form a
     * caller that owns its own budget (a rail set, a panel of its own) uses.
     *
     * @param int $bodyRows    rows the content panel exposes
     * @param int $hiddenRows  rows spent outside the list
     * @param int $rowsPerItem screen lines one entry renders
     */
    public static function viewport(int $bodyRows, int $hiddenRows = self::LEAD_ROWS, int $rowsPerItem = 1): int
    {
        return max(1, intdiv($bodyRows - $hiddenRows, max(1, $rowsPerItem)));
    }

    /**
     * Index of the first visible row for a selection — the app-wide window law,
     * single-sourced in {@see ListWindow} so a plain list, a table and this seam
     * can never drift apart.
     */
    public static function offset(int $count, int $selected, int $viewport): int
    {
        return ListWindow::offset($count, $selected, $viewport);
    }

    /**
     * The paint contract: window the full list around the selection and prefix
     * every visible row in one step, so no screen re-assembles the pair and no
     * screen can disagree about which row wears the ▶.
     *
     * @template T
     * @param list<T> $items    the FULL list, never a pre-sliced window
     * @param int $selected     index of the cursor row within $items
     * @param int $viewport     items the panel can show ({@see self::rowsFor()})
     * @param callable(T): string $render the screen's own row body, unprefixed
     * @return list<string>     painted lines of the visible window, in order
     */
    public static function paint(array $items, int $selected, int $viewport, callable $render): array
    {
        $offset = self::offset(count($items), $selected, $viewport);

        $lines = [];
        foreach (array_slice($items, $offset, $viewport) as $relative => $item) {
            $lines[] = ($offset + $relative === $selected ? self::CURSOR : self::BLANK) . $render($item);
        }

        return $lines;
    }

    /**
     * The slide law a paged (non-centring) window follows: the window moves only
     * once the cursor has walked off an edge, and then by the smallest step that
     * brings it back. Browse's rail stack runs this for both a key press and the
     * resize re-anchor [review console-screens-036], which is why it lives here
     * beside the centring law rather than inside one screen.
     *
     * @param int $cursor    the index to keep visible
     * @param int $scroll    current first-visible index
     * @param int $perScreen indices the panel shows at once
     * @return int           first-visible index after the slide
     */
    public static function slideTo(int $cursor, int $scroll, int $perScreen): int
    {
        if ($cursor < $scroll) {
            return $cursor;
        }

        if ($cursor >= $scroll + $perScreen) {
            return $cursor - $perScreen + 1;
        }

        return $scroll;
    }

    /**
     * The overscan law: the inclusive index range worth keeping alive around a
     * window — the window itself plus one screen of overscan above and below.
     * Null when the range is empty (nothing in the set, or the window fell past
     * it), so a caller releases nothing rather than holding a phantom edge.
     *
     * @param int $count        indices in the set
     * @param int $firstVisible window offset
     * @param int $visibleCount indices the panel shows at once
     * @return null|array{0:int, 1:int}
     */
    public static function overscanWindow(int $count, int $firstVisible, int $visibleCount): ?array
    {
        $start = max(0, $firstVisible - $visibleCount);
        $end = min($count - 1, $firstVisible + $visibleCount + ($visibleCount - 1));

        return $start > $end ? null : [$start, $end];
    }
}
