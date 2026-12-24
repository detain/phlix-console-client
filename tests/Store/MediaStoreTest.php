<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\ContinueWatchingItem;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class MediaStoreTest extends TestCase
{
    private function mediaResponse(string $id): array
    {
        return ['items' => [['id' => $id, 'name' => 'Item ' . $id, 'type' => 'movie']], 'total' => 1, 'limit' => 18, 'offset' => 0];
    }

    public function testPageCachesPerQueryWithinTtl(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $transport = (new FakeTransport())
            ->json(200, $this->mediaResponse('a'))
            ->json(200, $this->mediaResponse('b'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, $clock);
        $query = MediaQuery::forLibrary('lib-1', limit: 18);

        $first = $this->await($store->page($query));
        self::assertInstanceOf(MediaPage::class, $first);
        self::assertSame(1, $transport->requestCount());

        // Same query within TTL → cache.
        $now = 1030.0;
        $this->await($store->page($query));
        self::assertSame(1, $transport->requestCount(), 'cached');

        // A different library is a different cache key → fetch.
        $this->await($store->page(MediaQuery::forLibrary('lib-2', limit: 18)));
        self::assertSame(2, $transport->requestCount());
    }

    public function testDifferentOffsetIsADifferentCacheEntry(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->mediaResponse('a'))
            ->json(200, $this->mediaResponse('b'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib-1', limit: 18);

        $this->await($store->page($query));
        $this->await($store->page($query->withOffset(18)));

        self::assertSame(2, $transport->requestCount(), 'pages of the same query are cached separately');
    }

    public function testContinueWatchingCachesAndInvalidate(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $transport = (new FakeTransport())
            ->json(200, ['items' => [['media_item_id' => 'm1', 'name' => 'Show', 'position_ticks' => 5, 'duration_ticks' => 10]]])
            ->json(200, ['items' => []]);
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, $clock);

        $items = $this->await($store->continueWatching());
        self::assertContainsOnlyInstancesOf(ContinueWatchingItem::class, $items);
        self::assertSame(1, $transport->requestCount());

        $now = 1010.0;
        $this->await($store->continueWatching());
        self::assertSame(1, $transport->requestCount(), 'cached within TTL');

        $store->invalidate();
        $this->await($store->continueWatching());
        self::assertSame(2, $transport->requestCount(), 'invalidate forces a refetch');
    }

    /**
     * Pin (acceptance): an expired continue-watching slot is not resident after
     * a read touch — the single-slot leg of the CachePolicy expire-on-touch law.
     * The transport hangs every request, so the only way the seeded slot can
     * disappear is the expire-on-touch nulling in continueWatching(); a
     * refuse-but-keep implementation (stale hit refused, entry left resident)
     * fails this assertion.
     */
    public function testExpiredContinueSlotIsNotResidentAfterAStoreRead(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $store = new MediaStore(
            new ApiClient('https://srv', (new FakeTransport())->pending()),
            60.0,
            $clock,
        );

        $items = [ContinueWatchingItem::fromArray([
            'media_item_id' => 'm1',
            'name' => 'Show',
            'position_ticks' => 5,
            'duration_ticks' => 10,
        ])];
        (new \ReflectionProperty(MediaStore::class, 'continue'))->setValue($store, ['items' => $items, 'at' => 1000.0]);

        $now = 1000.0 + 60.0;
        $store->continueWatching();

        self::assertNull(
            (new \ReflectionProperty(MediaStore::class, 'continue'))->getValue($store),
            'the expired slot was dropped on the read touch',
        );
    }

    /** A `/media` page response with items whose id == their absolute index. */
    private function pageResponse(int $offset, int $count, int $total, int $limit): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = ['id' => (string) ($offset + $i), 'name' => 'Item ' . ($offset + $i), 'type' => 'movie'];
        }

        return ['items' => $items, 'total' => $total, 'offset' => $offset, 'limit' => $limit];
    }

    public function testEnsureRangeFetchesCoveringPagesAndSplicesAtAbsoluteIndex(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(10, 10, 50, 10))
            ->json(200, $this->pageResponse(20, 10, 50, 10));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 10);

        $range = $this->await($store->ensureRange($query, 12, 23));

        self::assertInstanceOf(MediaRange::class, $range);
        self::assertSame(50, $range->total);
        self::assertSame(range(12, 23), array_keys($range->items), 'items keyed by absolute index, clipped to the window');
        self::assertSame('12', $range->items[12]->id);
        self::assertSame('23', $range->items[23]->id);
        self::assertSame(2, $transport->requestCount(), 'two covering pages fetched');
        self::assertStringContainsString('offset=10', $transport->requestAt(0)['url']);
        self::assertStringContainsString('offset=20', $transport->requestAt(1)['url']);
    }

    public function testEnsureRangeWithinASinglePage(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 10, 50, 10));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $range = $this->await($store->ensureRange(MediaQuery::forLibrary('lib', limit: 10), 2, 5));

        self::assertSame([2, 3, 4, 5], array_keys($range->items));
        self::assertSame(1, $transport->requestCount());
    }

    public function testEnsureRangeEmptyWindowFetchesNothing(): void
    {
        $transport = new FakeTransport();
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        // An empty grid reports visibleRange() === [0, -1].
        $range = $this->await($store->ensureRange(MediaQuery::forLibrary('lib', limit: 10), 0, -1));

        self::assertTrue($range->isEmpty());
        self::assertSame(0, $transport->requestCount(), 'no fetch for an empty window');
    }

    public function testEnsureRangeReusesCachedPages(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 10, 50, 10))
            ->json(200, $this->pageResponse(10, 10, 50, 10));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 10);

        $this->await($store->ensureRange($query, 0, 5));   // fetches page@0
        $this->await($store->ensureRange($query, 8, 12));  // page@0 cached → only page@10

        self::assertSame(2, $transport->requestCount(), 'page@0 reused from cache');
    }

    /**
     * Regression test: ensureRange must fetch ALL pages covering a multi-page window.
     *
     * When limit=50 and the window [25, 74] spans two pages (items 25-49 on page 0,
     * items 50-74 on page 50), the bug was using `lastOffset = intdiv($lastOffset, $limit) * $limit`
     * directly instead of computing `windowEnd = max($lastOffset, $lastOffset - 1)` first.
     * This caused `lastOffset` to be calculated from $lastOffset (the raw $lastOffset param)
     * rather than the properly adjusted window end, resulting in under-fetching.
     */
    public function testEnsureRangeFetchesAllPagesForMultiPageWindow(): void
    {
        // Window [25, 74] with limit 50: page@0 covers 0-49, page@50 covers 50-99.
        // Both pages are needed to satisfy the window.
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->pageResponse(50, 50, 200, 50));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 50);

        $range = $this->await($store->ensureRange($query, 25, 74));

        self::assertSame(range(25, 74), array_keys($range->items));
        self::assertSame(2, $transport->requestCount(), 'both covering pages fetched');
        self::assertStringContainsString('offset=0', $transport->requestAt(0)['url']);
        self::assertStringContainsString('offset=50', $transport->requestAt(1)['url']);
    }

    /**
     * [S-api-032 / finding console-api-036] The filter key is paging-
     * independent, so one ensureRange window must serialize it ONCE: the
     * counter seam pins that a three-page window pays one http_build_query,
     * not three. The fallback leg pins that a direct page() call (no hoisted
     * key) still serializes exactly once — the hoist must not zero out the
     * single-fetch path.
     */
    public function testEnsureRangeSerializesCacheKeyOncePerWindow(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 10, 100, 10))
            ->json(200, $this->pageResponse(10, 10, 100, 10))
            ->json(200, $this->pageResponse(20, 10, 100, 10));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 10);

        $before = MediaQuery::keySerializationCount();
        $range = $this->await($store->ensureRange($query, 0, 25));

        self::assertCount(26, $range->items, 'window [0,25] splices 26 items from 3 pages');
        self::assertSame(3, $transport->requestCount(), 'three covering pages fetched');
        self::assertSame(
            1,
            MediaQuery::keySerializationCount() - $before,
            'the paging-independent key is serialized once for the whole window, not once per page',
        );

        // Fallback leg: a direct page() fetch with no hoisted key serializes once.
        $transport->json(200, $this->pageResponse(30, 10, 100, 10));
        $before = MediaQuery::keySerializationCount();
        $this->await($store->page($query->withOffset(30)));
        self::assertSame(
            1,
            MediaQuery::keySerializationCount() - $before,
            'page() without a hoisted key still serializes exactly once',
        );
    }

    /**
     * Single item at the start of a page boundary: item 50 is the first item on page 50.
     * Verifies that requesting a single item at a page boundary correctly fetches
     * only the covering page.
     */
    public function testEnsureRangeSingleItemAtPageBoundary(): void
    {
        // Item 50 is at offset 50 (first item of page 50, limit 50).
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(50, 50, 200, 50));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 50);

        $range = $this->await($store->ensureRange($query, 50, 50));

        self::assertSame([50], array_keys($range->items));
        self::assertSame(1, $transport->requestCount(), 'only the covering page at offset 50 fetched');
        self::assertStringContainsString('offset=50', $transport->requestAt(0)['url']);
    }

    /**
     * Edge case: start == end (single item in the middle of a page).
     * This verifies the window calculation handles the degenerate case correctly.
     */
    public function testEnsureRangeSingleItemSameStartAndEnd(): void
    {
        // Item 27 is on page 0 (limit 50).
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 50);

        $range = $this->await($store->ensureRange($query, 27, 27));

        self::assertSame([27], array_keys($range->items));
        self::assertSame(1, $transport->requestCount(), 'single page fetched for single item');
        self::assertStringContainsString('offset=0', $transport->requestAt(0)['url']);
    }

    /**
     * [S-api-07] The window is INCLUSIVE of $end, so a window of
     * [limit-1, limit] must fetch the page containing item `limit` — the
     * boundary where $end is the first index of the next page. The old
     * $end - 1 window calculation under-fetched here and dropped the item.
     */
    public function testEnsureRangeBoundaryWindowFetchesItemOnPageStart(): void
    {
        // limit=10: window [9, 10] spans page@0 (items 0-9) AND page@10 (items 10-19).
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 10, 50, 10))
            ->json(200, $this->pageResponse(10, 10, 50, 10));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 10);

        $range = $this->await($store->ensureRange($query, 9, 10));

        self::assertSame([9, 10], array_keys($range->items), 'inclusive window covers the page-start boundary item');
        self::assertSame('10', $range->items[10]->id, 'item at index `limit` is fetched, not silently dropped');
        self::assertSame(2, $transport->requestCount(), 'both covering pages fetched');
        self::assertStringContainsString('offset=0', $transport->requestAt(0)['url']);
        self::assertStringContainsString('offset=10', $transport->requestAt(1)['url']);
    }

    public function testConcurrentPageFetchesAreDeduplicated(): void
    {
        $transport = (new FakeTransport())->pending();
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 10);

        $first = $store->page($query);
        $second = $store->page($query);

        self::assertSame($first, $second, 'a concurrent fetch of the same page shares the in-flight promise');
        self::assertSame(1, $transport->requestCount(), 'only one underlying request');
    }

    public function testFailedPageClearsInFlightSoARetryRefetches(): void
    {
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('boom'))
            ->json(200, $this->pageResponse(0, 1, 1, 10));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib', limit: 10);

        $error = null;
        try {
            $this->await($store->page($query));
        } catch (\Throwable $e) {
            $error = $e;
        }
        self::assertNotNull($error, 'first fetch rejects');

        $page = $this->await($store->page($query));
        self::assertInstanceOf(MediaPage::class, $page, 'retry succeeds because in-flight was cleared');
        self::assertSame(2, $transport->requestCount());
    }

    public function testLetterIndexCachesWithinTtlAndInvalidates(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $transport = (new FakeTransport())
            ->json(200, ['letters' => [['letter' => 'A', 'offset' => 0, 'count' => 3]], 'total' => 3])
            ->json(200, ['letters' => [], 'total' => 0]);
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, $clock);
        $query = MediaQuery::forLibrary('lib');

        $first = $this->await($store->letterIndex($query));
        self::assertSame(3, $first->total);
        self::assertSame(1, $transport->requestCount());

        $now = 1030.0;
        $this->await($store->letterIndex($query));
        self::assertSame(1, $transport->requestCount(), 'cached within TTL');

        $store->invalidate();
        $this->await($store->letterIndex($query));
        self::assertSame(2, $transport->requestCount(), 'invalidate forces a refetch');
    }

    public function testConcurrentLetterIndexFetchesAreDeduplicated(): void
    {
        $transport = (new FakeTransport())->pending();
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib');

        $first = $store->letterIndex($query);
        $second = $store->letterIndex($query);

        self::assertSame($first, $second, 'a concurrent fetch of the same letter index shares the in-flight promise');
        self::assertSame(1, $transport->requestCount(), 'only one underlying request');
    }

    public function testLetterIndexFetchesUseNewRequestAfterRejection(): void
    {
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('boom'))
            ->json(200, ['letters' => [['letter' => 'A', 'offset' => 0, 'count' => 3]], 'total' => 3]);
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib');

        $error = null;
        try {
            $this->await($store->letterIndex($query));
        } catch (\Throwable $e) {
            $error = $e;
        }
        self::assertNotNull($error, 'first fetch rejects');

        $result = $this->await($store->letterIndex($query));
        self::assertNotNull($result, 'retry succeeds because in-flight was cleared');
        self::assertSame(2, $transport->requestCount());
    }

    public function testConcurrentContinueWatchingFetchesAreDeduplicated(): void
    {
        $transport = (new FakeTransport())->pending();
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $first = $store->continueWatching();
        $second = $store->continueWatching();

        self::assertSame($first, $second, 'a concurrent fetch of continue watching shares the in-flight promise');
        self::assertSame(1, $transport->requestCount(), 'only one underlying request');
    }

    /** The single-item detail envelope: `{ "item": { … } }`. */
    private function itemResponse(string $id, string $type = 'movie'): array
    {
        return ['item' => [
            'id' => $id,
            'name' => 'Item ' . $id,
            'type' => $type,
            'overview' => 'A synopsis.',
            'stream_url' => 'https://srv/media/' . $id . '/stream?sig=abc',
        ]];
    }

    public function testItemFetchesShapesAndCachesWithinTtl(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $transport = (new FakeTransport())
            ->json(200, $this->itemResponse('m1'))
            ->json(200, $this->itemResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, $clock);

        $item = $this->await($store->item('m1'));
        self::assertInstanceOf(MediaItem::class, $item);
        self::assertSame('m1', $item->id);
        self::assertSame('A synopsis.', $item->overview);
        self::assertSame('https://srv/media/m1/stream?sig=abc', $item->streamUrl, 'detail carries the signed stream url');
        self::assertSame(1, $transport->requestCount());
        self::assertStringContainsString('/api/v1/media/m1', $transport->requestAt(0)['url']);

        // Same id within TTL → cache, no second request.
        $now = 1030.0;
        $this->await($store->item('m1'));
        self::assertSame(1, $transport->requestCount(), 'cached within TTL');

        // Past the TTL → refetch.
        $now = 1070.0;
        $this->await($store->item('m1'));
        self::assertSame(2, $transport->requestCount(), 'refetched after TTL expiry');
    }

    public function testItemForceBypassesTheCache(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->itemResponse('m1'))
            ->json(200, $this->itemResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $this->await($store->item('m1'));
        $this->await($store->item('m1', force: true));

        self::assertSame(2, $transport->requestCount(), 'force refetches even within TTL');
    }

    public function testItemCachesPerId(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->itemResponse('m1'))
            ->json(200, $this->itemResponse('m2'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $a = $this->await($store->item('m1'));
        $b = $this->await($store->item('m2'));

        self::assertSame('m1', $a->id);
        self::assertSame('m2', $b->id);
        self::assertSame(2, $transport->requestCount(), 'a different id is a different cache entry');
    }

    public function testConcurrentItemFetchesAreDeduplicated(): void
    {
        $transport = (new FakeTransport())->pending();
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $first = $store->item('m1');
        $second = $store->item('m1');

        self::assertSame($first, $second, 'a concurrent fetch of the same item shares the in-flight promise');
        self::assertSame(1, $transport->requestCount(), 'only one underlying request');
    }

    public function testFailedItemClearsInFlightSoARetryRefetches(): void
    {
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('boom'))
            ->json(200, $this->itemResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $error = null;
        try {
            $this->await($store->item('m1'));
        } catch (\Throwable $e) {
            $error = $e;
        }
        self::assertNotNull($error, 'first fetch rejects');

        $item = $this->await($store->item('m1'));
        self::assertInstanceOf(MediaItem::class, $item, 'retry succeeds because in-flight was cleared');
        self::assertSame(2, $transport->requestCount());
    }

    public function testInvalidateDropsCachedItems(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->itemResponse('m1'))
            ->json(200, $this->itemResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $this->await($store->item('m1'));
        $store->invalidate();
        $this->await($store->item('m1'));

        self::assertSame(2, $transport->requestCount(), 'invalidate forces a refetch');
    }

    // ---- ratings -----------------------------------------------------------

    private function ratingsResponse(string $id): array
    {
        return [
            'item_id' => $id,
            'ratings' => [
                ['source' => 'tmdb', 'type' => 'critic', 'value' => 8.5],
                ['source' => 'user', 'type' => 'user', 'value' => 9.0],
            ],
            'aggregate_score' => 8.75,
        ];
    }

    public function testRatingsCachesWithinTtl(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $transport = (new FakeTransport())
            ->json(200, $this->ratingsResponse('m1'))
            ->json(200, $this->ratingsResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, $clock);

        $first = $this->await($store->ratings('m1'));
        self::assertSame(1, $transport->requestCount());

        $now = 1030.0;
        $this->await($store->ratings('m1'));
        self::assertSame(1, $transport->requestCount(), 'cached within TTL');
    }

    public function testRatingsForceBypassesCache(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->ratingsResponse('m1'))
            ->json(200, $this->ratingsResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $this->await($store->ratings('m1'));
        $this->await($store->ratings('m1', force: true));

        self::assertSame(2, $transport->requestCount(), 'force refetches even within TTL');
    }

    public function testRatingsCachesPerId(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->ratingsResponse('m1'))
            ->json(200, $this->ratingsResponse('m2'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $a = $this->await($store->ratings('m1'));
        $b = $this->await($store->ratings('m2'));

        self::assertNotSame($a, $b);
        self::assertSame(2, $transport->requestCount(), 'a different id is a different cache entry');
    }

    public function testConcurrentRatingsFetchesAreDeduplicated(): void
    {
        $transport = (new FakeTransport())->pending();
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $first = $store->ratings('m1');
        $second = $store->ratings('m1');

        self::assertSame($first, $second, 'a concurrent fetch of the same item shares the in-flight promise');
        self::assertSame(1, $transport->requestCount());
    }

    public function testFailedRatingsClearsInFlightSoARetryRefetches(): void
    {
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('boom'))
            ->json(200, $this->ratingsResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $error = null;
        try {
            $this->await($store->ratings('m1'));
        } catch (\Throwable $e) {
            $error = $e;
        }
        self::assertNotNull($error, 'first fetch rejects');

        $ratings = $this->await($store->ratings('m1'));
        self::assertNotNull($ratings, 'retry succeeds because in-flight was cleared');
        self::assertSame(2, $transport->requestCount());
    }

    // ---- chapters ----------------------------------------------------------

    private function chaptersResponse(): array
    {
        return [
            'chapters' => [
                ['start_seconds' => 0.0, 'end_seconds' => 300.0, 'title' => 'Chapter 1'],
                ['start_seconds' => 300.0, 'end_seconds' => 600.0, 'title' => 'Chapter 2'],
            ],
        ];
    }

    public function testChaptersCachesWithinTtl(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $transport = (new FakeTransport())
            ->json(200, $this->chaptersResponse())
            ->json(200, $this->chaptersResponse());
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, $clock);

        $first = $this->await($store->chapters('m1'));
        self::assertCount(2, $first);
        self::assertSame(1, $transport->requestCount());

        $now = 1030.0;
        $this->await($store->chapters('m1'));
        self::assertSame(1, $transport->requestCount(), 'cached within TTL');
    }

    public function testChaptersForceBypassesCache(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->chaptersResponse())
            ->json(200, $this->chaptersResponse());
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $this->await($store->chapters('m1'));
        $this->await($store->chapters('m1', force: true));

        self::assertSame(2, $transport->requestCount(), 'force refetches even within TTL');
    }

    public function testChaptersCachesPerId(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->chaptersResponse())
            ->json(200, $this->chaptersResponse());
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $a = $this->await($store->chapters('m1'));
        $b = $this->await($store->chapters('m2'));

        self::assertNotSame($a, $b);
        self::assertSame(2, $transport->requestCount(), 'a different id is a different cache entry');
    }

    public function testConcurrentChaptersFetchesAreDeduplicated(): void
    {
        $transport = (new FakeTransport())->pending();
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $first = $store->chapters('m1');
        $second = $store->chapters('m1');

        self::assertSame($first, $second, 'a concurrent fetch of the same item shares the in-flight promise');
        self::assertSame(1, $transport->requestCount());
    }

    public function testFailedChaptersClearsInFlightSoARetryRefetches(): void
    {
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('boom'))
            ->json(200, $this->chaptersResponse());
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $error = null;
        try {
            $this->await($store->chapters('m1'));
        } catch (\Throwable $e) {
            $error = $e;
        }
        self::assertNotNull($error, 'first fetch rejects');

        $chapters = $this->await($store->chapters('m1'));
        self::assertNotNull($chapters, 'retry succeeds because in-flight was cleared');
        self::assertCount(2, $chapters);
        self::assertSame(2, $transport->requestCount());
    }

    public function testInvalidateDropsCachedRatings(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->ratingsResponse('m1'))
            ->json(200, $this->ratingsResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $this->await($store->ratings('m1'));
        $store->invalidate();
        $this->await($store->ratings('m1'));

        self::assertSame(2, $transport->requestCount(), 'invalidate forces a refetch');
    }

    public function testInvalidateDropsCachedChapters(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->chaptersResponse())
            ->json(200, $this->chaptersResponse());
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $this->await($store->chapters('m1'));
        $store->invalidate();
        $this->await($store->chapters('m1'));

        self::assertSame(2, $transport->requestCount(), 'invalidate forces a refetch');
    }

    /**
     * Pin [phlix-console-screens-063]: patchWatched flips the toggled item
     * inside every cached page that holds it and evicts NOTHING — the old
     * whole-store invalidate() made the next page() refetch (requestCount
     * would rise), so this pin has teeth against the old behavior.
     */
    public function testPatchWatchedUpdatesCachedPageItemWithoutDroppingCache(): void
    {
        $pageRows = static fn (array $ids): array => [
            'items' => array_map(
                static fn (string $id): array => ['id' => $id, 'name' => 'Item ' . $id, 'type' => 'movie'],
                $ids,
            ),
            'total' => 3,
            'limit' => 18,
            'offset' => 0,
        ];
        $transport = (new FakeTransport())
            ->json(200, $pageRows(['m1', 'm2']))
            ->json(200, $pageRows(['m3']));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);
        $query = MediaQuery::forLibrary('lib-1', limit: 18);

        $this->await($store->page($query));
        $this->await($store->page($query->withOffset(18)));
        self::assertSame(2, $transport->requestCount());

        $store->patchWatched('m1', true);

        $page = $this->await($store->page($query));
        self::assertSame(2, $transport->requestCount(), 'patched page stays cached — no refetch');
        self::assertTrue($page->items[0]->watched, 'the toggled item carries the new flag');
        self::assertFalse($page->items[1]->watched, 'sibling items in the same page are untouched');

        $otherPage = $this->await($store->page($query->withOffset(18)));
        self::assertSame(2, $transport->requestCount(), 'a page without the item is never disturbed');
        self::assertFalse($otherPage->items[0]->watched);
    }

    public function testPatchWatchedUpdatesCachedDetailItem(): void
    {
        $transport = (new FakeTransport())->json(200, $this->itemResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $before = $this->await($store->item('m1'));
        self::assertFalse($before->watched);

        $store->patchWatched('m1', true);

        $after = $this->await($store->item('m1'));
        self::assertSame(1, $transport->requestCount(), 'detail slot is patched, not evicted');
        self::assertTrue($after->watched);
        self::assertSame('A synopsis.', $after->overview, 'every other field carried forward');
    }

    public function testPatchWatchedUpdatesContinueWatchingRow(): void
    {
        $store = new MediaStore(
            new ApiClient('https://srv', (new FakeTransport())->pending()),
            60.0,
            static fn (): float => 1000.0,
        );
        $rows = [
            ContinueWatchingItem::fromArray([
                'media_item_id' => 'm1',
                'name' => 'Show',
                'position_ticks' => 5,
                'duration_ticks' => 10,
            ]),
            ContinueWatchingItem::fromArray([
                'media_item_id' => 'm2',
                'name' => 'Other',
                'position_ticks' => 7,
                'duration_ticks' => 9,
            ]),
        ];
        (new \ReflectionProperty(MediaStore::class, 'continue'))->setValue($store, ['items' => $rows, 'at' => 1000.0]);

        $store->patchWatched('m1', true);

        /** @var array{items: list<ContinueWatchingItem>, at: float} $slot */
        $slot = (new \ReflectionProperty(MediaStore::class, 'continue'))->getValue($store);
        self::assertTrue($slot['items'][0]->item->watched, 'the matching row is patched');
        self::assertSame(5, $slot['items'][0]->positionTicks, 'ticks and status survive the rebuild');
        self::assertSame(10, $slot['items'][0]->durationTicks);
        self::assertFalse($slot['items'][1]->item->watched, 'non-matching rows are untouched');
    }

    public function testPatchWatchedIsANoOpForUncachedItems(): void
    {
        $transport = (new FakeTransport())->json(200, $this->mediaResponse('m1'));
        $store = new MediaStore(new ApiClient('https://srv', $transport), 60.0, static fn (): float => 1000.0);

        $this->await($store->page(MediaQuery::forLibrary('lib-1', limit: 18)));

        $store->patchWatched('nope', true);
        $store->patchWatched('m1', false); // already watched=false — no change to apply

        $page = $this->await($store->page(MediaQuery::forLibrary('lib-1', limit: 18)));
        self::assertSame(1, $transport->requestCount(), 'a patch that matches nothing never invalidates');
        self::assertFalse($page->items[0]->watched);
    }

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($v) use (&$state): void {
                $state['value'] = $v;
                $state['done'] = true;
                Loop::stop();
            },
            function ($e) use (&$state): void {
                $state['error'] = $e;
                $state['done'] = true;
                Loop::stop();
            },
        );
        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }
        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }
}
