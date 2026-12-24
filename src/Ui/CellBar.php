<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

/**
 * The client's single bracketed cell-bar renderer: `[████░░]`.
 *
 * The two watch-history surfaces each carried a private copy of this math
 * and they had already diverged: the admin row drew 6 cells over a raw wire
 * percent with no clamp — a `progress_percent` of 120 made `round()` fill
 * more cells than exist, the empty count went negative, and `str_repeat()`
 * threw a ValueError at draw time — while the playback row drew 10 cells
 * over a fraction with its own local clamp [S-screens-060]. This class owns
 * the glyphs, the rounding and the clamp once; the two screens pass their
 * own width and their own entry point, so what remains per-screen is a
 * layout parameter, not a forked algorithm.
 *
 * Contract: the value is pinned into range before rounding — fractions to
 * [0, 1], percents to [0, 100] — so the filled count always lands inside
 * [0, $cells] and a hostile or mis-scaled wire value degrades to a full or
 * empty bar instead of crashing the frame.
 */
final class CellBar
{
    /** The filled-cell glyph every bar shares. */
    private const FILLED = '█';

    /** The empty-cell glyph every bar shares. */
    private const EMPTY = '░';

    /**
     * Render a bar of $cells cells from a 0..1 fraction — the playback-side
     * shape, where the DTOs hand out position/duration ratios. Out-of-range
     * fractions clamp before rounding.
     */
    public static function fromFraction(float $fraction, int $cells): string
    {
        // min() first so a NAN saturates upward instead of poisoning the
        // round(): every comparison against NAN is false, so min(1.0, NAN)
        // keeps the 1.0 and the bar renders full rather than throwing.
        $fraction = max(0.0, min(1.0, $fraction));

        return self::render($fraction * $cells, $cells);
    }

    /**
     * Render a bar of $cells cells from a 0..100 percent — the admin wire
     * shape, where `progress_percent` arrives unscaled. Out-of-range
     * percents clamp before scaling.
     */
    public static function fromPercent(float $percent, int $cells): string
    {
        return self::fromFraction(max(0.0, min(100.0, $percent)) / 100.0, $cells);
    }

    private static function render(float $filledCells, int $cells): string
    {
        $cells = max(0, $cells);
        $filled = max(0, min($cells, (int) round($filledCells)));

        return '['
            . str_repeat(self::FILLED, $filled)
            . str_repeat(self::EMPTY, $cells - $filled)
            . ']';
    }
}
