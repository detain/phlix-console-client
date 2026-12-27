<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\CursorList;

/**
 * The single owner of the rail-stack viewport logic [phlix-console-screens-037].
 *
 * BrowseScreen stacked its poster rails vertically and hand-carried every
 * piece of the window that decides which rail is focused, which rails the
 * panel shows, when the set is too narrow to pay for the sidebar join
 * [review console__uxdesign, M-CONSOLE-71], and how the focus lands home when
 * a transition shrinks the set [review w13L8 round-5, R5-1]. The math itself
 * is pure and screen-shaped only in its call sites — the same drift class the
 * GridSweep planner was minted for, one axis over. This class lifts it out:
 * an immutable value object holding the focus STATE (cursor + first-visible
 * scroll offset) plus the pure geometry statics (fit threshold, rail column
 * width, per-screen rail count, keep-window bounds). It performs no I/O —
 * BrowseScreen keeps composing the ordered rail ids, the digest keep-set and
 * the poster release around these transitions, so the MOVE LAW, the CLAMP LAW
 * and the COLLAPSE LAW exist exactly once. All state transitions return clones,
 * which matches the repo's clone-mutate screen idiom: a screen holds one
 * `RailStack` field and replaces it in its successor.
 *
 * App-local first; upstreaming the component into sugar-gallery beside the
 * rail itself is the named follow-up owned by the estate lane, not this
 * pipeline [phlix-console-screens-037].
 */
final class RailStack
{
    /** Fixed left column the Browse sidebar pays for before any rail. */
    public const SIDEBAR_WIDTH = 22;
    /** Join gap between the sidebar and the rails column. */
    public const SIDEBAR_GAP = 2;
    /** Rows one rail occupies in the panel (estimate for vertical windowing). */
    public const RAIL_HEIGHT = 12;
    /**
     * The narrowest terminal whose content panel can pay for the fixed sidebar,
     * the join gap, and ONE rail column ({@see self::railWidth()}'s floor) plus
     * the 4-cell Chrome border: 22 + 2 + 14 + 4 = 42 columns.
     */
    public const RAILS_MIN_COLS = self::SIDEBAR_WIDTH + self::SIDEBAR_GAP + GridSweep::CARD_WIDTH + 4;

    private function __construct(
        private readonly int $cursor,
        private readonly int $scroll,
    ) {
    }

    /** A fresh stack: focus on the first rail, nothing scrolled away. */
    public static function start(): self
    {
        return new self(0, 0);
    }

    // ---- pure geometry (no state) ----------------------------------------

    /**
     * Do the rails fit beside the sidebar [review console__uxdesign,
     * M-CONSOLE-71]? Below the threshold the floor in railWidth() let the
     * horizontal join overflow the content panel instead of collapsing; Browse
     * then shows the library list (the sidebar) alone.
     */
    public static function railsFit(int $cols): bool
    {
        return $cols >= self::RAILS_MIN_COLS;
    }

    /** Columns the rails get: the panel width less the sidebar budget, floored at one card. */
    public static function railWidth(int $cols): int
    {
        // The sidebar takes a fixed left column; the rails get the rest.
        return GridSweep::fitCols($cols - self::SIDEBAR_WIDTH - self::SIDEBAR_GAP);
    }

    /**
     * Rails the panel shows at once (the vertical window size, floored at one).
     * A rail set has no lead/prompt rows of its own, so it bills the seam's
     * viewport law with nothing hidden and RAIL_HEIGHT lines per entry.
     */
    public static function visibleRailCount(int $rows): int
    {
        return CursorList::viewport(Chrome::bodyHeight($rows), 0, self::RAIL_HEIGHT);
    }

    /**
     * The inclusive rail-index range whose art the poster keep-set holds after
     * a viewport move: the visible window plus one screen of overscan above and
     * below. Null when the range is empty (no rails, or the window fell past
     * the set) — there is nothing to hold and the caller releases nothing.
     *
     * The overscan law itself is the cursor lists' — it lives in
     * {@see CursorList::overscanWindow()} so a rail keep-set and a list
     * keep-set cannot drift [review console-screens-034].
     *
     * @return null|array{0:int, 1:int}
     */
    public static function keepWindow(int $count, int $scroll, int $visibleCount): ?array
    {
        return CursorList::overscanWindow($count, $scroll, $visibleCount);
    }

    // ---- accessors -------------------------------------------------------

    public function cursor(): int
    {
        return $this->cursor;
    }

    public function scroll(): int
    {
        return $this->scroll;
    }

    // ---- transitions (pure, return clones) -------------------------------

    /**
     * Move the focus by $delta through the ordered set and slide the window so
     * the cursor stays visible: the clamp keeps it inside the set, and the
     * window only moves when the cursor walks off either edge.
     *
     * @param int $count     rails in the current ordered set
     * @param int $perScreen rails the panel shows at once (visibleRailCount)
     */
    public function move(int $delta, int $count, int $perScreen): self
    {
        return self::slide(
            max(0, min($count - 1, $this->cursor + $delta)),
            $this->scroll,
            $perScreen,
        );
    }

    /**
     * Re-anchor the window to the cursor after the VIEWPORT changed — a height
     * resize [review console-screens-036]. move() slides the window only when a
     * key press walks the cursor off an edge, so a shrink that pulls the last
     * visible row up past the cursor leaves the ▶ row OUTSIDE the window: the
     * selection paints nowhere until the next arrow is pressed. Standing the
     * cursor still and running the same slide law is the fix — clamp it into
     * the set, then let the window follow it.
     *
     * @param int $count     rails in the current ordered set
     * @param int $perScreen rails the panel shows at once AFTER the resize
     */
    public function reanchorTo(int $count, int $perScreen): self
    {
        $next = self::slide(max(0, min($count - 1, $this->cursor)), $this->scroll, $perScreen);

        return $next->cursor === $this->cursor && $next->scroll === $this->scroll
            ? $this
            : $next;
    }

    /**
     * The slide law {@see self::move()} and {@see self::reanchorTo()} share:
     * the window follows the cursor only once it has walked off either edge.
     * The law itself is the cursor lists' — it lives in
     * {@see CursorList::slideTo()} so a rail window and a list window cannot
     * drift [review console-screens-034].
     */
    private static function slide(int $cursor, int $scroll, int $perScreen): self
    {
        return new self($cursor, CursorList::slideTo($cursor, $scroll, $perScreen));
    }

    /**
     * Cursor and scroll clamped into a rail set of $count — the single-source
     * form of "a transition that shrinks the set moves the focus home". A
     * collapsed set with a stale cursor renders NO box at all (view() slices
     * past the end) while every cursor-relative key presses into the clamp
     * [review w13L8 round-5, R5-1, executed: the populated favorites raise
     * over a six-shelf cursor]. Three raise sites share this law: the two
     * onFavorites branches and the onLibraries reload.
     */
    public function clampTo(int $count): self
    {
        if ($count > 0 && ($this->cursor >= $count || $this->scroll >= $count)) {
            return new self(
                min($this->cursor, $count - 1),
                min($this->scroll, $count - 1),
            );
        }

        return $this;
    }

    /**
     * A rail was PREPENDED to the ordered set: every library shifted +1, so if
     * the focus was already off rail 0, bump cursor and window so the user's
     * focus stays put. Focus on rail 0 (or an unscrolled window) rides the law
     * unchanged.
     */
    public function afterPrepend(): self
    {
        if ($this->cursor === 0) {
            return $this;
        }

        return new self($this->cursor + 1, $this->scroll > 0 ? $this->scroll + 1 : 0);
    }
}
