<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Chapter;
use Phlix\Console\Api\Dto\ContinueWatchingItem;
use Phlix\Console\Api\Dto\LetterIndex;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\Dto\MediaRatings;
use Phlix\Console\Api\MediaQuery;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Caches media pages (keyed by query + paging) and the continue-watching list
 * over the {@see ApiClient} with a short TTL, and serves the library grid's
 * sparse, absolute-index range fetches via {@see ensureRange()}.
 */
final class MediaStore
{
    /** Maximum number of page entries to cache. */
    private const PAGE_CAPACITY = 2000;

    /** Maximum number of item/detail entries to cache. */
    private const ITEM_CAPACITY = 500;

    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var array<string, PromiseInterface<MediaPage>>  page key → in-flight fetch */
    private array $inFlight = [];

    /** @var LruMap<mixed> */
    private LruMap $letterIndexes;

    /** @var array<string, PromiseInterface<LetterIndex>>  cache key → in-flight fetch */
    private array $letterIndexesInFlight = [];

    /** @var LruMap<mixed> */
    private LruMap $items;

    /** @var array<string, PromiseInterface<MediaItem>>  item id → in-flight detail fetch */
    private array $itemsInFlight = [];

    /** @var LruMap<mixed> */
    private LruMap $ratings;

    /** @var array<string, PromiseInterface<MediaRatings>>  item id → in-flight ratings fetch */
    private array $ratingsInFlight = [];

    /** @var LruMap<mixed> */
    private LruMap $chapters;

    /** @var array<string, PromiseInterface<list<Chapter>>>  item id → in-flight chapters fetch */
    private array $chaptersInFlight = [];

    /** @var array{items: list<ContinueWatchingItem>, at: float}|null */
    private ?array $continue = null;

    /** @var PromiseInterface<list<ContinueWatchingItem>>|null  in-flight continue-watching fetch */
    private ?PromiseInterface $continueInFlight = null;

    /**
     * Bumped by {@see invalidate()}. A fetch captures the epoch it started under
     * and writes the caches (and clears its in-flight slot) only while that epoch
     * is still current, so a response that lands after an invalidate (for example
     * from the server the store was just switched away from) is dropped.
     */
    private int $epoch = 0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): float)|null $clock
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly float $ttl = 60.0,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->pages = LruMap::new(self::PAGE_CAPACITY);
        $this->letterIndexes = LruMap::new(self::PAGE_CAPACITY);
        $this->items = LruMap::new(self::ITEM_CAPACITY);
        $this->ratings = LruMap::new(self::ITEM_CAPACITY);
        $this->chapters = LruMap::new(self::ITEM_CAPACITY);
    }

    public function api(): ApiClient
    {
        return $this->api;
    }

    /**
     * @return PromiseInterface<MediaPage>
     */
    public function page(MediaQuery $query, bool $force = false): PromiseInterface
    {
        $key = $this->pageKey($query);
        $now = ($this->clock)();

        // Use peek() to check existence and TTL without promoting an expired entry.
        $entry = $this->pages->peek($key);
        /** @var array{page: MediaPage, at: float}|null $entry */
        if (!$force && $entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->pages->get($key);
            /** @var array{page: MediaPage, at: float} $cached */
            return resolve($cached['page']);
        }

        // Coalesce concurrent fetches of the same page so a scroll that revisits
        // an in-flight offset never doubles up the request. Drive a Deferred so
        // the guard is registered before the inner request can settle (react may
        // resolve synchronously) and cleared exactly once.
        if (isset($this->inFlight[$key])) {
            return $this->inFlight[$key];
        }

        /** @var Deferred<MediaPage> $deferred */
        $deferred = new Deferred();
        $this->inFlight[$key] = $deferred->promise();

        $epoch = $this->epoch;
        $this->api->media($query)->then(
            function (MediaPage $page) use ($key, $now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->pages->put($key, ['page' => $page, 'at' => $now]);
                    unset($this->inFlight[$key]);
                }
                $deferred->resolve($page);
            },
            function (\Throwable $error) use ($key, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->inFlight[$key]);
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    /**
     * Fetch a single item's full detail — the shaped detail endpoint, which adds
     * the signed `stream_url` + `streams` the list shape omits — TTL-cached and
     * de-duplicated like {@see page()} so the detail screen can refetch freely.
     *
     * @return PromiseInterface<MediaItem>
     */
    public function item(string $id, bool $force = false): PromiseInterface
    {
        $now = ($this->clock)();

        $entry = $this->items->peek($id);
        /** @var array{item: MediaItem, at: float}|null $entry */
        if (!$force && $entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->items->get($id);
            /** @var array{item: MediaItem, at: float} $cached */
            return resolve($cached['item']);
        }

        if (isset($this->itemsInFlight[$id])) {
            return $this->itemsInFlight[$id];
        }

        /** @var Deferred<MediaItem> $deferred */
        $deferred = new Deferred();
        $this->itemsInFlight[$id] = $deferred->promise();

        $epoch = $this->epoch;
        $this->api->mediaItem($id)->then(
            function (MediaItem $item) use ($id, $now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->items->put($id, ['item' => $item, 'at' => $now]);
                    unset($this->itemsInFlight[$id]);
                }
                $deferred->resolve($item);
            },
            function (\Throwable $error) use ($id, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->itemsInFlight[$id]);
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    /**
     * Fetch all ratings for a media item (TMDB, IMDb, user, aggregated).
     * TTL-cached and de-duplicated like {@see item()}.
     *
     * @return PromiseInterface<MediaRatings>
     */
    public function ratings(string $id, bool $force = false): PromiseInterface
    {
        $now = ($this->clock)();

        $entry = $this->ratings->peek($id);
        /** @var array{ratings: MediaRatings, at: float}|null $entry */
        if (!$force && $entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->ratings->get($id);
            /** @var array{ratings: MediaRatings, at: float} $cached */
            return resolve($cached['ratings']);
        }

        if (isset($this->ratingsInFlight[$id])) {
            return $this->ratingsInFlight[$id];
        }

        /** @var Deferred<MediaRatings> $deferred */
        $deferred = new Deferred();
        $this->ratingsInFlight[$id] = $deferred->promise();

        $epoch = $this->epoch;
        $this->api->mediaRatings($id)->then(
            function (MediaRatings $mediaRatings) use ($id, $now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->ratings->put($id, ['ratings' => $mediaRatings, 'at' => $now]);
                    unset($this->ratingsInFlight[$id]);
                }
                $deferred->resolve($mediaRatings);
            },
            function (\Throwable $error) use ($id, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->ratingsInFlight[$id]);
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    /**
     * Fetch the chapter list for a media item (movie/episode).
     * TTL-cached and de-duplicated like {@see item()}.
     *
     * @return PromiseInterface<list<Chapter>>
     */
    public function chapters(string $id, bool $force = false): PromiseInterface
    {
        $now = ($this->clock)();

        $entry = $this->chapters->peek($id);
        /** @var array{chapters: list<Chapter>, at: float}|null $entry */
        if (!$force && $entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->chapters->get($id);
            /** @var array{chapters: list<Chapter>, at: float} $cached */
            return resolve($cached['chapters']);
        }

        if (isset($this->chaptersInFlight[$id])) {
            return $this->chaptersInFlight[$id];
        }

        /** @var Deferred<list<Chapter>> $deferred */
        $deferred = new Deferred();
        $this->chaptersInFlight[$id] = $deferred->promise();

        $epoch = $this->epoch;
        $this->api->mediaChapters($id)->then(
            function (array $chapters) use ($id, $now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->chapters->put($id, ['chapters' => $chapters, 'at' => $now]);
                    unset($this->chaptersInFlight[$id]);
                }
                $deferred->resolve($chapters);
            },
            function (\Throwable $error) use ($id, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->chaptersInFlight[$id]);
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    /**
     * Fetch the page(s) covering the absolute-index window [$start, $end] and
     * resolve the items keyed by their ABSOLUTE index, plus the total. Pages are
     * TTL-cached and de-duplicated, so the grid can call this freely on scroll.
     *
     * @param MediaQuery $query  The query defining filters and page size ($limit)
     * @param int        $start  Absolute start index (inclusive)
     * @param int        $end    Absolute end index (inclusive)
     *
     * @return PromiseInterface<MediaRange>
     *
     * @note The window is inclusive of $end, so the last page to fetch is the
     *       page that CONTAINS $end itself: lastOffset = intdiv($end, $limit) *
     *       $limit. Subtracting 1 from $end before dividing under-fetched the
     *       boundary page whenever $end fell on the first index of a page.
     */
    public function ensureRange(MediaQuery $query, int $start, int $end): PromiseInterface
    {
        if ($end < 0 || $start > $end) {
            return resolve(new MediaRange([], 0));
        }

        $start = max(0, $start);
        $limit = max(1, $query->limit);
        $firstOffset = intdiv($start, $limit) * $limit;
        // $end is inclusive: the page containing index $end is the last page the
        // window needs. Computing it from $end - 1 under-fetched whenever $end
        // fell on the first index of a page (end % limit === 0), silently
        // dropping the boundary item [S-api-07 / phlix-console-api-001].
        $lastOffset = intdiv($end, $limit) * $limit;

        /** @var array<int, PromiseInterface<MediaPage>> $promises */
        $promises = [];
        for ($offset = $firstOffset; $offset <= $lastOffset; $offset += $limit) {
            $promises[$offset] = $this->page($query->withOffset($offset));
        }

        return all($promises)->then(static function (array $pages) use ($start, $end): MediaRange {
            $items = [];
            $total = 0;
            foreach ($pages as $offset => $page) {
                $total = max($total, $page->total);
                foreach ($page->items as $i => $item) {
                    $absolute = $offset + $i;
                    if ($absolute >= $start && $absolute <= $end) {
                        $items[$absolute] = $item;
                    }
                }
            }
            ksort($items);

            return new MediaRange($items, $total);
        });
    }

    /**
     * The A–Z jump index for a query's filters (paging-independent), TTL-cached.
     *
     * @return PromiseInterface<LetterIndex>
     */
    public function letterIndex(MediaQuery $query, bool $force = false): PromiseInterface
    {
        $key = $query->cacheKey();
        $now = ($this->clock)();

        $entry = $this->letterIndexes->peek($key);
        /** @var array{index: LetterIndex, at: float}|null $entry */
        if (!$force && $entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->letterIndexes->get($key);
            /** @var array{index: LetterIndex, at: float} $cached */
            return resolve($cached['index']);
        }

        if (isset($this->letterIndexesInFlight[$key])) {
            return $this->letterIndexesInFlight[$key];
        }

        /** @var Deferred<LetterIndex> $deferred */
        $deferred = new Deferred();
        $this->letterIndexesInFlight[$key] = $deferred->promise();

        $epoch = $this->epoch;
        $this->api->letterIndex($query)->then(
            function (LetterIndex $index) use ($key, $now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->letterIndexes->put($key, ['index' => $index, 'at' => $now]);
                    unset($this->letterIndexesInFlight[$key]);
                }
                $deferred->resolve($index);
            },
            function (\Throwable $error) use ($key, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->letterIndexesInFlight[$key]);
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    /**
     * @return PromiseInterface<list<ContinueWatchingItem>>
     */
    public function continueWatching(bool $force = false): PromiseInterface
    {
        $now = ($this->clock)();

        if (!$force && $this->continue !== null && ($now - $this->continue['at']) < $this->ttl) {
            return resolve($this->continue['items']);
        }

        if ($this->continueInFlight !== null) {
            return $this->continueInFlight;
        }

        /** @var Deferred<list<ContinueWatchingItem>> $deferred */
        $deferred = new Deferred();
        $this->continueInFlight = $deferred->promise();

        $epoch = $this->epoch;
        $this->api->continueWatching()->then(
            function (array $items) use ($now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->continue = ['items' => $items, 'at' => $now];
                    $this->continueInFlight = null;
                }
                $deferred->resolve($items);
            },
            function (\Throwable $error) use ($epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->continueInFlight = null;
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->pages->clear();
        $this->inFlight = [];
        $this->letterIndexes->clear();
        $this->letterIndexesInFlight = [];
        $this->items->clear();
        $this->itemsInFlight = [];
        $this->ratings->clear();
        $this->ratingsInFlight = [];
        $this->chapters->clear();
        $this->chaptersInFlight = [];
        $this->continue = null;
        $this->continueInFlight = null;
    }

    private function pageKey(MediaQuery $query): string
    {
        return $query->cacheKey() . ':' . $query->offset . ':' . $query->limit;
    }
}
