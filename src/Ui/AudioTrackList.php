<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\Api\Dto\StreamAudioTrack;
use Phlix\Console\I18n\Lang;
use SugarCraft\Panels\SugarPanels;
use SugarCraft\Style\Style;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;

/**
 * The in-player audio track picker overlay. A small single-column menu listing
 * all available audio tracks — composited as a bordered box centred over a
 * sugar-overlay dimmed backdrop, mirroring the {@see QualityMenu} overlay pattern.
 *
 * Immutable (clone-mutate). The cursor never leaves [0, count(tracks)-1].
 */
final class AudioTrackList
{
    private const MAX_WIDTH = 48;
    private const MIN_WIDTH = 24;
    private const BACKDROP_DIM = 40;

    /**
     * @param list<StreamAudioTrack> $tracks the pickable audio tracks
     */
    private function __construct(
        private array $tracks,
        private int $cursor,
        private int $winWidth,
        private int $winHeight,
        private int $cols,
        private int $rows,
    ) {
    }

    /**
     * Open the menu over the given terminal size, pre-highlighting the currently
     * selected track (`$selectedId` null → first track). An unknown id falls back
     * to the first track.
     *
     * @param list<StreamAudioTrack> $tracks
     */
    public static function open(array $tracks, ?string $selectedId, int $cols, int $rows): self
    {
        $cursor = 0;
        if ($selectedId !== null) {
            foreach ($tracks as $i => $track) {
                if ($track->id === $selectedId) {
                    $cursor = $i;
                    break;
                }
            }
        }

        [$w, $h] = self::dims($cols, $rows, count($tracks));

        return new self($tracks, $cursor, $w, $h, $cols, $rows);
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
        [$w, $h] = self::dims($cols, $rows, $this->rowCount());

        $next = clone $this;
        $next->winWidth = $w;
        $next->winHeight = $h;

        return $next;
    }

    /** The audio track under the cursor. */
    public function selectedTrack(): ?StreamAudioTrack
    {
        return $this->tracks[$this->cursor] ?? null;
    }

    /** The id of the selected track, or null if list is empty. */
    public function selectedId(): ?string
    {
        return $this->selectedTrack()?->id;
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
                ->withTitle(Lang::t('audio.tracks_header')),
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
        $lines = [];
        foreach ($this->rowLabels() as $i => $label) {
            $lines[] = $i === $this->cursor
                ? Style::new()->reverse()->bold()->render('▶ ' . $label)
                : '  ' . $label;
        }

        return implode("\n", $lines);
    }

    /** @return list<string> the visible rows. */
    private function rowLabels(): array
    {
        return array_map(
            static fn (StreamAudioTrack $track): string => $track->displayLabel(),
            $this->tracks,
        );
    }

    private function rowCount(): int
    {
        return count($this->tracks);
    }

    /**
     * @return array{int, int} [winWidth, winHeight]
     */
    private static function dims(int $cols, int $rows, int $rowCount): array
    {
        // [phlix-console-shell-019] Overlay-fit clamp: the MIN_WIDTH floor may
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

    /** @return list<StreamAudioTrack> the tracks, in order. */
    public function tracks(): array
    {
        return $this->tracks;
    }
}
