<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use SugarCraft\Core\Util\LruMap;

/**
 * The cache policy every store-level TTL map obeys: one documented capacity
 * scale, and expire-on-touch eviction so a dead entry can never squat in a
 * cache after its TTL has passed.
 *
 * ## Why one capacity
 *
 * The stores historically diverged: the page/detail maps of the library
 * screens ran ceilings of 2000/500 slots while the music family ran 64
 * [phlix-console-api-018]. A page entry holds a full DTO page (~100 items at
 * the server cap), so 2000 resident pages can pin order-100k live DTOs for
 * the whole session. The divergent 64 is the honest scale: a scroll session
 * keeps the window it displays plus a few pages of overscan and history, and
 * anything older than that is dead weight the LRU should shed rather than
 * hoard. One constant here makes the scale greppable and the drift impossible.
 *
 * ## Why expiry must evict, not just refuse
 *
 * TTL answers "is this stale?"; capacity answers "how much RAM?". They are
 * orthogonal, and checking the age at read time while merely refusing the
 * value leaves the expired entry resident until the LRU happens to reach it.
 * A long-tailed working set (offsets of a library scrolled back from) never
 * revisits those keys, so the memory never comes back. {@see freshEntry()}
 * is the single read path for store caches: an entry found expired is
 * removed on the touch, never promoted.
 */
final class CachePolicy
{
    /**
     * Entries held per paged cache (keyed by library/query + paging). Sized
     * to the scroll working set, not the library size — see the class
     * docblock; referenced by all seven paged stores.
     */
    public const PAGE_CAPACITY = 64;

    /**
     * Entries held per single-item detail/ratings/chapters cache. A detail
     * DTO is one record, so a few hundred of them stay within the same order
     * of magnitude of live objects as a page cache at PAGE_CAPACITY.
     */
    public const ITEM_CAPACITY = 500;

    /**
     * The one lawful way to read a store TTL entry. Policy, in order:
     *  - absent key → null (fetch);
     *  - present but aged past $ttl → REMOVED from the map (expire-on-touch,
     *    never promoted) and null (fetch), so the dead entry stops paying
     *    rent in RAM;
     *  - present and fresh while the caller forced a refetch → null (fetch),
     *    entry left resident and unpromoted;
     *  - present and fresh → the entry, promoted to most-recently-used.
     *
     * Entries follow the house store shape: the payload fields plus an
     * `'at' => float` fetch-time stamp every store writes. Callers assert the
     * concrete entry shape on the result with the house `@var` narrowing, as
     * they already do around every {@see LruMap::peek()} read.
     *
     * @param LruMap<mixed> $map    the store's TTL cache
     * @param string        $key    the entry key
     * @param float         $now    the store's clock reading for this touch
     * @param float         $ttl    seconds an entry stays fresh
     * @param bool          $forced true when the caller demands a refetch
     *
     * @return array<array-key, mixed>|null the fresh entry (already MRU), or
     *                                      null meaning "fetch"
     */
    public static function freshEntry(LruMap $map, string $key, float $now, float $ttl, bool $forced = false): ?array
    {
        /** @var array{at: float}|null $entry */
        $entry = $map->peek($key);

        if ($entry === null) {
            return null;
        }

        if (($now - $entry['at']) >= $ttl) {
            $map->remove($key);

            return null;
        }

        if ($forced) {
            return null;
        }

        $map->touch($key);

        return $entry;
    }

    /** Static policy home — never instantiated. */
    private function __construct()
    {
    }
}
