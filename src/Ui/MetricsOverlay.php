<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Core\Util\Width;

/**
 * The toggleable diagnostic HUD: a small bordered box of `Label  value` lines
 * drawn in the TOP-LEFT corner, composited over whatever screen is showing
 * (like the toast / palette overlays). Purely a render — no mutable state; the
 * App owns the toggle flag and supplies the metric lines.
 *
 *   ┌────────────────────────┐
 *   │ Mem    3.2 / 4.1 MB     │
 *   │ Term   80×24           │
 *   │ Route  Browse          │
 *   └────────────────────────┘
 *
 * Compositing is a precise, non-corrupting line-replace: $base is split on
 * `\n`, and for each of the box's rows the leading $boxWidth cells of the
 * underlying line are replaced with the box content while the line's right-hand
 * TAIL is preserved via {@see Width::dropAnsi} (ANSI state carried through). The
 * box content is itself ANSI-safe — every row is {@see Width::truncateAnsi}-
 * truncated and {@see Width::padRight}-padded to exactly $boxWidth cells. Rows
 * below the box are left completely untouched, so $base's overall line count is
 * unchanged.
 *
 * On an opaque graphics frame ($opaqueFrame = true, see
 * {@see \Phlix\Console\Screen\LineAligned}) the line splice cannot run: the
 * frame's first line carries a pixel-graphics blob whose DCS/APC payload
 * dropAnsi would cut like plain text. The box is then GRAFTED instead — same
 * rows, same top-left anchor, written with absolute cursor moves
 * ({@see Graft::at}); no tail is preserved because the "tail" is image cells,
 * not re-emittable text.
 *
 * The border + the leading `│ ` of each content row may be tinted with the
 * theme's brand accent (Nocturne is plain — a no-op, asserted zero-SGR); the
 * `Label  value` text stays plain.
 */
final class MetricsOverlay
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
     * Composite a metrics box of $lines onto the top-left of $base.
     *
     * @param list<string> $lines each a `Label  value` string (ANSI-stripped for width)
     * @param bool $opaqueFrame true when $base's first line is an opaque pixel-graphics
     *                          blob (see {@see \Phlix\Console\Screen\LineAligned}) — the
     *                          box is grafted with absolute moves instead of line-spliced
     */
    public static function render(
        string $base,
        array $lines,
        int $cols,
        int $rows,
        ?Theme $theme = null,
        bool $opaqueFrame = false,
    ): string {
        $cols = max(1, $cols);
        $rows = max(1, $rows);

        // Widest content line bounds the inner width; the box never exceeds the
        // terminal (leaving 2 cells for the borders + the inner padding).
        $maxContent = $cols - 2 - (2 * self::INNER_PAD);
        if ($maxContent < 1) {
            // The terminal is too narrow for even a 1-cell box — render nothing.
            return $base;
        }

        $inner = 0;
        foreach ($lines as $line) {
            $inner = max($inner, Width::string($line));
        }
        $inner = max(1, min($inner, $maxContent));

        $accent = ($theme ?? Theme::nocturne())->brandStyle();

        // The box rows: top border, one row per metric line, bottom border.
        // [phlix-console-once-017] every border glyph — corners, rules, posts
        // — falls back through the table before the accent tint wraps it, so
        // an ASCII terminal draws the box in +,-,|. Each substitute is one
        // cell wide, so $inner/$boxWidth stay honest on both arms; the row
        // count and the splice geometry never shift.
        $box = [];
        $rule = str_repeat(self::HORIZONTAL, $inner + 2 * self::INNER_PAD);
        $box[] = $accent->render(Theme::glyphText(self::TOP_LEFT . $rule . self::TOP_RIGHT));
        foreach ($lines as $line) {
            $cell = Width::padRight(Width::truncateAnsi($line, $inner), $inner);
            $left = $accent->render(Theme::glyphText(self::VERTICAL)) . str_repeat(' ', self::INNER_PAD);
            $right = str_repeat(' ', self::INNER_PAD) . $accent->render(Theme::glyphText(self::VERTICAL));
            $box[] = $left . $cell . $right;
        }
        $box[] = $accent->render(Theme::glyphText(self::BOTTOM_LEFT . $rule . self::BOTTOM_RIGHT));

        // The exact display width every box row occupies (border + pad + inner).
        $boxWidth = $inner + 2 + 2 * self::INNER_PAD;

        if ($opaqueFrame) {
            // Never draw below the terminal's last row (mirrors overlay()'s cap).
            return Graft::at($base, array_slice($box, 0, $rows), 0, 0);
        }

        return self::overlay($base, $box, $boxWidth, $rows);
    }

    /**
     * Replace the leading $boxWidth cells of the first count($box) lines of
     * $base with the box rows, preserving each underlying line's tail (and
     * appending missing lines if $base is shorter than the box). Lines beyond
     * the box are untouched; the line count never shrinks.
     *
     * @param list<string> $box each row exactly $boxWidth display cells
     */
    private static function overlay(string $base, array $box, int $boxWidth, int $rows): string
    {
        $lines = explode("\n", $base);
        $count = count($box);

        for ($i = 0; $i < $count; $i++) {
            // Never draw below the terminal's last row.
            if ($i >= $rows) {
                break;
            }
            $under = $lines[$i] ?? '';
            // Keep the underlying line's tail (everything past the box) with its
            // ANSI state intact; dropAnsi on a too-short line yields '' (no pad,
            // which is fine — the chrome already fills the row).
            $lines[$i] = $box[$i] . Width::dropAnsi($under, $boxWidth);
        }

        return implode("\n", $lines);
    }
}
