<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\Api\Dto\Chapter;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * The player's progress bar: `m:ss [████████│░░░░░░░] h:mm:ss`.
 *
 * A hand-rolled immutable widget (matching {@see Sidebar}/{@see FilterBar}/
 * {@see LetterRail} rather than pulling a new dep): the filled portion shows
 * playback position, and chapter boundaries are overlaid as `│` ticks so they
 * read on any terminal (the glyphs carry the meaning, not colour). Progress is
 * glyph-based (`█` vs `░`) so it survives a monochrome / NO_COLOR terminal.
 *
 * NARROW-WIDTH DEGRADATION (console-shell-028): the full layout needs
 * `W(pos) + W(dur) + 5` cells — both clocks, the brackets, the spaces, and at
 * least one bar cell (21 cells once either clock crosses ten hours). Below
 * that the scrubber degrades explicitly to **bars-only mode**: the clocks are
 * dropped entirely and the bar fills every available cell, so the line never
 * exceeds the width. Bars-only was chosen over compacted MM:SS clocks because
 * a compacted clock would mis-report any time past an hour; the bar is the
 * one element whose meaning survives truncation of the decoration.
 */
final class Scrubber
{
    private const FILLED = '█';
    private const EMPTY = '░';
    private const TICK = '│';

    /**
     * @param list<Chapter> $chapters
     */
    private function __construct(
        private readonly float $position,
        private readonly float $duration,
        private readonly int $width,
        private readonly array $chapters,
    ) {
    }

    /**
     * @param list<Chapter> $chapters
     */
    public static function of(float $position, float $duration, int $width, array $chapters = []): self
    {
        return new self(max(0.0, $position), max(0.0, $duration), max(1, $width), $chapters);
    }

    public function render(): string
    {
        $pos = self::clock($this->position);
        $dur = $this->duration > 0.0 ? self::clock($this->duration) : '--:--';

        // Bar fills the width minus the two clocks, two surrounding spaces, and
        // the two brackets. The old max(1) floor papered over a fit failure:
        // when the clocks plus decoration already spend the box, forcing one
        // bar cell makes the line WIDER than the caller's width (console-shell-028).
        // Check the fit instead, and degrade explicitly to bars-only mode — the
        // clocks are dropped and the bar takes every cell (see the class note).
        $barWidth = $this->width - Width::of($pos) - Width::of($dur) - 4;
        if ($barWidth < 1) {
            return $this->renderBar($this->width);
        }

        return sprintf('%s [%s] %s', $pos, $this->renderBar($barWidth), $dur);
    }

    /**
     * The bar alone, filling exactly $cells (>= 1), with chapter ticks overlaid.
     *
     * [phlix-console-once-017] the bar's own fill glyphs (U+2588 block,
     * U+2591 shade) and the U+2502 chapter tick fall back through the table
     * before the bold wrap: an ASCII terminal reads `[########|--------]`.
     * Every substitute is one cell wide, so the console-shell-028 width law
     * (the line never exceeds the caller's width) holds on both arms.
     */
    private function renderBar(int $cells): string
    {
        $fraction = $this->duration > 0.0 ? max(0.0, min(1.0, $this->position / $this->duration)) : 0.0;
        $filled = (int) round($fraction * $cells);

        $bar = [];
        for ($i = 0; $i < $cells; $i++) {
            $bar[$i] = $i < $filled ? self::FILLED : self::EMPTY;
        }
        foreach ($this->chapters as $chapter) {
            $idx = $this->chapterCell($chapter, $cells);
            if ($idx !== null) {
                $bar[$idx] = self::TICK;
            }
        }

        return Style::new()->bold()->render(Theme::glyphText(implode('', $bar)));
    }

    /** The bar cell a chapter boundary maps to, or null if at/outside the ends. */
    private function chapterCell(Chapter $chapter, int $barWidth): ?int
    {
        if ($this->duration <= 0.0 || $chapter->start <= 0.0 || $chapter->start >= $this->duration) {
            return null;
        }
        $idx = (int) round(($chapter->start / $this->duration) * $barWidth);

        return ($idx >= 0 && $idx < $barWidth) ? $idx : null;
    }

    /** Seconds → "m:ss" (or "h:mm:ss" past an hour). */
    private static function clock(float $seconds): string
    {
        return Clock::format((int) round($seconds));
    }
}
