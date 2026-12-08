<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SwitchServerMsg;
use Phlix\Console\Route;
use Phlix\Console\Screen\Teardownable;
use Phlix\Console\Store\AuthStore;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Image\Mosaic;

/**
 * A server switch invalidates the library and media stores the App holds, and a
 * response that was in flight against the old server must not repopulate them.
 */
final class ServerSwitchInvalidationTest extends TestCase
{
    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        // The switch persists the active server id, so keep config out of the real home.
        $this->dir = sys_get_temp_dir() . '/phlix-switch-' . bin2hex(random_bytes(6));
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

    /** @return array{App, LibrariesStore, MediaStore, DeferredTransport} */
    private function bootTwoServers(): array
    {
        $transport = new DeferredTransport();
        $api = new ApiClient('https://one.example', $transport);
        $libraries = new LibrariesStore($api, 60.0, static fn (): float => 1000.0);
        $media = new MediaStore($api, 60.0, static fn (): float => 1000.0);
        $config = new Config(
            servers: [
                new ServerEntry(id: 's1', label: 'One', url: 'https://one.example'),
                new ServerEntry(id: 's2', label: 'Two', url: 'https://two.example'),
            ],
            activeServerId: 's1',
        );
        $app = App::boot($config, new AuthStore($api, TokenStore::default()), $api, $libraries, $media, new PosterLoader(Mosaic::halfBlock()));

        return [$app, $libraries, $media, $transport];
    }

    /**
     * An App constructed with an explicit shared FacetsStore (the copy seams
     * forward the same instance) so the test can watch that exact store.
     *
     * @return array{App, FacetsStore, DeferredTransport}
     */
    private function appWithFacetsStore(): array
    {
        $transport = new DeferredTransport();
        $api = new ApiClient('https://one.example', $transport);
        $config = new Config(
            servers: [
                new ServerEntry(id: 's1', label: 'One', url: 'https://one.example'),
                new ServerEntry(id: 's2', label: 'Two', url: 'https://two.example'),
            ],
            activeServerId: 's1',
        );
        $facets = new FacetsStore($api, 60.0, static fn (): float => 1000.0);
        $app = new App(
            $config,
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api, 60.0, static fn (): float => 1000.0),
            new MediaStore($api, 60.0, static fn (): float => 1000.0),
            new PosterLoader(Mosaic::halfBlock()),
            [],
            facets: $facets,
        );

        return [$app, $facets, $transport];
    }

    public function testServerSwitchInvalidatesTheFacetsStore(): void
    {
        [$app, $facets, $transport] = $this->appWithFacetsStore();

        $facets->facets('lib-1');
        $transport->respondJson(0, ['genres' => ['Action']]);
        self::assertSame(1, $transport->requestCount());
        $facets->facets('lib-1');
        self::assertSame(1, $transport->requestCount(), 'precondition: the facets slot is cached');

        $app->update(new SwitchServerMsg('s2'));

        $facets->facets('lib-1');
        self::assertSame(2, $transport->requestCount(), 'the switch drops the cached facets, so they refetch');
        self::assertStringStartsWith('https://two.example', $transport->requests[1]['url'], 'the refetched facets are addressed to the new server');
    }

    public function testServerSwitchInvalidatesTheLibraryAndMediaStores(): void
    {
        [$app, $libraries, $media, $transport] = $this->bootTwoServers();
        $query = MediaQuery::forLibrary('lib-1', limit: 18);
        $base = $transport->requestCount();

        $libraries->all();
        $transport->respondJson($base, ['libraries' => [['id' => 'l1', 'name' => 'Movies', 'type' => 'movie']]]);
        $media->page($query);
        $transport->respondJson($base + 1, ['items' => [['id' => 'm1', 'name' => 'Old', 'type' => 'movie']], 'total' => 1, 'offset' => 0, 'limit' => 18]);
        self::assertNotNull($libraries->cached(), 'precondition: the library list is cached');

        $app->update(new SwitchServerMsg('s2'));

        self::assertNull($libraries->cached(), 'the switch drops the cached library list');
        $media->page($query);
        self::assertSame($base + 3, $transport->requestCount(), 'the switch drops the cached media page, so it refetches');
    }

    public function testResponseFromTheOldServerSettlingAfterTheSwitchIsNotCached(): void
    {
        [$app, $libraries, , $transport] = $this->bootTwoServers();
        $base = $transport->requestCount();

        $libraries->all();
        $app->update(new SwitchServerMsg('s2'));
        // The browse screen re-enters after the switch and refetches, which re-creates
        // the cache slot; only the epoch guard stops the old server's late write.
        $libraries->all();
        self::assertSame($base + 2, $transport->requestCount(), 'the post-switch fetch goes to the new server');
        self::assertStringStartsWith('https://two.example', $transport->requests[$base + 1]['url'], 'the post-switch fetch is addressed to the new server');

        $transport->respondJson($base, ['libraries' => [['id' => 'old', 'name' => 'Stale', 'type' => 'movie']]]);
        self::assertNull($libraries->cached(), 'a library list from the previous server is not cached after the switch');

        $transport->respondJson($base + 1, ['libraries' => [['id' => 'new', 'name' => 'Fresh', 'type' => 'movie']]]);
        $cached = $libraries->cached();
        self::assertNotNull($cached, 'the new server\'s list is cached once it settles');
        self::assertSame('Fresh', $cached[0]->name);
    }

    public function testMediaPageFromTheOldServerSettlingAfterTheSwitchIsNotServed(): void
    {
        [$app, , $media, $transport] = $this->bootTwoServers();
        $query = MediaQuery::forLibrary('lib-1', limit: 18);
        $base = $transport->requestCount();

        $media->page($query);
        $app->update(new SwitchServerMsg('s2'));
        $pending = null;
        $media->page($query)->then(static function (MediaPage $page) use (&$pending): void {
            $pending = $page;
        });
        self::assertSame($base + 2, $transport->requestCount(), 'the post-switch page goes to the new server');
        self::assertStringStartsWith('https://two.example', $transport->requests[$base + 1]['url'], 'the post-switch page is addressed to the new server');

        $transport->respondJson($base, ['items' => [['id' => 'old', 'name' => 'Stale', 'type' => 'movie']], 'total' => 1, 'offset' => 0, 'limit' => 18]);

        // The old response must not seed the page cache, so a repeat call still waits on
        // the new server's in-flight fetch instead of being served the stale page.
        $served = null;
        $media->page($query)->then(static function (MediaPage $page) use (&$served): void {
            $served = $page;
        });
        self::assertNull($served, 'a page from the previous server is not served from the cache after the switch');
        self::assertSame($base + 2, $transport->requestCount(), 'the repeat call joins the in-flight fetch rather than refetching');

        $transport->respondJson($base + 1, ['items' => [['id' => 'new', 'name' => 'Fresh', 'type' => 'movie']], 'total' => 1, 'offset' => 0, 'limit' => 18]);
        self::assertNotNull($pending, 'the post-switch caller receives the new server\'s page');
        self::assertSame('Fresh', $pending->items[0]->name);
    }

    /**
     * The paged store family (music / books / audiobooks / photos / artists)
     * plus favorites now live on the App [phlix-console-api-006]: one instance
     * for the whole session, so a switch must wipe every one of them — a page
     * fetched from the old server must never render after the base URL moved.
     *
     * @return array<string, array{0: class-string, 1: string, 2: \Closure(ApiClient): object, 3: \Closure(object): void, 4: array<string, mixed>}>
     */
    public static function appHeldPagedStores(): array
    {
        return [
            'music' => [
                MusicStore::class, 'music',
                static fn (ApiClient $api): MusicStore => new MusicStore($api, 60.0, static fn (): float => 1000.0),
                static function (MusicStore $store): void {
                    $store->ensureRange(0, 24, 100);
                },
                ['albums' => [[
                    'name' => 'Abbey Road', 'artist' => 'The Beatles', 'year' => 1969, 'track_count' => 1,
                    'tracks' => [['id' => 't1', 'name' => 'x', 'metadata' => ['title' => 'Come Together', 'duration_secs' => 259]]],
                ]], 'total' => 1, 'limit' => 100, 'offset' => 0],
            ],
            'books' => [
                BooksStore::class, 'books',
                static fn (ApiClient $api): BooksStore => new BooksStore($api, 60.0, static fn (): float => 1000.0),
                static function (BooksStore $store): void {
                    $store->page("lib-1", 24, 0);
                },
                ['books' => [['id' => 'b1', 'name' => 'x.epub', 'path' => '/x/x.epub', 'metadata' => ['title' => 'Dune', 'author' => 'Frank Herbert']]], 'limit' => 24, 'offset' => 0],
            ],
            'audiobooks' => [
                AudiobooksStore::class, 'audiobooks',
                static fn (ApiClient $api): AudiobooksStore => new AudiobooksStore($api, 60.0, static fn (): float => 1000.0),
                static function (AudiobooksStore $store): void {
                    $store->page("lib-1", 100, 0);
                },
                ['audiobooks' => [['id' => 'a1', 'title' => 'Dune', 'metadata' => ['author' => 'Frank Herbert']]], 'limit' => 100, 'offset' => 0],
            ],
            'photos' => [
                PhotosStore::class, 'photos',
                static fn (ApiClient $api): PhotosStore => new PhotosStore($api, 60.0, static fn (): float => 1000.0),
                static function (PhotosStore $store): void {
                    $store->albums("lib-1");
                },
                ['albums' => [[
                    'id' => 'album-1', 'date' => '2023-11-14', 'photo_count' => 1,
                    'cover_photo' => ['id' => 'p1', 'name' => 'a.jpg', 'thumbnail_url' => '/t/p1', 'full_url' => '/f/p1'],
                    'photos' => [['id' => 'p1', 'name' => 'a.jpg', 'thumbnail_url' => '/t/p1', 'full_url' => '/f/p1']],
                ]]],
            ],
            'musicArtists' => [
                MusicArtistsStore::class, 'musicArtists',
                static fn (ApiClient $api): MusicArtistsStore => new MusicArtistsStore($api, 60.0, static fn (): float => 1000.0),
                static function (MusicArtistsStore $store): void {
                    $store->ensureRange(0, 9, 10);
                },
                ['artists' => [['name' => '0'], ['name' => '1'], ['name' => '2'], ['name' => '3'], ['name' => '4'], ['name' => '5'], ['name' => '6'], ['name' => '7'], ['name' => '8'], ['name' => '9']], 'total' => 100, 'limit' => 10, 'offset' => 0],
            ],
            'favorites' => [
                FavoritesStore::class, 'favorites',
                static fn (ApiClient $api): FavoritesStore => new FavoritesStore($api, 60.0, static fn (): float => 1000.0),
                static function (FavoritesStore $store): void {
                    $store->page();
                },
                ['items' => [['id' => 'm1', 'name' => 'Movie One', 'type' => 'movie']], 'total' => 1, 'limit' => 100, 'offset' => 0],
            ],
        ];
    }

    #[DataProvider('appHeldPagedStores')]
    public function testServerSwitchInvalidatesEveryAppHeldPagedStore(
        string $class,
        string $param,
        \Closure $makeStore,
        \Closure $load,
        array $payload,
    ): void {
        $transport = new DeferredTransport();
        $api = new ApiClient('https://one.example', $transport);
        $config = new Config(
            servers: [
                new ServerEntry(id: 's1', label: 'One', url: 'https://one.example'),
                new ServerEntry(id: 's2', label: 'Two', url: 'https://two.example'),
            ],
            activeServerId: 's1',
        );
        $store = $makeStore($api);
        $app = new App(
            $config,
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api, 60.0, static fn (): float => 1000.0),
            new MediaStore($api, 60.0, static fn (): float => 1000.0),
            new PosterLoader(Mosaic::halfBlock()),
            [],
            ...[$param => $store],
        );

        $load($store);
        $transport->respondJson(0, $payload);
        self::assertSame(1, $transport->requestCount(), $class . ': precondition — the load fetched once');
        $load($store);
        self::assertSame(1, $transport->requestCount(), $class . ': a repeat load within the TTL rides the App-held cache');

        $app->update(new SwitchServerMsg('s2'));

        $load($store);
        self::assertSame(2, $transport->requestCount(), $class . ': the switch drops the cached page, so it refetches');
        self::assertStringStartsWith('https://two.example', $transport->requests[1]['url'], $class . ': the refetch is addressed to the new server');
    }

    public function testSwitchingToAnUnknownServerKeepsTheStackAndOnlyToasts(): void
    {
        // [finding console-shell-030] The refusal arm used to return an EMPTY
        // stack, pushing the App onto no screen at all — a typo'd or stale server
        // id blanked the live session. It must stay a toast-only refusal: the
        // screen the user is standing on survives, nothing is torn down, and no
        // request fires against any server.
        $transport = new DeferredTransport();
        $api = new ApiClient('https://one.example', $transport);
        $config = new Config(
            servers: [
                new ServerEntry(id: 's1', label: 'One', url: 'https://one.example'),
                new ServerEntry(id: 's2', label: 'Two', url: 'https://two.example'),
            ],
            activeServerId: 's1',
        );
        $screen = new SwitchProbeScreen();
        $app = new App(
            $config,
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api, 60.0, static fn (): float => 1000.0),
            new MediaStore($api, 60.0, static fn (): float => 1000.0),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => $screen]],
        );

        self::assertSame(1, $app->stackDepth(), 'precondition — one frame is on the stack');

        [$kept, $cmd] = $app->update(new SwitchServerMsg('no-such-server'));

        self::assertSame(1, $kept->stackDepth(), 'an unknown server does not wipe the stack');
        self::assertSame($screen, $kept->screen(), 'the screen the user was on survives untouched');
        self::assertNotNull($cmd, 'the refusal is surfaced as a toast');
        $toast = $cmd();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Server not found', $toast->message);
        self::assertSame(0, $screen->teardownCalls, 'the surviving screen is never torn down');
        self::assertSame(0, $transport->requestCount(), 'the refusal fires no request against any server');
    }
}

/**
 * A stack-frame double that records teardown calls, so the unknown-server test
 * can prove the refusal neither clears the stack nor disposes of its screen.
 */
final class SwitchProbeScreen implements Model, Teardownable
{
    public int $teardownCalls = 0;

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        return [$this, null];
    }

    public function view(): string
    {
        return '';
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }

    public function teardown(): void
    {
        ++$this->teardownCalls;
    }
}
