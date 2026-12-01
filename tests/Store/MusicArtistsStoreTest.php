<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MusicArtist;
use Phlix\Console\Store\MusicArtistsRange;
use Phlix\Console\Store\MusicArtistsStore;
use Phlix\Console\Tests\Support\DeferredTransport;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * Dedicated per-store suite for MusicArtistsStore [S-api-20], pinning the two
 * fixed laws the store now carries plus its paging arithmetic:
 *
 *  - the inclusive-window boundary [S-api-07 / phlix-console-api-001]: the
 *    page containing the LAST window index $end is always fetched (the old
 *    $end - 1 math dropped the boundary item whenever $end landed on a page
 *    start);
 *  - the generation-epoch law [S-api-06]: a settle that lands after
 *    invalidate() neither writes the cache nor frees the fresh generation's
 *    in-flight slot (on success OR on error);
 *  - paging happy/stale via the deferred transport: multi-page splicing,
 *    within-TTL cache hits, TTL-expiry refetch, and in-flight coalescing.
 *
 * Every response lands exactly when the test says (DeferredTransport), so the
 * stale/fresh interleavings above are hermetic. The range VO boundary legs pin
 * MusicArtistsRange at the empty and sparse-get edges.
 */
final class MusicArtistsStoreTest extends TestCase
{
    private const LIMIT = 10;

    /** Test-adjustable clock reading; the store sees every move of $clockNow. */
    private float $clockNow = 1000.0;

    /** @var \Closure(): float */
    private \Closure $clock;

    protected function setUp(): void
    {
        $this->clock = $this->readClock(...);
    }

    private function readClock(): float
    {
        return $this->clockNow;
    }

    /**
     * A page envelope whose artist names equal their ABSOLUTE index, so a
     * resolved range can be asserted positionally.
     *
     * @return array<string, mixed>
     */
    private function page(int $offset, int $count, int $total = 100, ?string $forcedName = null): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $abs = $offset + $i;
            $rows[] = ['name' => $forcedName ?? (string) $abs];
        }

        return ['artists' => $rows, 'total' => $total, 'limit' => $count, 'offset' => $offset];
    }

    private function store(DeferredTransport $transport): MusicArtistsStore
    {
        return new MusicArtistsStore(
            new ApiClient('https://srv', $transport),
            60.0,
            $this->clock,
        );
    }

    /** Record a promise's outcome on a plain object the closures mutate. */
    private function track(PromiseInterface $promise): \stdClass
    {
        $outcome = new \stdClass();
        $outcome->value = null;
        $outcome->error = null;
        $promise->then(
            static function (mixed $value) use ($outcome): void {
                $outcome->value = $value;
            },
            static function (\Throwable $error) use ($outcome): void {
                $outcome->error = $error;
            },
        );

        return $outcome;
    }

    // ------------------------------------------------------------------
    // Inclusive-window boundary [S-api-07] — red on the parent of the fix:
    // the old intdiv($end - 1, limit) math fetched only offset 0 for the
    // [9, 10] window and silently dropped item 10.
    // ------------------------------------------------------------------

    public function testWindowEndingOnPageStartFetchesTheBoundaryPage(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $caller = $this->track($store->ensureRange(self::LIMIT - 1, self::LIMIT, self::LIMIT));

        self::assertSame(2, $transport->requestCount(), 'both covering pages are requested');
        self::assertStringContainsString('/api/v1/music/artists', $transport->requests[0]['url']);
        self::assertStringContainsString('offset=0', $transport->requests[0]['url']);
        self::assertStringContainsString('offset=10', $transport->requests[1]['url']);

        $transport->respondJson(0, $this->page(0, self::LIMIT));
        $transport->respondJson(1, $this->page(self::LIMIT, self::LIMIT));

        self::assertInstanceOf(MusicArtistsRange::class, $caller->value);
        self::assertSame(
            [self::LIMIT - 1, self::LIMIT],
            array_keys($caller->value->artists),
            "the item on the next page's first index is fetched, not silently dropped",
        );
        self::assertSame('10', $caller->value->artists[10]->name);
        self::assertSame(100, $caller->value->total);
    }

    public function testWindowEndingOnPageLastIndexDoesNotOverFetch(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $caller = $this->track($store->ensureRange(0, self::LIMIT - 1, self::LIMIT));

        self::assertSame(1, $transport->requestCount(), 'a full-page window needs exactly one page');
        $transport->respondJson(0, $this->page(0, self::LIMIT));

        self::assertSame(range(0, self::LIMIT - 1), array_keys($caller->value->artists));
    }

    // ------------------------------------------------------------------
    // Guard clauses + range VO boundaries.
    // ------------------------------------------------------------------

    public function testEmptyWindowsResolveTheEmptyVoWithoutRequests(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $negativeEnd = $this->track($store->ensureRange(0, -1));
        $inverted = $this->track($store->ensureRange(3, 2));

        self::assertSame(0, $transport->requestCount(), 'a vacuous window never hits the network');
        foreach ([$negativeEnd, $inverted] as $caller) {
            self::assertInstanceOf(MusicArtistsRange::class, $caller->value);
            self::assertSame([], $caller->value->artists, 'the empty VO carries no rows');
            self::assertSame(0, $caller->value->total, 'the empty VO reports zero total');
            self::assertTrue($caller->value->isEmpty());
        }
    }

    public function testNegativeStartClampsToTheFirstPage(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $caller = $this->track($store->ensureRange(-5, 2, self::LIMIT));

        self::assertSame(1, $transport->requestCount());
        self::assertStringContainsString('offset=0', $transport->requests[0]['url']);
        $transport->respondJson(0, $this->page(0, self::LIMIT));

        self::assertSame([0, 1, 2], array_keys($caller->value->artists), 'indices below zero are clamped away');
    }

    public function testRangeVoSparseGetAtWindowBoundaries(): void
    {
        $empty = new MusicArtistsRange([], 0);
        self::assertTrue($empty->isEmpty(), 'the zero-row VO is empty');

        $sparse = new MusicArtistsRange([
            5 => MusicArtist::fromArray(['name' => '5']),
            24 => MusicArtist::fromArray(['name' => '24']),
        ], 100);
        self::assertFalse($sparse->isEmpty());
        self::assertSame([5, 24], array_keys($sparse->artists), 'the VO keeps ABSOLUTE indices, not packed offsets');
        self::assertSame('5', $sparse->artists[5]->name, 'the window-start index is directly addressable');
        self::assertSame('24', $sparse->artists[24]->name, 'the window-end index is directly addressable');
        self::assertSame(100, $sparse->total);
    }

    // ------------------------------------------------------------------
    // Paging happy/stale legs (via DeferredTransport).
    // ------------------------------------------------------------------

    public function testWideWindowSplicesMiddlePagesAndDropsOutsideRows(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $caller = $this->track($store->ensureRange(5, 24, self::LIMIT));

        self::assertSame(3, $transport->requestCount(), 'window [5,24] spans pages 0/10/20');
        foreach ([0, 10, 20] as $i => $offset) {
            self::assertStringContainsString("offset={$offset}", $transport->requests[$i]['url']);
        }

        $transport->respondJson(0, $this->page(0, self::LIMIT));
        $transport->respondJson(1, $this->page(10, self::LIMIT));
        $transport->respondJson(2, $this->page(20, self::LIMIT));

        $range = $caller->value;
        self::assertSame(range(5, 24), array_keys($range->artists), 'the window is contiguous and ksort-ed');
        self::assertSame('24', $range->artists[24]->name);
        self::assertArrayNotHasKey(4, $range->artists, 'rows before the window start are dropped');
        self::assertArrayNotHasKey(25, $range->artists, 'rows past the window end are dropped');
    }

    public function testRevisitWithinTtlIsServedFromCache(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $first = $this->track($store->ensureRange(0, 4, self::LIMIT));
        $transport->respondJson(0, $this->page(0, self::LIMIT));
        self::assertSame(range(0, 4), array_keys($first->value->artists));

        // Well inside the 60s TTL → cached, no new request.
        $this->clockNow = 1030.0;
        $second = $this->track($store->ensureRange(0, 4, self::LIMIT));
        self::assertSame(1, $transport->requestCount(), 'a within-TTL revisit never refetches');
        self::assertSame(range(0, 4), array_keys($second->value->artists), 'the cached page answers the window');
    }

    public function testStalePageRefetchesAfterTtlExpiry(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $first = $this->track($store->ensureRange(0, 0, self::LIMIT));
        $transport->respondJson(0, $this->page(0, 1, forcedName: 'First'));
        self::assertSame('First', $first->value->artists[0]->name);

        // Past the 60s TTL the entry is stale: the next window refetches.
        $this->clockNow = 1070.0;
        $second = $this->track($store->ensureRange(0, 0, self::LIMIT));
        self::assertSame(2, $transport->requestCount(), 'TTL expiry forces a fresh request');

        $transport->respondJson(1, $this->page(0, 1, forcedName: 'Second'));
        self::assertSame('Second', $second->value->artists[0]->name);
    }

    public function testConcurrentWindowsCoalesceToOneRequestPerOffset(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $first = $this->track($store->ensureRange(0, 4, self::LIMIT));
        $second = $this->track($store->ensureRange(1, 3, self::LIMIT));

        self::assertSame(1, $transport->requestCount(), 'the second window rides the in-flight page');

        $transport->respondJson(0, $this->page(0, self::LIMIT));
        self::assertSame(range(0, 4), array_keys($first->value->artists));
        self::assertSame(range(1, 3), array_keys($second->value->artists));
    }

    public function testFailedFetchClearsInFlightSoRetryRefetches(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $caller = $this->track($store->ensureRange(0, 0, self::LIMIT));
        self::assertSame(1, $transport->requestCount());

        // Reject the in-flight request; the error must reach the caller and
        // the slot must be freed so a retry can fire.
        $transport->requests[0]['deferred']->reject(new \RuntimeException('boom'));
        self::assertInstanceOf(\RuntimeException::class, $caller->error);

        $retry = $this->track($store->ensureRange(0, 0, self::LIMIT));
        self::assertSame(2, $transport->requestCount(), 'the failed slot was cleared for the retry');
        $transport->respondJson(1, $this->page(0, 1, forcedName: 'Fresh'));
        self::assertSame('Fresh', $retry->value->artists[0]->name);
    }

    // ------------------------------------------------------------------
    // Generation-epoch law [S-api-06] — red on the parent of the epoch
    // port: the pre-fix settle paths wrote the cache / freed the in-flight
    // slot unconditionally.
    // ------------------------------------------------------------------

    public function testInvalidateForcesRefetchOfTheSameWindow(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $first = $this->track($store->ensureRange(0, 0, self::LIMIT));
        $transport->respondJson(0, $this->page(0, 1, forcedName: 'First'));
        self::assertSame('First', $first->value->artists[0]->name);

        $store->invalidate();

        $second = $this->track($store->ensureRange(0, 0, self::LIMIT));
        self::assertSame(2, $transport->requestCount(), 'invalidate drops the cache so the window refetches');
        $transport->respondJson(1, $this->page(0, 1, forcedName: 'Second'));
        self::assertSame('Second', $second->value->artists[0]->name);
    }

    public function testWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $caller = $this->track($store->ensureRange(0, 0, self::LIMIT));
        $store->invalidate();
        $transport->respondJson(0, $this->page(0, 1, forcedName: 'Stale'));

        self::assertSame('Stale', $caller->value->artists[0]->name, 'the caller still settles with its response');

        $next = $this->track($store->ensureRange(0, 0, self::LIMIT));
        // Pre-fix the polluted cache would answer this instantly with Stale.
        self::assertSame(
            2,
            $transport->requestCount(),
            'the stale write was not cached, so the next window refetches',
        );
        self::assertNull($next->value, 'the refetch is genuinely in flight');
    }

    public function testStaleSettleDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $this->track($store->ensureRange(0, 0, self::LIMIT));
        $store->invalidate();
        $fresh = $this->track($store->ensureRange(0, 0, self::LIMIT));

        // The old-generation response lands: it must neither cache Stale nor
        // free the fresh generation's in-flight slot.
        $transport->respondJson(0, $this->page(0, 1, forcedName: 'Stale'));
        $coalesced = $this->track($store->ensureRange(0, 0, self::LIMIT));
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight fetch still coalesces callers');

        $transport->respondJson(1, $this->page(0, 1, forcedName: 'Fresh'));
        self::assertSame('Fresh', $fresh->value->artists[0]->name);
        self::assertSame(
            'Fresh',
            $coalesced->value->artists[0]->name,
            'the coalesced caller rides the fresh request (pre-fix it was served the polluted Stale cache)',
        );
    }

    public function testStaleErrorSettleDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = $this->store($transport);

        $old = $this->track($store->ensureRange(0, 0, self::LIMIT));
        $store->invalidate();
        $this->track($store->ensureRange(0, 0, self::LIMIT));

        // The old-generation request FAILS after the switch: rejecting its own
        // deferred is fine, but the fresh generation's slot must survive.
        $transport->requests[0]['deferred']->reject(new \RuntimeException('old server died'));
        self::assertInstanceOf(\RuntimeException::class, $old->error);

        $coalesced = $this->track($store->ensureRange(0, 0, self::LIMIT));
        self::assertSame(2, $transport->requestCount(), 'a stale error must not fork a third request');
        self::assertNull($coalesced->value, 'the coalesced caller still waits on the fresh request');
    }
}
