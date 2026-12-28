<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

/**
 * The page-window law every paged store's {@see MediaStore::ensureRange()}
 * family obeys: a limit is clamped to at least 1 before it touches any
 * arithmetic, a known total pulls the window end back to the last index
 * that can exist, and the covering-page fan-out is capped at
 * {@see self::MAX_RANGE_PAGES}.
 *
 * ## Why the clamp lives here (phlix-console-api-024)
 *
 * Three of the seven stores inlined `max(1, $limit)` ahead of their
 * `intdiv()` window math; the other four fed `$limit` straight in. A zero
 * limit then threw `DivisionByZeroError` from inside a promise chain, and a
 * negative one made `$offset += $limit` walk the window backwards forever —
 * an endless fan-out of page requests. Defensive today (the callers pass
 * internal constants), but the law was duplicated unevenly, so the next
 * store added to the family would have to remember it. One helper makes the
 * clamp the only shape the window math can take.
 *
 * ## Why the fan-out is capped (phlix-console-api-007)
 *
 * The window loop all()-promises every page covering [$start, $end] at once.
 * The window is UI-derived — a viewport plus overscan is a handful of pages —
 * but the END can be driven by a server-reported total, which is untrusted
 * input: an inflated total (or a wide "load all" gesture) turned one
 * ensureRange() into hundreds of simultaneous dials, an unbounded resource
 * commitment. {@see offsets()} slices the covering list to the first
 * {@see MAX_RANGE_PAGES} pages instead of refusing the call outright: the
 * caller gets the head of its window (a truncated range, not an error), and
 * the request count stays bounded no matter what the server claims.
 *
 * ## Why the boundary law stays visible here
 *
 * `$end` is INCLUSIVE, so the last page to fetch is the page that CONTAINS
 * $end itself: `intdiv($end, $limit) * $limit`. Subtracting 1 from $end
 * before dividing under-fetched the boundary page whenever $end fell on the
 * first index of a page, silently dropping the item at $end
 * [S-api-07 / phlix-console-api-001].
 */
final class RangeWindow
{
    /**
     * Hard ceiling on the page requests one window may fan out to. A
     * viewport-plus-overscan at the stores' page sizes (50–100 rows) needs
     * a handful of pages; sixteen bounds any legitimate scroll several
     * times over while making an untrusted total unable to drive an
     * unbounded fan-out [phlix-console-api-007].
     */
    public const MAX_RANGE_PAGES = 16;

    /**
     * The clamp law: every $limit that reaches window arithmetic goes
     * through here first, so no caller can hand `intdiv()` a zero or a
     * negative page size [phlix-console-api-024].
     */
    public static function clampLimit(int $limit): int
    {
        return max(1, (int) $limit);
    }

    /**
     * The known-total clamp law: when the caller already knows the size of
     * the result set, the window end never reaches past its last index, so
     * an overscan past the final row can never request a page that cannot
     * exist [S-api-042 / phlix-console-api-018].
     *
     * A total of zero or less means NOT KNOWN — the paginated endpoint
     * carries its total in the page envelope (PhotosStore, MediaStore and
     * the music family), so their windows pass through untouched and the
     * fan-out cap above is what bounds them. Only the endpoints that send no
     * total (books, audiobooks) hand one in, and only they clamp.
     */
    public static function clampEnd(int $end, int $total): int
    {
        return $total > 0 ? min($end, $total - 1) : $end;
    }

    /**
     * The offsets of the pages covering the inclusive window [$start, $end]
     * at $limit — page-aligned, ascending, at most
     * {@see self::MAX_RANGE_PAGES} of them.
     *
     * $limit is clamped via {@see clampLimit()} and $start is floored at 0,
     * so the only honest empty answer is an empty window ($end below $start);
     * nothing here can throw or spin.
     *
     * @return list<int>
     */
    public static function offsets(int $start, int $end, int $limit): array
    {
        $limit = self::clampLimit($limit);
        $start = max(0, $start);

        if ($end < $start) {
            return [];
        }

        $firstOffset = intdiv($start, $limit) * $limit;
        $lastOffset = intdiv($end, $limit) * $limit;

        $covering = intdiv($lastOffset - $firstOffset, $limit) + 1;
        $pages = min($covering, self::MAX_RANGE_PAGES);

        $offsets = [];
        for ($i = 0; $i < $pages; $i++) {
            $offsets[] = $firstOffset + $i * $limit;
        }

        return $offsets;
    }

    /** Static window-law home — never instantiated. */
    private function __construct()
    {
    }
}
