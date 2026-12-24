<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AudiobookPage;
use Phlix\Console\Store\AudiobooksStore;
use Phlix\Console\Store\CachePolicy;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\LruMap;

/**
 * The store cache policy [phlix-console-api-018]: one documented capacity
 * scale referenced by every paged store, and expire-on-touch eviction so a
 * dead entry cannot squat in a cache after its TTL has passed.
 */
final class CachePolicyTest extends TestCase
{
    private const TTL = 60.0;

    /**
     * A map seeded with 'older' then 'newer', so the MRU-first order is
     * ['newer', 'older'] and both entries are fresh at $now.
     *
     * @return LruMap<array{page: string, at: float}>
     */
    private function seededMap(float $now = 1000.0): LruMap
    {
        /** @var LruMap<array{page: string, at: float}> $map */
        $map = LruMap::new(4);
        $map->put('older', ['page' => 'O', 'at' => $now]);
        $map->put('newer', ['page' => 'N', 'at' => $now]);

        return $map;
    }

    public function testFreshHitReturnsTheEntryAndPromotesIt(): void
    {
        $map = $this->seededMap();

        $entry = CachePolicy::freshEntry($map, 'older', 1010.0, self::TTL);

        self::assertNotNull($entry, 'a fresh entry is served');
        self::assertSame('O', $entry['page']);
        self::assertSame(['older', 'newer'], $map->keys(), 'the served entry became most-recently-used');
    }

    public function testExpiredEntryIsEvictedOnTouchAndNotServed(): void
    {
        $map = $this->seededMap();

        $entry = CachePolicy::freshEntry($map, 'older', 1000.0 + self::TTL, self::TTL);

        self::assertNull($entry, 'an expired entry is never served');
        self::assertFalse($map->has('older'), 'an expired entry is dropped the moment it is touched');
        self::assertSame(1, $map->count());
    }

    public function testForcedRefetchLeavesAFreshEntryResidentAndUnpromoted(): void
    {
        $map = $this->seededMap();

        $entry = CachePolicy::freshEntry($map, 'older', 1010.0, self::TTL, true);

        self::assertNull($entry, 'a forced read never serves the cache');
        self::assertTrue($map->has('older'), 'a still-fresh entry is kept while a refetch is in flight');
        self::assertSame(['newer', 'older'], $map->keys(), 'a refused read must not promote the entry');
    }

    public function testForcedRefetchStillEvictsAnExpiredEntry(): void
    {
        $map = $this->seededMap();

        $entry = CachePolicy::freshEntry($map, 'older', 1000.0 + self::TTL, self::TTL, true);

        self::assertNull($entry);
        self::assertFalse($map->has('older'), 'expiry eviction is not gated on the forced flag');
    }

    public function testMissingKeyIsAnOrdinaryMiss(): void
    {
        $map = $this->seededMap();

        self::assertNull(CachePolicy::freshEntry($map, 'absent', 1010.0, self::TTL));
    }

    /**
     * The acceptance grep, machine-pinned: every paged store references the
     * one documented capacity constant (no private ceilings left).
     *
     * @return array<string, array{0: string}>
     */
    public static function pagedStoreProvider(): array
    {
        return [
            'AudiobooksStore' => ['AudiobooksStore.php'],
            'BooksStore' => ['BooksStore.php'],
            'MediaStore' => ['MediaStore.php'],
            'PhotosStore' => ['PhotosStore.php'],
            'MusicStore' => ['MusicStore.php'],
            'MusicArtistsStore' => ['MusicArtistsStore.php'],
            'ArtistAlbumsStore' => ['ArtistAlbumsStore.php'],
        ];
    }

    #[DataProvider('pagedStoreProvider')]
    public function testEveryPagedStoreReferencesTheSharedCapacityConstant(string $file): void
    {
        $path = dirname(__DIR__, 2) . '/src/Store/' . $file;
        $source = file_get_contents($path);

        self::assertIsString($source, $file . ' is readable');
        self::assertStringContainsString('CachePolicy::PAGE_CAPACITY', $source);
        self::assertStringNotContainsString(
            'private const PAGE_CAPACITY',
            $source,
            'per-store ceilings must not return — the policy is single-sourced',
        );
    }

    public function testTheDocumentedCapacityScaleMatchesThePolicyDocblock(): void
    {
        self::assertSame(64, CachePolicy::PAGE_CAPACITY);
        self::assertSame(500, CachePolicy::ITEM_CAPACITY);
    }

    /**
     * Pin (acceptance): an expired page is not resident after a read touch —
     * proved through a real store, not just the helper. The transport hangs
     * every request so the only way the seeded entry can disappear is the
     * expire-on-touch eviction in the read path.
     */
    public function testExpiredPageIsNotResidentAfterAStoreRead(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };

        $store = new AudiobooksStore(
            new ApiClient('https://srv', (new FakeTransport())->pending()),
            self::TTL,
            $clock,
        );

        /** @var LruMap<array{page: AudiobookPage, at: float}> $pages */
        $pages = (new \ReflectionProperty(AudiobooksStore::class, 'pages'))->getValue($store);
        $pages->put('|100|0', [
            'page' => AudiobookPage::fromArray([
                'audiobooks' => [['id' => 'a1', 'title' => 'Dune', 'metadata' => ['author' => 'A']]],
                'limit' => 100,
                'offset' => 0,
            ]),
            'at' => 1000.0,
        ]);

        $now = 1000.0 + self::TTL;
        $store->page(null, 100, 0);

        self::assertFalse($pages->has('|100|0'), 'the expired page was evicted on the read touch');
    }

    public function testIsFreshRefusesANegativeAge(): void
    {
        self::assertFalse(CachePolicy::isFresh(990.0, 1000.0, self::TTL), 'an entry stamped ahead of the clock has negative age — that is not freshness [phlix-console-api-020]');
        self::assertTrue(CachePolicy::isFresh(1000.0, 1000.0, self::TTL), 'age 0 is fresh');
        self::assertTrue(CachePolicy::isFresh(1059.0, 1000.0, self::TTL), 'just under TTL is fresh');
        self::assertFalse(CachePolicy::isFresh(1060.0, 1000.0, self::TTL), 'exactly at TTL is stale');
    }

    public function testFutureStampedEntryIsEvictedOnTouchAndNotServed(): void
    {
        $map = $this->seededMap();

        $entry = CachePolicy::freshEntry($map, 'older', 990.0, self::TTL);

        self::assertNull($entry, 'a backward clock step never serves the entry it stamped ahead');
        self::assertFalse($map->has('older'), 'the future-stamped entry is dropped on the touch, like any dead one');
    }

    /**
     * Acceptance [console-api-020]: the backward-step law proved through a
     * real store with an injected clock. The entry is fetched at 1000, the
     * clock then steps 30 s back to 970 — the entry is only 30 s old, so the
     * pre-fix test `(now - at) < ttl` saw age −30 and served it for the rest
     * of its TTL. The cured read refetches instead.
     */
    public function testBackwardClockStepCannotExtendFreshnessThroughAStore(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $transport = (new FakeTransport())
            ->json(200, ['libraries' => [['id' => 'l1', 'name' => 'Movies', 'type' => 'movie']]])
            ->json(200, ['libraries' => [
                ['id' => 'l1', 'name' => 'Movies', 'type' => 'movie'],
                ['id' => 'l2', 'name' => 'TV', 'type' => 'series'],
            ]]);
        $store = new LibrariesStore(new ApiClient('https://srv', $transport), self::TTL, $clock);

        $store->all();
        self::assertSame(1, $transport->requestCount());

        $now = 970.0;
        $store->all();
        self::assertSame(2, $transport->requestCount(), 'the stepped-back read refetches rather than trusting the negative age');
    }

    public function testTheDefaultClockIsMonotonicAndNeverRunsBackwards(): void
    {
        $clock = CachePolicy::monotonicClock();

        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Store/CachePolicy.php');
        self::assertIsString($source);
        self::assertStringContainsString('hrtime(', $source, 'the default clock is hrtime-backed, not the wall clock');

        $first = $clock();
        $second = $clock();
        self::assertGreaterThan(0.0, $first);
        self::assertGreaterThanOrEqual($first, $second, 'successive readings never decrease');
    }

    /**
     * The acceptance grep, machine-pinned: no store clock default may return
     * to the wall clock — every injectable store clock defaults to the shared
     * monotonic one [phlix-console-api-020].
     *
     * @return array<string, array{0: string}>
     */
    public static function clockedStoreProvider(): array
    {
        return [
            'ArtistAlbumsStore' => ['ArtistAlbumsStore.php'],
            'AudiobooksStore' => ['AudiobooksStore.php'],
            'BooksStore' => ['BooksStore.php'],
            'FacetsStore' => ['FacetsStore.php'],
            'FavoritesStore' => ['FavoritesStore.php'],
            'LibrariesStore' => ['LibrariesStore.php'],
            'MediaStore' => ['MediaStore.php'],
            'MusicArtistsStore' => ['MusicArtistsStore.php'],
            'MusicStore' => ['MusicStore.php'],
            'PhotosStore' => ['PhotosStore.php'],
        ];
    }

    #[DataProvider('clockedStoreProvider')]
    public function testEveryStoreClockDefaultsToTheMonotonicClock(string $file): void
    {
        $path = dirname(__DIR__, 2) . '/src/Store/' . $file;
        $source = file_get_contents($path);

        self::assertIsString($source, $file . ' is readable');
        self::assertStringNotContainsString(
            'microtime',
            $source,
            'the store clock must never default back to the wall clock [phlix-console-api-020]',
        );
        self::assertStringContainsString(
            'CachePolicy::monotonicClock()',
            $source,
            'every store defaults its clock seam to the shared monotonic clock',
        );
    }
}
