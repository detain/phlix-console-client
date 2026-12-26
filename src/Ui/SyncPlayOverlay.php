<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Core\Util\Width;

/**
 * The SyncPlay status overlay — a small bordered box showing the current
 * SyncPlay room state when the player is part of a group.
 *
 *   ┌─────────────────────────────┐
 *   │ ◉ Room: Movie Night  (3)  │ │
 *   │   Synced                   │ │
 *   └─────────────────────────────┘
 *
 * Composited in the TOP-RIGHT corner over the player frame, preserving the
 * underlying content's right-hand tail via Width::dropAnsi.
 */
final class SyncPlayOverlay
{
    /** Box-drawing corners / edges for the frame. */
    private const TOP_LEFT = '┌';
    private const TOP_RIGHT = '┐';
    private const BOTTOM_LEFT = '└';
    private const BOTTOM_RIGHT = '┘';
    private const HORIZONTAL = '─';
    private const VERTICAL = '│';

    /** Cells of padding inside the vertical borders (one space each side). */
    private const INNER_PAD = 1;

    /**
     * Composite a SyncPlay status box onto the top-right of $base.
     *
     * @param string      $base    The terminal screen to overlay onto
     * @param string|null $roomName Name of the SyncPlay room (null if not in a room)
     * @param int         $memberCount Number of members in the room
     * @param string      $syncStatus Status text: "Synced", "Syncing...", "Connecting..."
     * @param int         $cols    Terminal column count
     * @param int         $rows    Terminal row count
     * @param bool        $opaqueFrame true when $base's first line is an opaque pixel-graphics
     *                                 blob (see {@see \Phlix\Console\Screen\LineAligned}) — the box is
     *                                 grafted at the same top-right anchor with absolute cursor
     *                                 moves instead of line-spliced
     * @param string|null $infoLine    Optional room-context line (queue depth,
     *                                 typing peers) shown under the status [finding phlix-console-once-034]
     * @param string|null $chatLine    Optional latest-chat line shown under the context
     */
    public static function render(
        string $base,
        ?string $roomName,
        int $memberCount,
        string $syncStatus,
        int $cols,
        int $rows,
        ?Theme $theme = null,
        bool $opaqueFrame = false,
        ?string $infoLine = null,
        ?string $chatLine = null,
    ): string {
        // If not in a room, render nothing.
        if ($roomName === null) {
            return $base;
        }

        $cols = max(1, $cols);
        $rows = max(1, $rows);

        $accent = ($theme ?? Theme::nocturne())->brandStyle();

        // Build the content lines.
        $roomLine = "◉ {$roomName}  ({$memberCount})";
        $statusLine = "  {$syncStatus}";

        $lines = [$roomLine, $statusLine];
        // Room-context legs (queue/typing + latest chat) ride under the
        // status line when present [finding phlix-console-once-034].
        if ($infoLine !== null && $infoLine !== '') {
            $lines[] = "  {$infoLine}";
        }
        if ($chatLine !== null && $chatLine !== '') {
            $lines[] = "  {$chatLine}";
        }

        // Widest content line bounds the inner width.
        $maxContent = $cols - 2 - (2 * self::INNER_PAD);
        if ($maxContent < 1) {
            return $base;
        }

        $inner = 0;
        foreach ($lines as $line) {
            // CU-054 [finding console-playback-033]: this box is SPLICED into
            // cols-exact frame rows (see {@see self::overlayTopRight()}), so the
            // row is billed with the conservative cell scorer, not the vendor
            // one — a ⏸/▶ the vendor scores 1 occupies 2 on an emoji-aware
            // terminal, and the under-count pushed the spliced physical line a
            // cell past $cols (a DECAWM wrap on the last row scrolls the screen).
            $inner = max($inner, DisplayCells::string($line));
        }
        $inner = max(1, min($inner, $maxContent));

        // The box rows: top border, one row per content line, bottom border.
        // [phlix-console-once-017] the border glyphs route through the
        // fallback table (see MetricsOverlay for the law): '+','-','|' on an
        // ASCII terminal, byte-identical Unicode box on a UTF-8 one, and
        // every substitute is one cell wide so the splice geometry holds.
        $box = [];
        $rule = str_repeat(self::HORIZONTAL, $inner + 2 * self::INNER_PAD);
        $box[] = $accent->render(Theme::glyphText(self::TOP_LEFT . $rule . self::TOP_RIGHT));
        foreach ($lines as $line) {
            $cell = self::fitCells($line, $inner);
            $left = $accent->render(Theme::glyphText(self::VERTICAL)) . str_repeat(' ', self::INNER_PAD);
            $right = str_repeat(' ', self::INNER_PAD) . $accent->render(Theme::glyphText(self::VERTICAL));
            $box[] = $left . $cell . $right;
        }
        $box[] = $accent->render(Theme::glyphText(self::BOTTOM_LEFT . $rule . self::BOTTOM_RIGHT));

        // Box width including borders and padding.
        $boxWidth = $inner + 2 + 2 * self::INNER_PAD;

        if ($opaqueFrame) {
            // Same top-right anchor, absolute cursor moves — the blob line
            // must not be line-spliced (see \Phlix\Console\Screen\LineAligned).
            return Graft::topRight($base, array_slice($box, 0, $rows), $boxWidth, $cols);
        }

        return self::overlayTopRight($base, $box, $boxWidth, $cols, $rows);
    }

    /**
     * Replace the trailing $boxWidth cells of the first count($box) lines of
     * $base with the box rows, preserving each underlying line's left-hand content
     * and appending missing lines if $base is shorter than the box.
     *
     * @param list<string> $box     Each row exactly $boxWidth display cells
     * @param int          $boxWidth Total width of the box in cells
     * @param int          $cols     Terminal columns
     * @param int          $rows     Terminal rows
     */
    private static function overlayTopRight(string $base, array $box, int $boxWidth, int $cols, int $rows): string
    {
        $lines = explode("\n", $base);
        $count = count($box);

        for ($i = 0; $i < $count; $i++) {
            if ($i >= $rows) {
                break;
            }
            $under = $lines[$i] ?? '';
            // Keep the underlying line's left content (everything before where the box starts),
            // using dropAnsi from the right to preserve ANSI state.
            $boxStartX = max(0, $cols - $boxWidth);
            $leftContent = self::takeCells($under, $boxStartX);
            $lines[$i] = $leftContent . $box[$i];
        }

        return implode("\n", $lines);
    }

    /**
     * $line cut to at most $cells conservative display cells and padded to
     * exactly $cells [CU-054 / finding console-playback-033].
     *
     * {@see DisplayCells::truncate()} is the same law without ANSI
     * pass-through; the room name and chat legs are server text, so the
     * vendor ANSI-aware cut runs first and the emoji reservation is billed
     * against what survived — each iteration strictly shortens the vendor
     * width, so the loop terminates. Padding bills the CONSERVATIVE width:
     * {@see Width::padRight()} would top a reserved-glyph cell up to
     * $vendor + extra cells past the column.
     */
    private static function fitCells(string $line, int $cells): string
    {
        $cut = Width::truncateAnsi($line, $cells);
        while (DisplayCells::string($cut) > $cells) {
            $cut = Width::truncateAnsi($cut, $cells - DisplayCells::extra($cut));
        }

        return $cut . str_repeat(' ', max(0, $cells - DisplayCells::string($cut)));
    }

    /**
     * The leading $cells conservative display cells of the underlying frame
     * line, ANSI state preserved [CU-054 / finding console-playback-033].
     *
     * The box splices at $cols - $boxWidth, so the left leg must not occupy
     * more than its share of cells on an emoji-aware terminal: the vendor
     * take runs first and the budget shrinks by the surviving reserved-glyph
     * count until the reservation is paid.
     *
     * Unlike {@see self::fitCells()}, the vendor take here INCLUDES a wide
     * cluster straddling the boundary whole (Width::takeAnsi, unlike
     * truncateAnsi), so a re-take can return the identical string: a CJK leg
     * re-taken at its own budget is a fixed point, and with a reserved glyph
     * also present (extra > 0) the budget never moves either. The loop
     * therefore breaks on no-progress — the unpaid remainder is the
     * pre-existing one-cell straddle overhang, never a hang [r1 cure].
     */
    private static function takeCells(string $under, int $cells): string
    {
        $taken = Width::takeAnsi($under, $cells);
        while (DisplayCells::string($taken) > $cells) {
            $shorter = Width::takeAnsi($taken, $cells - DisplayCells::extra($taken));
            if ($shorter === $taken) {
                break;
            }
            $taken = $shorter;
        }

        return $taken;
    }
}
