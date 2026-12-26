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
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncCache;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Caches media pages (keyed by query + paging) and the continue-watching list
 * over the {@see ApiClient} with a short TTL, and serves the library grid's
 * sparse, absolute-index range fetches via {@see ensureRange()}.
 *
 * Concurrent-fetch coalescing is driven by the shared sugar-async flight
 * ledger (finding 019, [S-api-17]): one {@see AsyncCache} handle keyed by
 * category-prefixed names ('page:', 'letter:', 'item:', 'ratings:',
 * 'chapters:', 'continue') replaces the per-category hand-rolled Deferred
 * maps. The ledger never STORES a value — every fresh-generation settle
 * preempts adoption via invalidate() inside the epoch guard, every failure
 * releases through the ledger's own identity check — so fetch() behaves as a
 * pure join-or-load slot. The epoch law below still gates the actual cache
 * writes: a settle landing after invalidate() must not write the caches of
 * the new generation.
 */
final class MediaStore
{
    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var LruMap<mixed> */
    private LruMap $letterIndexes;

    /** @var LruMap<mixed> */
    private LruMap $items;

    /** @var LruMap<mixed> */
    private LruMap $ratings;

    /** @var LruMap<mixed> */
    private LruMap $chapters;

    /** @var array{items: list<ContinueWatchingItem>, at: float}|null */
    private ?array $continue = null;

    /**
     * In-flight coalescing ledger for every fetch below (sugar-async
     * AsyncCache [S-api-17]). Keys are category-prefixed so the same item id
     * requested as a detail and as chapters never joins the wrong flight.
     */
    private readonly AsyncCache $flights;

    /**
     * Bumped by {@see invalidate()}. A fetch captures the epoch it started under
     * and writes the caches (and releases its flight slot) only while that epoch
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
        $this->clock = $clock ?? CachePolicy::monotonicClock();
        $this->pages = LruMap::new(CachePolicy::PAGE_CAPACITY);
        $this->letterIndexes = LruMap::new(CachePolicy::PAGE_CAPACITY);
        $this->items = LruMap::new(CachePolicy::ITEM_CAPACITY);
        $this->ratings = LruMap::new(CachePolicy::ITEM_CAPACITY);
        $this->chapters = LruMap::new(CachePolicy::ITEM_CAPACITY);
        // The ledger's TTL/clock never fire: adoption is always preempted
        // (see class docblock), so the value store stays empty by construction.
        $this->flights = AsyncCache::new($this->ttl, false, $this->clock);
    }

    public function api(): ApiClient
    {
        return $this->api;
    }

    /**
     * @return PromiseInterface<MediaPage>
     */
    public function page(MediaQuery $query, bool $force = false, ?string $cacheKey = null): PromiseInterface
    {
        $key = $this->pageKey($query, $cacheKey);
        $flightKey = 'page:' . $key;
        $now = ($this->clock)();

        // freshEntry(): checks TTL without promoting, and evicts an expired
        // entry the moment it is touched (see CachePolicy).
        $entry = CachePolicy::freshEntry($this->pages, $key, $now, $this->ttl, $force);
        /** @var array{page: MediaPage, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['page']);
        }

        // Coalesce concurrent fetches of the same page so a scroll that revisits
        // an in-flight offset never doubles up the request: the ledger slot is
        // begun before the request runs (react may settle synchronously) and
        // released exactly once on settle [S-api-17].
        return $this->flights->fetch($flightKey, function () use ($query, $key, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->media($query)->then(
                function (MediaPage $page) use ($key, $flightKey, $now, $epoch): MediaPage {
                    if ($epoch === $this->epoch) {
                        $this->pages->put($key, ['page' => $page, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $page;
                },
            );
        });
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
        $flightKey = 'item:' . $id;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->items, $id, $now, $this->ttl, $force);
        /** @var array{item: MediaItem, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['item']);
        }

        return $this->flights->fetch($flightKey, function () use ($id, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->mediaItem($id)->then(
                function (MediaItem $item) use ($id, $flightKey, $now, $epoch): MediaItem {
                    if ($epoch === $this->epoch) {
                        $this->items->put($id, ['item' => $item, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $item;
                },
            );
        });
    }

    /**
     * Fetch all ratings for a media item (TMDB, IMDb, user, aggregated).
     * TTL-cached and de-duplicated like {@see item()}.
     *
     * @return PromiseInterface<MediaRatings>
     */
    public function ratings(string $id, bool $force = false): PromiseInterface
    {
        $flightKey = 'ratings:' . $id;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->ratings, $id, $now, $this->ttl, $force);
        /** @var array{ratings: MediaRatings, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['ratings']);
        }

        return $this->flights->fetch($flightKey, function () use ($id, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->mediaRatings($id)->then(
                function (MediaRatings $mediaRatings) use ($id, $flightKey, $now, $epoch): MediaRatings {
                    if ($epoch === $this->epoch) {
                        $this->ratings->put($id, ['ratings' => $mediaRatings, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $mediaRatings;
                },
            );
        });
    }

    /**
     * Fetch the chapter list for a media item (movie/episode).
     * TTL-cached and de-duplicated like {@see item()}.
     *
     * @return PromiseInterface<list<Chapter>>
     */
    public function chapters(string $id, bool $force = false): PromiseInterface
    {
        $flightKey = 'chapters:' . $id;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->chapters, $id, $now, $this->ttl, $force);
        /** @var array{chapters: list<Chapter>, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['chapters']);
        }

        return $this->flights->fetch($flightKey, function () use ($id, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->mediaChapters($id)->then(
                function (array $chapters) use ($id, $flightKey, $now, $epoch): array {
                    if ($epoch === $this->epoch) {
                        $this->chapters->put($id, ['chapters' => $chapters, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $chapters;
                },
            );
        });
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
        // The limit clamp and the covering-page window math (inclusive $end,
        // fan-out capped at MAX_RANGE_PAGES) are shared through RangeWindow
        // [S-api-006 / phlix-console-api-007, phlix-console-api-024].
        $limit = RangeWindow::clampLimit($query->limit);

        // [S-api-032 / finding console-api-036] The filter key is paging-
        // independent, so every page in this window shares ONE serialization:
        // hoist it out of the loop and hand it to page(). Each withOffset()
        // clone used to re-run the identical 13-field http_build_query per
        // covering page — a ten-page window paid for it ten times.
        $cacheKey = $query->cacheKey();

        /** @var array<int, PromiseInterface<MediaPage>> $promises */
        $promises = [];
        foreach (RangeWindow::offsets($start, $end, $limit) as $offset) {
            $promises[$offset] = $this->page($query->withOffset($offset), false, $cacheKey);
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
            // No re-sort: RangeWindow::offsets() hands out ascending offsets
            // and all() keys its result by that input order rather than by
            // settle order, so the window is appended strictly ascending
            // [S-api-030 / console-api-034].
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
        $flightKey = 'letter:' . $key;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->letterIndexes, $key, $now, $this->ttl, $force);
        /** @var array{index: LetterIndex, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['index']);
        }

        return $this->flights->fetch($flightKey, function () use ($query, $key, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->letterIndex($query)->then(
                function (LetterIndex $index) use ($key, $flightKey, $now, $epoch): LetterIndex {
                    if ($epoch === $this->epoch) {
                        $this->letterIndexes->put($key, ['index' => $index, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $index;
                },
            );
        });
    }

    /**
     * @return PromiseInterface<list<ContinueWatchingItem>>
     */
    public function continueWatching(bool $force = false): PromiseInterface
    {
        $now = ($this->clock)();

        // Expire-on-touch (CachePolicy law): a stale single-slot entry is
        // dropped when read, never left resident behind a refused hit.
        if ($this->continue !== null && !CachePolicy::isFresh($now, $this->continue['at'], $this->ttl)) {
            $this->continue = null;
        }

        if (!$force && $this->continue !== null) {
            return resolve($this->continue['items']);
        }

        return $this->flights->fetch('continue', function () use ($now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->continueWatching()->then(
                function (array $items) use ($now, $epoch): array {
                    if ($epoch === $this->epoch) {
                        $this->continue = ['items' => $items, 'at' => $now];
                        $this->flights->invalidate('continue');
                    }

                    return $items;
                },
            );
        });
    }

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->pages->clear();
        $this->letterIndexes->clear();
        $this->items->clear();
        $this->ratings->clear();
        $this->chapters->clear();
        $this->continue = null;
        // Forgets every open flight slot: a fetch of the doomed generation can
        // never be joined by the new one (its own settle finds the slot gone
        // and the identity gate keeps it out of the fresh generation's way).
        $this->flights->clear();
    }

    /**
     * Flip one item's watched flag inside the caches in place of the
     * whole-store {@see invalidate()} — the watched checkmark on a single
     * title never justified dropping every cached page, letter index,
     * rating and chapter list and refetching them all
     * [review console__screens-063].
     *
     * Touches only entries that actually hold the item: cached pages, the
     * item's detail slot, and the continue-watching list. The epoch is NOT
     * bumped; it guards server-swap drops, not per-item patches. Known
     * window (accepted): a page fetch that started before the server saw the
     * toggle may settle after this patch and re-cache the old flag for that
     * one query — it self-heals at TTL or the next invalidate(), which is the
     * same staleness any cache-on-read carries, at a fraction of the cost.
     */
    public function patchWatched(string $id, bool $watched): void
    {
        foreach ($this->pages->keys() as $key) {
            $entry = $this->pages->peek($key);
            /** @var array{page: MediaPage, at: float}|null $entry */
            if ($entry === null) {
                continue;
            }
            $patched = $entry['page']->patchedWatched($id, $watched);
            if ($patched !== null) {
                $this->pages->put($key, ['page' => $patched, 'at' => $entry['at']]);
            }
        }

        $detail = $this->items->peek($id);
        /** @var array{item: MediaItem, at: float}|null $detail */
        if ($detail !== null && $detail['item']->id === $id && $detail['item']->watched !== $watched) {
            $this->items->put($id, ['item' => $detail['item']->withWatched($watched), 'at' => $detail['at']]);
        }

        if ($this->continue === null) {
            return;
        }
        $rows = $this->continue['items'];
        $changed = false;
        foreach ($rows as $index => $row) {
            if ($row->item->id === $id && $row->item->watched !== $watched) {
                $rows[$index] = new ContinueWatchingItem(
                    $row->item->withWatched($watched),
                    $row->positionTicks,
                    $row->durationTicks,
                    $row->playbackStatus,
                );
                $changed = true;
            }
        }
        if ($changed) {
            $this->continue = ['items' => $rows, 'at' => $this->continue['at']];
        }
    }

    /**
     * @param string|null $cacheKey  Precomputed filter key for the SAME query
     *                               (paging-independent); null serializes it
     *                               here. [S-api-032] ensureRange hoists the
     *                               serialization once per window.
     */
    private function pageKey(MediaQuery $query, ?string $cacheKey = null): string
    {
        return ($cacheKey ?? $query->cacheKey()) . ':' . $query->offset . ':' . $query->limit;
    }
}
