<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\Api\Dto\Chapter;
use Phlix\Console\I18n\Lang;
use SugarCraft\Panels\SugarPanels;
use SugarCraft\Style\Style;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;

/**
 * The in-player chapter picker overlay. A small single-column menu listing
 * all available chapters — composited as a bordered box centred over a
 * sugar-overlay dimmed backdrop, mirroring the {@see AudioTrackList} overlay pattern.
 *
 * Immutable (clone-mutate). The cursor never leaves [0, count(chapters)-1].
 */
final class ChapterList
{
    private const MAX_WIDTH = 56;
    private const MIN_WIDTH = 28;
    private const BACKDROP_DIM = 40;

    /**
     * @param list<Chapter> $chapters the pickable chapters
     */
    private function __construct(
        private array $chapters,
        private int $cursor,
        private int $winWidth,
        private int $winHeight,
        private int $cols,
        private int $rows,
    ) {
    }

    /**
     * Open the menu over the given terminal size, pre-highlighting the chapter
     * containing $currentSeconds (or the first chapter if none). An unknown
     * position falls back to the first chapter.
     *
     * @param list<Chapter> $chapters
     */
    public static function open(array $chapters, float $currentSeconds, int $cols, int $rows): self
    {
        $cursor = 0;
        foreach ($chapters as $i => $chapter) {
            if ($chapter->start <= $currentSeconds && $currentSeconds < $chapter->end) {
                $cursor = $i;
                break;
            }
        }

        [$w, $h] = self::calculateDims($cols, $rows, count($chapters));

        return new self($chapters, $cursor, $w, $h, $cols, $rows);
    }

    public function up(): self
    {
        $next = clone $this;
        $next->cursor = max(0, $this->cursor - 1);

        return $next;
    }

    public function down(): self
    {
        $next = clone $this;
        $next->cursor = min($this->rowCount() - 1, $this->cursor + 1);

        return $next;
    }

    public function resizedTo(int $cols, int $rows): self
    {
        [$w, $h] = self::calculateDims($cols, $rows, $this->rowCount());

        $next = clone $this;
        $next->winWidth = $w;
        $next->winHeight = $h;

        return $next;
    }

    /** The chapter under the cursor. */
    public function selectedChapter(): ?Chapter
    {
        return $this->chapters[$this->cursor] ?? null;
    }

    /** Composite the menu box centred over a sugar-overlay dimmed background. */
    public function render(string $background, bool $opaqueFrame = false): string
    {
        // The box frame rides Theme::frameBorder() — '+---+' on a plain LANG/C
        // terminal, the app's rounded runes everywhere else, so this modal never
        // draws a border byte the terminal cannot print. [console-once-017 r1]
        $box = PanelRender::render(
            SugarPanels::new()
                ->leaf($this->body())
                ->withBorder(true)
                ->withBorderStyle(Theme::frameBorder())
                ->withPadding(0)
                ->withTitle(Lang::t('chapters.header')),
            $this->winWidth,
            $this->winHeight,
        );

        if ($opaqueFrame) {
            // The background's first line is an opaque pixel-graphics blob — a line
            // splice cannot touch it (see \Phlix\Console\Screen\LineAligned). Graft the
            // same box at the same CENTER anchor with absolute cursor moves.
            return Graft::centered($background, $box, $this->cols, $this->rows);
        }

        return Veil::new()
            ->withBackdrop(self::BACKDROP_DIM)
            ->composite($box, $background, Position::CENTER, Position::CENTER);
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        // [phlix-console-shell-012] calculateDims() caps the box at rows-4, but the old
        // body() laid out every chapter row: past the cap the rows — the
        // cursor's own included — were clipped off the canvas and Down made
        // nothing happen. Window the drawn slice around the cursor through the
        // app-wide ListWindow offset law (the same one Table::scrollY uses).
        $viewport = $this->viewport();
        $offset = ListWindow::offset($this->rowCount(), $this->cursor, $viewport);
        $last = min($this->rowCount(), $offset + $viewport);

        $lines = [];
        foreach ($this->rowLabels() as $i => $label) {
            if ($i < $offset || $i >= $last) {
                continue;
            }
            $lines[] = $i === $this->cursor
                ? Style::new()->reverse()->bold()->render('▶ ' . $label)
                : '  ' . $label;
        }

        return implode("\n", $lines);
    }

    /**
     * Rows the frame can actually draw: height minus both borders (padding is 0).
     */
    private function viewport(): int
    {
        return max(1, $this->winHeight - 2);
    }

    /** @return list<string> every chapter's label — body() windows it. */
    private function rowLabels(): array
    {
        return array_map(
            fn (Chapter $chapter, int $idx) => sprintf(
                '%s  %s',
                $this->formatTime($chapter->start),
                $chapter->title ?: Lang::t('chapters.row_prefix', ['number' => $idx + 1]),
            ),
            $this->chapters,
            array_keys($this->chapters),
        );
    }

    private function rowCount(): int
    {
        return count($this->chapters);
    }

    private function formatTime(float $seconds): string
    {
        return Clock::format((int) floor($seconds));
    }

    /**
     * @return array{int, int} [winWidth, winHeight]
     */
    private static function calculateDims(int $cols, int $rows, int $rowCount): array
    {
        // [phlix-console-shell-034] Overlay-fit clamp: the MIN_WIDTH floor may
        // never push the box past the screen edge on narrow terminals.
        $w = min(max(self::MIN_WIDTH, min($cols - 8, self::MAX_WIDTH)), max(1, $cols - 2));
        // Rows + top/bottom border (2). Never taller than the terminal leaves room for.
        $h = max(3, min(max(3, $rows - 4), $rowCount + 2));

        return [$w, $h];
    }

    // ---- accessors (for tests) ----------------------------------------

    public function cursor(): int
    {
        return $this->cursor;
    }

    /** @return list<Chapter> the chapters, in order. */
    public function chapters(): array
    {
        return $this->chapters;
    }

    /** @return array{width:int, height:int} the box the frame is drawn in. */
    public function dims(): array
    {
        return ['width' => $this->winWidth, 'height' => $this->winHeight];
    }
}
