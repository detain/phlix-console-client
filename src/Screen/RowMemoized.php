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
 */
trait RowMemoized
{
    /** @var array<string, array{0: string, 1: mixed}> built views by row id: [key, view] */
    private array $rowMemo = [];

    private int $rowBuildCount = 0;

    /**
     * Monotonic data-version stamp the user advances at every write to the
     * row-source data; every memo key carries it, so a re-read rebuilds the
     * window exactly once and unchanged ticks rebuild nothing.
     */
    private int $rowsVersion = 0;

    /**
     * Build (or reuse) one row's rendered LINE.
     *
     * @param Closure(): string $build
     */
    private function memoRowLine(string $id, string $key, Closure $build): string
    {
        $memo = $this->rowMemo[$id] ?? null;
        if ($memo !== null && $memo[0] === $key) {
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
        $memo = $this->rowMemo[$id] ?? null;
        if ($memo !== null && $memo[0] === $key) {
            /** @var list<string> $cached */
            $cached = $memo[1];

            return $cached;
        }

        $view = $build();
        $this->rowMemo[$id] = [$key, $view];
        $this->rowBuildCount++;

        return $view;
    }

    /** Rows actually built since construction — the zero-rebuild pin seam. */
    public function rowBuildCount(): int
    {
        return $this->rowBuildCount;
    }
}
