<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ListWindow;

/**
 * Windowed, memoized row bodies for the hub-list screens
 * [S-screens-34/phlix-console-screens-029].
 *
 * Shared With Me, Federation Shares and Invite Links each rendered EVERY
 * item every frame with no window and no height budget: a long list overflowed
 * the content panel, stole the Chrome tail (the hint bar), and re-built every
 * row string on every tick — the exact class of jank the finding names. This
 * trait sizes the visible row window to {@see Chrome::bodyHeight()} minus the
 * lead lines the body itself spends, scrolls it around the cursor through the
 * app-wide {@see ListWindow::offset()} law, and feeds it rows cached by
 * {@see RowMemoized} so unchanged re-frames build nothing.
 *
 * A screen `use`s this trait when it holds private list $items, private int
 * $selectedIndex and private int $cols/$rows fields and declares a private
 * renderRow(array): string — the trio's verbatim shapes. The cursor prefix is
 * painted OUTSIDE the memo (selection is not row data); the memo key carries
 * the data version and the display width, which are renderRow()'s only inputs.
 */
trait HubListWindow
{
    use RowMemoized;

    /**
     * The visible window of ▶/space-prefixed row lines.
     *
     * @param int $leadLines non-row body lines already spent above the list —
     *                       the blank lead, plus the revoke-gate prompt rows
     *                       when the typed-confirm gate is armed — so the
     *                       windowed rows can never push the frame tail out
     */
    /** @return list<string> */
    private function windowedRowLines(int $leadLines): array
    {
        $count = count($this->items);
        $viewport = max(1, Chrome::bodyHeight($this->rows) - $leadLines);
        $offset = ListWindow::offset($count, $this->selectedIndex, $viewport);
        $end = min($count, $offset + $viewport);

        $lines = [];
        for ($i = $offset; $i < $end; $i++) {
            $lines[] = ($i === $this->selectedIndex ? '▶ ' : '  ') . $this->memoizedRowLine($i);
        }

        return $lines;
    }

    /**
     * The row's text, cached per data version and display width — the two
     * inputs {@see renderRow()} actually reads.
     */
    private function memoizedRowLine(int $index): string
    {
        return $this->memoRowLine(
            'r' . $index,
            $this->rowsVersion . ':' . $this->cols . ':' . $index,
            fn (): string => $this->renderRow($this->items[$index]),
        );
    }
}
