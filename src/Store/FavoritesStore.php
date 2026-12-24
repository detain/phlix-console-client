<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaPage;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncCache;

use function React\Promise\resolve;

/**
 * Caches the first page of favorites for {@see FavoritesScreen} for the
 * store's TTL, with the same short de-duplication window the browse screens
 * use over in {@see MediaStore} — the favorites screen is re-entered on every
 * navigation and its first page rendered from a cold cache is visibly slow.
 *
 * Concurrent-fetch coalescing is driven by the shared sugar-async flight
 * ledger (finding 020's family, [S-api-17]): one {@see AsyncCache} handle
 * replaces the hand-rolled Deferred slot. The ledger never STORES a value —
 * every fresh-epoch settle preempts adoption via invalidate() inside the
 * epoch guard, every failure releases through the ledger's own identity
 * check — so fetch() behaves as a pure join-or-load slot.
 */
final class FavoritesStore
{
    /** @var array{page: MediaPage, at: float}|null */
    private ?array $cache = null;

    /** In-flight coalescing ledger for the single favorites slot (sugar-async AsyncCache [S-api-17]). */
    private readonly AsyncCache $flights;

    /**
     * Bumped by {@see invalidate()}; a fetch captures the epoch it started
     * under and writes its cache (and releases its flight slot) only while
     * that epoch is still current, so a response that lands after an
     * invalidate (for example from the server the store was just switched
     * away from) is dropped.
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
     * @return PromiseInterface<MediaPage>
     */
    public function page(bool $force = false): PromiseInterface
    {
        $now = ($this->clock)();
        if (!$force && $this->cache !== null && CachePolicy::isFresh($now, $this->cache['at'], $this->ttl)) {
            return resolve($this->cache['page']);
        }

        // Single-slot store: one constant ledger key.
        return $this->flights->fetch('favorites', function () use ($now): PromiseInterface {
            $epoch = $this->epoch;

            return $this->api->favorites()->then(
                function (MediaPage $page) use ($now, $epoch): MediaPage {
                    if ($epoch === $this->epoch) {
                        $this->cache = ['page' => $page, 'at' => $now];
                        $this->flights->invalidate('favorites');
                    }

                    return $page;
                },
            );
        });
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

    /**
     * Flip one item's watched flag inside the cached favorites page instead
     * of the whole-store {@see invalidate()} [review console__screens-063];
     * same targeted-patch law (and same accepted in-flight window) as
     * {@see MediaStore::patchWatched()}.
     */
    public function patchWatched(string $id, bool $watched): void
    {
        if ($this->cache === null) {
            return;
        }

        $patched = $this->cache['page']->patchedWatched($id, $watched);
        if ($patched !== null) {
            $this->cache = ['page' => $patched, 'at' => $this->cache['at']];
        }
    }
}
