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
 *
 * ## Why the default clock is monotonic
 *
 * Freshness is `now - at`, which measures real elapsed time only while the
 * clock runs at one rate in one direction. A wall clock can step backwards
 * (NTP correction, manual change): an entry stamped after the step sits at
 * `at > now`, its age goes negative, and it stays fresh for its TTL *plus*
 * the size of the step. `hrtime(true)` is monotonic on every supported
 * platform, so the default {@see self::monotonicClock()} takes the step out
 * of the store's world entirely: elapsed only ever grows, and a TTL can
 * never be extended by an event outside the process [phlix-console-api-020].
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
     * The house default store clock: monotonic seconds.
     *
     * Every store's `$clock` seam defaults to this (tests inject their own
     * scripted reading); see the class docblock for why the wall clock is
     * not the default [phlix-console-api-020].
     *
     * @return \Closure(): float
     */
    public static function monotonicClock(): \Closure
    {
        return static fn (): float => hrtime(true) * 1e-9;
    }

    /**
     * The freshness test every store read applies to an entry's `at` stamp.
     *
     * `now - at < ttl` alone is not honest: a clock that stepped backwards
     * leaves an entry stamped after the step with a NEGATIVE age, which is
     * below any TTL, so the stale entry would be served for its TTL plus the
     * size of the step — the step EXTENDS freshness. The `now >= $at` term is
     * what closes that: an entry stamped ahead of the current reading is
     * never fresh [phlix-console-api-020].
     */
    public static function isFresh(float $now, float $at, float $ttl): bool
    {
        return $now >= $at && ($now - $at) < $ttl;
    }

    /**
     * The one lawful way to read a store TTL entry. Policy, in order:
     *  - absent key → null (fetch);
     *  - present but aged past $ttl → REMOVED from the map (expire-on-touch,
     *    never promoted) and null (fetch), so the dead entry stops paying
     *    rent in RAM;
     *  - present but stamped in the clock's future (the clock stepped back
     *    under it) → same treatment as expired: removed and null (fetch),
     *    so a backward step can never extend freshness [phlix-console-api-020];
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

        if (!self::isFresh($now, $entry['at'], $ttl)) {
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
