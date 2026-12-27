<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\I18n\Lang;
use SugarCraft\Panels\SugarPanels;
use SugarCraft\Style\Style;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;

/**
 * Interactive star rating picker overlay for the terminal.
 *
 * Opened via the 'r' key on the detail screen. Displays 5 stars representing
 * ratings 2-10 (2 points per star) plus a "clear" option at position 0.
 * The user navigates with ←/→ or 1-6 keys (1 = clear, 2-6 = stars),
 * confirms with Enter, and cancels with Escape.
 *
 * Immutable (clone-mutate). The cursor is in [0, 5] where 0 = clear and
 * 1-5 represent stars (rating = cursor * 2).
 */
final class UserRatingPicker
{
    private const MAX_WIDTH = 30;
    private const BACKDROP_DIM = 40;
    private const STAR_MULTIPLIER = 2;
    private const STAR_COUNT = 5;

    /**
     * @param int  $cursor           Index 0-5 (0 = clear, 1-5 = stars giving ratings 2,4,6,8,10)
     * @param ?int $currentUserRating The user's existing rating, or null
     */
    private function __construct(
        private int $cursor,
        private ?int $currentUserRating,
        private int $winWidth,
        private int $winHeight,
    ) {
    }

    /**
     * Open the rating picker, pre-selecting the current user rating if set.
     * Position 0 is "clear"; positions 1-5 are stars (ratings 2, 4, 6, 8, 10).
     */
    public static function open(?int $currentUserRating, int $cols, int $rows): self
    {
        // Cursor 0 = clear, cursor 1-5 = stars
        $cursor = 0;
        if ($currentUserRating !== null && $currentUserRating > 0) {
            // Rating maps to star index: cursor = rating / 2, clamped to [1, 5]
            $cursor = max(1, min(self::STAR_COUNT, (int) ($currentUserRating / self::STAR_MULTIPLIER)));
        }

        [$w, $h] = self::dims($cols, $rows);

        return new self($cursor, $currentUserRating, $w, $h);
    }

    public function left(): self
    {
        $next = clone $this;
        $next->cursor = max(0, $this->cursor - 1);

        return $next;
    }

    public function right(): self
    {
        $next = clone $this;
        $next->cursor = min(self::STAR_COUNT, $this->cursor + 1);

        return $next;
    }

    /**
     * Move the cursor to an ABSOLUTE position (0 = clear, 1-5 = stars),
     * clamped. The number keys are direct selectors — what `2` picks must
     * not depend on where `open()` pre-seeded or `left()`/`right()` moved
     * the cursor [review M14: the relative loop this replaces made the
     * documented keys lie].
     */
    public function toCursor(int $index): self
    {
        $next = clone $this;
        $next->cursor = max(0, min(self::STAR_COUNT, $index));

        return $next;
    }

    public function resizedTo(int $cols, int $rows): self
    {
        [$w, $h] = self::dims($cols, $rows);

        $next = clone $this;
        $next->winWidth = $w;
        $next->winHeight = $h;

        return $next;
    }

    /** The rating value for the current cursor position (2, 4, 6, 8, 10), or null if clear is selected. */
    public function selectedRating(): ?int
    {
        if ($this->cursor === 0) {
            return null; // clear
        }

        return $this->cursor * self::STAR_MULTIPLIER;
    }

    /** Whether the user has selected the "clear" option. */
    public function isClearing(): bool
    {
        return $this->cursor === 0;
    }

    /** Whether the current selection differs from the existing user rating. */
    public function hasChanges(): bool
    {
        if ($this->isClearing()) {
            return $this->currentUserRating !== null;
        }

        return $this->currentUserRating === null || $this->selectedRating() !== $this->currentUserRating;
    }

    /** Composite the picker box centred over a sugar-overlay dimmed background. */
    public function render(string $background, Theme $theme): string
    {
        // The box frame rides Theme::frameBorder() — '+---+' on a plain
        // LANG/C terminal, the app's rounded runes everywhere else, so this
        // modal never draws a border byte the terminal cannot print.
        // [console-once-017 r1]
        $box = PanelRender::render(
            SugarPanels::new()
                ->leaf($this->body($theme))
                ->withBorder(true)
                ->withBorderStyle(Theme::frameBorder())
                ->withPadding(0)
                ->withTitle(Lang::t('rating.header')),
            $this->winWidth,
            $this->winHeight,
        );

        return Veil::new()
            ->withBackdrop(self::BACKDROP_DIM)
            ->composite($box, $background, Position::CENTER, Position::CENTER);
    }

    // ---- rendering -----------------------------------------------------

    private function body(Theme $theme): string
    {
        $lines = [];
        $lines[] = $this->renderStars($theme);
        $lines[] = '';
        $lines[] = $this->renderHint();

        return implode("\n", $lines);
    }

    private function renderStars(Theme $theme): string
    {
        $accent = $theme->widgetStyle(Theme::ROLE_STAR);
        $dim = Style::new()->faint();
        $clearColor = $theme->widgetStyle(Theme::ROLE_DANGER);

        $result = '';
        // Position 0: "✕" (clear/rating removal)
        if ($this->cursor === 0) {
            $result .= $theme->widgetStyle(Theme::ROLE_DANGER, reversed: true)->render('✕');
        } else {
            $result .= $clearColor->render('✕');
        }
        $result .= ' ';

        // Positions 1-5: stars representing ratings 2, 4, 6, 8, 10
        for ($i = 1; $i <= self::STAR_COUNT; $i++) {
            if ($i === $this->cursor) {
                $result .= $theme->widgetStyle(Theme::ROLE_STAR, reversed: true)->render('★');
            } elseif ($i < $this->cursor) {
                $result .= $accent->render('★');
            } else {
                $result .= $dim->render('☆');
            }
        }

        $rating = $this->selectedRating();
        $ratingText = $rating !== null ? "{$rating}/10" : '—';
        $result .= '  ' . Style::new()->bold()->render($ratingText);

        return $result;
    }

    private function renderHint(): string
    {
        $dim = Style::new()->faint();

        // [S-shell-014] The whole key row rides the catalog: the glyphs and
        // the house six-space gaps stay with the key tokens, only the words
        // move. The row is 53 cells and MAX_WIDTH is 30, so the frame clips
        // it on every terminal — the overflow call-out the finding asked for
        // stays open work for the widget-width wave (console-shell-019 owns
        // the dims law; widening MAX_WIDTH here would move goldens).
        return $dim->render(Lang::t('rating.hint'));
    }

    /**
     * @return array{int, int} [winWidth, winHeight]
     */
    private static function dims(int $cols, int $rows): array
    {
        // [phlix-console-shell-019] Overlay-fit clamp: the 20-cell floor may
        // never push the box past the screen edge on narrow terminals.
        $w = min(max(20, min($cols - 8, self::MAX_WIDTH)), max(1, $cols - 2));
        $h = 6; // Stars + blank + hint + border top/bottom

        return [$w, $h];
    }

    // ---- accessors (for tests) ----------------------------------------

    public function cursor(): int
    {
        return $this->cursor;
    }

    public function currentUserRating(): ?int
    {
        return $this->currentUserRating;
    }
}
