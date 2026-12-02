<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Core\Util\Width;
use SugarCraft\Table\Column;
use SugarCraft\Table\ColumnWidth;
use SugarCraft\Table\Row;
use SugarCraft\Table\RowData;
use SugarCraft\Table\Table as SugarTable;

/**
 * A thin adapter from the app's column spec to a borderless {@see SugarTable}.
 *
 * The hand-rolled plain-text TableView this replaces existed only because
 * sugar-table double-bordered inside the {@see Chrome} shell, had non-deterministic
 * width, and wasn't ANSI-safe for selection. Those are fixed upstream now
 * (borderless mode, width-exact Flex columns, reverse-video selection that
 * sugar-panels's ANSI-aware placement keeps from bleeding), so this just maps the
 * caller's spec onto the library and lets it do all the rendering — no padding
 * or truncation logic of our own.
 *
 * Borderless so it nests in Chrome's content box without a double border;
 * width-exact so the table is precisely the given content width; the selected row
 * renders real reverse-video spanning the full row.
 *
 * The row feed is windowed: {@see rows()} materializes only the visible
 * [$offset, $offset + $viewport) slice, so a 5k-row dataset no longer builds
 * thousands of discarded Row objects on every frame
 * [S-shell-17/phlix-console-shell-020]. The window law itself stays app-wide —
 * {@see ListWindow::offset()} through {@see scrollY()}; this class chooses WHICH
 * rows reach the library, the library still decides how they render. The slice
 * is fed with scroll pinned to 0 and the selection re-expressed slice-relative
 * ({@see windowedIndex()}); the case analysis in that helper shows both paths
 * land the highlight on the same physical row, frame for frame.
 *
 * When the caller's width cannot pay for the declared columns, the layout
 * degrades GRACEFULLY instead of silently deleting its primary column: named
 * (fixed-width) columns are dropped right-to-left until the `width: 0` primary
 * has room to show its own header — {@see reservePrimaryColumns()}.
 */
final class Table
{
    /**
     * Cells sugar-table reserves between adjacent columns. Measured from the
     * vendored width solver (it deducts `count - 1` gap cells before dividing
     * the remainder among flex columns), so the budget law below spends the
     * same currency the renderer will.
     */
    private const COLUMN_GAP = 1;

    /**
     * The floor the primary column gets even when its header is shorter (an
     * empty or tiny title must not re-open the zero-width vanishing act this
     * cures — four cells is the narrowest honest cell: a cluster plus the
     * truncation marker).
     */
    private const PRIMARY_MIN_WIDTH = 4;

    /**
     * Rows materialized by the most recent {@see render()} call. A counted seam
     * for the windowing pin in TableWindowMaterializationTest
     * [S-shell-17/phlix-console-shell-020], not a tuning knob; process-static
     * because Table is a static facade, and the single-threaded TUI makes the
     * last render the live measurement.
     */
    private static int $rowsMaterialized = 0;

    /**
     * Render the table to `\n`-joined lines: a header, a rule, then the data rows
     * windowed to $viewportRows around $selected (this adapter builds only the
     * visible window; the library paints the reverse-video highlight inside it).
     *
     * @param list<array{title: string, width: int, align?: string}> $columns each column's
     *        header title, fixed width (0 = the single flex column, filling the remainder), and
     *        optional 'right' alignment (default left). When the budget cannot fit the table,
     *        named columns drop right-to-left; the primary (width 0) never vanishes silently.
     * @param list<list<string>> $rows each row = one cell string per column, in column order
     * @param int $selected index into $rows of the selected (cursor) row
     * @param int $totalWidth the available content width (caller passes `cols - 4`)
     * @param int $viewportRows the number of DATA rows to show (header + rule are extra)
     * @param bool $selectable whether a row is highlighted (reverse-video); pass false for a
     *        read-only table (e.g. a stats panel) so no row is shown as a cursor. Default true.
     */
    public static function render(array $columns, array $rows, int $selected, int $totalWidth, int $viewportRows, bool $selectable = true): string
    {
        $count = count($rows);
        $viewport = max(1, $viewportRows);
        $kept = self::reservePrimaryColumns($columns, $totalWidth);
        $offset = self::scrollY($count, $selected, $viewport);
        self::$rowsMaterialized = 0;

        return SugarTable::fromColumns(self::columns($kept))
            ->withRows(self::rows($kept, $rows, $offset, $viewport))
            ->withBorderless()
            ->withWidth(max(1, $totalWidth))
            ->withCellPadding(0)
            ->withSelectable($selectable && $count > 0)
            ->withSelectedIndex(self::windowedIndex($count, $selected, $offset))
            ->withViewportHeight($viewport)
            ->withScrollY(0)
            ->View();
    }

    /**
     * Rows built by the most recent {@see render()} call — the window size, by
     * construction. Witness for the materialization pin; see the property doc.
     */
    public static function rowsMaterialized(): int
    {
        return self::$rowsMaterialized;
    }

    /**
     * The compact position tail a windowed list shows its reader [review
     * console__uxdesign, M-CONSOLE-75]: the poster grids already carry
     * `· {cursor+1}/{total}` (the LibraryScreen count-line idiom) while long
     * tables showed nothing, so a scrolled-off cursor looked like the whole
     * list. Callers append this to a line they already render (their header or
     * their status hint) — never as a new body line, which would cost the
     * table a viewport row it has not budgeted for.
     *
     * `''` for a list of 0 or 1 (nothing to position); the selection is
     * clamped into range so a mid-mutation index can never render `0/3` or
     * `9/3`. The digits are caller data — the tail can only shrink a hint
     * (Chrome::fitHint owns that budget), never a fixed-width header.
     */
    public static function positionIndicator(int $count, int $selected): string
    {
        if ($count <= 1) {
            return '';
        }

        $position = min(max(0, $selected), $count - 1) + 1;

        return ' · ' . $position . '/' . $count;
    }

    /**
     * Degrade a table whose declared columns do not fit (M-CONSOLE-46).
     *
     * The `width: 0` column is the table's primary — sugar-table solves it as
     * "whatever remains after every named column and its gap cell", so on a
     * narrow terminal the remainder went NEGATIVE and the primary silently
     * vanished: AdminUsersScreen's Username column rendered as a 4-cell stub
     * at 80 terminal cols (76 content) and as zero cells — deleted, header
     * included — at 76 terminal cols. Measured at HEAD before this cure.
     *
     * The law: declaration order IS priority. Every screen declares its
     * identifier first and its trailing metadata last, so when the budget
     * cannot fit the table the RIGHTMOST named column yields, one at a time,
     * until every kept column can show at least its own header (the primary
     * additionally floored at {@see PRIMARY_MIN_WIDTH}). The primary is never
     * dropped; at worst it keeps a sugar-table `…`-marked truncation, which
     * is honest, instead of silent deletion. A table that fits — every
     * wide-terminal render — passes through untouched, byte-identical, and so
     * does a table with no primary at all (nothing to protect).
     *
     * @param list<array{title: string, width: int, align?: string}> $columns
     * @return array<int, array{title: string, width: int, align?: string}> kept
     *         columns with their ORIGINAL keys, so {@see rows()} still reads
     *         cell `$i` of each row for the kept column `$i`
     */
    private static function reservePrimaryColumns(array $columns, int $totalWidth): array
    {
        $hasPrimary = false;
        foreach ($columns as $column) {
            if ($column['width'] === 0) {
                $hasPrimary = true;
                break;
            }
        }
        if (!$hasPrimary) {
            return $columns;
        }

        $kept = $columns;
        while (self::minimumWidth($kept) > $totalWidth) {
            $rightmostNamed = null;
            foreach ($kept as $index => $column) {
                if ($column['width'] !== 0) {
                    $rightmostNamed = $index;
                }
            }
            if ($rightmostNamed === null) {
                break;
            }
            unset($kept[$rightmostNamed]);
        }

        return $kept;
    }

    /**
     * The narrowest width at which every column can show its own header: each
     * named column's declared width, each primary's header width (floored),
     * plus sugar-table's gap cell between every adjacent pair.
     *
     * @param array<int, array{title: string, width: int, align?: string}> $columns
     */
    private static function minimumWidth(array $columns): int
    {
        $width = max(0, count($columns) - 1) * self::COLUMN_GAP;
        foreach ($columns as $column) {
            $width += $column['width'] === 0
                ? max(self::PRIMARY_MIN_WIDTH, Width::string($column['title']))
                : max(0, $column['width']);
        }

        return $width;
    }

    /**
     * @param array<int, array{title: string, width: int, align?: string}> $columns
     *        original keys allowed (the drop ladder leaves gaps); each entry
     *        appends to the true list sugar-table is handed
     * @return list<Column>
     */
    private static function columns(array $columns): array
    {
        $out = [];
        foreach ($columns as $i => $col) {
            $column = Column::new('c' . $i, $col['title'], max(0, $col['width']))
                // width 0 = the flex column that fills the remaining width exactly.
                ->withColumnWidth($col['width'] === 0 ? ColumnWidth::Flex : ColumnWidth::Fixed)
                // sugar-table left-aligns when alignLeft is true; our spec marks
                // right-aligned columns with align => 'right'.
                ->withAlignLeft(($col['align'] ?? 'left') !== 'right');
            $out[] = $column;
        }

        return $out;
    }

    /**
     * @param array<int, array{title: string, width: int, align?: string}> $columns
     *        original keys allowed; each row's cell at index `$i` feeds the
     *        kept column `$i`
     * @param list<list<string>> $rows the FULL dataset; only the
     *        [$offset, $offset + $viewport) window is turned into Row objects
     * @param int $offset first visible row (from {@see scrollY()})
     * @param int $viewport number of data rows the renderer will show
     * @return list<Row> the window only, in original order
     */
    private static function rows(array $columns, array $rows, int $offset, int $viewport): array
    {
        $out = [];
        foreach (array_slice($rows, $offset, $viewport) as $row) {
            $data = [];
            foreach ($columns as $i => $col) {
                $data['c' . $i] = $row[$i] ?? '';
            }
            $out[] = Row::new(RowData::from($data));
        }
        self::$rowsMaterialized = count($out);

        return $out;
    }

    /**
     * First visible row so the selected row stays on screen, centring it when the
     * data overflows the viewport (mirrors the prior windowing behaviour). The
     * math is the app-wide law — {@see ListWindow::offset()}, single-sourced when
     * the ▶-cursor lists joined it (CU-047).
     */
    private static function scrollY(int $count, int $selected, int $viewport): int
    {
        return ListWindow::offset($count, $selected, $viewport);
    }

    /**
     * Selection index in the SLICE domain the windowed {@see rows()} feed
     * occupies, replacing the absolute index the library used to clamp itself.
     *
     * The old chain handed the library the full list with `withScrollY(o)` and
     * `withSelectedIndex(clampA)` where clampA = max(0, min(selected, count-1));
     * the library sliced [o, o+v) internally and highlighted the slice position
     * `ri` where `ri + o === clampA`. Feeding only the slice with scroll 0 means
     * the same physical row is hit at `ri === clampA - o`, so that difference IS
     * the slice-domain index. Case check (v = viewport, c = intdiv(v-1,2)):
     * count <= v gives o = 0 and clampA < count, so clampA - o stays in range;
     * count > v gives o = min(selected - c, count - v) clamped at 0, both arms
     * of which sit <= clampA <= count - 1 and leave clampA - o below the slice
     * length min(v, count - o). Negative $selected degrades to 0/0 like before.
     * The goldens in TableTest pin the byte-identity this helper promises.
     */
    private static function windowedIndex(int $count, int $selected, int $offset): int
    {
        if ($count === 0) {
            return 0;
        }

        return max(0, min($selected, $count - 1) - $offset);
    }
}
