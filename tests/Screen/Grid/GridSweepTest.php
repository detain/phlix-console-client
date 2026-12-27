<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen\Grid;

use Phlix\Console\Screen\GridSweep;
use Phlix\Console\Ui\Chrome;
use PHPUnit\Framework\TestCase;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;

/**
 * The planner's own laws [phlix-console-screens-012]: window seeding, the
 * rewind dispatch law [phlix-console-screens-020], the failure rewind/retry
 * pair, dedup via the grid seam, generation supersession incl. the untagged
 * doctrine [phlix-console-screens-025], and the digest keep-set — keyed writes
 * that never renumber sparse indices [phlix-console-screens-027] and splices
 * that drop dead keys [phlix-console-screens-026].
 */
final class GridSweepTest extends TestCase
{
    private function grid(int $termCols = 80, int $termRows = 40, int $total = 200): PosterGrid
    {
        // 80x40 chars: columns = intdiv(80+2, 14+2) = 5, visibleRows =
        // intdiv(40+1, 9+2+1) = 3 — the protocol always views the grid through
        // fitCols/fitRows-shaped char measurements, never raw card counts.
        return GridSweep::newGrid()->withViewport($termCols, $termRows)->withReset($total);
    }

    public function testGeometryConstantsAreTheSingleSource(): void
    {
        self::assertSame(14, GridSweep::CARD_WIDTH);
        self::assertSame(9, GridSweep::POSTER_HEIGHT);
        self::assertSame(2, GridSweep::H_SPACING);
        self::assertSame(1, GridSweep::V_SPACING);
        self::assertSame(1, GridSweep::OVERSCAN);
    }

    public function testFitColsAndFitRows(): void
    {
        self::assertSame(14, GridSweep::fitCols(10)); // floor holds below one card row
        self::assertSame(46, GridSweep::fitCols(50)); // 50 - 4 border
        foreach ([10, 24, 40] as $rows) {
            self::assertSame(
                max(GridSweep::POSTER_HEIGHT + 2, Chrome::bodyHeight($rows) - 2),
                GridSweep::fitRows($rows),
            );
        }
    }

    public function testNewGridCarriesTheSharedMetrics(): void
    {
        // The seam exposes no metrics reader; construction identity is proved by
        // the viewport math the whole protocol relies on (windowEnd below).
        self::assertInstanceOf(PosterGrid::class, GridSweep::newGrid());
    }

    public function testWindowEndMath(): void
    {
        $grid = $this->grid();
        self::assertSame(5, $grid->columns());
        self::assertSame(3, $grid->visibleRows());
        // 5 cols x (3 visible rows + 1 overscan) - 1 = 19.
        self::assertSame(19, GridSweep::windowEnd($grid));
    }

    public function testStartIsUnrequestedAndGenerationless(): void
    {
        $sweep = GridSweep::start();
        self::assertSame(0, $sweep->generation());
        self::assertSame([0, -1], $sweep->requestedRange());
        self::assertSame([0, -1], $sweep->rewindTarget());
        self::assertNull($sweep->retryWindow());
        self::assertSame([], $sweep->allDigests());
    }

    public function testWithFreshWindowSeedsRequestedAndRewindTogether(): void
    {
        $sweep = GridSweep::start()->withFreshWindow($this->grid());
        self::assertSame([0, 19], $sweep->requestedRange());
        self::assertSame([0, 19], $sweep->rewindTarget());
        self::assertNull($sweep->retryWindow());
    }

    public function testWithWindowShiftsTheRewindTarget(): void
    {
        $sweep = GridSweep::start()->withFreshWindow($this->grid()); // requested [0,19]
        $moved = $sweep->withWindow(20, 39); // NEW window: rewind takes the old requested
        self::assertSame([20, 39], $moved->requestedRange());
        self::assertSame([0, 19], $moved->rewindTarget());
    }

    public function testReRequestingTheSameWindowKeepsTheRewindTarget(): void
    {
        $sweep = GridSweep::start()->withFreshWindow($this->grid())->withWindow(20, 39);
        $retry = $sweep->withWindow(20, 39); // explicit retry of the same window
        self::assertSame([20, 39], $retry->requestedRange());
        self::assertSame([0, 19], $retry->rewindTarget(), 'the law [phlix-console-screens-020/S-screens-10]: re-request must not strand the older target');
    }

    public function testRewoundAfterFailureParksTheRetryWindow(): void
    {
        $sweep = GridSweep::start()->withFreshWindow($this->grid())->withWindow(20, 39);
        $failed = $sweep->rewoundAfterFailure();
        self::assertSame([0, 19], $failed->requestedRange(), 'request falls back to the on-screen window');
        self::assertSame([0, 19], $failed->rewindTarget());
        self::assertSame([20, 39], $failed->retryWindow(), 'the failed window parks for an explicit retry');
    }

    public function testWithRetryDispatchedDropsTheParkedWindow(): void
    {
        $failed = GridSweep::start()->withFreshWindow($this->grid())->withWindow(20, 39)->rewoundAfterFailure();
        $dispatched = $failed->withRetryDispatched();
        self::assertNull($dispatched->retryWindow());
        self::assertSame($failed->requestedRange(), $dispatched->requestedRange(), 'the caller re-requests the parked window itself');
    }

    public function testNeedsFetchDedupsThroughTheGridSeam(): void
    {
        $sweep = GridSweep::start()->withFreshWindow($this->grid());
        self::assertFalse($sweep->needsFetch($this->grid()), 'no move: window already requested');
        $moved = $this->grid();
        for ($i = 0; $i < 6; $i++) {
            $moved = $moved->down();
        }
        self::assertTrue($sweep->needsFetch($moved), 'cursor left the requested window');
    }

    public function testSweepVisibleAdvancesWindowAndBatchesOnce(): void
    {
        $moved = $this->grid();
        for ($i = 0; $i < 6; $i++) {
            $moved = $moved->down();
        }
        $fetchCalls = [];
        [$sweep, $cmd] = GridSweep::start()->withFreshWindow($this->grid())->sweepVisible(
            $moved,
            function (int $start, int $end) use (&$fetchCalls): ?\Closure {
                $fetchCalls[] = [$start, $end];

                return static fn () => null;
            },
            static fn (): ?\Closure => null,
        );
        self::assertCount(1, $fetchCalls, 'exactly one window fetch');
        self::assertNotNull($cmd);
        self::assertSame($fetchCalls[0], $sweep->requestedRange(), 'the recorded window is the dispatched one');

        [$again, $cmd2] = $sweep->sweepVisible($moved, static fn (): ?\Closure => null, static fn (): ?\Closure => null);
        self::assertNull($cmd2, 'same window again: deduped, nothing to dispatch');
        self::assertSame($sweep->requestedRange(), $again->requestedRange());
    }

    public function testIsCurrentHonoursTheUntaggedDoctrine(): void
    {
        $gen2 = GridSweep::start()->nextGeneration()->nextGeneration();
        self::assertTrue($gen2->isCurrent(null), 'untagged producers are always current [phlix-console-screens-025]');
        self::assertTrue($gen2->isCurrent(2));
        self::assertFalse($gen2->isCurrent(1), 'a superseded generation must not land');
    }

    public function testNextGenerationBumpsWithoutTouchingWindows(): void
    {
        $sweep = GridSweep::start()->withFreshWindow($this->grid())->withWindow(20, 39);
        $bumped = $sweep->nextGeneration();
        self::assertSame(1, $bumped->generation());
        self::assertSame($sweep->requestedRange(), $bumped->requestedRange());
        self::assertSame($sweep->rewindTarget(), $bumped->rewindTarget());
    }

    public function testRecordDigestWritesKeyedAndSparse(): void
    {
        $sweep = GridSweep::start()
            ->recordDigest(0, 'a')
            ->recordDigest(20, 'b'); // a far index, nothing between
        self::assertSame('a', $sweep->digest(0));
        self::assertSame('b', $sweep->digest(20), 'a keyed write never renumbers sparse indices [phlix-console-screens-027]');
        self::assertSame(['a', 'b'], $sweep->allDigests());
    }

    public function testRecordDigestWithNullIsIdentity(): void
    {
        $sweep = GridSweep::start()->recordDigest(3, 'x');
        self::assertSame($sweep, $sweep->recordDigest(4, null));
    }

    public function testWithoutDigestsSplicesOnlyDeadKeys(): void
    {
        $sweep = GridSweep::start()->recordDigest(1, 'a')->recordDigest(2, 'b')->recordDigest(3, 'c');
        $trimmed = $sweep->withoutDigests([2]);
        self::assertNull($trimmed->digest(2), 'a spliced-away cell cannot keep pinning superseded art [phlix-console-screens-026]');
        self::assertSame('a', $trimmed->digest(1));
        self::assertSame('c', $trimmed->digest(3));
        self::assertSame($sweep, $sweep->withoutDigests([]), 'nothing spliced: same instance');
    }

    public function testWithoutAllDigestsClears(): void
    {
        $sweep = GridSweep::start()->recordDigest(1, 'a');
        $cleared = $sweep->withoutAllDigests();
        self::assertSame([], $cleared->allDigests());
        self::assertSame($cleared, $cleared->withoutAllDigests());
    }

    public function testKeepSetHoldsOnlyLoadedVisibleCards(): void
    {
        $grid = $this->grid(); // visible window (0,19) incl overscan
        $cards = [];
        for ($i = 0; $i < 5; $i++) {
            $cards[$i] = new PosterCard('c' . $i, 'title'); // loaded, no poster yet
        }
        $grid = $grid->withItems($cards);

        $sweep = GridSweep::start()
            ->recordDigest(0, 'd0')
            ->recordDigest(2, 'd2')
            ->recordDigest(40, 'd40'); // outside the visible window
        $keep = $sweep->keepSet($grid);
        self::assertContains('d0', $keep);
        self::assertContains('d2', $keep);
        self::assertNotContains('d40', $keep, 'off-window art is releasable');
    }

    public function testKeepSetForRailKeys(): void
    {
        $sweep = GridSweep::start()->recordDigest('r1:c2', 'x')->recordDigest('r1:c9', 'y');
        self::assertSame(['x'], $sweep->keepSetFor(['r1:c2', 'r1:missing']));
    }

    public function testFillBatchIsNullWhenNothingToLoad(): void
    {
        self::assertNull(GridSweep::fillBatch($this->grid(), static fn (PosterCard $c): bool => true, static fn (int $i): ?\Closure => null));
    }

    // ---- paged-grid eviction [phlix-console-client__screens::S-screens-003] ----

    public function testWithoutDigestsOutsideDropsPagedPastKeys(): void
    {
        $sweep = GridSweep::start()
            ->recordDigest(0, 'a')
            ->recordDigest(10, 'b')
            ->recordDigest(150, 'c'); // paged far past the start

        $kept = $sweep->withoutDigestsOutside([100, 160]);
        self::assertNull($kept->digest(0), 'a paged-past index releases its digest [S-screens-003]');
        self::assertNull($kept->digest(10));
        self::assertSame('c', $kept->digest(150), 'an index inside the window keeps its own key');
    }

    public function testWithoutDigestsOutsideKeepsRailKeys(): void
    {
        $sweep = GridSweep::start()->recordDigest('r1:c2', 'x')->recordDigest(5, 'y');

        $kept = $sweep->withoutDigestsOutside([0, 4]);
        self::assertSame(
            'x',
            $kept->digest('r1:c2'),
            'a rail key carries no absolute position, so a window cannot name it',
        );
        self::assertNull($kept->digest(5), 'an int key outside the window drops');
    }

    public function testWithoutDigestsOutsideIsIdentityOnACoveringWindow(): void
    {
        $sweep = GridSweep::start()->recordDigest(3, 'a')->recordDigest(7, 'b');

        self::assertSame($sweep, $sweep->withoutDigestsOutside([0, 100]), 'a covering window: identity no-op');
        self::assertSame($sweep, $sweep->withoutDigestsOutside([3, 7]), 'the exact span: identity no-op');
    }

    public function testWithoutDigestsOutsideEmptyWindowDropsAllIntKeys(): void
    {
        $sweep = GridSweep::start()->recordDigest(3, 'a')->recordDigest(7, 'b');

        self::assertSame([], $sweep->withoutDigestsOutside([0, -1])->allDigests(), 'an empty window drops every int key');
    }

    /**
     * The bounded-count pin the seat's acceptance asks for: page 10 times the
     * way a screen does (move, splice the new window's loaded cards, record a
     * digest for each, then run the eviction pair). Without it both maps grow
     * with every page forever; with it each stays inside the overscan window the
     * seam reports, and page-0 art is released rather than pinned.
     */
    public function testEvictOutsideWindowBoundsBothMapsAcrossAPagingBurst(): void
    {
        $grid = $this->grid(80, 40, 2000);
        $sweep = GridSweep::start()->withFreshWindow($grid);

        for ($page = 0; $page < 10; $page++) {
            $grid = $grid->pageDown();
            [$start, $end] = $grid->visibleRange(GridSweep::OVERSCAN);
            $cards = [];
            for ($i = $start; $i <= $end; $i++) {
                $cards[$i] = new PosterCard((string) $i, 'title');
            }
            $grid = $grid->withItems($cards);
            foreach (array_keys($cards) as $i) {
                $sweep = $sweep->recordDigest($i, 'd' . $i);
            }
            [$sweep, $grid] = $sweep->evictOutsideWindow($grid);
        }

        [$start, $end] = $grid->visibleRange(GridSweep::OVERSCAN);
        $span = $end - $start + 1;

        self::assertLessThanOrEqual($span, $grid->loadedCount(), 'the item map is pruned to the visible window');
        self::assertLessThanOrEqual($span, count($sweep->allDigests()), 'the digest keyset follows the item map');
        self::assertGreaterThan($span, $end, 'the burst paged far from the start, so the bound is real');
        self::assertNull($sweep->digest(0), 'page-0 art is evicted, not pinned forever');
    }
}
