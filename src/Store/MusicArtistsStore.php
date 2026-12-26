<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncCache;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Caches music artist pages over the {@see ApiClient} with a short TTL,
 * de-duplicating concurrent fetches. Pages are keyed by offset so scrolling
 * to a previously-visited region never re-fetches. The screen uses
 * {@see ensureRange()} to fetch only the visible window (plus overscan), so
 * even a large artist list scrolls smoothly.
 *
 * Coalescing runs on the shared sugar-async flight ledger (finding 019,
 * [S-api-17]): the {@see AsyncCache} handle never stores a value (every
 * fresh-generation settle preempts adoption under the epoch guard, failures
 * release via its identity check), so it acts as a pure join-or-load slot
 * store while the epoch law below still gates the actual cache writes.
 */
final class MusicArtistsStore
{
    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** In-flight coalescing ledger for page fetches (sugar-async [S-api-17]). */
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
        // The ledger's TTL/clock never fire: adoption is always preempted
        // (see class docblock), so the value store stays empty by construction.
        $this->flights = AsyncCache::new($this->ttl, false, $this->clock);
    }

    /**
     * Fetch the page(s) covering the absolute-index window [$start, $end] and
     * resolve the artists keyed by their ABSOLUTE index, plus the total. Pages
     * are cached and de-duplicated so a scroll that revisits an in-flight offset
     * never doubles the request.
     *
     * @return PromiseInterface<MusicArtistsRange>
     */
    public function ensureRange(int $start, int $end, int $limit = self::DEFAULT_LIMIT): PromiseInterface
    {
        if ($end < 0 || $start > $end) {
            return resolve(new MusicArtistsRange([], 0));
        }

        $start = max(0, $start);
        // The limit clamp and the covering-page window math (inclusive $end,
        // fan-out capped at MAX_RANGE_PAGES) are shared through RangeWindow
        // [S-api-006 / phlix-console-api-007, phlix-console-api-024].
        $limit = RangeWindow::clampLimit($limit);

        /** @var array<int, PromiseInterface<\Phlix\Console\Api\Dto\MusicArtistPage>> $promises */
        $promises = [];
        foreach (RangeWindow::offsets($start, $end, $limit) as $offset) {
            $promises[$offset] = $this->page($offset, $limit);
        }

        return all($promises)->then(static function (array $pages) use ($start, $end): MusicArtistsRange {
            $artists = [];
            $total = 0;
            foreach ($pages as $offset => $page) {
                $total = max($total, $page->total);
                foreach ($page->artists as $i => $artist) {
                    $absolute = $offset + $i;
                    if ($absolute >= $start && $absolute <= $end) {
                        $artists[$absolute] = $artist;
                    }
                }
            }
            // No re-sort: RangeWindow::offsets() hands out ascending offsets
            // and all() keys its result by that input order rather than by
            // settle order, so the window is appended strictly ascending
            // [S-api-030 / console-api-034].

            return new MusicArtistsRange($artists, $total);
        });
    }

    /**
     * @return PromiseInterface<\Phlix\Console\Api\Dto\MusicArtistPage>
     */
    private function page(int $offset, int $limit): PromiseInterface
    {
        $key = "{$offset}:{$limit}";
        $flightKey = 'page:' . $key;
        $now = ($this->clock)();

        $entry = CachePolicy::freshEntry($this->pages, $key, $now, $this->ttl);
        /** @var array{page: \Phlix\Console\Api\Dto\MusicArtistPage, at: float}|null $entry */
        if ($entry !== null) {
            return resolve($entry['page']);
        }

        return $this->flights->fetch($flightKey, function () use ($offset, $limit, $key, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->musicArtists($limit, $offset)->then(
                function (\Phlix\Console\Api\Dto\MusicArtistPage $page) use ($key, $flightKey, $now, $epoch): \Phlix\Console\Api\Dto\MusicArtistPage {
                    if ($epoch === $this->epoch) {
                        $this->pages->put($key, ['page' => $page, 'at' => $now]);
                        $this->flights->invalidate($flightKey);
                    }

                    return $page;
                },
            );
        });
    }

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->pages->clear();
        // Forgets every open flight slot so the new generation can never join
        // a doomed fetch (see class docblock).
        $this->flights->clear();
    }
}
