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

use function React\Promise\resolve;

/**
 * Caches the available filter facets (genres) per library from
 * {@see ApiClient::facets()} with a short TTL and de-duplicates concurrent
 * fetches of the same library via the shared sugar-async flight ledger
 * (finding 019, [S-api-17]).
 *
 * The cache is keyed by library id and the ledger slot is namespaced by it
 * ('facets:<id>'): a facet set fetched for one library can never be served
 * for another, and a fetch of a second library coalesces only with an
 * in-flight fetch of that same library [phlix-console-api-042]. The ledger
 * never stores a value — every fresh-epoch settle preempts adoption via
 * invalidate(), failures release through its identity check — so it acts as
 * a pure join-or-load slot store while the epoch law below still gates the
 * actual cache writes.
 */
final class FacetsStore
{
    /** @var array<string, array{facets: array<string, list<string>>, at: float}> fresh facet sets, keyed by library id */
    private array $cache = [];

    /**
     * Bumped by {@see invalidate()}. A fetch captures the epoch it started under
     * and writes its library's cache slot (and releases that slot's flight) only
     * while that epoch is still current, so a response that lands after an
     * invalidate (for example from the server the store was just switched away
     * from) is dropped.
     */
    private int $epoch = 0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** In-flight coalescing ledger per library (sugar-async [S-api-17]). */
    private readonly AsyncCache $flights;

    /**
     * @param (\Closure(): float)|null $clock
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly float $ttl = 60.0,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? CachePolicy::monotonicClock();
        // The ledger's TTL/clock never fire: adoption is always preempted
        // (see class docblock), so the value store stays empty by construction.
        $this->flights = AsyncCache::new($this->ttl, false, $this->clock);
    }

    public function api(): ApiClient
    {
        return $this->api;
    }

    /**
     * Fetch the facets for a library, serving from that library's cache slot
     * if fresh or coalescing concurrent requests for the SAME library into a
     * single HTTP call.
     *
     * @return PromiseInterface<array<string, list<string>>>
     */
    public function facets(string $libraryId, bool $force = false): PromiseInterface
    {
        $flightKey = 'facets:' . $libraryId;
        $now = ($this->clock)();

        if (!$force && isset($this->cache[$libraryId]) && CachePolicy::isFresh($now, $this->cache[$libraryId]['at'], $this->ttl)) {
            return resolve($this->cache[$libraryId]['facets']);
        }

        return $this->flights->fetch($flightKey, function () use ($libraryId, $flightKey, $now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->facets($libraryId)->then(
                function (array $facets) use ($libraryId, $flightKey, $now, $epoch): array {
                    if ($epoch === $this->epoch) {
                        $this->cache[$libraryId] = ['facets' => $facets, 'at' => $now];
                        $this->flights->invalidate($flightKey);
                    }

                    return $facets;
                },
            );
        });
    }

    /**
     * Invalidate every library's cached facets so the next request to each
     * fetches fresh data; a fetch that settles under the old epoch is dropped.
     */
    public function invalidate(): void
    {
        ++$this->epoch;
        $this->cache = [];
        // Forgets every open flight slot so the new generation can never join
        // a doomed fetch (see class docblock).
        $this->flights->clear();
    }
}
