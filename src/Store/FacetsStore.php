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

use function React\Promise\resolve;

/**
 * Caches the available filter facets (genres) per library from
 * {@see ApiClient::facets()} with a short TTL and de-duplicates concurrent
 * fetches of the same library via an in-flight Deferred.
 *
 * The cache and the in-flight slot are keyed by library id: a facet set
 * fetched for one library can never be served for another, and a fetch of a
 * second library coalesces only with an in-flight fetch of that same library
 * [phlix-console-api-042].
 */
final class FacetsStore
{
    /** @var array<string, array{facets: array<string, list<string>>, at: float}> fresh facet sets, keyed by library id */
    private array $cache = [];

    /** @var array<string, PromiseInterface<array<string, list<string>>>> in-flight fetches, keyed by library id */
    private array $inFlight = [];

    /**
     * Bumped by {@see invalidate()}. A fetch captures the epoch it started under
     * and writes its library's cache slot (and clears that slot's in-flight
     * entry) only while that epoch is still current, so a response that lands
     * after an invalidate (for example from the server the store was just
     * switched away from) is dropped.
     */
    private int $epoch = 0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): float)|null $clock
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly float $ttl = 60.0,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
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
        $now = ($this->clock)();

        if (!$force && isset($this->cache[$libraryId]) && ($now - $this->cache[$libraryId]['at']) < $this->ttl) {
            return resolve($this->cache[$libraryId]['facets']);
        }

        if (isset($this->inFlight[$libraryId])) {
            return $this->inFlight[$libraryId];
        }

        /** @var Deferred<array<string, list<string>>> $deferred */
        $deferred = new Deferred();
        $this->inFlight[$libraryId] = $deferred->promise();
        $epoch = $this->epoch;

        $this->api->facets($libraryId)->then(
            function (array $facets) use ($libraryId, $now, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    $this->cache[$libraryId] = ['facets' => $facets, 'at' => $now];
                    unset($this->inFlight[$libraryId]);
                }
                $deferred->resolve($facets);
            },
            function (\Throwable $error) use ($libraryId, $epoch, $deferred): void {
                if ($epoch === $this->epoch) {
                    unset($this->inFlight[$libraryId]);
                }
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    /**
     * Invalidate every library's cached facets so the next request to each
     * fetches fresh data; a fetch that settles under the old epoch is dropped.
     */
    public function invalidate(): void
    {
        ++$this->epoch;
        $this->cache = [];
        $this->inFlight = [];
    }
}
