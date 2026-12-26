<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\QuickPick\FilteredItem;
use SugarCraft\QuickPick\QuickPick;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;

/**
 * The ⌘K-style command palette overlay. Wraps a sugar-quickpick {@see QuickPick}
 * (configured with a sugar-fuzzy ranker so typing fuzzy-ranks the actions) over
 * an action registry, and composites the list box centered above a sugar-overlay
 * dimmed backdrop.
 *
 * Immutable (clone-mutate). The box renders the fuzzy-matched characters of each
 * action in bold and pops as a bright modal over a dimmed backdrop: sugar-quickpick's
 * View() and sugar-overlay's composite() are both ANSI-width-aware, so the styled
 * (highlighted) item lines survive the width math and compositing intact.
 *
 * @phpstan-type Actions list<PaletteAction>
 */
final class CommandPalette
{
    private const MAX_WIDTH = 50;
    private const MIN_WIDTH = 24;
    private const MAX_VISIBLE = 10;
    private const BACKDROP_DIM = 40;

    /**
     * @param list<PaletteAction> $actions
     */
    private function __construct(
        private QuickPick $quickPick,
        private array $actions,
        private int $winWidth,
        private int $winHeight,
        private int $cols,
        private int $rows,
    ) {
    }

    /**
     * @param list<PaletteAction> $actions
     */
    public static function open(array $actions, int $cols, int $rows): self
    {
        [$w, $h] = self::dims($cols, $rows, count($actions));
        $quickPick = self::buildQuickPick($actions, $w, $h);

        return new self($quickPick, $actions, $w, $h, $cols, $rows);
    }

    /**
     * Replace the action registry, preserving the typed query (used to augment
     * the palette with library actions that arrive asynchronously after open).
     *
     * @param list<PaletteAction> $actions
     */
    public function withActions(array $actions): self
    {
        $next = clone $this;
        $next->actions = $actions;
        // withItems() re-applies the current filter text, so a query typed before
        // the libraries arrived is kept.
        $next->quickPick = $this->quickPick->withItems(self::items($actions));

        return $next;
    }

    public function type(string $rune): self
    {
        $next = clone $this;
        $next->quickPick = $this->quickPick->type($rune);

        return $next;
    }

    public function backspace(): self
    {
        $next = clone $this;
        $next->quickPick = $this->quickPick->backspace();

        return $next;
    }

    public function up(): self
    {
        $next = clone $this;
        $next->quickPick = $this->quickPick->cursorUp();

        return $next;
    }

    public function down(): self
    {
        $next = clone $this;
        $next->quickPick = $this->quickPick->cursorDown();

        return $next;
    }

    /**
     * Scroll the selection one list-page up [finding phlix-console-shell-029].
     *
     * The page size is the row count the box actually paints — QuickPick shows
     * windowHeight-2 items (header + separator take two rows, the same law the
     * dims() height carries) — with a floor of 1 so a degenerate window still
     * moves one row instead of freezing.
     */
    public function pageUp(): self
    {
        $next = clone $this;
        $next->quickPick = $this->quickPick->cursorUp(self::pageSize($this->winHeight));

        return $next;
    }

    /** Scroll the selection one list-page down (see {@see self::pageUp()}). */
    public function pageDown(): self
    {
        $next = clone $this;
        $next->quickPick = $this->quickPick->cursorDown(self::pageSize($this->winHeight));

        return $next;
    }

    /** Jump the selection to the first visible action. */
    public function first(): self
    {
        $next = clone $this;
        $next->quickPick = $this->quickPick->cursorTop();

        return $next;
    }

    /** Jump the selection to the last visible action. */
    public function last(): self
    {
        $next = clone $this;
        $next->quickPick = $this->quickPick->cursorBottom();

        return $next;
    }

    /** The painted row count for a window height (header + separator take two). */
    private static function pageSize(int $winHeight): int
    {
        return max(1, $winHeight - 2);
    }

    public function resizedTo(int $cols, int $rows): self
    {
        [$w, $h] = self::dims($cols, $rows, count($this->actions));

        $next = clone $this;
        $next->winWidth = $w;
        $next->winHeight = $h;
        // withWindowWidth/Height return clones that keep the filter/cursor/items.
        $next->quickPick = $this->quickPick->withWindowWidth($w)->withWindowHeight($h);

        return $next;
    }

    /** The action under the cursor (mapped back via the item's 1-based ordinal). */
    public function selectedAction(): ?PaletteAction
    {
        $item = $this->quickPick->selected();
        if ($item === null) {
            return null;
        }

        return $this->actions[$item->number() - 1] ?? null;
    }

    /**
     * Composite the palette box centered over a sugar-overlay dimmed background.
     *
     * [phlix-console-once-017] the composed box is mapped through the fallback
     * table before it is grafted: QuickPick draws its own header separator with
     * the light horizontal (U+2500) and its own elision with the ellipsis, and
     * those vendor literals are palette chrome the LANG/C acceptance sweep
     * counts. Because every substitute is one cell wide, the box keeps the
     * exact display width {@see self::dims()} budgeted — the map runs AFTER the
     * vendor's width math, which is what makes it safe to apply to a composed
     * frame (Chrome::frame() runs it BEFORE the fit only because an ASCII
     * substitute can be WIDER than the glyph, as '↵' → 'Enter' is).
     *
     * [phlix-console-once-017 r1] the sweep is {@see Theme::chromeText()}, not
     * the whole table: the composed box carries the command LABELS, and
     * library actions are built from server text (`palette.go_to` with a
     * library name), so a full-table map rewrote a title's '½' to the badge's
     * 'h'. The chrome subset covers everything the vendor draws as frame —
     * the U+2500 rule, the U+258F caret, its U+22EF overflow sibling and the
     * U+2195 position marker — and leaves label bytes alone.
     */
    public function render(string $background, bool $opaqueFrame = false): string
    {
        $blank = implode("\n", array_fill(0, $this->winHeight, str_repeat(' ', $this->winWidth)));
        $box = Theme::chromeText($this->quickPick->View($blank));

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

    // ---- helpers -------------------------------------------------------

    /**
     * @return array{int, int} [winWidth, winHeight]
     */
    private static function dims(int $cols, int $rows, int $actionCount): array
    {
        // [phlix-console-shell-019] Overlay-fit clamp: the MIN_WIDTH floor may
        // never push the box past the screen edge on narrow terminals.
        $w = min(max(self::MIN_WIDTH, min($cols - 8, self::MAX_WIDTH)), max(1, $cols - 2));
        $visible = max(1, min($actionCount, self::MAX_VISIBLE));
        // QuickPick shows windowHeight-2 items (header + separator take two rows).
        $h = max(3, min($rows - 4, $visible + 2));

        return [$w, $h];
    }

    /**
     * @param list<PaletteAction> $actions
     */
    private static function buildQuickPick(array $actions, int $winWidth, int $winHeight): QuickPick
    {
        // [phlix-console-once-017] the palette's own chrome glyphs — the '›'
        // prompt and the '▶' selection cursor — route through the fallback
        // table at construction, so an ASCII terminal sees '> ' for both.
        // Every substitute is one cell wide, keeping the vendor's width math
        // and the dims() fit law intact on either arm.
        return QuickPick::new(self::items($actions))
            ->withRanker(new SmithWatermanMatcher())
            ->withPrompt(Theme::glyphText('› '))
            ->withMatchStyle("\e[1m") // bold the fuzzy-matched runes (ANSI-safe now)
            ->withItemFormatter(
                static fn (string $value, bool $selected): string => Theme::glyphText($selected ? '▶ ' : '  ') . $value
            )
            ->withWindowWidth($winWidth)
            ->withWindowHeight($winHeight)
            ->withOffset(0, 0)
            ->show();
    }

    /**
     * @param list<PaletteAction> $actions
     * @return list<FilteredItem>
     */
    private static function items(array $actions): array
    {
        $items = [];
        foreach ($actions as $i => $action) {
            $items[] = new FilteredItem($i + 1, $action->label);
        }

        return $items;
    }

    // ---- accessors (for tests) ----------------------------------------

    /** @return list<PaletteAction> */
    public function actions(): array
    {
        return $this->actions;
    }

    public function filterText(): string
    {
        return $this->quickPick->filterText();
    }

    /**
     * The currently visible (filtered + ranked) action labels, in order.
     *
     * @return list<string>
     */
    public function visibleLabels(): array
    {
        return array_map(static fn ($item): string => $item->value(), $this->quickPick->items());
    }
}
