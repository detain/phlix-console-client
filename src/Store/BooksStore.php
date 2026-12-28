<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Book;
use Phlix\Console\Api\Dto\BookPage;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncCache;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Caches book pages (keyed by library + paging) and single-book details over the
 * {@see ApiClient} with a short TTL, de-duplicating concurrent fetches. Mirrors
 * {@see MediaStore}; the book detail cache exists so the grid can lazily resolve
 * a card's signed cover URL on demand.
 *
 * Concurrent-fetch coalescing is driven by the shared sugar-async flight
 * ledger (finding 019, [S-api-17]): one {@see AsyncCache} handle keyed by
 * category-prefixed names ('page:', 'book:') replaces the hand-rolled
 * Deferred maps. The ledger never STORES a value — every fresh-epoch settle
 * preempts adoption via invalidate() inside the epoch guard, every failure
 * releases through the ledger's own identity check — so fetch() behaves as a
 * pure join-or-load slot. The epoch law still gates the actual cache writes:
 * a settle landing after invalidate() must not write the new generation's
 * caches.
 */
final class BooksStore
{
    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var LruMap<mixed> */
    private LruMap $books;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** In-flight coalescing ledger for the page + book caches (sugar-async AsyncCache [S-api-17]). */
    private readonly AsyncCache $flights;

    /**
     * Bumped by {@see invalidate()}. A fetch captures the epoch it started under
     * and writes the caches (and releases its flight slot) only while that epoch
     * is still current, so a response that lands after an invalidate (for example
     * from the server the store was just switched away from) is dropped.
     */
    private int $epoch = 0;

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
        $this->books = LruMap::new(CachePolicy::ITEM_CAPACITY);
        // The ledger's TTL/clock never fire: adoption is always preempted
        // (see class docblock), so the value store stays empty by construction.
        $this->flights = AsyncCache::new($this->ttl, false, $this->clock);
    }

    /**
     * A page of books for a library (or all libraries when `$libraryId` is null),
     * TTL-cached and de-duplicated so the grid can call it freely on scroll.
     *
     * @return PromiseInterface<BookPage>
     */
    public function page(?string $libraryId, int $limit, int $offset, bool $force = false): PromiseInterface
    {
        $key = ($libraryId ?? '') . '|' . $limit . '|' . $offset;
        $flightKey = 'page:' . $key;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->pages, $key, $now, $this->ttl, $force);
        /** @var array{page: BookPage, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['page']);
        }

        // Coalesce concurrent fetches of the same page: the ledger slot is
        // begun before the request runs (react may settle synchronously) and
        // released exactly once on settle/reject [S-api-17].
        return $this->flights->fetch($flightKey, function () use ($libraryId, $limit, $offset, $key, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->books($libraryId, $limit, $offset)->then(
                function (BookPage $page) use ($key, $flightKey, $now, $epoch): BookPage {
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
     * A single book's detail — the shape that adds the signed cover/read/download
     * URLs the list omits — TTL-cached and de-duplicated like {@see page()}.
     *
     * @return PromiseInterface<Book>
     */
    public function book(string $id, bool $force = false): PromiseInterface
    {
        $flightKey = 'book:' . $id;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->books, $id, $now, $this->ttl, $force);
        /** @var array{book: Book, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['book']);
        }

        return $this->flights->fetch($flightKey, function () use ($id, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->book($id)->then(
                function (Book $book) use ($id, $flightKey, $now, $epoch): Book {
                    if ($epoch === $this->epoch) {
                        $this->books->put($id, ['book' => $book, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $book;
                },
            );
        });
    }

    /**
     * Fetch the page(s) covering the absolute-index window [$start, $end] and
     * resolve the books keyed by their ABSOLUTE index. Unlike
     * {@see MediaStore::ensureRange()} the `/books` endpoint sends no total, so
     * the grid's total ($total — the library's item count) is PASSED IN and used
     * only to clamp the window; the returned map carries just the books. Pages
     * are TTL-cached and de-duplicated via {@see page()}, so the grid can call
     * this freely on scroll.
     *
     * @param string|null $libraryId  The library to fetch from, or null for all
     * @param int         $total      Total number of books in the library (used to clamp $end)
     * @param int         $start      Absolute start index (inclusive)
     * @param int         $end        Absolute end index (inclusive)
     * @param int         $limit      Number of items per page (default 50)
     *
     * @return PromiseInterface<array<int, Book>>
     *
     * @note The window is inclusive of $end, so the last page to fetch is the
     *       page that CONTAINS $end itself: lastOffset = intdiv($end, $limit) *
     *       $limit. Subtracting 1 from $end before dividing under-fetched the
     *       boundary page whenever $end fell on the first index of a page.
     */
    public function ensureRange(?string $libraryId, int $total, int $start, int $end, int $limit = 50): PromiseInterface
    {
        $limit = RangeWindow::clampLimit($limit);
        $start = max(0, $start);
        // The known-total clamp law (overscan past the last book never
        // requests pages that cannot exist) is pinned once in RangeWindow
        // [S-api-042 / phlix-console-api-018].
        $end = RangeWindow::clampEnd($end, $total);
        if ($end < 0 || $start > $end) {
            return resolve([]);
        }

        /** @var array<int, PromiseInterface<BookPage>> $promises */
        $promises = [];
        // The covering-page window math (inclusive $end, fan-out capped at
        // MAX_RANGE_PAGES) is shared through RangeWindow
        // [S-api-006 / phlix-console-api-007].
        foreach (RangeWindow::offsets($start, $end, $limit) as $offset) {
            $promises[$offset] = $this->page($libraryId, $limit, $offset);
        }

        return all($promises)->then(static function (array $pages) use ($start, $end): array {
            $books = [];
            foreach ($pages as $offset => $page) {
                foreach ($page->books as $i => $book) {
                    $absolute = $offset + $i;
                    if ($absolute >= $start && $absolute <= $end) {
                        $books[$absolute] = $book;
                    }
                }
            }
            // No re-sort: RangeWindow::offsets() hands out ascending offsets
            // and all() keys its result by that input order rather than by
            // settle order, so the window is appended strictly ascending
            // [S-api-030 / console-api-034].

            return $books;
        });
    }

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->pages->clear();
        $this->books->clear();
        // Forgets every open flight slot: a fetch of the doomed generation can
        // never be joined by the new one (its own settle finds the slot gone
        // and the identity gate keeps it out of the fresh generation's way).
        $this->flights->clear();
    }
}
