<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Closure;

/**
 * Row-view memoization for table screens [S-screens-34/phlix-console-screens-029].
 *
 * A table body built every frame re-rendered EVERY row view on each tick —
 * download progress and heartbeat frames pay a full list rebuild for pixels
 * that did not move. This trait caches each row's built view (a single line or
 * a cell list) under a stable id, keyed by a version string the user updates
 * whenever the underlying data changes; a key hit returns the cached view with
 * zero building. The {@see rowBuildCount()} seam is the pin witness: identical
 * re-frames must not move it.
 *
 * The law mirrors {@see \Phlix\Console\Screen\PlayerScreen}'s chrome memo
 * [S-playback-23]: the key must enumerate every input the builder reads, or a
 * stale row survives a real change. The fields ride the clone-mutate idiom, so
 * a resize/select copy keeps the warm cache while a data copy invalidates it
 * through a bumped version — the trait ships {@see $rowsVersion} for exactly
 * that: advance it at every write to the row-source data and carry it in every
 * memo key, alongside whatever else the row builder reads (the display width,
 * say — but never the cursor, which is painted outside the row view).
 *
 * The memo is kept bounded [S-screens-053/phlix-console-screens-055]: a table
 * body rebuilds its whole visible window every frame, so the row requested a
 * second time inside one pass is the frame looping back to the top — the trait
 * counts those passes and drops entries it did not see for more than a small
 * overscan grace, which is every row the window has scrolled away for good. A
 * {@see $rowsVersion} bump clears the memo outright: the version rides every
 * consumer's key and only ever advances, so no old-version entry can hit again.
 * Neither mechanism can change a rendered row — an evicted entry is an
 * ordinary miss that rebuilds byte-identical output.
 */
trait RowMemoized
{
    /**
     * Frame passes an entry survives untouched — the overscan that keeps a
     * short scroll back from rebuilding rows the window only just left.
     */
    private const ROW_MEMO_GRACE_PASSES = 2;

    /** @var array<string, array{0: string, 1: mixed}> built views by row id: [key, view] */
    private array $rowMemo = [];

    /** @var array<string, int> frame pass each memo entry was last touched in */
    private array $rowMemoPass = [];

    private int $rowBuildCount = 0;

    /**
     * Monotonic data-version stamp the user advances at every write to the
     * row-source data; every memo key carries it, so a re-read rebuilds the
     * window exactly once and unchanged ticks rebuild nothing.
     */
    private int $rowsVersion = 0;

    /** @var int the {@see $rowsVersion} the current memo contents were built under */
    private int $rowMemoVersion = 0;

    /** @var int monotonic frame-pass counter, advanced on the first repeat within a pass */
    private int $rowPass = 0;

    /**
     * Build (or reuse) one row's rendered LINE.
     *
     * @param Closure(): string $build
     */
    private function memoRowLine(string $id, string $key, Closure $build): string
    {
        $memo = $this->rowMemoLookup($id, $key);
        if ($memo !== null) {
            /** @var string $cached */
            $cached = $memo[1];

            return $cached;
        }

        $view = $build();
        $this->rowMemo[$id] = [$key, $view];
        $this->rowBuildCount++;

        return $view;
    }

    /**
     * Build (or reuse) one row's table CELL list.
     *
     * @param Closure(): list<string> $build
     *
     * @return list<string>
     */
    private function memoRowCells(string $id, string $key, Closure $build): array
    {
        $memo = $this->rowMemoLookup($id, $key);
        if ($memo !== null) {
            /** @var list<string> $cached */
            $cached = $memo[1];

            return $cached;
        }

        $view = $build();
        $this->rowMemo[$id] = [$key, $view];
        $this->rowBuildCount++;

        return $view;
    }

    /**
     * Look one row's live entry up after running the memo's housekeeping: a
     * data-version bump drops every superseded entry, and the first row seen
     * twice in a pass marks the frame loop — the pass advances and entries
     * outside the window plus the grace passes are evicted. The touched id is
     * stamped with the current pass either way, hit or miss.
     *
     * @return array{0: string, 1: mixed}|null the live entry, or null to rebuild
     */
    private function rowMemoLookup(string $id, string $key): ?array
    {
        if ($this->rowMemoVersion !== $this->rowsVersion) {
            $this->rowMemo = [];
            $this->rowMemoPass = [];
            $this->rowMemoVersion = $this->rowsVersion;
        }

        if (($this->rowMemoPass[$id] ?? -1) === $this->rowPass) {
            $this->advanceRowPass();
        }
        $this->rowMemoPass[$id] = $this->rowPass;

        $memo = $this->rowMemo[$id] ?? null;

        return $memo !== null && $memo[0] === $key ? $memo : null;
    }

    /**
     * Open the next frame pass and drop every entry untouched for longer than
     * the grace window — rows the current frame no longer builds.
     */
    private function advanceRowPass(): void
    {
        $this->rowPass++;
        $keepFrom = $this->rowPass - self::ROW_MEMO_GRACE_PASSES;

        foreach ($this->rowMemoPass as $id => $pass) {
            if ($pass < $keepFrom) {
                unset($this->rowMemo[$id], $this->rowMemoPass[$id]);
            }
        }
    }

    /** Rows actually built since construction — the zero-rebuild pin seam. */
    public function rowBuildCount(): int
    {
        return $this->rowBuildCount;
    }

    /** Memo entries currently held — the bounded-size pin seam [S-screens-053]. */
    public function rowMemoCount(): int
    {
        return count($this->rowMemo);
    }
}
