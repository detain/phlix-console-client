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
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Caches book pages (keyed by library + paging) and single-book details over the
 * {@see ApiClient} with a short TTL, de-duplicating concurrent fetches. Mirrors
 * {@see MediaStore}; the book detail cache exists so the grid can lazily resolve
 * a card's signed cover URL on demand.
 */
final class BooksStore
{
    /** Maximum number of page entries to cache. */
    private const PAGE_CAPACITY = 2000;

    /** Maximum number of item/detail entries to cache. */
    private const ITEM_CAPACITY = 500;

    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var array<string, PromiseInterface<BookPage>>  page key → in-flight fetch */
    private array $inFlight = [];

    /** @var LruMap<mixed> */
    private LruMap $books;

    /** @var array<string, PromiseInterface<Book>>  book id → in-flight detail fetch */
    private array $booksInFlight = [];

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * Bumped by {@see invalidate()}. A fetch captures the epoch it started under
     * and writes the caches (and clears its in-flight slot) only while that epoch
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
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->pages = LruMap::new(self::PAGE_CAPACITY);
        $this->books = LruMap::new(self::ITEM_CAPACITY);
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
        $now = ($this->clock)();

        $entry = $this->pages->peek($key);
        /** @var array{page: BookPage, at: float}|null $entry */
        if (!$force && $entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->pages->get($key);
            /** @var array{page: BookPage, at: float} $cached */
            return resolve($cached['page']);
        }

        // Coalesce concurrent fetches of the same page. Drive a Deferred so the
        // guard is registered before the inner request can settle (react may
        // resolve synchronously) and cleared exactly once on settle/reject.
        if (isset($this->inFlight[$key])) {
            return $this->inFlight[$key];
        }

        /** @var Deferred<BookPage> $deferred */
        $deferred = new Deferred();
        $this->inFlight[$key] = $deferred->promise();
        $epoch = $this->epoch;

        $this->api->books($libraryId, $limit, $offset)->then(
            function (BookPage $page) use ($key, $now, $epoch, $deferred): void {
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
     * A single book's detail — the shape that adds the signed cover/read/download
     * URLs the list omits — TTL-cached and de-duplicated like {@see page()}.
     *
     * @return PromiseInterface<Book>
     */
    public function book(string $id, bool $force = false): PromiseInterface
    {
        $now = ($this->clock)();

        $entry = $this->books->peek($id);
        /** @var array{book: Book, at: float}|null $entry */
        if (!$force && $entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->books->get($id);
            /** @var array{book: Book, at: float} $cached */
            return resolve($cached['book']);
        }

        if (isset($this->booksInFlight[$id])) {
            return $this->booksInFlight[$id];
        }

        /** @var Deferred<Book> $deferred */
        $deferred = new Deferred();
        $this->booksInFlight[$id] = $deferred->promise();
        $epoch = $this->epoch;

        $this->api->book($id)->then(
            function (Book $book) use ($id, $now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->books->put($id, ['book' => $book, 'at' => $now]);
                    unset($this->booksInFlight[$id]);
                }
                $deferred->resolve($book);
            },
            function (\Throwable $error) use ($id, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->booksInFlight[$id]);
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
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
        $limit = max(1, $limit);
        $start = max(0, $start);
        // Clamp the window to the known total so a grid overscan past the last
        // book never requests pages that cannot exist.
        if ($total > 0) {
            $end = min($end, $total - 1);
        }
        if ($end < 0 || $start > $end) {
            return resolve([]);
        }

        $firstOffset = intdiv($start, $limit) * $limit;
        // $end is inclusive: the page containing index $end is the last page the
        // window needs. ($end - 1 under-fetched whenever $end landed on a page
        // start — end % limit === 0 — silently dropping the boundary item
        // [S-api-07 / phlix-console-api-001].)
        $lastOffset = intdiv($end, $limit) * $limit;

        /** @var array<int, PromiseInterface<BookPage>> $promises */
        $promises = [];
        for ($offset = $firstOffset; $offset <= $lastOffset; $offset += $limit) {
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
            ksort($books);

            return $books;
        });
    }

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->pages->clear();
        $this->inFlight = [];
        $this->books->clear();
        $this->booksInFlight = [];
    }
}
