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
use SugarCraft\Core\Util\LruMap;

use function React\Promise\resolve;

/**
 * Caches the library list over the {@see ApiClient} with a short TTL, so the
 * browse home doesn't refetch on every redraw.
 */
final class LibrariesStore
{
    /** Single-entry cache capacity. */
    private const CACHE_CAPACITY = 1;

    /** @var LruMap<mixed>|null */
    private ?LruMap $cache;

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

        $epoch = $this->epoch;

        return $this->api->libraries()->then(function (array $libraries) use ($key, $now, $epoch): array {
            if ($epoch === $this->epoch && $this->cache !== null) {
                $this->cache->put($key, ['cache' => $libraries, 'at' => $now]);
            }

            return $libraries;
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
    }
}
