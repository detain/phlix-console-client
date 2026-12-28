<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\Api\Dto\AudiobookChapter;
use Phlix\Console\Api\Dto\AudiobookPage;
use Phlix\Console\Api\Dto\AudiobookProgress;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncCache;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Caches audiobook pages (keyed by library + paging) and single-audiobook
 * details and chapter lists over the {@see ApiClient} with a short TTL,
 * de-duplicating concurrent fetches. Mirrors {@see BooksStore}.
 *
 * The screen pages lazily through {@see ensureRange()}: it fetches only the
 * window it displays (plus overscan) and extends the range on scroll, so a
 * large library never drains the whole endpoint. The `/audiobooks` endpoint
 * carries no total, so a known item count is passed to {@see ensureRange()}
 * purely to clamp the window (0 means "unknown"). Progress is never cached
 * (it must always be read fresh).
 *
 * Concurrent-fetch coalescing is driven by the shared sugar-async flight
 * ledger (finding 019, [S-api-17]): one {@see AsyncCache} handle keyed by
 * category-prefixed names ('page:', 'audiobook:', 'chapters:') replaces the
 * three hand-rolled Deferred maps. The ledger never STORES a value — every
 * fresh-epoch settle preempts adoption via invalidate() inside the epoch
 * guard, every failure releases through the ledger's own identity check — so
 * fetch() behaves as a pure join-or-load slot. The epoch law below still
 * gates the actual cache writes: a settle landing after invalidate() must
 * not write the caches of the new generation.
 */
final class AudiobooksStore
{
    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var LruMap<mixed> */
    private LruMap $audiobooks;

    /** @var LruMap<mixed> */
    private LruMap $chapters;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * In-flight coalescing ledger for the page, detail and chapter fetches
     * (sugar-async AsyncCache [S-api-17]). Keys are category-prefixed so the
     * same id requested as a detail and as chapters never joins the wrong
     * flight.
     */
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
        $this->audiobooks = LruMap::new(CachePolicy::ITEM_CAPACITY);
        $this->chapters = LruMap::new(CachePolicy::ITEM_CAPACITY);
        // The ledger's TTL/clock never fire: adoption is always preempted
        // (see class docblock), so the value store stays empty by construction.
        $this->flights = AsyncCache::new($this->ttl, false, $this->clock);
    }

    /**
     * A page of audiobooks for a library (or all libraries when `$libraryId`
     * is null), TTL-cached and de-duplicated so the screen can call it freely
     * on scroll.
     *
     * @return PromiseInterface<AudiobookPage>
     */
    public function page(?string $libraryId, int $limit, int $offset, bool $force = false): PromiseInterface
    {
        $key = ($libraryId ?? '') . '|' . $limit . '|' . $offset;
        $flightKey = 'page:' . $key;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->pages, $key, $now, $this->ttl, $force);
        /** @var array{page: AudiobookPage, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['page']);
        }

        // Coalesce concurrent fetches of the same page: the ledger slot is
        // begun before the request runs (react may settle synchronously) and
        // released exactly once on settle [S-api-17].
        return $this->flights->fetch($flightKey, function () use ($libraryId, $limit, $offset, $key, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->audiobooks($libraryId, $limit, $offset)->then(
                function (AudiobookPage $page) use ($key, $flightKey, $now, $epoch): AudiobookPage {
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
     * Fetch the page(s) covering the absolute-index window [$start, $end] and
     * resolve the audiobooks keyed by their ABSOLUTE index. Unlike
     * {@see MusicStore::ensureRange()} the `/audiobooks` endpoint sends no
     * total, so the library's total ($total — the item count) is PASSED IN and
     * used only to clamp the window; the returned map carries just the
     * audiobooks. Pages are TTL-cached and de-duplicated via {@see page()},
     * so the screen can call this freely on scroll.
     *
     * @param string|null $libraryId  The library to fetch from, or null for all
     * @param int         $total      Total number of audiobooks in the library (used to clamp $end)
     * @param int         $start      Absolute start index (inclusive)
     * @param int         $end        Absolute end index (inclusive)
     * @param int         $limit      Number of items per page (default 100, matching server cap)
     *
     * @return PromiseInterface<AudiobookRange>
     */
    public function ensureRange(?string $libraryId, int $total, int $start, int $end, int $limit = 100): PromiseInterface
    {
        $limit = RangeWindow::clampLimit($limit);
        $start = max(0, $start);
        // The known-total clamp law (overscan past the last audiobook never
        // requests pages that cannot exist) is pinned once in RangeWindow
        // [S-api-042 / phlix-console-api-018].
        $end = RangeWindow::clampEnd($end, $total);
        if ($end < 0 || $start > $end) {
            return resolve(new AudiobookRange([]));
        }

        /** @var array<int, PromiseInterface<AudiobookPage>> $promises */
        $promises = [];
        // The covering-page window math (inclusive $end, fan-out capped at
        // MAX_RANGE_PAGES) is shared through RangeWindow
        // [S-api-006 / phlix-console-api-007].
        foreach (RangeWindow::offsets($start, $end, $limit) as $offset) {
            $promises[$offset] = $this->page($libraryId, $limit, $offset);
        }

        return all($promises)->then(static function (array $pages) use ($start, $end): AudiobookRange {
            $audiobooks = [];
            foreach ($pages as $offset => $page) {
                foreach ($page->audiobooks as $i => $audiobook) {
                    $absolute = $offset + $i;
                    if ($absolute >= $start && $absolute <= $end) {
                        $audiobooks[$absolute] = $audiobook;
                    }
                }
            }
            // No re-sort: RangeWindow::offsets() hands out ascending offsets
            // and all() keys its result by that input order rather than by
            // settle order, so the window is appended strictly ascending
            // [S-api-030 / console-api-034].

            return new AudiobookRange($audiobooks);
        });
    }

    /**
     * A single audiobook's detail — the shape that adds the signed stream URL
     * the list omits — TTL-cached and de-duplicated like {@see page()}.
     *
     * @return PromiseInterface<Audiobook>
     */
    public function audiobook(string $id, bool $force = false): PromiseInterface
    {
        $flightKey = 'audiobook:' . $id;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->audiobooks, $id, $now, $this->ttl, $force);
        /** @var array{audiobook: Audiobook, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['audiobook']);
        }

        return $this->flights->fetch($flightKey, function () use ($id, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->audiobook($id)->then(
                function (Audiobook $audiobook) use ($id, $flightKey, $now, $epoch): Audiobook {
                    if ($epoch === $this->epoch) {
                        $this->audiobooks->put($id, ['audiobook' => $audiobook, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $audiobook;
                },
            );
        });
    }

    /**
     * The formatted chapter list for an audiobook, TTL-cached and de-duplicated.
     *
     * @return PromiseInterface<list<AudiobookChapter>>
     */
    public function chapters(string $id, bool $force = false): PromiseInterface
    {
        $flightKey = 'chapters:' . $id;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->chapters, $id, $now, $this->ttl, $force);
        /** @var array{chapters: list<AudiobookChapter>, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['chapters']);
        }

        return $this->flights->fetch($flightKey, function () use ($id, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->audiobookChapters($id)->then(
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
     * The listener's progress through an audiobook — NEVER cached (it must
     * always reflect the latest position), a thin delegate to the client.
     *
     * @return PromiseInterface<AudiobookProgress>
     */
    public function progress(string $id): PromiseInterface
    {
        return $this->api->audiobookProgress($id);
    }

    /**
     * Persist the listener's progress — a thin delegate to the client.
     *
     * @param list<int> $completedChapters
     *
     * @return PromiseInterface<AudiobookProgress>
     */
    public function saveProgress(
        string $id,
        int $positionMs,
        int $currentChapterIndex,
        array $completedChapters = [],
        float $percentComplete = 0.0,
    ): PromiseInterface {
        return $this->api->saveAudiobookProgress($id, $positionMs, $currentChapterIndex, $completedChapters, $percentComplete);
    }

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->pages->clear();
        $this->audiobooks->clear();
        $this->chapters->clear();
        // Forgets every open flight slot: a fetch of the doomed generation can
        // never be joined by the new one (its own settle finds the slot gone
        // and the identity gate keeps it out of the fresh generation's way).
        $this->flights->clear();
    }
}
