<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Ui\Chrome;
use SugarCraft\Core\Cmd;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;

/**
 * The single owner of the poster-grid sweep/ownership protocol [phlix-console-screens-012].
 *
 * Seven screens (Books, Browse, Detail, Library, PhotoAlbum, Photos, Search) all
 * drive a virtualized {@see PosterGrid} (Browse: rail geometry sharing the same
 * card metrics) and each hand-carried the same bookkeeping — the fixed card
 * geometry, the last-requested window and its dedup, the supersession
 * generation, and the digest keep-set that decides which image-layer entries a
 * grid move may release. The copies drifted exactly as feared: the CARD_WIDTH=14
 * literal lived in seven files, the rewind dispatch law [phlix-console-screens-020,
 * S-screens-10] was present in some copies and missing in others, the digest map
 * rebuild renumbered sparse keys in one copy [phlix-console-screens-027] and
 * stale keys outlived their cards in others [phlix-console-screens-026], and the
 * untagged-generation doctrine [phlix-console-screens-025] was ad-hoc per file.
 *
 * This class is the planner those screens converge onto: an immutable value
 * object holding the protocol STATE (the {@see Ticket} epoch, requested window,
 * rewind target, retry window, digest keep-map) plus the pure geometry math (card
 * metrics, viewport fit, initial window end, fill batching). It performs no
 * I/O — screens keep composing their own transport {@see \Closure}s and call
 * the shared methods below, so the DEDUP DECISION, the REWIND LAW and the
 * KEEP-SET SHAPE exist exactly once. All state transitions return clones, which
 * matches the repo's clone-mutate screen idiom: a screen holds one `GridSweep`
 * field and replaces it in its successor.
 *
 * App-local first; upstreaming the planner into sugar-gallery beside the grid
 * itself is the named follow-up owned by the estate lane, not this pipeline.
 */
final class GridSweep
{
    /**
     * The ONE place card geometry is spelled. Every grid screen sizes its
     * {@see PosterGrid} and its poster loads through these constants; a second
     * literal is the drift [phlix-console-screens-012] this class exists to stop
     * (pinned by tests/Screen/Grid/GridSweepParityTest).
     */
    public const CARD_WIDTH = 14;
    public const POSTER_HEIGHT = 9;
    public const H_SPACING = 2;
    public const V_SPACING = 1;
    /** Rows fetched/rendered beyond the visible window so scrolling never shows bare skeletons. */
    public const OVERSCAN = 1;

    /**
     * @param array{0:int,1:int}  $requestedRange last absolute window requested (dedups fetches)
     * @param array{0:int,1:int}  $rewindTarget   window to fall back to when a fetch fails
     * @param ?array{0:int,1:int} $retryWindow    window parked for an explicit retry
     * @param array<array-key, string> $digestByKey digest keyed by grid index (or 'railId:cardId')
     */
    private function __construct(
        private readonly Ticket $ticket,
        private readonly array $requestedRange,
        private readonly array $rewindTarget,
        private readonly ?array $retryWindow,
        private readonly array $digestByKey,
    ) {
    }

    /** A fresh sweep: the start ticket, nothing requested, nothing held. */
    public static function start(): self
    {
        return new self(Ticket::start(), [0, -1], [0, -1], null, []);
    }

    // ---- pure geometry (no state) ----------------------------------------

    /** The app-wide grid with the single-sourced card metrics. */
    public static function newGrid(): PosterGrid
    {
        return PosterGrid::new(self::CARD_WIDTH, self::POSTER_HEIGHT, self::H_SPACING, self::V_SPACING);
    }

    /** Grid columns for a terminal width: full width less the 4-cell Chrome border, floored at one card. */
    public static function fitCols(int $cols): int
    {
        return max(self::CARD_WIDTH, $cols - 4);
    }

    /**
     * Grid rows for a terminal height: the content panel's body less the count
     * line + blank above it (2), floored so the bottom rows never clip.
     *
     * Screens that render extra conditional rows above the grid (DetailScreen's
     * missing-episodes notice, phlix-console-screens-022) pass their line count
     * in $extraLines so each rendered row is paid for out of the grid budget
     * instead of stealing one from the panel.
     */
    public static function fitRows(int $rows, int $extraLines = 0): int
    {
        return max(self::POSTER_HEIGHT + 2, Chrome::bodyHeight($rows) - 2 - $extraLines);
    }

    /** The inclusive last index the first fetch of a fresh viewport must cover. */
    public static function windowEnd(PosterGrid $grid): int
    {
        return max(0, $grid->columns() * ($grid->visibleRows() + self::OVERSCAN) - 1);
    }

    /**
     * Batch the seam's fill for the visible window: every loaded, poster-less
     * cell passes through `$loadOne`, whose command joins the batch unless it
     * demurs (null). The batching and the null-means-nothing-to-do guard live
     * here once, not in every loadVisible* copy.
     *
     * @param \Closure(PosterCard): bool $isFillable  transport fillability predicate
     * @param callable(int): ?\Closure   $loadOne     index -> load command, or null to skip
     */
    public static function fillBatch(PosterGrid $grid, \Closure $isFillable, callable $loadOne): ?\Closure
    {
        $cmds = [];
        foreach ($grid->indicesNeedingPoster(self::OVERSCAN, $isFillable) as $index) {
            $cmd = $loadOne($index);
            if ($cmd !== null) {
                $cmds[] = $cmd;
            }
        }

        return $cmds === [] ? null : Cmd::batch(...$cmds);
    }

    // ---- accessors -------------------------------------------------------

    public function generation(): int
    {
        return $this->ticket->value();
    }

    /** @return array{0:int,1:int} */
    public function requestedRange(): array
    {
        return $this->requestedRange;
    }

    /** @return array{0:int,1:int} */
    public function rewindTarget(): array
    {
        return $this->rewindTarget;
    }

    /** @return ?array{0:int,1:int} */
    public function retryWindow(): ?array
    {
        return $this->retryWindow;
    }

    public function digest(string|int $key): ?string
    {
        return $this->digestByKey[$key] ?? null;
    }

    /**
     * Every tracked digest (teardown release-all).
     *
     * @return list<string>
     */
    public function allDigests(): array
    {
        return array_values($this->digestByKey);
    }

    // ---- generation ------------------------------------------------------

    /**
     * Is a tagged result from the current sweep? An UNTAGGED (null) producer is
     * always current — the doctrine every grid screen shares: messages from
     * transports that never grew generation tracking (Books/Detail posters, the
     * failure-message precedent) must not be dropped by the supersession gate
     * [phlix-console-screens-025]. The law itself lives in {@see Ticket::holds()}
     * [S-screens-029]; this is the sweep's call into it.
     */
    public function isCurrent(?int $generation): bool
    {
        return $this->ticket->holds($generation);
    }

    /** Advance the ticket: in-flight windows and posters become superseded. */
    public function nextGeneration(): self
    {
        return new self(
            $this->ticket->next(),
            $this->requestedRange,
            $this->rewindTarget,
            $this->retryWindow,
            $this->digestByKey,
        );
    }

    // ---- window bookkeeping ----------------------------------------------

    /**
     * Seed the first window of a (fresh or re-laid-out) grid: [0, windowEnd],
     * rewind set alongside it, retry dropped. Digested art is deliberately
     * untouched — releasing is the keep-set's job at the next sweep.
     */
    public function withFreshWindow(PosterGrid $grid): self
    {
        $window = [0, self::windowEnd($grid)];

        return new self($this->ticket, $window, $window, null, $this->digestByKey);
    }

    /**
     * Record the dispatch of window [start,end] under the rewind law
     * [phlix-console-screens-020 / S-screens-10]: re-requesting the SAME window
     * (an explicit retry) keeps the old rewind target, so failing again rewinds
     * past the hole a second time would strand; a NEW window hands the rewind
     * target to the window it supersedes, so the failed new request falls back
     * to what was on screen.
     */
    public function withWindow(int $start, int $end): self
    {
        $window = [$start, $end];
        $rewind = $window === $this->requestedRange ? $this->rewindTarget : $this->requestedRange;

        return new self($this->ticket, $window, $rewind, $this->retryWindow, $this->digestByKey);
    }

    /**
     * The dedup decision: did the grid move outside the requested window?
     * Asks the grid seam itself — the window/overscan pairing is protocol, not
     * per-screen taste.
     */
    public function needsFetch(PosterGrid $grid): bool
    {
        return $grid->needsFetch($this->requestedRange, self::OVERSCAN);
    }

    /**
     * A fetch failure rewinds: the retry parks the just-failed window and the
     * requested window falls back to the rewind target, re-opening the hole for
     * the dedup check [phlix-console-screens-020].
     */
    public function rewoundAfterFailure(): self
    {
        return new self($this->ticket, $this->rewindTarget, $this->rewindTarget, $this->requestedRange, $this->digestByKey);
    }

    /** The parked retry window was dispatched (the caller re-requests it via withWindow). */
    public function withRetryDispatched(): self
    {
        return new self($this->ticket, $this->requestedRange, $this->rewindTarget, null, $this->digestByKey);
    }

    /**
     * The shared after-grid-move sweep: when the grid left the requested window,
     * record the new window and compose the fetch command from `$fetch`; then
     * append the visible-fill command from `$fill` when there is one. Returns
     * the successor sweep and the batched dispatch (null when nothing moved).
     *
     * @param callable(int,int): ?\Closure $fetch window fetch command builder
     * @param callable(): ?\Closure        $fill  visible-cell fill command builder
     *
     * @return array{self, ?\Closure}
     */
    public function sweepVisible(PosterGrid $grid, callable $fetch, callable $fill): array
    {
        $sweep = $this;
        $cmds = [];
        if ($this->needsFetch($grid)) {
            [$start, $end] = $grid->visibleRange(self::OVERSCAN);
            $fetchCmd = $fetch($start, $end);
            if ($fetchCmd !== null) {
                $cmds[] = $fetchCmd;
            }
            $sweep = $this->withWindow($start, $end);
        }
        $fillCmd = $fill();
        if ($fillCmd !== null) {
            $cmds[] = $fillCmd;
        }

        return [$sweep, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    // ---- digest keep-set --------------------------------------------------

    /**
     * Record that the art placed at `$key` may not be released while it stays
     * on screen. A null digest keeps the current sweep. Written KEYED — never a
     * spread-rebuild — so sparse indices stay at their own keys
     * [phlix-console-screens-027].
     */
    public function recordDigest(string|int $key, ?string $digest): self
    {
        if ($digest === null) {
            return $this;
        }
        $map = $this->digestByKey;
        $map[$key] = $digest;

        return new self($this->ticket, $this->requestedRange, $this->rewindTarget, $this->retryWindow, $map);
    }

    /**
     * Drop the digests of spliced-away cells, so stale keys cannot pin superseded art [phlix-console-screens-026].
     *
     * @param list<int|string> $keys
     */
    public function withoutDigests(array $keys): self
    {
        if ($keys === []) {
            return $this;
        }
        $map = $this->digestByKey;
        foreach ($keys as $key) {
            unset($map[$key]);
        }

        return new self($this->ticket, $this->requestedRange, $this->rewindTarget, $this->retryWindow, $map);
    }

    /**
     * The digest twin of the seam's {@see PosterGrid::withoutItemsOutside()}:
     * drop every digest whose grid-index key falls OUTSIDE the inclusive
     * [$start, $end] window, so the keep-set map shrinks with the card map
     * instead of outliving it — a digest for a paged-past cell pins superseded
     * art into {@see keepSet()} forever, and the loader's release never reaches
     * it. Keys that are not ints are rail keys ('railId:cardId'): they carry no
     * absolute position, so a window cannot name them and the rail family's own
     * clear laws keep them. Returns the receiver unchanged when the window
     * already covers every index key — the seam's identity contract, so a
     * caller can cheaply detect the no-op by identity.
     *
     * @param array{0:int, 1:int} $range inclusive [startIndex, endIndex]; an
     *                                    empty window ([a,b] with b < a) drops all
     */
    public function withoutDigestsOutside(array $range): self
    {
        [$start, $end] = $range;

        $map = [];
        foreach ($this->digestByKey as $key => $digest) {
            if (!is_int($key) || ($key >= $start && $key <= $end)) {
                $map[$key] = $digest;
            }
        }

        if (count($map) === count($this->digestByKey)) {
            return $this;
        }

        return new self($this->ticket, $this->requestedRange, $this->rewindTarget, $this->retryWindow, $map);
    }

    /** Drop every digest: the cells they keyed are gone (grid reset / rail clear) [phlix-console-screens-026]. */
    public function withoutAllDigests(): self
    {
        if ($this->digestByKey === []) {
            return $this;
        }

        return new self($this->ticket, $this->requestedRange, $this->rewindTarget, $this->retryWindow, []);
    }

    // ---- paged-grid eviction ----------------------------------------------

    /**
     * The eviction pair [phlix-console-client__screens::S-screens-003]: prune
     * the grid's sparse item map to the overscan-widened visible window with
     * the seam's {@see PosterGrid::withoutItemsOutside()} and shrink this
     * sweep's digest keep-set to follow with
     * {@see withoutDigestsOutside()}, so neither map can grow past the live
     * region as a user pages a very large library. The item map otherwise only
     * ever accumulates — every range fetch splices cards in and nothing ever
     * took them out — and a digest for a paged-past cell pinned superseded art
     * into {@see keepSet()} forever, so the loader's release never reached it.
     * The cursor's own cell is always inside the window, so Enter, the count
     * line and the fill batch never lose a card eviction did not already
     * release. Both sides return the receiver on a covering window, so a move
     * that strands nothing costs one scan and no clone.
     *
     * @return array{self, PosterGrid} the evicted sweep and the pruned grid
     */
    public function evictOutsideWindow(PosterGrid $grid): array
    {
        $window = $grid->visibleRange(self::OVERSCAN);

        return [$this->withoutDigestsOutside($window), $grid->withoutItemsOutside($window)];
    }

    /**
     * The keep-set for a grid move: the digests of the LOADED cards inside the
     * overscan window. Skeleton cells hold no art and pin nothing (the seam's
     * visibleCards reports only loaded cells), and indices never loaded keep no
     * entry — everything else the loader tracks is releasable.
     *
     * @return list<string>
     */
    public function keepSet(PosterGrid $grid): array
    {
        return $this->keepSetFor(array_keys($grid->visibleCards(self::OVERSCAN)));
    }

    /**
     * The keep-set shape both families share: digests held for `$keys` — grid
     * indices for the window screens, 'railId:cardId' strings for rails.
     *
     * @param iterable<array-key> $keys
     *
     * @return list<string>
     */
    public function keepSetFor(iterable $keys): array
    {
        $keep = [];
        foreach ($keys as $key) {
            if (isset($this->digestByKey[$key])) {
                $keep[] = $this->digestByKey[$key];
            }
        }

        return $keep;
    }
}
