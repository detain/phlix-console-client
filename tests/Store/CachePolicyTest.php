<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AudiobookPage;
use Phlix\Console\Store\AudiobooksStore;
use Phlix\Console\Store\CachePolicy;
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
}
