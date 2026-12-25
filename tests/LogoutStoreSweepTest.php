<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\LoginDoneMsg;
use Phlix\Console\Msg\RequestLogoutMsg;
use Phlix\Console\Route;
use Phlix\Console\Store\AudiobooksStore;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\BooksStore;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Store\MusicArtistsStore;
use Phlix\Console\Store\MusicStore;
use Phlix\Console\Store\PhotosStore;
use Phlix\Console\Tests\Support\DeferredTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Image\Mosaic;

/**
 * [review console-api-010 / phlix-console-client__api::S-api-009] The bearer
 * is not the only actor-scoped state: every cache the App holds is keyed to
 * whoever fetched it, so BOTH sides of an account switch — the logout and the
 * authenticated re-entry (login/restore) — must run the store sweep. A page
 * fetched for the previous user must never render for the next one.
 *
 * The proof shape is the one {@see ServerSwitchInvalidationTest} established:
 * the stores are final, so the invalidate() spy is behavioural — a cached
 * load refetching after the transition is exactly what "the slot was dropped"
 * means on a store that never hands its cache out without a TTL hit.
 */
final class LogoutStoreSweepTest extends TestCase
{
    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        // Logout persists the queued revocation and the auth drop touches the
        // token file, so keep config out of the real home.
        $this->dir = sys_get_temp_dir() . '/phlix-sweep-' . bin2hex(random_bytes(6));
        $this->prevXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
    }

    protected function tearDown(): void
    {
        $this->prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $this->prevXdg);
        foreach (glob($this->dir . '/phlix/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/phlix');
        @rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * Every App-held store: the constructor parameter name, the class, a
     * loader that fills one cache slot, and the wire payload that settles it.
     *
     * @return array<string, array{0: string, 1: class-string, 2: \Closure(object): mixed, 3: array<string, mixed>}>
     */
    public static function appHeldStores(): array
    {
        return [
            'libraries' => [
                'libraries', LibrariesStore::class,
                static fn (LibrariesStore $store): mixed => $store->all(),
                ['libraries' => [['id' => 'l1', 'name' => 'Movies', 'type' => 'movie']]],
            ],
            'media' => [
                'media', MediaStore::class,
                static fn (MediaStore $store): mixed => $store->page(MediaQuery::forLibrary('lib-1', limit: 18)),
                ['items' => [['id' => 'm1', 'name' => 'Old', 'type' => 'movie']], 'total' => 1, 'offset' => 0, 'limit' => 18],
            ],
            'facets' => [
                'facets', FacetsStore::class,
                static fn (FacetsStore $store): mixed => $store->facets('lib-1'),
                ['genres' => ['Action']],
            ],
            'music' => [
                'music', MusicStore::class,
                static fn (MusicStore $store): mixed => $store->ensureRange(0, 24, 100),
                ['albums' => [[
                    'name' => 'Abbey Road', 'artist' => 'The Beatles', 'year' => 1969, 'track_count' => 1,
                    'tracks' => [['id' => 't1', 'name' => 'x', 'metadata' => ['title' => 'Come Together', 'duration_secs' => 259]]],
                ]], 'total' => 1, 'limit' => 100, 'offset' => 0],
            ],
            'books' => [
                'books', BooksStore::class,
                static fn (BooksStore $store): mixed => $store->page('lib-1', 24, 0),
                ['books' => [['id' => 'b1', 'name' => 'x.epub', 'path' => '/x/x.epub', 'metadata' => ['title' => 'Dune', 'author' => 'Frank Herbert']]], 'limit' => 24, 'offset' => 0],
            ],
            'audiobooks' => [
                'audiobooks', AudiobooksStore::class,
                static fn (AudiobooksStore $store): mixed => $store->page('lib-1', 100, 0),
                ['audiobooks' => [['id' => 'a1', 'title' => 'Dune', 'metadata' => ['author' => 'Frank Herbert']]], 'limit' => 100, 'offset' => 0],
            ],
            'photos' => [
                'photos', PhotosStore::class,
                static fn (PhotosStore $store): mixed => $store->albums('lib-1'),
                ['albums' => [[
                    'id' => 'album-1', 'date' => '2023-11-14', 'photo_count' => 1,
                    'cover_photo' => ['id' => 'p1', 'name' => 'a.jpg', 'thumbnail_url' => '/t/p1', 'full_url' => '/f/p1'],
                    'photos' => [['id' => 'p1', 'name' => 'a.jpg', 'thumbnail_url' => '/t/p1', 'full_url' => '/f/p1']],
                ]]],
            ],
            'musicArtists' => [
                'musicArtists', MusicArtistsStore::class,
                static fn (MusicArtistsStore $store): mixed => $store->ensureRange(0, 9, 10),
                ['artists' => [['name' => '0'], ['name' => '1'], ['name' => '2'], ['name' => '3'], ['name' => '4'], ['name' => '5'], ['name' => '6'], ['name' => '7'], ['name' => '8'], ['name' => '9']], 'total' => 100, 'limit' => 10, 'offset' => 0],
            ],
            'favorites' => [
                'favorites', FavoritesStore::class,
                static fn (FavoritesStore $store): mixed => $store->page(),
                ['items' => [['id' => 'm1', 'name' => 'Movie One', 'type' => 'movie']], 'total' => 1, 'limit' => 100, 'offset' => 0],
            ],
        ];
    }

    /**
     * An App wired with one instance of EVERY App-held store (the real
     * construction shape), so the sweep must reach each of them; the store
     * under test is the one the caller keeps a handle on.
     *
     * @return array{App, DeferredTransport, object}
     */
    private function appWithAllStores(string $param, string $class, bool $withToken): array
    {
        $transport = new DeferredTransport();
        $api = new ApiClient('https://srv.example', $transport);
        $clock = static fn (): float => 1000.0;
        $make = static fn (string $c): object => new $c($api, 60.0, $clock);
        /** @var array<string, object> $stores */
        $stores = [];
        foreach (array_column(self::appHeldStores(), 1) as $c) {
            $stores[$c] = $make($c);
        }

        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'One', url: 'https://srv.example')],
            activeServerId: 's1',
        );
        if ($withToken) {
            // A live bearer makes requestLogout take its full shape: the
            // revoke POST fires, the queue row persists, the local drop runs.
            $api->setToken(new TokenBundle('stored-access', 'stored-refresh', 'Bearer', null));
        }
        $app = new App(
            $config,
            new AuthStore($api, TokenStore::default()),
            $api,
            $stores[LibrariesStore::class],
            $stores[MediaStore::class],
            new PosterLoader(Mosaic::halfBlock()),
            [],
            facets: $stores[FacetsStore::class],
            music: $stores[MusicStore::class],
            books: $stores[BooksStore::class],
            audiobooks: $stores[AudiobooksStore::class],
            photos: $stores[PhotosStore::class],
            musicArtists: $stores[MusicArtistsStore::class],
            favorites: $stores[FavoritesStore::class],
        );

        return [$app, $transport, $stores[$class]];
    }

    /** Fill one cache slot and prove it is cached: load, settle, reload rides the TTL. */
    private function prime(\Closure $load, object $store, DeferredTransport $transport, array $payload): void
    {
        $load($store);
        $transport->respondJson(0, $payload);
        self::assertSame(1, $transport->requestCount(), 'precondition: the load fetched once');
        $load($store);
        self::assertSame(1, $transport->requestCount(), 'precondition: a repeat load within the TTL rides the cache');
    }

    #[DataProvider('appHeldStores')]
    public function testLogoutDropsEveryAppHeldStoreCache(
        string $param,
        string $class,
        \Closure $load,
        array $payload,
    ): void {
        [$app, $transport, $store] = $this->appWithAllStores($param, $class, withToken: true);
        $this->prime($load, $store, $transport, $payload);

        [$next] = $app->update(new RequestLogoutMsg());

        self::assertSame(Route::Login, $next->route(), 'the logout lands on login');
        $base = $transport->requestCount();
        $load($store);
        self::assertSame(
            $base + 1,
            $transport->requestCount(),
            $class . ': the logout drops the cached page, so it refetches — a signed-out App serves the next actor nothing of this one',
        );
    }

    #[DataProvider('appHeldStores')]
    public function testAuthenticatedReEntryDropsEveryAppHeldStoreCache(
        string $param,
        string $class,
        \Closure $load,
        array $payload,
    ): void {
        [$app, $transport, $store] = $this->appWithAllStores($param, $class, withToken: false);
        $this->prime($load, $store, $transport, $payload);

        [$next] = $app->update(new LoginDoneMsg(AuthUser::fromArray(['id' => 'u2', 'username' => 'bob'])));

        self::assertSame(Route::Browse, $next->route(), 'the login lands on browse');
        $base = $transport->requestCount();
        $load($store);
        self::assertSame(
            $base + 1,
            $transport->requestCount(),
            $class . ': re-entry drops the cached page, so it refetches — the sweep runs on the login/restore path, not just on switch',
        );
    }

    public function testAccountSwitchServesTheFreshActorNoPriorRows(): void
    {
        // The headline acceptance: actor A's favorites page is cached, A logs
        // out, B logs in, and B's first favorites read must wait on a NEW
        // request and render B's rows — never A's from the shared store.
        $load = static fn (FavoritesStore $store): mixed => $store->page();
        $transport = new DeferredTransport();
        $api = new ApiClient('https://srv.example', $transport);
        $favorites = new FavoritesStore($api, 60.0, static fn (): float => 1000.0);
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'One', url: 'https://srv.example')],
            activeServerId: 's1',
        );
        $app = new App(
            $config,
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api, 60.0, static fn (): float => 1000.0),
            new MediaStore($api, 60.0, static fn (): float => 1000.0),
            new PosterLoader(Mosaic::halfBlock()),
            [],
            favorites: $favorites,
        );

        $favorites->page();
        $transport->respondJson(0, ['items' => [['id' => 'mA', 'name' => 'Alice One', 'type' => 'movie']], 'total' => 1, 'limit' => 100, 'offset' => 0]);
        $alice = null;
        $favorites->page()->then(static function ($page) use (&$alice): void {
            $alice = $page;
        });
        self::assertNotNull($alice, 'precondition: the first actor\'s page is cached');
        self::assertSame('Alice One', $alice->items[0]->name);

        [$loggedOut] = $app->update(new RequestLogoutMsg());
        [$asBob] = $loggedOut->update(new LoginDoneMsg(AuthUser::fromArray(['id' => 'uB', 'username' => 'bob'])));
        self::assertSame(Route::Browse, $asBob->route(), 'precondition: the switch-account login entered browse');

        // goBrowse's BrowseScreen::init() fires its own load on entry, so the
        // favorites refetch is the LAST request, not the next index.
        $base = $transport->requestCount();
        $bob = null;
        $favorites->page()->then(static function ($page) use (&$bob): void {
            $bob = $page;
        });
        self::assertNull($bob, 'the fresh login does not serve the previous actor\'s rows from the shared store');
        self::assertSame($base + 1, $transport->requestCount(), 'the post-switch read is an in-flight fetch, not a cache hit');

        $transport->respondJson($transport->requestCount() - 1, ['items' => [['id' => 'mB', 'name' => 'Bob One', 'type' => 'movie']], 'total' => 1, 'limit' => 100, 'offset' => 0]);
        self::assertNotNull($bob, 'the new actor\'s own page settles the fetch');
        self::assertSame('Bob One', $bob->items[0]->name);
        self::assertStringNotContainsString('Alice', $bob->items[0]->name);
    }
}
