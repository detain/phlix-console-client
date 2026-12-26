<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Style\Style;

/**
 * Renders a star-based rating badge for display in the terminal.
 *
 * Shows 5 stars with proportional fill based on a 0-10 score.
 * Full stars: every 2 points (0-2 → 1★, 2-4 → 2★, etc.)
 * Half star: when the fractional part >= 0.5
 *
 * Example outputs:
 *   score 7.5 → "★★★½☆  7.5/10"
 *   score 10  → "★★★★★  10/10"
 *   score null → ""
 */
final readonly class RatingBadge
{
    private const FULL_STAR = '★';
    private const EMPTY_STAR = '☆';
    private const HALF_STAR = '½';

    public function __construct(
        public ?float $score,
    ) {
    }

    public function render(Theme $theme): string
    {
        if ($this->score === null) {
            return '';
        }

        $score = max(0.0, min(10.0, $this->score));
        $stars = $this->buildStarString($score, $theme);
        $label = number_format($score, 1) . '/10';

        return $stars . '  ' . $label;
    }

    /**
     * Build the star string with proportional fill; the filled-star colour is
     * the theme's star token (M-CONSOLE-48), empties stay attribute-only dim.
     *
     * [phlix-console-once-017] the composed string falls back through
     * {@see Theme::glyphText()}: the ★/☆/½ trio is table vocabulary like the
     * hint glyphs, so a LANG/C terminal reads `*h---` where a Unicode one
     * reads `★½☆☆☆`. The substitution runs on the RENDERED string (after the
     * Style SGR wraps) — strtr touches only the mapped UTF-8 bytes and never
     * an escape sequence, and every star substitute is one cell wide, so the
     * badge keeps its shape on either arm.
     */
    private function buildStarString(float $score, Theme $theme): string
    {
        $normalizedScore = $score / 2; // Convert 0-10 to 0-5 scale
        $fullStars = (int) floor($normalizedScore);
        $hasHalfStar = ($normalizedScore - $fullStars) >= 0.5;
        $emptyStars = 5 - $fullStars - ($hasHalfStar ? 1 : 0);

        $accent = $theme->widgetStyle(Theme::ROLE_STAR);
        $dim = Style::new()->faint();

        $result = $accent->render(str_repeat(self::FULL_STAR, $fullStars));

        if ($hasHalfStar) {
            $result .= $accent->render(self::HALF_STAR);
        }

        $result .= $dim->render(str_repeat(self::EMPTY_STAR, $emptyStars));

        return Theme::glyphText($result);
    }
}
