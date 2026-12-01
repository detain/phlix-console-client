<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\Store\ArtistAlbumsStore;
use Phlix\Console\Store\AudiobooksStore;
use Phlix\Console\Store\BooksStore;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Store\MusicArtistsStore;
use Phlix\Console\Store\MusicStore;
use Phlix\Console\Store\PhotosStore;
use Phlix\Console\Tests\Support\DeferredTransport;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * A fetch that is in flight when a store is invalidated must not write the
 * cache when it settles: the write belongs to the generation that was dropped.
 * Ported from Media/Favorites/Libraries to the seven TTL stores (facets,
 * music, artist albums, music artists, books, photos, audiobooks) with a
 * census pin over src/Store.
 */
final class StoreGenerationEpochTest extends TestCase
{
    /** @return array<string, mixed> */
    private function mediaPage(string $name): array
    {
        return ['items' => [['id' => 'm1', 'name' => $name, 'type' => 'movie']], 'total' => 1, 'offset' => 0, 'limit' => 18];
    }

    /** @return array<string, mixed> */
    private function favoritesPage(string $name): array
    {
        return ['items' => [['id' => 'm1', 'name' => $name, 'type' => 'movie']], 'total' => 1, 'limit' => 100, 'offset' => 0];
    }

    /** Record a promise's outcome on a plain object the closures mutate. */
    private function track(PromiseInterface $promise): \stdClass
    {
        $outcome = new \stdClass();
        $outcome->value = null;
        $outcome->error = null;
        $promise->then(
            static function (mixed $value) use ($outcome): void {
                $outcome->value = $value;
            },
            static function (\Throwable $error) use ($outcome): void {
                $outcome->error = $error;
            },
        );

        return $outcome;
    }

    private function fixedClock(): \Closure
    {
        return static fn (): float => 1000.0;
    }

    public function testMediaWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new MediaStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());
        $query = MediaQuery::forLibrary('lib-1', limit: 18);

        $caller = $this->track($store->page($query));
        $store->invalidate();
        $transport->respondJson(0, $this->mediaPage('Stale'));

        self::assertInstanceOf(MediaPage::class, $caller->value, 'the caller still settles with its response');

        $this->track($store->page($query));
        self::assertSame(2, $transport->requestCount(), 'the stale write was not cached, so the next page() refetches');
    }

    public function testStaleMediaWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new MediaStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());
        $query = MediaQuery::forLibrary('lib-1', limit: 18);

        $this->track($store->page($query));
        $store->invalidate();
        $fresh = $this->track($store->page($query));

        $transport->respondJson(0, $this->mediaPage('Stale'));
        $coalesced = $this->track($store->page($query));
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight fetch still coalesces callers');

        $transport->respondJson(1, $this->mediaPage('Fresh'));
        self::assertSame('Fresh', $fresh->value->items[0]->name);
        self::assertSame('Fresh', $coalesced->value->items[0]->name);
        self::assertSame('Fresh', $this->track($store->page($query))->value->items[0]->name, 'the cache holds the fresh page');
        self::assertSame(2, $transport->requestCount());
    }

    public function testFavoritesWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new FavoritesStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $caller = $this->track($store->page());
        $store->invalidate();
        $transport->respondJson(0, $this->favoritesPage('Stale'));

        self::assertInstanceOf(MediaPage::class, $caller->value);

        $this->track($store->page());
        self::assertSame(2, $transport->requestCount(), 'the stale favorites write was not cached');
    }

    public function testStaleFavoritesWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new FavoritesStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->page());
        $store->invalidate();
        $fresh = $this->track($store->page());

        $transport->respondJson(0, $this->favoritesPage('Stale'));
        $this->track($store->page());
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight favorites fetch still coalesces callers');

        $transport->respondJson(1, $this->favoritesPage('Fresh'));
        self::assertSame('Fresh', $fresh->value->items[0]->name);
        self::assertSame('Fresh', $this->track($store->page())->value->items[0]->name);
        self::assertSame(2, $transport->requestCount());
    }

    public function testLibrariesWriteStartedBeforeInvalidateIsDropped(): void
    {
        $transport = new DeferredTransport();
        $store = new LibrariesStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->all());
        $store->invalidate();
        // The next all() re-creates the cache slot, the window the stale write used to land in.
        $this->track($store->all());

        $transport->respondJson(0, ['libraries' => [['id' => 'old', 'name' => 'Stale', 'type' => 'movie']]]);
        self::assertNull($store->cached(), 'a stale libraries write does not reach the cache');

        $transport->respondJson(1, ['libraries' => [['id' => 'new', 'name' => 'Fresh', 'type' => 'movie']]]);
        self::assertNotNull($store->cached(), 'the fresh write is cached');
        self::assertSame('new', $store->cached()[0]->id);
    }

    // ---------------------------------------------------------------------
    // The seven TTL stores ported to the epoch law (S-api-06).
    //
    // Same two laws proven per store as for Media/Favorites/Libraries:
    //   (a) a response that lands after invalidate() must not reach the cache;
    //   (b) it must also not free the fresh generation's in-flight slot, so a
    //       coalesced caller still rides the one fresh request.
    // The request-count transitions encode both: a stale write that was cached
    // would answer the next fetch from cache (count stays 1), and a stale
    // settle that wrongly cleared the slot would make the coalescing call fire
    // a second request (count 3).
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function facetsPayload(string $genre): array
    {
        return ['genres' => [$genre]];
    }

    /** @return array<string, mixed> */
    private function albumsPage(string $name): array
    {
        return ['albums' => [['name' => $name]], 'total' => 1, 'limit' => 100, 'offset' => 0];
    }

    /** @return array<string, mixed> */
    private function artistsPage(string $name): array
    {
        return ['artists' => [['name' => $name]], 'total' => 1, 'limit' => 100, 'offset' => 0];
    }

    /** @return array<string, mixed> */
    private function booksPage(string $name): array
    {
        return ['books' => [['id' => 'b1', 'name' => $name]], 'limit' => 50, 'offset' => 0];
    }

    /** @return array<string, mixed> */
    private function audiobooksPage(): array
    {
        return ['audiobooks' => [['id' => 'a1']], 'limit' => 100, 'offset' => 0];
    }

    public function testFacetsWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new FacetsStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $caller = $this->track($store->facets('lib-1'));
        $store->invalidate();
        $transport->respondJson(0, $this->facetsPayload('Stale'));

        self::assertSame(['genres' => ['Stale']], $caller->value, 'the caller still settles with its response');

        $this->track($store->facets('lib-1'));
        self::assertSame(2, $transport->requestCount(), 'the stale facets write was not cached, so the next call refetches');
    }

    public function testStaleFacetsWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new FacetsStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->facets('lib-1'));
        $store->invalidate();
        $fresh = $this->track($store->facets('lib-1'));

        $transport->respondJson(0, $this->facetsPayload('Stale'));
        $coalesced = $this->track($store->facets('lib-1'));
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight fetch still coalesces callers');

        $transport->respondJson(1, $this->facetsPayload('Fresh'));
        self::assertSame(['genres' => ['Fresh']], $fresh->value);
        self::assertSame(['genres' => ['Fresh']], $coalesced->value);
        self::assertSame(['genres' => ['Fresh']], $this->track($store->facets('lib-1'))->value, 'the cache holds the fresh facets');
        self::assertSame(2, $transport->requestCount());
    }

    public function testMusicWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new MusicStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $caller = $this->track($store->ensureRange(0, 0));
        $store->invalidate();
        $transport->respondJson(0, $this->albumsPage('Stale'));

        self::assertSame('Stale', $caller->value->albums[0]->name, 'the caller still settles with its response');

        $this->track($store->ensureRange(0, 0));
        self::assertSame(2, $transport->requestCount(), 'the stale music write was not cached, so the next range refetches');
    }

    public function testStaleMusicWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new MusicStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->ensureRange(0, 0));
        $store->invalidate();
        $fresh = $this->track($store->ensureRange(0, 0));

        $transport->respondJson(0, $this->albumsPage('Stale'));
        $coalesced = $this->track($store->ensureRange(0, 0));
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight fetch still coalesces callers');

        $transport->respondJson(1, $this->albumsPage('Fresh'));
        self::assertSame('Fresh', $fresh->value->albums[0]->name);
        self::assertSame('Fresh', $coalesced->value->albums[0]->name);
        self::assertSame(2, $transport->requestCount(), 'the fresh page is cached');
        $this->track($store->ensureRange(0, 0));
        self::assertSame(2, $transport->requestCount());
    }

    public function testArtistAlbumsWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new ArtistAlbumsStore(new ApiClient('https://old.example', $transport), 'Some Artist', 60.0, $this->fixedClock());

        $caller = $this->track($store->ensureRange(0, 0));
        $store->invalidate();
        $transport->respondJson(0, $this->albumsPage('Stale'));

        self::assertSame('Stale', $caller->value->albums[0]->name);

        $this->track($store->ensureRange(0, 0));
        self::assertSame(2, $transport->requestCount(), 'the stale artist-albums write was not cached');
    }

    public function testStaleArtistAlbumsWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new ArtistAlbumsStore(new ApiClient('https://old.example', $transport), 'Some Artist', 60.0, $this->fixedClock());

        $this->track($store->ensureRange(0, 0));
        $store->invalidate();
        $fresh = $this->track($store->ensureRange(0, 0));

        $transport->respondJson(0, $this->albumsPage('Stale'));
        $this->track($store->ensureRange(0, 0));
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight fetch still coalesces callers');

        $transport->respondJson(1, $this->albumsPage('Fresh'));
        self::assertSame('Fresh', $fresh->value->albums[0]->name);
        self::assertSame(2, $transport->requestCount());
    }

    public function testMusicArtistsWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new MusicArtistsStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $caller = $this->track($store->ensureRange(0, 0));
        $store->invalidate();
        $transport->respondJson(0, $this->artistsPage('Stale'));

        self::assertCount(1, $caller->value->artists, 'the caller still settles with its response');

        $this->track($store->ensureRange(0, 0));
        self::assertSame(2, $transport->requestCount(), 'the stale music-artists write was not cached');
    }

    public function testStaleMusicArtistsWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new MusicArtistsStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->ensureRange(0, 0));
        $store->invalidate();
        $fresh = $this->track($store->ensureRange(0, 0));

        $transport->respondJson(0, $this->artistsPage('Stale'));
        $this->track($store->ensureRange(0, 0));
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight fetch still coalesces callers');

        $transport->respondJson(1, $this->artistsPage('Fresh'));
        self::assertCount(1, $fresh->value->artists);
        self::assertSame(2, $transport->requestCount());
    }

    public function testBooksWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new BooksStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $caller = $this->track($store->page(null, 50, 0));
        $store->invalidate();
        $transport->respondJson(0, $this->booksPage('Stale'));

        self::assertCount(1, $caller->value->books, 'the caller still settles with its response');

        $this->track($store->page(null, 50, 0));
        self::assertSame(2, $transport->requestCount(), 'the stale books write was not cached, so the next page refetches');
    }

    public function testStaleBooksWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new BooksStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->page(null, 50, 0));
        $store->invalidate();
        $fresh = $this->track($store->page(null, 50, 0));

        $transport->respondJson(0, $this->booksPage('Stale'));
        $this->track($store->page(null, 50, 0));
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight fetch still coalesces callers');

        $transport->respondJson(1, $this->booksPage('Fresh'));
        self::assertCount(1, $fresh->value->books);
        self::assertSame(2, $transport->requestCount(), 'the fresh page is cached');
        $this->track($store->page(null, 50, 0));
        self::assertSame(2, $transport->requestCount());
    }

    public function testPhotosWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new PhotosStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $caller = $this->track($store->ensureRange('lib-1', 0, 0));
        $store->invalidate();
        $transport->respondJson(0, $this->albumsPage('Stale'));

        self::assertCount(1, $caller->value->albums, 'the caller still settles with its response');

        $this->track($store->ensureRange('lib-1', 0, 0));
        self::assertSame(2, $transport->requestCount(), 'the stale photos write was not cached, so the next range refetches');
    }

    public function testStalePhotosWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new PhotosStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->ensureRange('lib-1', 0, 0));
        $store->invalidate();
        $fresh = $this->track($store->ensureRange('lib-1', 0, 0));

        $transport->respondJson(0, $this->albumsPage('Stale'));
        $this->track($store->ensureRange('lib-1', 0, 0));
        self::assertSame(2, $transport->requestCount(), 'the fresh in-flight fetch still coalesces callers');

        $transport->respondJson(1, $this->albumsPage('Fresh'));
        self::assertCount(1, $fresh->value->albums);
        self::assertSame(2, $transport->requestCount());
    }

    public function testStaleForcedAlbumsWriteDoesNotClearAFreshInFlightSlot(): void
    {
        $transport = new DeferredTransport();
        $store = new PhotosStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->albums('lib-1', true));
        $store->invalidate();
        $fresh = $this->track($store->albums('lib-1', true));

        $transport->respondJson(0, $this->albumsPage('Stale'));
        $this->track($store->albums('lib-1', true));
        self::assertSame(2, $transport->requestCount(), 'the stale forced settle must not free the fresh forced slot');

        $transport->respondJson(1, $this->albumsPage('Fresh'));
        self::assertCount(1, $fresh->value);
    }

    public function testAudiobooksWriteStartedBeforeInvalidateIsDiscarded(): void
    {
        $transport = new DeferredTransport();
        $store = new AudiobooksStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $caller = $this->track($store->page(null, 100, 0));
        $store->invalidate();
        $transport->respondJson(0, $this->audiobooksPage());

        self::assertCount(1, $caller->value->audiobooks, 'the caller still settles with its response');

        $this->track($store->page(null, 100, 0));
        self::assertSame(2, $transport->requestCount(), 'the stale audiobooks page write was not cached');
    }

    public function testStaleAudiobooksPageWriteDoesNotClearAFreshInFlightFetch(): void
    {
        $transport = new DeferredTransport();
        $store = new AudiobooksStore(new ApiClient('https://old.example', $transport), 60.0, $this->fixedClock());

        $this->track($store->page(null, 100, 0));
        $store->invalidate();
        $fresh = $this->track($store->page(null, 100, 0));

        // The stale chain settles mid-flight; its (epoch-discarded) write must
        // not free the fresh chain's in-flight slot.
        $transport->respondJson(0, $this->audiobooksPage());
        $late = $this->track($store->page(null, 100, 0));
        self::assertSame(2, $transport->requestCount(), 'the fresh audiobooks chain still coalesces callers');

        $transport->respondJson(1, $this->audiobooksPage());
        self::assertSame($fresh->value, $late->value, 'the late caller rode the fresh chain');
        $this->track($store->page(null, 100, 0));
        self::assertSame(2, $transport->requestCount(), 'the fresh page is cached');
    }

    /**
     * Census: every generation-aware store in src/Store must carry the epoch
     * law — a bumped counter in invalidate(), a capture/compare guard on its
     * settle paths, and the counter property itself. A new caching store that
     * forgets the idiom (or a store whose guard is deleted) reddens this test;
     * the per-store behaviour tests above give the same redness with teeth on
     * the current roster, this pin is the fail-loud net for the future one.
     *
     * AuthStore is exempt and asserted to stay the only exemption: it keeps no
     * TTL cache and has no invalidate() — its isolation lives in per-server
     * token keying (CU-004) instead of generations. If a future store joins
     * the exempt list, classify it consciously by updating this expectation.
     */
    public function testEveryCacheStoreHonorsTheEpoch(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/src/Store/*Store.php');
        self::assertIsArray($files, 'the store census glob resolved');
        self::assertNotEmpty($files, 'the store census found src/Store/*Store.php');
        sort($files);

        $exempt = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            if (!str_contains($source, 'function invalidate')) {
                $exempt[] = basename($file);
                continue;
            }

            foreach (
                [
                    'the epoch counter property' => 'private int $epoch',
                    'the capture/compare guard' => '$epoch === $this->epoch',
                    'the invalidate() bump' => '++$this->epoch',
                ] as $label => $marker
            ) {
                self::assertStringContainsString(
                    $marker,
                    $source,
                    basename($file) . ' declares invalidate() but is missing ' . $label . ' — the epoch law is mandatory for TTL caches.',
                );
            }
        }

        self::assertSame(
            ['AuthStore.php'],
            $exempt,
            'only AuthStore may sit outside the epoch law; classify any newcomer deliberately.',
        );
    }
}
