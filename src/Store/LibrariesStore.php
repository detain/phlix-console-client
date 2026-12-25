<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Library;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncCache;
use SugarCraft\Core\Util\LruMap;

use function React\Promise\resolve;

/**
 * Caches the library list over the {@see ApiClient} with a short TTL, so the
 * browse home doesn't refetch on every redraw.
 *
 * Concurrent-fetch coalescing is driven by the shared sugar-async flight
 * ledger ([S-api-018], finding console-api-021): one {@see AsyncCache} handle
 * joins every burst of {@see all()} calls onto a single dial, the same
 * join-or-load law Favorites and Facets carry. The ledger never STORES a
 * value — every fresh-epoch settle preempts adoption via invalidate() inside
 * the epoch guard, every failure releases through the ledger's own identity
 * check — so fetch() behaves as a pure join-or-load slot while the LruMap
 * above stays the only value cache.
 */
final class LibrariesStore
{
    /** Single-entry cache capacity. */
    private const CACHE_CAPACITY = 1;

    /** @var LruMap<mixed>|null */
    private ?LruMap $cache;

    /** In-flight coalescing ledger for the single libraries slot (sugar-async AsyncCache [S-api-018]). */
    private readonly AsyncCache $flights;

    /**
     * Bumped by {@see invalidate()}. A fetch that settles under an older epoch
     * (it started before the invalidate, e.g. against the server just switched
     * away from) must not write the cache.
     */
    private int $epoch = 0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): float)|null $clock  Time source (seconds); injectable for tests.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly float $ttl = 60.0,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? CachePolicy::monotonicClock();
        $this->cache = LruMap::new(self::CACHE_CAPACITY);
        // The ledger's TTL/clock never fire: adoption is always preempted
        // (see class docblock), so the value store stays empty by construction.
        $this->flights = AsyncCache::new($this->ttl, false, $this->clock);
    }

    /**
     * Return the libraries, fetching when the cache is empty or stale.
     *
     * @return PromiseInterface<list<Library>>
     */
    public function all(bool $force = false): PromiseInterface
    {
        $key = 'libraries';
        $now = ($this->clock)();

        // Reinitialize cache if it was invalidated (set to null).
        if ($this->cache === null) {
            $this->cache = LruMap::new(self::CACHE_CAPACITY);
        }

        $entry = $this->cache->peek($key);
        /** @var array{cache: list<Library>, at: float}|null $entry */
        if (!$force && $entry !== null && CachePolicy::isFresh($now, $entry['at'], $this->ttl)) {
            $cached = $this->cache->get($key);
            /** @var array{cache: list<Library>, at: float} $cached */
            return resolve($cached['cache']);
        }

        // Single-slot store: one constant ledger key.
        return $this->flights->fetch($key, function () use ($key, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->libraries()->then(
                /** @param list<Library> $libraries */
                function (array $libraries) use ($key, $now, $epoch): array {
                    if ($epoch === $this->epoch && $this->cache !== null) {
                        $this->cache->put($key, ['cache' => $libraries, 'at' => $now]);
                        $this->flights->invalidate($key);
                    }

                    return $libraries;
                },
            );
        });
    }

    /** @return list<Library>|null */
    public function cached(): ?array
    {
        if ($this->cache === null) {
            return null;
        }

        /** @var array{cache: list<Library>, at: float}|null $entry */
        $entry = $this->cache->peek('libraries');

        return $entry !== null ? $entry['cache'] : null;
    }

    public function invalidate(): void
    {
        ++$this->epoch;
        $this->cache = null;
        // Forgets the open flight slot: a fetch of the doomed generation can
        // never be joined by the new one (its own settle finds the slot gone
        // and the identity gate keeps it out of the fresh generation's way).
        $this->flights->clear();
    }
}
