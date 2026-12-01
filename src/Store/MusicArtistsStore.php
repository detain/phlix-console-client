<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Caches music artist pages over the {@see ApiClient} with a short TTL,
 * de-duplicating concurrent fetches. Pages are keyed by offset so scrolling
 * to a previously-visited region never re-fetches. The screen uses
 * {@see ensureRange()} to fetch only the visible window (plus overscan), so
 * even a large artist list scrolls smoothly.
 */
final class MusicArtistsStore
{
    /** @var LruMap<mixed> */
    private LruMap $pages;

    /** @var array<string, PromiseInterface<\Phlix\Console\Api\Dto\MusicArtistPage>>  In-flight page fetches, keyed by offset. */
    private array $inFlight = [];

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
        $this->pages = LruMap::new(64);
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
        $firstOffset = intdiv($start, $limit) * $limit;
        // $end is inclusive: the page containing index $end is the last page the
        // window needs. ($end - 1 under-fetched whenever $end landed on a page
        // start — end % limit === 0 — silently dropping the boundary item
        // [S-api-07 / phlix-console-api-001].)
        $lastOffset = intdiv($end, $limit) * $limit;

        /** @var array<int, PromiseInterface<\Phlix\Console\Api\Dto\MusicArtistPage>> $promises */
        $promises = [];
        for ($offset = $firstOffset; $offset <= $lastOffset; $offset += $limit) {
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
            ksort($artists);

            return new MusicArtistsRange($artists, $total);
        });
    }

    /**
     * @return PromiseInterface<\Phlix\Console\Api\Dto\MusicArtistPage>
     */
    private function page(int $offset, int $limit): PromiseInterface
    {
        $key = "{$offset}:{$limit}";
        $now = ($this->clock)();

        $entry = $this->pages->peek($key);
        /** @var array{page: \Phlix\Console\Api\Dto\MusicArtistPage, at: float}|null $entry */
        if ($entry !== null && ($now - $entry['at']) < $this->ttl) {
            $cached = $this->pages->get($key);
            /** @var array{page: \Phlix\Console\Api\Dto\MusicArtistPage, at: float} $cached */
            return resolve($cached['page']);
        }

        if (isset($this->inFlight[$key])) {
            return $this->inFlight[$key];
        }

        /** @var Deferred<\Phlix\Console\Api\Dto\MusicArtistPage> $deferred */
        $deferred = new Deferred();
        $this->inFlight[$key] = $deferred->promise();
        $epoch = $this->epoch;

        $this->api->musicArtists($limit, $offset)->then(
            function (\Phlix\Console\Api\Dto\MusicArtistPage $page) use ($key, $now, $epoch, $deferred): void {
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

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->pages->clear();
        $this->inFlight = [];
    }
}
