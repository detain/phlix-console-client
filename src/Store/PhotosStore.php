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
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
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
 */
final class PhotosStore
{
    /** Maximum number of page entries to cache. */
    private const PAGE_CAPACITY = 2000;

    /** Maximum number of item/detail entries to cache. */
    private const ITEM_CAPACITY = 500;

    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var array<string, PromiseInterface<PhotoAlbumPage>>  page key → in-flight fetch */
    private array $inFlight = [];

    /** @var array<string, PromiseInterface<list<PhotoAlbum>>>  libraryId → in-flight album fetch */
    private array $albumsInFlight = [];

    /** @var array<string, PromiseInterface<list<PhotoAlbum>>>  libraryId → in-flight forced album fetch */
    private array $albumsForceInFlight = [];

    /** @var LruMap<mixed> */
    private LruMap $photos;

    /** @var array<string, PromiseInterface<Photo>>  photo id → in-flight detail fetch */
    private array $photosInFlight = [];

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * Bumped by {@see invalidate()}. A fetch captures the epoch it started under
     * and writes the caches (and clears its in-flight slot) only while that epoch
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
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->pages = LruMap::new(self::PAGE_CAPACITY);
        $this->photos = LruMap::new(self::ITEM_CAPACITY);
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
        $firstOffset = intdiv($start, $limit) * $limit;
        // $end is inclusive: the page containing index $end is the last page the
        // window needs. ($end - 1 under-fetched whenever $end landed on a page
        // start — end % limit === 0 — silently dropping the boundary item
        // [S-api-07 / phlix-console-api-001].)
        $lastOffset = intdiv($end, $limit) * $limit;

        /** @var array<int, PromiseInterface<PhotoAlbumPage>> $promises */
        $promises = [];
        for ($offset = $firstOffset; $offset <= $lastOffset; $offset += $limit) {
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
            ksort($albums);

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

        if (isset($this->albumsInFlight[$libraryId])) {
            return $this->albumsInFlight[$libraryId];
        }

        $epoch = $this->epoch;
        $promise = $this->page($libraryId, 0, self::DEFAULT_LIMIT)->then(
            static fn (PhotoAlbumPage $page): array => $page->albums,
        );
        $this->albumsInFlight[$libraryId] = $promise;

        // Clear the in-flight entry once the promise settles — but only while
        // the epoch this call started under is still current, so a settle that
        // lands after an invalidate never frees a fresh generation's slot.
        $promise->then(
            function () use ($libraryId, $epoch): void {
                if ($epoch === $this->epoch) {
                    unset($this->albumsInFlight[$libraryId]);
                }
            },
            function () use ($libraryId, $epoch): void {
                if ($epoch === $this->epoch) {
                    unset($this->albumsInFlight[$libraryId]);
                }
            },
        );

        return $promise;
    }

    /**
     * Bypass the cache and force-fetch the first page of albums for a library.
     * Concurrent calls for the same library are still deduplicated.
     *
     * @return PromiseInterface<list<PhotoAlbum>>
     */
    private function albumsForce(string $libraryId): PromiseInterface
    {
        if (isset($this->albumsForceInFlight[$libraryId])) {
            return $this->albumsForceInFlight[$libraryId];
        }

        /** @var Deferred<list<PhotoAlbum>> $deferred */
        $deferred = new Deferred();
        $this->albumsForceInFlight[$libraryId] = $deferred->promise();
        $epoch = $this->epoch;

        $this->api->photoAlbums($libraryId, self::DEFAULT_LIMIT, 0)->then(
            function (PhotoAlbumPage $page) use ($libraryId, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->albumsForceInFlight[$libraryId]);
                }
                $deferred->resolve($page->albums);
            },
            function (\Throwable $error) use ($libraryId, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->albumsForceInFlight[$libraryId]);
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    /**
     * @return PromiseInterface<PhotoAlbumPage>
     */
    private function page(string $libraryId, int $offset, int $limit): PromiseInterface
    {
        $key = "{$libraryId}:{$offset}:{$limit}";
        $now = ($this->clock)();

        $entry = $this->pages->peek($key);
        /** @var array{page: PhotoAlbumPage, at: float}|null $entry */
        if ($entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->pages->get($key);
            /** @var array{page: PhotoAlbumPage, at: float} $cached */
            return resolve($cached['page']);
        }

        if (isset($this->inFlight[$key])) {
            return $this->inFlight[$key];
        }

        /** @var Deferred<PhotoAlbumPage> $deferred */
        $deferred = new Deferred();
        $this->inFlight[$key] = $deferred->promise();
        $epoch = $this->epoch;

        $this->api->photoAlbums($libraryId, $limit, $offset)->then(
            function (PhotoAlbumPage $page) use ($key, $now, $epoch, $deferred): void {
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
     * A single photo's detail — the shape that adds the full EXIF map — TTL-cached
     * and de-duplicated.
     *
     * @return PromiseInterface<Photo>
     */
    public function photo(string $id, bool $force = false): PromiseInterface
    {
        $now = ($this->clock)();

        $entry = $this->photos->peek($id);
        /** @var array{photo: Photo, at: float}|null $entry */
        if (!$force && $entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->photos->get($id);
            /** @var array{photo: Photo, at: float} $cached */
            return resolve($cached['photo']);
        }

        if (isset($this->photosInFlight[$id])) {
            return $this->photosInFlight[$id];
        }

        /** @var Deferred<Photo> $deferred */
        $deferred = new Deferred();
        $this->photosInFlight[$id] = $deferred->promise();
        $epoch = $this->epoch;

        $this->api->photo($id)->then(
            function (Photo $photo) use ($id, $now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->photos->put($id, ['photo' => $photo, 'at' => $now]);
                    unset($this->photosInFlight[$id]);
                }
                $deferred->resolve($photo);
            },
            function (\Throwable $error) use ($id, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->photosInFlight[$id]);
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
        // The album-list slots chain off page() and the forced slot drives its
        // own request: a stale settle under a later epoch is dropped by the
        // guards, so both must be cleared here or the next call would coalesce
        // onto the dead promise forever.
        $this->albumsInFlight = [];
        $this->albumsForceInFlight = [];
        $this->photos->clear();
        $this->photosInFlight = [];
    }
}
