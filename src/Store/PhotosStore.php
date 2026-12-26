<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Photo;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Api\Dto\PhotoAlbumPage;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncCache;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Caches photo album pages over the {@see ApiClient} with a short TTL,
 * de-duplicating concurrent fetches. Pages are keyed by libraryId+offset so
 * scrolling to a previously-visited region never re-fetches. The screen uses
 * {@see ensureRange()} to fetch only the visible window (plus overscan), so
 * even a large library scrolls smoothly.
 *
 * Also caches single photo details via {@see photo()}.
 *
 * Concurrent-fetch coalescing is driven by the shared sugar-async flight
 * ledger (finding 019, [S-api-17]): one {@see AsyncCache} handle keyed by
 * category-prefixed names ('page:', 'albums:', 'albums-force:', 'photo:')
 * replaces the four hand-rolled Deferred maps. The ledger never STORES a
 * value — every fresh-epoch settle preempts adoption via invalidate() inside
 * the epoch guard, every failure releases through the ledger's own identity
 * check — so fetch() behaves as a pure join-or-load slot. The epoch law
 * still gates the actual cache writes: a settle landing after invalidate()
 * must not write the new generation's caches.
 */
final class PhotosStore
{
    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var LruMap<mixed> */
    private LruMap $photos;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * In-flight coalescing ledger for the page, album-list, forced-album and
     * photo-detail fetches (sugar-async AsyncCache [S-api-17]). Keys are
     * category-prefixed so an album-chain slot never joins a page flight.
     */
    private readonly AsyncCache $flights;

    /**
     * Bumped by {@see invalidate()}. A fetch captures the epoch it started under
     * and writes the caches (and releases its flight slot) only while that epoch
     * is still current, so a response that lands after an invalidate (for example
     * from the server the store was just switched away from) is dropped.
     */
    private int $epoch = 0;

    private const DEFAULT_LIMIT = 100;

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
        $this->photos = LruMap::new(CachePolicy::ITEM_CAPACITY);
        // The ledger's TTL/clock never fire: adoption is always preempted
        // (see class docblock), so the value store stays empty by construction.
        $this->flights = AsyncCache::new($this->ttl, false, $this->clock);
    }

    /**
     * Fetch the page(s) covering the absolute-index window [$start, $end] for a
     * library and resolve the albums keyed by their ABSOLUTE index, plus the
     * total. Pages are cached and de-duplicated so a scroll that revisits an
     * in-flight offset never doubles the request.
     *
     * @return PromiseInterface<PhotoRange>
     */
    public function ensureRange(string $libraryId, int $start, int $end, int $limit = self::DEFAULT_LIMIT): PromiseInterface
    {
        if ($end < 0 || $start > $end) {
            return resolve(new PhotoRange([], 0));
        }

        $start = max(0, $start);
        // The limit clamp and the covering-page window math (inclusive $end,
        // fan-out capped at MAX_RANGE_PAGES) are shared through RangeWindow
        // [S-api-006 / phlix-console-api-007, phlix-console-api-024].
        $limit = RangeWindow::clampLimit($limit);

        /** @var array<int, PromiseInterface<PhotoAlbumPage>> $promises */
        $promises = [];
        foreach (RangeWindow::offsets($start, $end, $limit) as $offset) {
            $promises[$offset] = $this->page($libraryId, $offset, $limit);
        }

        return all($promises)->then(static function (array $pages) use ($start, $end): PhotoRange {
            $albums = [];
            $total = 0;
            foreach ($pages as $offset => $page) {
                $total = max($total, $page->total);
                foreach ($page->albums as $i => $album) {
                    $absolute = $offset + $i;
                    if ($absolute >= $start && $absolute <= $end) {
                        $albums[$absolute] = $album;
                    }
                }
            }
            // No re-sort: RangeWindow::offsets() hands out ascending offsets
            // and all() keys its result by that input order rather than by
            // settle order, so the window is appended strictly ascending
            // [S-api-030 / console-api-034].

            return new PhotoRange($albums, $total);
        });
    }

    /**
     * Fetch the first page of albums for a library, returning just the albums list.
     * Concurrent calls for the same library are deduplicated.
     *
     * @return PromiseInterface<list<PhotoAlbum>>
     */
    public function albums(string $libraryId, bool $force = false): PromiseInterface
    {
        if ($force) {
            return $this->albumsForce($libraryId);
        }

        $flightKey = 'albums:' . $libraryId;

        // The chain slot rides on page()'s own flight (the page fetch below
        // joins an in-flight page rather than doubling it); the release and
        // the map happen in the ledger loader's success arm, epoch-guarded so
        // a settle that lands after an invalidate never frees a fresh
        // generation's slot [S-api-17].
        return $this->flights->fetch($flightKey, function () use ($libraryId, $flightKey): PromiseInterface {
            $epoch = $this->epoch;

            return $this->page($libraryId, 0, self::DEFAULT_LIMIT)->then(
                function (PhotoAlbumPage $page) use ($flightKey, $epoch): array {
                    if ($epoch === $this->epoch) {
                        $this->flights->invalidate($flightKey);
                    }

                    return $page->albums;
                },
            );
        });
    }

    /**
     * Bypass the cache and force-fetch the first page of albums for a library.
     * Concurrent calls for the same library are still deduplicated.
     *
     * @return PromiseInterface<list<PhotoAlbum>>
     */
    private function albumsForce(string $libraryId): PromiseInterface
    {
        $flightKey = 'albums-force:' . $libraryId;

        return $this->flights->fetch($flightKey, function () use ($libraryId, $flightKey): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->photoAlbums($libraryId, self::DEFAULT_LIMIT, 0)->then(
                function (PhotoAlbumPage $page) use ($flightKey, $epoch): array {
                    // Forced fetches never write the page cache — the slot
                    // release alone is epoch-guarded.
                    if ($epoch === $this->epoch) {
                        $this->flights->invalidate($flightKey);
                    }

                    return $page->albums;
                },
            );
        });
    }

    /**
     * @return PromiseInterface<PhotoAlbumPage>
     */
    private function page(string $libraryId, int $offset, int $limit): PromiseInterface
    {
        $key = "{$libraryId}:{$offset}:{$limit}";
        $flightKey = 'page:' . $key;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->pages, $key, $now, $this->ttl);
        /** @var array{page: PhotoAlbumPage, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['page']);
        }

        return $this->flights->fetch($flightKey, function () use ($libraryId, $offset, $limit, $key, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->photoAlbums($libraryId, $limit, $offset)->then(
                function (PhotoAlbumPage $page) use ($key, $flightKey, $now, $epoch): PhotoAlbumPage {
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
     * A single photo's detail — the shape that adds the full EXIF map — TTL-cached
     * and de-duplicated.
     *
     * @return PromiseInterface<Photo>
     */
    public function photo(string $id, bool $force = false): PromiseInterface
    {
        $flightKey = 'photo:' . $id;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->photos, $id, $now, $this->ttl, $force);
        /** @var array{photo: Photo, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['photo']);
        }

        return $this->flights->fetch($flightKey, function () use ($id, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->photo($id)->then(
                function (Photo $photo) use ($id, $flightKey, $now, $epoch): Photo {
                    if ($epoch === $this->epoch) {
                        $this->photos->put($id, ['photo' => $photo, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $photo;
                },
            );
        });
    }

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->pages->clear();
        $this->photos->clear();
        // Forgets every open flight slot — including the album-list slots that
        // chain off page() and the forced slot that drives its own request: a
        // stale settle under a later epoch is dropped by the guards, so all
        // must be cleared here or the next call would coalesce onto the dead
        // promise forever.
        $this->flights->clear();
    }
}
