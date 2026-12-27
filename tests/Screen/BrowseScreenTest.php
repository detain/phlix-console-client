<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Dto\ContinueWatchingItem;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\BrowseMostWatchedFailedMsg;
use Phlix\Console\Msg\BrowseMostWatchedLoadedMsg;
use Phlix\Console\Msg\BrowsePosterFlushMsg;
use Phlix\Console\Msg\ContinueWatchingLoadedMsg;
use Phlix\Console\Msg\FavoritesFailedMsg;
use Phlix\Console\Msg\LibrariesFailedMsg;
use Phlix\Console\Msg\LibrariesLoadedMsg;
use Phlix\Console\Msg\LibraryKind;
use Phlix\Console\Msg\LibraryMediaLoadedMsg;
use Phlix\Console\Msg\NextUpFailedMsg;
use Phlix\Console\Msg\NextUpLoadedMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\OpenLibraryMsg;
use Phlix\Console\Msg\OpenPlaylistsMsg;
use Phlix\Console\Msg\OpenWatchHistoryMsg;
use Phlix\Console\Msg\PosterLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Screen\GridSweep;
use Phlix\Console\Screen\RailStack;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use Phlix\Console\Msg\RequestQuitMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Image\Mosaic;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

final class BrowseScreenTest extends TestCase
{
    use PromiseHarness;

    private ?SocketServer $socket = null;

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    private function screen(): BrowseScreen
    {
        return $this->screenWith(new FakeTransport());
    }

    private function screenWith(FakeTransport $transport, ?PosterLoader $posters = null, string $base = 'https://srv', int $cols = 120): BrowseScreen
    {
        $api = new ApiClient($base, $transport);

        return new BrowseScreen(
            AuthUser::fromArray(['id' => 'u', 'username' => 'joe', 'display_name' => 'Joe Huss']),
            new LibrariesStore($api),
            new MediaStore($api),
            new FavoritesStore($api),
            $posters ?? new PosterLoader(Mosaic::halfBlock()),
            $base,
            cols: $cols,
            rows: 40,
        );
    }

    private function library(string $id, string $name): Library
    {
        return Library::fromArray(['id' => $id, 'name' => $name, 'type' => 'movie']);
    }

    private function page(string ...$ids): MediaPage
    {
        $items = [];
        foreach ($ids as $id) {
            $items[] = ['id' => $id, 'name' => 'Item ' . $id, 'type' => 'movie', 'poster_url' => "https://p/{$id}.jpg"];
        }

        return MediaPage::fromArray(['items' => $items, 'total' => count($ids), 'limit' => 18, 'offset' => 0]);
    }

    public function testInitLoadsData(): void
    {
        self::assertInstanceOf(\Closure::class, $this->screen()->init());
    }

    public function testLoadingViewBeforeData(): void
    {
        $view = $this->screen()->view();

        self::assertStringContainsString('Loading', $view);
        self::assertStringContainsString('Joe Huss', $view);
    }

    // ---- CU-049: zero libraries is a STATE, not an eternal spinner --------

    private function adminScreen(): BrowseScreen
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return new BrowseScreen(
            AuthUser::fromArray(['id' => 'u', 'username' => 'joe', 'display_name' => 'Joe Huss', 'is_admin' => true]),
            new LibrariesStore($api),
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
            cols: 120,
            rows: 40,
        );
    }

    public function testAnEmptyLibraryListRendersAnHonestEmptyState(): void
    {
        [$next] = $this->screen()->update(new LibrariesLoadedMsg([]));

        $view = $next->view();

        self::assertStringNotContainsString('Loading', $view, 'nothing is pending any more — the spinner must stop lying');
        self::assertStringContainsString('No libraries yet.', $view, 'the empty state names itself');
        self::assertStringContainsString('Ask an administrator', $view, 'a member is told the real path forward');
        self::assertStringContainsString('R  refresh', $view, 'the empty state advertises the refresh escape key');
    }

    public function testAdminsSeeThePalettePathWhenNoLibrariesExist(): void
    {
        [$next] = $this->adminScreen()->update(new LibrariesLoadedMsg([]));

        $view = $next->view();

        // The menu labels 'Admin' + 'Libraries' are app constants (unlocalized
        // tokens), so the hint matches what the palette actually shows.
        self::assertStringContainsString('Admin → Libraries', $view, 'an admin is given the keyboard path to add one');
        self::assertStringNotContainsString('Ask an administrator', $view, 'an admin is not told to ask themselves');
    }

    public function testAFailedLibraryLoadStillExplainsItselfOverTheEmptyState(): void
    {
        [$next] = $this->screen()->update(new LibrariesFailedMsg('Could not load the libraries.'));

        $view = $next->view();

        self::assertStringContainsString('Could not load the libraries.', $view, 'the error arm keeps precedence');
        self::assertStringNotContainsString('No libraries yet.', $view, 'a failure is not silently re-labelled as an empty account');
    }

    // ---- CU-049 round-2: the published "R  refresh" hint is a REAL key --------
    // [review w13 L8 DD major] The empty-state arm shipped "R  refresh  q  quit"
    // while handleRailsKey no-oped every keystroke behind its empty-rails guard
    // — a dead key advertised in the one state the guard made reachable. These
    // drive the REAL update() key path at HANDLER level (the render pin above
    // cannot see this hole); the law they hold: the hint row never lies.

    public function testRefreshKeyReachesTheFetchFromTheEmptyState(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                              // continue-watching
            ->json(200, ['items' => []])                              // most-watched
            ->json(200, ['items' => []])                              // next-up
            ->json(200, ['libraries' => [['id' => 'lib-a', 'name' => 'Movies', 'type' => 'movie']]]);

        [$screen] = $this->screenWith($transport)->update(new LibrariesLoadedMsg([]));
        self::assertSame(0, $transport->requestCount(), 'reaching the empty state costs no requests');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the advertised "R  refresh" must reach the fetch, not die behind the empty-rails guard');

        foreach ($this->runBatch($cmd) as $msg) {
            [$screen] = $screen->update($msg);
        }

        self::assertSame(4, $transport->requestCount(), 'a refresh re-queries the browse feeds and the libraries');
        self::assertSame(['lib-a'], $screen->railIds(), 'the empty state recovers when a library appeared server-side');
    }

    public function testRefreshKeyIsLiveFromSidebarFocusInTheEmptyState(): void
    {
        // The empty-state hint row publishes "R  refresh" wherever the focus
        // ring sits — the Tab-away path must not silence the advertised key.
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])
            ->json(200, ['items' => []])
            ->json(200, ['items' => []])
            ->json(200, ['libraries' => []]);

        [$screen] = $this->screenWith($transport)->update(new LibrariesLoadedMsg([]));
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab)); // focus the (empty) sidebar

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        self::assertInstanceOf(\Closure::class, $cmd, 'refresh is focus-independent, like the q/Esc escape it shares the hint row with');

        $msgs = $this->runBatch($cmd);
        self::assertContains(LibrariesLoadedMsg::class, array_map('get_class', $msgs), 'the libraries leg of the batch ran');
        self::assertSame(4, $transport->requestCount());
    }

    public function testFilterKeyKeepsCyclingInTheEmptyState(): void
    {
        // [review w13 L8 DD info] The 'a' arm sat behind the same empty-rails
        // guard, so zero libraries froze the watch-filter mid-cycle. The
        // Favorites step is a live recovery path even without libraries —
        // the cycle stays alive in the empty state.
        $transport = (new FakeTransport())->json(200, [
            'items' => [['id' => 'f1', 'name' => 'F', 'type' => 'movie', 'poster_url' => null]],
            'total' => 1,
            'limit' => 18,
            'offset' => 0,
        ]);
        [$screen] = $this->screenWith($transport)->update(new LibrariesLoadedMsg([]));

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // All → Watched
        self::assertNull($cmd, 'the watched/unwatched steps fetch nothing while nothing is loaded');
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // Watched → Unwatched
        self::assertNull($cmd, '…and keep not fetching on the second step');
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // Unwatched → Favorites
        self::assertInstanceOf(\Closure::class, $cmd, 'the cycle must REACH the Favorites step — that is where content can appear');

        foreach ($this->runBatch($cmd) as $msg) {
            [$screen] = $screen->update($msg);
        }

        self::assertSame(1, $transport->requestCount(), 'only the Favorites step queries');
        self::assertSame(['favorites'], $screen->railIds(), 'the filter cycle recovers content even with zero libraries');
    }

    // ---- CU-049 round-3: the hint row never lies, in ANY rails state -------
    // [review w13 L8 DD major] Round-2's 'a' hoist made the favorites rail
    // liftable over zero libraries; with that rail up, the FULL sidebar hint
    // row renders — above the empty-sidebar guard that silenced H and P into
    // dead keys. Same law as the 'R' fold, one state deeper: every key the
    // published hint advertises must reach, in both rails states (favorites
    // over no libraries × populated libraries) and both focus zones.

    /** Favorites raised via the real 'a' cycle over a zero-library account. */
    private function favoritesRaisedOverZeroLibraries(int $cols = 120): BrowseScreen
    {
        $transport = (new FakeTransport())->json(200, [
            'items' => [['id' => 'f1', 'name' => 'F', 'type' => 'movie', 'poster_url' => null]],
            'total' => 1,
            'limit' => 18,
            'offset' => 0,
        ]);
        [$screen] = $this->screenWith($transport, cols: $cols)->update(new LibrariesLoadedMsg([]));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // All → Watched
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // Watched → Unwatched
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // → Favorites
        self::assertInstanceOf(\Closure::class, $cmd, 'the cycle reached its fetching step');

        foreach ($this->runBatch($cmd) as $msg) {
            [$screen] = $screen->update($msg);
        }

        self::assertSame(['favorites'], $screen->railIds(), 'the rail the conviction state needs');

        return $screen;
    }

    public function testHistoryAndPlaylistsKeysAreLiveOverAFavoritesRailWithNoLibraries(): void
    {
        // THE CONVICTION TEST: hint visible, keys advertised, press inert.
        $screen = $this->favoritesRaisedOverZeroLibraries();
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab)); // focus the empty sidebar

        self::assertTrue($screen->sidebar()->isEmpty(), 'the guard state the round-2 fold created');
        $view = $screen->view();
        self::assertStringContainsString('H  history', $view, 'the hint row advertises H here');
        self::assertStringContainsString('P  playlists', $view, '…and P');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'h'));
        self::assertInstanceOf(
            OpenWatchHistoryMsg::class,
            $cmd?->__invoke(),
            'the advertised "H  history" must reach, not die behind the empty-sidebar guard',
        );

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'P'));
        self::assertInstanceOf(
            OpenPlaylistsMsg::class,
            $cmd?->__invoke(),
            'the advertised "P  playlists" likewise — both ride the user, not the shelves',
        );
    }

    public function testEmptySidebarNeverAdvertisesLibraryMovementOrOpen(): void
    {
        // The arms that legitimately stay behind the guard (library Up/Down/
        // Enter — there is nothing to move over) must be TRIMMED from the
        // published hint, the same honesty the M-CONSOLE-71 Tab trim ships.
        $screen = $this->favoritesRaisedOverZeroLibraries();
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));

        $view = $screen->view();

        self::assertStringNotContainsString('↑↓  library', $view, 'no entries, no advertised movement');
        self::assertStringNotContainsString('↵  open', $view, 'nothing selected, no advertised open');
        self::assertStringContainsString('Tab  rails', $view, 'Tab still fits and still toggles at 120 cols');
        self::assertStringContainsString('q  quit', $view, 'the escape stays published');
    }

    public function testPopulatedSidebarAdvertisesAndDeliversEveryKey(): void
    {
        // The full-matrix counterpart: with libraries loaded, every token of
        // the untrimmed hint must be live (the cure may not cost a real key).
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('lib-a', 'Movies'),
            $this->library('lib-b', 'TV'),
        ]))[0];
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));

        $view = $screen->view();
        self::assertStringContainsString('↑↓  library', $view);
        self::assertStringContainsString('↵  open', $view);
        self::assertStringContainsString('H  history', $view);
        self::assertStringContainsString('P  playlists', $view);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'h'));
        self::assertInstanceOf(OpenWatchHistoryMsg::class, $cmd?->__invoke());
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertInstanceOf(OpenPlaylistsMsg::class, $cmd?->__invoke());

        [$moved] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame('lib-b', $moved->sidebar()->selectedId(), 'the advertised ↑↓ arms move');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertInstanceOf(OpenLibraryMsg::class, $cmd?->__invoke(), 'the advertised ↵ opens');
    }

    public function testPopulatedRailsFocusDeliversAAndRAndMovement(): void
    {
        // 168 cols: the rails hint is long, and Chrome's fitHint law drops
        // whole words from the middle at narrower widths (its own suite pins
        // that) — the FULL published row is what these liveness claims test.
        $screen = $this->screenWith(new FakeTransport(), cols: 168)->update(new LibrariesLoadedMsg([
            $this->library('lib-a', 'Movies'),
            $this->library('lib-b', 'TV'),
        ]))[0]; // rails focus by default

        $view = $screen->view();
        self::assertStringContainsString('a  filter(All)', $view);
        self::assertStringContainsString('R  refresh', $view);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNull($cmd, 'the Watched step is a pure state move');
        self::assertStringContainsString('a  filter(Watched)', $next->view(), '…and the state visibly moves');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the advertised R re-fetches');

        [$next] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $next->railCursor(), 'the advertised ↑↓ arms move rails');
    }

    /**
     * [S-screens-23 fix1 / review r1 MINOR-2] The rails hint badge must render
     * through the catalog in the ACTIVE locale, convicting the localized leg of
     * BrowseScreen::watchFilterLabel() (raw-label revert must redden this pin).
     */
    public function testTheFilterBadgeInflectsInTheActiveLocale(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['libraries' => [$this->library('lib-a', 'Movies')]]);

        [$screen] = $this->screenWith($transport, cols: 168)->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'a'));   // All → Watched
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'a'));   // Watched → Unwatched

        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            $view = $screen->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('a  filter(Ungesehen)', $view, 'in the German locale the badge renders the catalog label');
        self::assertStringNotContainsString('a  filter(Unwatched)', $view, 'the English literal must not survive into a localized render');
    }

    public function testFavoritesFocusDeliversAAndRAndMovesOnToTheHonestEmptyState(): void
    {
        // The sibling state of the conviction: same favorites rail, focus
        // still on it. Its hint advertises a/R; cycling off Favorites empties
        // the rails, and the view falls back to the honest empty-state hint
        // whose own keys (R/q) stay live — no new advertised-dead state.
        $screen = $this->favoritesRaisedOverZeroLibraries(cols: 168);

        $view = $screen->view();
        self::assertStringContainsString('a  filter(♥ Favorites)', $view);
        self::assertStringContainsString('R  refresh', $view);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        self::assertInstanceOf(\Closure::class, $cmd);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNull($cmd);
        self::assertSame([], $next->railIds(), 'cycling off Favorites clears the lifted rail');
        self::assertStringContainsString('R  refresh', $next->view(), 'the empty-state hint, whose keys are live by the round-2 fold');
    }

    // ---- S-screens-06: 'R' refresh lifecycle + watch-filter state ----------
    // [review console-screens-004, phlix-console-screens-018]

    public function testRefreshSuspendsTheTerminalEmptyStateUntilLibrariesReAnswer(): void
    {
        // 'R' cleared every rail but left librariesLoaded true, so the WHOLE
        // refetch window painted the terminal "No libraries yet." panel over
        // an account whose shelves were merely in flight. The honest shape:
        // the same spinner a cold boot shows during the refetch, and the
        // terminal panel only once the libraries leg ANSWERS empty again.
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                              // continue-watching
            ->json(200, ['items' => []])                              // most-watched
            ->json(200, ['items' => []])                              // next-up
            ->json(200, ['libraries' => []]);                         // libraries (still none)

        [$screen] = $this->screenWith($transport)->update(new LibrariesLoadedMsg([]));
        self::assertStringContainsString('No libraries yet.', $screen->view(), 'a zero answer makes the terminal state honest BEFORE the refresh');

        [$pending, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        self::assertInstanceOf(\Closure::class, $cmd);
        self::assertStringNotContainsString('No libraries yet.', $pending->view(), 'the refetch window must not claim the account has no libraries');
        self::assertStringContainsString('Loading', $pending->view(), '…and it rides the same honest spinner a cold boot shows');

        foreach ($this->runBatch($cmd) as $msg) {
            [$pending] = $pending->update($msg);
        }

        self::assertStringContainsString('No libraries yet.', $pending->view(), 'the terminal panel re-arms only when the libraries leg answers empty again');
    }

    public function testRefreshClearsTheFavoritesBadgeSoItNeverAdvertisesOverUnfilteredRails(): void
    {
        // The 'R' batch re-queries the browse feeds WITHOUT a favorites
        // parameter, but watchFilter survived the refresh — leaving
        // "♥ Favorites" in the hint over freshly-fetched UNFILTERED rails.
        // 'R' now resets the cycle to All [review console-screens-018].
        $transport = (new FakeTransport())
            ->json(200, [
                'items' => [['id' => 'f1', 'name' => 'F', 'type' => 'movie', 'poster_url' => null]],
                'total' => 1,
                'limit' => 18,
                'offset' => 0,
            ])                                                                  // fetchFavorites
            ->json(200, ['items' => []])                                        // R: continue-watching
            ->json(200, ['items' => [['id' => 'mw1', 'name' => 'M', 'type' => 'movie', 'poster_url' => null]]]) // R: most-watched
            ->json(200, ['items' => []])                                        // R: next-up
            ->json(200, ['libraries' => [['id' => 'lib-a', 'name' => 'Movies', 'type' => 'movie']]]); // R: libraries

        [$screen] = $this->screenWith($transport, cols: 168)->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // All → Watched
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // Watched → Unwatched
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a')); // → Favorites

        foreach ($this->runBatch($cmd) as $msg) {
            [$screen] = $screen->update($msg);
        }

        self::assertSame(['favorites'], $screen->railIds(), 'the conviction state: favorites raised');
        self::assertStringContainsString('a  filter(♥ Favorites)', $screen->view());

        [$pending, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        foreach ($this->runBatch($cmd) as $msg) {
            [$pending] = $pending->update($msg);
        }

        self::assertSame(['most-watched', 'lib-a'], $pending->railIds(), 'the refresh restored the plain browse feeds');
        self::assertStringContainsString('a  filter(All)', $pending->view(), 'the badge resets with the data it describes');
        self::assertStringNotContainsString('♥ Favorites', $pending->view(), '…and the stale favorites label is gone');
    }

    /**
     * [phlix-console-screens-026] 'R' tears the rails down and re-queries them,
     * but the rail poster digest map survived untouched: after the refresh the
     * re-fetched card re-keyed onto its stale digest, so the keep-set treated
     * the orphaned pre-refresh placement as still-live and never released it.
     * 'R' now clears the map, so the first rail navigation honestly empties the
     * keep-set and the orphaned image goes with it.
     */
    public function testRefreshClearsThePosterDigestMapSoOrphanedRailArtIsReleased(): void
    {
        $port = $this->startPosterServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $transport = (new FakeTransport())
            ->json(200, [
                'items' => [['id' => 'm1', 'name' => 'M1', 'type' => 'movie', 'poster_url' => 'https://p/m1.jpg']],
                'total' => 1,
                'limit' => 18,
                'offset' => 0,
            ])                                                              // boot: fetchLibraryMedia(lib-a)
            ->json(200, ['items' => []])                                     // R: continue-watching
            ->json(200, ['items' => []])                                     // R: most-watched
            ->json(200, ['items' => []])                                     // R: next-up
            ->json(200, ['libraries' => [['id' => 'lib-a', 'name' => 'Movies', 'type' => 'movie']]]); // R: libraries
        $screen = $this->screenWith($transport, $loader);

        [$screen, $boot] = $screen->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]));
        foreach ($this->runBatch($boot) as $msg) {
            [$screen] = $screen->update($msg);
        }

        $old = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        [$screen] = $screen->update(new PosterLoadedMsg('lib-a', 'm1', $old->marker, $old->imageId, $old->digest));
        // [S-screens-016] The digest only enters the keep-set when the flush
        // applies the arrival; flush so the pin tests the digest-clear law.
        [$screen] = $screen->update(new BrowsePosterFlushMsg());
        self::assertArrayHasKey(
            $old->imageId,
            $loader->imageLayer(),
            'the tracked placement is live before the refresh',
        );

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        foreach ($this->runBatch($cmd) as $msg) {
            [$screen] = $screen->update($msg);
        }

        // The rail comes back with the same card id, poster-less, and no fresh
        // digest has landed yet — nothing is legitimately on screen. A rail
        // navigation (Down moves within the focused rail) drives the keep-set.
        [$screen] = $screen->update(new LibraryMediaLoadedMsg('lib-a', $this->page('m1')));
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));

        self::assertArrayNotHasKey(
            $old->imageId,
            $loader->imageLayer(),
            'R cleared the digest map, so the keep-set no longer pins the orphaned pre-refresh placement alive',
        );
    }

    public function testRefreshReZeroesTheMostWatchedPagingOffset(): void
    {
        // ']' pages most-watched ±20 from mostWatchedOffset; the offset
        // survived 'R', so the next ']' after a refresh jumped two pages deep
        // into a list the user had just re-zeroed [review console-screens-018].
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                        // first ']' page (offset=20)
            ->json(200, ['items' => []])                                        // R: continue-watching
            ->json(200, ['items' => [['id' => 'mw1', 'name' => 'M', 'type' => 'movie', 'poster_url' => null]]]) // R: most-watched
            ->json(200, ['items' => []])                                        // R: next-up
            ->json(200, ['libraries' => [['id' => 'lib-a', 'name' => 'Movies', 'type' => 'movie']]]) // R: libraries
            ->json(200, ['items' => []]);                                       // second ']' page (offset=20, NOT 40)

        [$screen] = $this->screenWith($transport)->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]));
        [$screen] = $screen->update(new BrowseMostWatchedLoadedMsg([
            MediaItem::fromArray(['id' => 'mw1', 'name' => 'M', 'type' => 'movie']),
        ], 0));
        self::assertSame(['most-watched', 'lib-a'], $screen->railIds(), 'most-watched focused at cursor 0');

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, ']'));
        $this->runCmd($cmd);
        self::assertStringContainsString('offset=20', (string) $transport->lastRequest()['url'], 'the first page steps 20 deep');

        [$pending, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        foreach ($this->runBatch($cmd) as $msg) {
            [$pending] = $pending->update($msg);
        }
        self::assertSame(['most-watched', 'lib-a'], $pending->railIds(), 'the refreshed rail set refocuses most-watched at the top');

        [, $cmd] = $pending->update(new KeyMsg(KeyType::Char, ']'));
        $this->runBatch($cmd);
        $url = (string) $transport->lastRequest()['url'];
        self::assertStringContainsString('/api/v1/media/most-watched', $url, 'the second page targets the same rail');
        self::assertStringContainsString('offset=20', $url, 'after a refresh the FIRST page step is 20, not 40 — the offset was re-zeroed');
    }

    public function testStragglerContinueLegUnderTheFavoritesFilterKeepsFavoritesNotUnwatched(): void
    {
        // matchesWatchFilter had no FILTER_FAVORITES arm, so a continue-
        // watching leg still in flight when the 'a' cycle reached Favorites
        // fell into the unwatched FALLBACK — rendering a not-favorite,
        // unwatched card under the "♥ Favorites" badge and dropping the
        // favorite that WAS watched [review console-screens-018].
        $screen = $this->favoritesRaisedOverZeroLibraries();

        $watchedFavorite = ContinueWatchingItem::fromArray([
            'media_item_id' => 'cw-fav', 'name' => 'Fav Run', 'position_ticks' => 4, 'duration_ticks' => 10,
            'metadata' => ['poster_url' => 'https://p/fav.jpg'], 'user_data' => ['favorite' => true, 'watched' => true],
        ]);
        $unwatchedStranger = ContinueWatchingItem::fromArray([
            'media_item_id' => 'cw-new', 'name' => 'Fresh', 'position_ticks' => 2, 'duration_ticks' => 10,
            'metadata' => ['poster_url' => 'https://p/new.jpg'],
            'user_data' => ['favorite' => false, 'watched' => false],
        ]);

        [$next] = $screen->update(new ContinueWatchingLoadedMsg([$watchedFavorite, $unwatchedStranger]));

        $cards = $next->rail('continue')?->cards ?? [];
        self::assertSame(
            ['cw-fav'],
            array_map(static fn ($c) => $c->id, $cards),
            'under the Favorites filter only favorites land on the rail — the watched favorite stays, the unwatched non-favorite goes'
        );
        self::assertSame(['favorites'], $next->railIds(), 'the straggler builds its rail behind the favorites display, not instead of it');
    }

    public function testLibrariesLoadedCreatesEmptyRailsAndFetchesMedia(): void
    {
        [$next, $cmd] = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('lib-a', 'Movies'),
            $this->library('lib-b', 'TV'),
        ]));

        self::assertInstanceOf(BrowseScreen::class, $next);
        self::assertSame(['lib-a', 'lib-b'], $next->railIds());
        self::assertTrue($next->rail('lib-a')?->isEmpty());
        self::assertInstanceOf(\Closure::class, $cmd, 'fetches each library\'s media');
    }

    public function testLibraryMediaPopulatesRailAndLoadsPosters(): void
    {
        [$withRails] = $this->screen()->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]));

        [$next, $cmd] = $withRails->update(new LibraryMediaLoadedMsg('lib-a', $this->page('m1', 'm2')));

        $rail = $next->rail('lib-a');
        self::assertNotNull($rail);
        self::assertCount(2, $rail->cards);
        self::assertSame('m1', $rail->cards[0]->id);
        self::assertInstanceOf(\Closure::class, $cmd, 'loads posters for the cards');
    }

    public function testMediaForUnknownLibraryIsIgnored(): void
    {
        [$next, $cmd] = $this->screen()->update(new LibraryMediaLoadedMsg('ghost', $this->page('m1')));

        self::assertSame([], $next->railIds());
        self::assertNull($cmd);
    }

    public function testContinueWatchingPrependsRail(): void
    {
        $entry = ContinueWatchingItem::fromArray([
            'media_item_id' => 'cw1', 'name' => 'Show', 'position_ticks' => 3, 'duration_ticks' => 10,
            'metadata' => ['poster_url' => 'https://p/cw.jpg'],
        ]);

        [$next] = $this->screen()
            ->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0]
            ->update(new ContinueWatchingLoadedMsg([$entry]));

        self::assertSame(['continue', 'lib-a'], $next->railIds(), 'continue watching comes first');
        self::assertCount(1, $next->rail('continue')?->cards ?? []);
    }

    public function testContinueWatchingDeduplicatesByMediaItem(): void
    {
        // The same title watched across several sessions/devices can arrive more
        // than once; only one card per media item should appear (the first, most
        // recent occurrence) so the rail isn't full of duplicates.
        $meta = ['poster_url' => 'https://p/cw.jpg'];
        $dup1 = ContinueWatchingItem::fromArray(['media_item_id' => 'cw1', 'name' => 'Show', 'position_ticks' => 7, 'duration_ticks' => 10, 'metadata' => $meta]);
        $dup2 = ContinueWatchingItem::fromArray(['media_item_id' => 'cw1', 'name' => 'Show', 'position_ticks' => 3, 'duration_ticks' => 10, 'metadata' => $meta]);
        $other = ContinueWatchingItem::fromArray(['media_item_id' => 'cw2', 'name' => 'Other', 'position_ticks' => 1, 'duration_ticks' => 10, 'metadata' => $meta]);

        [$next] = $this->screen()->update(new ContinueWatchingLoadedMsg([$dup1, $dup2, $other]));

        $cards = $next->rail('continue')?->cards ?? [];
        self::assertCount(2, $cards, 'duplicate media items collapse to one card each');
        self::assertSame(['cw1', 'cw2'], array_map(static fn ($c) => $c->id, $cards));
        // The kept card is the first (most recent) occurrence — 70% progress.
        self::assertEqualsWithDelta(0.7, $cards[0]->progress, 0.001);
    }

    public function testEmptyContinueWatchingAddsNoRail(): void
    {
        [$next] = $this->screen()->update(new ContinueWatchingLoadedMsg([]));

        self::assertSame([], $next->railIds());
    }

    public function testContinueWatchingWithNoValidItemsAddsNoRail(): void
    {
        // Non-ContinueWatchingItem entries are skipped; if none remain, no rail.
        [$next] = $this->screen()->update(new ContinueWatchingLoadedMsg(['garbage']));

        self::assertSame([], $next->railIds());
        self::assertNull($next->rail('continue'));
    }

    public function testNonLibraryEntriesAreSkipped(): void
    {
        [$next] = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('a', 'A'),
            'not-a-library',
            $this->library('b', 'B'),
        ]));

        self::assertSame(['a', 'b'], $next->railIds());
    }

    public function testContinueWatchingPrependKeepsTheFocusedRail(): void
    {
        // Libraries load first; the user moves focus to the second library.
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('lib-a', 'A'),
            $this->library('lib-b', 'B'),
        ]))[0];
        [$moved] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame('lib-b', $moved->railIds()[$moved->railCursor()]);

        // Then Continue Watching resolves and prepends its rail.
        $entry = ContinueWatchingItem::fromArray(['media_item_id' => 'cw', 'name' => 'X', 'position_ticks' => 1, 'duration_ticks' => 2]);
        [$next] = $moved->update(new ContinueWatchingLoadedMsg([$entry]));

        self::assertSame(['continue', 'lib-a', 'lib-b'], $next->railIds());
        self::assertSame('lib-b', $next->railIds()[$next->railCursor()], 'focus stays on the same rail, not shifted');
        // The un-scrolled window does not bump (the `scroll > 0 ? +1 : 0` arm
        // of RailStack::afterPrepend) even though the cursor did.
        self::assertSame(2, $next->railCursor(), 'cursor rides the prepend +1');
        self::assertSame(0, $next->railScroll(), 'a window at the top is not shifted');
    }

    public function testReloadingFewerLibrariesClampsTheCursor(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('a', 'A'),
            $this->library('b', 'B'),
            $this->library('c', 'C'),
        ]))[0];
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(2, $screen->railCursor());
        // The second Down walked off the two-rail window, so the scroll moved
        // too — the stale pair the clamp must home.
        self::assertSame(1, $screen->railScroll());

        [$reloaded] = $screen->update(new LibrariesLoadedMsg([$this->library('a', 'A')]));

        self::assertSame(0, $reloaded->railCursor(), 'cursor clamped into the smaller rail set');
        self::assertSame(0, $reloaded->railScroll(), 'scroll clamped with it — a stale window slices past the set');
    }

    public function testPosterLoadedFillsTheCard(): void
    {
        $screen = $this->withLibraryMedia('lib-a', 'Movies', 'm1', 'm2');
        $cardId = $screen->rail('lib-a')?->cards[0]->id ?? '';

        // [S-screens-016] Arrivals buffer; the flush tick applies the burst.
        [$screen] = $screen->update(new PosterLoadedMsg('lib-a', $cardId, "POSTER-ANSI"));
        [$next] = $screen->update(new BrowsePosterFlushMsg());

        self::assertTrue($next->rail('lib-a')?->cards[0]->hasPoster());
        self::assertFalse($next->rail('lib-a')?->cards[1]->hasPoster());
    }

    public function testPosterForUnknownRailOrCardIsIgnored(): void
    {
        $screen = $this->withLibraryMedia('lib-a', 'Movies', 'm1');

        [$screen] = $screen->update(new PosterLoadedMsg('nope', 'm1', 'X'));
        [$screen] = $screen->update(new PosterLoadedMsg('lib-a', 'ghost', 'X'));
        // [S-screens-016] Both sit in the buffer until the flush — apply them
        // so the assertion tests the arrival law, not just the buffering.
        [$flushed] = $screen->update(new BrowsePosterFlushMsg());

        self::assertFalse($flushed->rail('lib-a')?->cards[0]->hasPoster());
    }

    // ---- S-screens-016: windowed fetch + deferred rails + coalesced repaint ----

    /**
     * A freshly landed rail enqueues AT MOST the visible window plus one row of
     * overscan [review console-screens-017]. At the fixture geometry (cols 120,
     * rows 40) the rail column is RailStack::railWidth(120)=92 cells wide, so
     * Rail::perRow(92, 14)=5 cards fit per row and the grid seam measures one
     * visible row + GridSweep::OVERSCAN=1 → a 10-card window. The old walk
     * queued a fetch for every one of the rail's 18 cards on landing.
     */
    public function testAFreshlyLandedRailFetchesOnlyWindowPlusOverscan(): void
    {
        $ids = [];
        for ($i = 1; $i <= 18; $i++) {
            $ids[] = "m{$i}";
        }
        $screen = $this->screen()->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0];
        [, $cmd] = $screen->update(new LibraryMediaLoadedMsg('lib-a', $this->page(...$ids)));

        $queued = $this->scheduledPosterLoads($cmd);

        self::assertSame(10, $queued, 'window (5 cards/row x 1 visible row) + overscan (5) = 10 fetches for an 18-card rail');
        self::assertLessThan(18, $queued, '…strictly fewer than the whole rail — the fan-out the finding names');
    }

    /**
     * Rails below the fold idle until first shown [review console-screens-017]:
     * a landing outside the painted window queues NOTHING and marks the rail
     * deferred; walking the rail cursor onto it drains the deferred fill.
     */
    public function testRailsBelowTheFoldIdleUntilFirstShown(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('lib-a', 'A'),
            $this->library('lib-b', 'B'),
            $this->library('lib-c', 'C'),
            $this->library('lib-d', 'D'),
        ]))[0];

        $cmds = [];
        foreach (['lib-a', 'lib-b', 'lib-c', 'lib-d'] as $libId) {
            [$screen, $cmd] = $screen->update(new LibraryMediaLoadedMsg($libId, $this->page('m1', 'm2')));
            $cmds[$libId] = $cmd;
        }

        // rows=40 paints two rails at once: [lib-a, lib-b] are shown, the rest idle.
        self::assertNotNull($cmds['lib-a'], 'a shown rail fills at landing');
        self::assertNotNull($cmds['lib-b'], '…both visible rails do');
        self::assertNull($cmds['lib-c'], 'a rail below the fold queues nothing');
        self::assertNull($cmds['lib-d'], '…nor does one deeper still');
        self::assertSame(['lib-c', 'lib-d'], $screen->deferredRailIds(), 'the idle rails are marked deferred');

        // Down x2 walks the cursor onto lib-c; the window slides to [1,2] and the drain fills it.
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertNull($cmd, 'the first Down stays inside the window — nothing to drain');
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertNotNull($cmd, 'the move that reveals lib-c pays its deferred fill');
        self::assertGreaterThanOrEqual(1, $this->scheduledPosterLoads($cmd));
        self::assertSame(['lib-d'], $screen->deferredRailIds(), 'lib-c left the deferred set; lib-d still idles');
    }

    /**
     * A burst of arrivals applies in ONE flush [review console-screens-018]:
     * the arrival arm buffers (no per-arrival rail rebuild) and arms the flush
     * tick; the tick applies the whole burst and moves the paint counter by
     * exactly 1, not by the arrival count.
     */
    public function testABurstOfPosterArrivalsRepaintsOncePerTick(): void
    {
        $screen = $this->withLibraryMedia('lib-a', 'Movies', 'm1', 'm2', 'm3');
        $cardIds = array_map(static fn ($card): string => $card->id, $screen->rail('lib-a')?->cards ?? []);
        self::assertCount(3, $cardIds);

        $before = $screen->posterFlushCount();
        foreach ($cardIds as $cardId) {
            [$screen, $cmd] = $screen->update(new PosterLoadedMsg('lib-a', $cardId, 'POSTER-ANSI'));
            self::assertNotNull($cmd, 'each arrival arms the flush tick');
        }
        self::assertFalse($screen->rail('lib-a')?->cards[0]->hasPoster(), 'but nothing applies before the tick');

        [$screen] = $screen->update(new BrowsePosterFlushMsg());

        self::assertTrue($screen->rail('lib-a')?->cards[0]->hasPoster());
        self::assertTrue($screen->rail('lib-a')?->cards[2]->hasPoster(), 'the whole burst landed in one pass');
        self::assertSame($before + 1, $screen->posterFlushCount(), 'three arrivals cost ONE flush, not three');

        // An empty tick is inert: identity, no cmd, counter unmoved.
        [$same, $cmd] = $screen->update(new BrowsePosterFlushMsg());
        self::assertSame($screen, $same, 'a flush with an empty buffer returns the receiver');
        self::assertNull($cmd);
        self::assertSame($before + 1, $same->posterFlushCount());
    }

    /**
     * The rail-window dedup law [S-screens-016], the grid screens'
     * needsFetch() companion: a card-cursor move that stays inside the last
     * fetched window queues nothing; crossing its edge queues the new window.
     */
    public function testARailCursorMoveInsideTheFetchedWindowQueuesNothing(): void
    {
        $ids = [];
        for ($i = 1; $i <= 18; $i++) {
            $ids[] = "m{$i}";
        }
        $screen = $this->screen()->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0];
        [$screen] = $screen->update(new LibraryMediaLoadedMsg('lib-a', $this->page(...$ids)));

        // Window [0,9]: the first four Rights stay inside it.
        for ($i = 0; $i < 4; $i++) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
            self::assertNull($cmd, "cursor move " . ($i + 1) . ' stays inside the fetched window');
        }

        // The fifth lands on index 4 but slides the grid row — the window moves to [0,14].
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertNotNull($cmd, 'walking past the fetched edge queues the new window');
    }

    public function testVerticalAndHorizontalNavigation(): void
    {
        $screen = $this->withLibraryMedia('lib-a', 'Movies', 'm1', 'm2', 'm3')
            ->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies'), $this->library('lib-b', 'TV')]))[0];
        // Re-populate after the second LibrariesLoaded reset the rail map.
        $screen = $screen->update(new LibraryMediaLoadedMsg('lib-a', $this->page('m1', 'm2', 'm3')))[0];

        self::assertSame(0, $screen->railCursor());

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->railCursor());

        [$clamped] = $down->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $clamped->railCursor(), 'clamped at the last rail');

        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->railCursor());

        // Horizontal moves the focused rail's cursor.
        [$right] = $up->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $right->rail('lib-a')?->cursor);
    }

    public function testUpdateDoesNotMutateTheOriginalScreen(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('a', 'A'),
            $this->library('b', 'B'),
        ]))[0];
        self::assertSame(0, $screen->railCursor());

        // Deriving a moved copy must leave the source screen untouched — the
        // clone-mutate immutability contract this screen now relies on.
        [$moved] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $moved->railCursor());
        self::assertSame(0, $screen->railCursor(), 'the original screen is unchanged');
    }

    // ---- sidebar + focus ring -----------------------------------------

    public function testDefaultFocusIsTheRails(): void
    {
        self::assertSame('rails', $this->screen()->focusedRegion());
    }

    public function testTabSwitchesFocusBetweenRailsAndSidebar(): void
    {
        $screen = $this->screen();
        self::assertFalse($screen->sidebar()->focused);

        [$toSidebar] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertSame('sidebar', $toSidebar->focusedRegion());
        self::assertTrue($toSidebar->sidebar()->focused, 'the sidebar accent follows the focus ring');

        [$backToRails] = $toSidebar->update(new KeyMsg(KeyType::Tab));
        self::assertSame('rails', $backToRails->focusedRegion());
        self::assertFalse($backToRails->sidebar()->focused);
    }

    public function testShiftTabSwitchesFocusBackwards(): void
    {
        // Two regions, so Shift-Tab from the rails also lands on the sidebar.
        [$next] = $this->screen()->update(new KeyMsg(KeyType::Tab, shift: true));
        self::assertSame('sidebar', $next->focusedRegion());
    }

    public function testLibrariesPopulateTheSidebar(): void
    {
        [$next] = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('lib-a', 'Movies'),
            $this->library('lib-b', 'TV'),
        ]));

        self::assertFalse($next->sidebar()->isEmpty());
        self::assertSame('lib-a', $next->sidebar()->selectedId());
    }

    public function testReloadingFewerLibrariesClampsTheSidebar(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('a', 'A'),
            $this->library('b', 'B'),
            $this->library('c', 'C'),
        ]))[0];
        $screen = $screen->update(new KeyMsg(KeyType::Tab))[0];
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame('c', $screen->sidebar()->selectedId());

        [$reloaded] = $screen->update(new LibrariesLoadedMsg([$this->library('a', 'A')]));
        self::assertSame('a', $reloaded->sidebar()->selectedId(), 'sidebar selection clamped into the smaller set');
    }

    public function testSidebarFocusedArrowsMoveTheSidebarNotTheRails(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('lib-a', 'Movies'),
            $this->library('lib-b', 'TV'),
        ]))[0];

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // focus the sidebar
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));  // move the sidebar

        self::assertSame('lib-b', $screen->sidebar()->selectedId());
        self::assertSame(0, $screen->railCursor(), 'the rails cursor is untouched while the sidebar has focus');
    }

    public function testSidebarEnterOpensTheSelectedLibrary(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('lib-a', 'Movies'),
            $this->library('lib-b', 'TV'),
        ]))[0];

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib-b', $msg->libraryId);
        self::assertSame('TV', $msg->name);
    }

    public function testSidebarEnterOnAMusicLibraryCarriesTheMusicType(): void
    {
        // A music-typed library threads its type into the OpenLibraryMsg so the
        // App can branch to the MusicScreen instead of the poster grid.
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            Library::fromArray(['id' => 'lib-mov', 'name' => 'Movies', 'type' => 'movie']),
            Library::fromArray(['id' => 'lib-mus', 'name' => 'Tunes', 'type' => 'music']),
        ]))[0];

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // focus the sidebar
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));  // select the music library
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib-mus', $msg->libraryId);
        self::assertSame('Tunes', $msg->name);
        self::assertSame(LibraryKind::Music, $msg->kind);
    }

    public function testSidebarEnterOnANonMusicLibraryCarriesItsType(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            Library::fromArray(['id' => 'lib-mov', 'name' => 'Movies', 'type' => 'movie']),
        ]))[0];

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame(LibraryKind::Movie, $msg->kind, 'movie-typed libraries keep their kind too');
    }

    public function testSidebarEnterOnAnAudiobookLibraryCarriesTheAudiobookType(): void
    {
        // An audiobook-typed library threads its type into the OpenLibraryMsg so
        // the App branches to the AudiobooksScreen — the existing generic type
        // threading covers audiobooks with no BrowseScreen change.
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            Library::fromArray(['id' => 'lib-mov', 'name' => 'Movies', 'type' => 'movie']),
            Library::fromArray(['id' => 'lib-ab', 'name' => 'Listens', 'type' => 'audiobook']),
        ]))[0];

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // focus the sidebar
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));  // select the audiobook library
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib-ab', $msg->libraryId);
        self::assertSame('Listens', $msg->name);
        self::assertSame(LibraryKind::Audiobook, $msg->kind);
    }

    public function testSidebarEnterOnAPhotoLibraryCarriesThePhotoType(): void
    {
        // A photo-typed library threads its type into the OpenLibraryMsg so the
        // App branches to the PhotosScreen — the existing generic type threading
        // covers photos with no BrowseScreen change.
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            Library::fromArray(['id' => 'lib-mov', 'name' => 'Movies', 'type' => 'movie']),
            Library::fromArray(['id' => 'lib-ph', 'name' => 'Snaps', 'type' => 'photo']),
        ]))[0];

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // focus the sidebar
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));  // select the photo library
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib-ph', $msg->libraryId);
        self::assertSame('Snaps', $msg->name);
        self::assertSame(LibraryKind::Photo, $msg->kind);
    }

    public function testSidebarEnterThreadsTheLibraryItemCountIntoTheOpenMessage(): void
    {
        // A book-typed library's item count is threaded into OpenLibraryMsg so
        // the App can seed the BooksScreen grid total (the /books endpoint sends
        // no total).
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            Library::fromArray(['id' => 'lib-books', 'name' => 'Reads', 'type' => 'book', 'item_count' => 33]),
        ]))[0];

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // focus the sidebar
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib-books', $msg->libraryId);
        self::assertSame(LibraryKind::Book, $msg->kind);
        self::assertSame(33, $msg->itemCount, 'the library item count is carried for the grid total');
    }

    public function testSidebarEnterWithNoLibrariesDoesNothing(): void
    {
        [$screen] = $this->screen()->update(new KeyMsg(KeyType::Tab));   // sidebar focus, but empty
        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd);
        self::assertSame('sidebar', $next->focusedRegion());
    }

    public function testFocusSwitchIsReflectedInTheView(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0];

        // (sugar-panels collapses the hint's alignment spaces, so key off the
        // distinguishing word "menu", which only the rails-focused hint shows.)
        $railsView = $screen->view();
        self::assertStringContainsString('Libraries', $railsView, 'the sidebar is shown beside the rails');
        self::assertStringContainsString('menu', $railsView, 'the rails-focused hint offers Tab → menu');

        [$sidebar] = $screen->update(new KeyMsg(KeyType::Tab));
        $sidebarView = $sidebar->view();
        self::assertStringNotContainsString('menu', $sidebarView, 'the hint switched when focus moved to the sidebar');
        self::assertNotSame($railsView, $sidebarView, 'moving focus visibly changes the view');
    }

    public function testSidebarUpMovesTheSelectionBack(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('a', 'A'),
            $this->library('b', 'B'),
        ]))[0];

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame('b', $screen->sidebar()->selectedId());

        [$screen] = $screen->update(new KeyMsg(KeyType::Up));
        self::assertSame('a', $screen->sidebar()->selectedId());
    }

    public function testSidebarFocusedIgnoresHorizontalKeys(): void
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([
            $this->library('a', 'A'),
            $this->library('b', 'B'),
        ]))[0];
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Left));

        self::assertNull($cmd);
        self::assertSame('a', $next->sidebar()->selectedId(), '←/→ do nothing in the vertical sidebar');
    }

    public function testArrowWithNoRailsIsANoOp(): void
    {
        // Rails focused by default, nothing loaded yet.
        [$next, $cmd] = $this->screen()->update(new KeyMsg(KeyType::Down));

        self::assertNull($cmd);
        self::assertSame(0, $next->railCursor());
    }

    public function testUnhandledRailsKeyIsIgnored(): void
    {
        $screen = $this->withLibraryMedia('lib-a', 'Movies', 'm1');

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'x'));

        self::assertNull($cmd);
        self::assertSame('lib-a', $next->railIds()[$next->railCursor()]);
    }

    public function testUnhandledMessageIsIgnored(): void
    {
        // A Msg this screen does not handle (it's emitted, not consumed, here).
        [$next, $cmd] = $this->screen()->update(new SessionExpiredMsg('not handled here'));

        self::assertInstanceOf(BrowseScreen::class, $next);
        self::assertNull($cmd);
    }

    public function testPosterLoadedFillsTheContinueRailCard(): void
    {
        $entry = ContinueWatchingItem::fromArray([
            'media_item_id' => 'cw1', 'name' => 'Show', 'position_ticks' => 3, 'duration_ticks' => 10,
            'metadata' => ['poster_url' => 'https://p/cw.jpg'],
        ]);
        [$screen] = $this->screen()->update(new ContinueWatchingLoadedMsg([$entry]));
        $cardId = $screen->rail('continue')?->cards[0]->id ?? '';

        // [S-screens-016] Buffer, then flush.
        [$screen] = $screen->update(new PosterLoadedMsg('continue', $cardId, 'POSTER-ANSI'));
        [$next] = $screen->update(new BrowsePosterFlushMsg());

        self::assertTrue($next->rail('continue')?->cards[0]->hasPoster());
    }

    public function testNavigatingManyRailsScrollsBothWays(): void
    {
        $libs = [];
        for ($i = 0; $i < 6; $i++) {
            $libs[] = $this->library("l{$i}", "Lib {$i}");
        }
        $screen = $this->screen()->update(new LibrariesLoadedMsg($libs))[0];

        // Down past the visible window scrolls the rails to follow the cursor.
        for ($i = 0; $i < 5; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }
        self::assertSame(5, $screen->railCursor());
        // rows=40 shows two rails per screen, so the window slid to [4,5] —
        // the scroll side of the slide law (part 2 of S-screens-18).
        self::assertSame(4, $screen->railScroll(), 'the window follows the cursor down');
        self::assertIsString($screen->view());

        // Back up to the top scrolls the other way.
        for ($i = 0; $i < 5; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Up));
        }
        self::assertSame(0, $screen->railCursor());
        self::assertSame(0, $screen->railScroll(), 'the window slides back with the cursor');
        self::assertIsString($screen->view());
    }

    // ---- RailStack viewport component (part 2 of S-screens-18) ----------

    public function testRailStackStartsAtTheTopOfTheStack(): void
    {
        $stack = RailStack::start();

        self::assertSame(0, $stack->cursor());
        self::assertSame(0, $stack->scroll());
    }

    public function testRailStackMoveHomesAgainstBothEndsOfTheSet(): void
    {
        $down = RailStack::start()->move(5, 3, 2);
        self::assertSame(2, $down->cursor(), 'clamped at the last rail');

        $up = RailStack::start()->move(-5, 3, 2);
        self::assertSame(0, $up->cursor(), 'floored at the first rail');
        self::assertSame(0, $up->scroll(), 'an un-scrolled window cannot go negative');
    }

    public function testRailStackMoveSlidesTheWindowOnlyAtTheEdges(): void
    {
        // Cursor 1 rides inside the two-rail window: no slide.
        $inside = RailStack::start()->move(1, 6, 2);
        self::assertSame([1, 0], [$inside->cursor(), $inside->scroll()], 'in-window moves leave the window alone');

        // Cursor 2 walks off the bottom edge: the window follows by exactly one.
        $bottom = $inside->move(1, 6, 2);
        self::assertSame([2, 1], [$bottom->cursor(), $bottom->scroll()], 'the bottom edge slides the window');

        // Back over the top edge: the window homes with the cursor.
        $top = $bottom->move(-2, 6, 2);
        self::assertSame([0, 0], [$top->cursor(), $top->scroll()], 'the top edge homes the window');
    }

    public function testRailStackTransitionsArePure(): void
    {
        $stack = RailStack::start()->move(1, 6, 2);
        $moved = $stack->move(1, 6, 2);

        self::assertNotSame($stack, $moved, 'a move returns a clone');
        self::assertSame([1, 0], [$stack->cursor(), $stack->scroll()], 'the source stack is unchanged');
        self::assertSame([2, 1], [$moved->cursor(), $moved->scroll()]);
    }

    public function testRailStackClampToHomesThePairIntoAShrunkSet(): void
    {
        // Two downs through a three-rail set walk the window to scroll 1.
        $stale = RailStack::start()->move(2, 3, 2);
        self::assertSame([2, 1], [$stale->cursor(), $stale->scroll()]);

        $clamped = $stale->clampTo(1);
        self::assertSame([0, 0], [$clamped->cursor(), $clamped->scroll()], 'both halves home into the one-rail set');
    }

    public function testRailStackClampToLeavesFittingAndEmptyStacksAlone(): void
    {
        $stack = RailStack::start()->move(1, 6, 2);

        self::assertSame($stack, $stack->clampTo(6), 'a set that still fits is untouched');
        self::assertSame($stack, $stack->clampTo(0), 'the zero-rail guard must not produce a negative index');
    }

    public function testRailStackAfterPrependShiftsAnOffZeroFocus(): void
    {
        $top = RailStack::start();
        self::assertSame($top, $top->afterPrepend(), 'focus on rail 0 stays put');

        $unscrolled = $top->move(1, 2, 2);
        $shifted = $unscrolled->afterPrepend();
        self::assertSame(
            [2, 0],
            [$shifted->cursor(), $shifted->scroll()],
            'the cursor bumps; an un-scrolled window stays',
        );

        $scrolled = RailStack::start()->move(2, 3, 2);
        $both = $scrolled->afterPrepend();
        self::assertSame([3, 2], [$both->cursor(), $both->scroll()], 'a live window follows the cursor');
    }

    public function testRailStackFitThresholdPaysForSidebarAndOneColumn(): void
    {
        self::assertFalse(RailStack::railsFit(RailStack::RAILS_MIN_COLS - 1), 'one column short collapses the rails');
        self::assertTrue(RailStack::railsFit(RailStack::RAILS_MIN_COLS), 'the threshold frame fits');
    }

    public function testRailStackGeometryFollowsThePanel(): void
    {
        self::assertSame(
            GridSweep::CARD_WIDTH,
            RailStack::railWidth(RailStack::RAILS_MIN_COLS),
            'the rail column floors at one card',
        );
        self::assertGreaterThan(
            RailStack::railWidth(60),
            RailStack::railWidth(120),
            'a wider panel buys a wider rails column',
        );

        self::assertSame(1, RailStack::visibleRailCount(8), 'the window is never shorter than one rail');
        self::assertSame(2, RailStack::visibleRailCount(40));
        self::assertSame(4, RailStack::visibleRailCount(64));
    }

    public function testRailStackKeepWindowHoldsVisiblePlusOneScreenOverscan(): void
    {
        // Window [2,3] of six with one screen of overscan above and below:
        // every rail stays held.
        self::assertSame([0, 5], RailStack::keepWindow(6, 2, 2));
        // Window at the bottom of the set: the end is clamped to the last rail.
        self::assertSame([2, 5], RailStack::keepWindow(6, 4, 2));

        self::assertNull(RailStack::keepWindow(0, 0, 2), 'no rails, nothing held');
        self::assertNull(RailStack::keepWindow(3, 5, 2), 'a window past the set holds nothing');
    }

    public function testQuitKeys(): void
    {
        [, $q] = $this->screen()->update(new KeyMsg(KeyType::Char, 'q'));
        [, $esc] = $this->screen()->update(new KeyMsg(KeyType::Escape));

        // CU-001 [review console__qa C1]: the root quit arm routes through the
        // App's RequestQuitMsg chokepoint (teardownForExit first), not the
        // bare QuitMsg that skipped every subprocess teardown. App-side
        // RequestQuitMsg → quit-with-teardown is pinned in AppTest.
        self::assertInstanceOf(RequestQuitMsg::class, $q());
        self::assertInstanceOf(RequestQuitMsg::class, $esc());
    }

    public function testEnterOnALibraryRailOpensTheFocusedCardDetail(): void
    {
        $screen = $this->withLibraryMedia('lib-a', 'Movies', 'm1', 'm2');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        // A poster opens the item's detail (the sidebar opens the whole library);
        // the cursor starts on the first card.
        self::assertInstanceOf(OpenDetailMsg::class, $msg);
        self::assertSame('m1', $msg->mediaId);
        self::assertSame('Item m1', $msg->name);
    }

    public function testEnterOnContinueWatchingRailOpensThatItemDetail(): void
    {
        $entry = ContinueWatchingItem::fromArray(['media_item_id' => 'cw', 'name' => 'X', 'position_ticks' => 1, 'duration_ticks' => 2]);
        // Continue Watching prepends at index 0, where the cursor starts.
        [$screen] = $this->screen()
            ->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0]
            ->update(new ContinueWatchingLoadedMsg([$entry]));
        self::assertSame('continue', $screen->railIds()[$screen->railCursor()]);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenDetailMsg::class, $msg, 'a continue-watching card opens its detail');
        self::assertSame('cw', $msg->mediaId);
    }

    public function testEmptyMostWatchedAddsNoRail(): void
    {
        [$next] = $this->screen()->update(new BrowseMostWatchedLoadedMsg([], 0));

        self::assertSame([], $next->railIds(), 'empty most-watched renders nothing');
        self::assertNull($next->rail('most-watched'));
    }

    public function testMostWatchedWithItemsAddsRailWithCorrectTitle(): void
    {
        $items = [
            MediaItem::fromArray(['id' => 'mw1', 'name' => 'Top Movie', 'type' => 'movie', 'poster_url' => 'https://p/mw1.jpg']),
            MediaItem::fromArray(['id' => 'mw2', 'name' => 'Second Movie', 'type' => 'movie', 'poster_url' => 'https://p/mw2.jpg']),
        ];
        [$next] = $this->screen()->update(new BrowseMostWatchedLoadedMsg($items, 0));

        $rail = $next->rail('most-watched');
        self::assertNotNull($rail, 'most-watched rail is present');
        self::assertCount(2, $rail->cards);
        self::assertSame('mw1', $rail->cards[0]->id);
        self::assertStringContainsString('Most Watched', $rail->title);
    }

    public function testMostWatchedPositionedAfterContinueWatching(): void
    {
        // Most-watched appears after continue-watching, before library rails.
        $entry = ContinueWatchingItem::fromArray(['media_item_id' => 'cw', 'name' => 'X', 'position_ticks' => 1, 'duration_ticks' => 2]);
        $items = [
            MediaItem::fromArray(['id' => 'mw1', 'name' => 'M', 'type' => 'movie']),
        ];

        [$withContinue] = $this->screen()
            ->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0]
            ->update(new ContinueWatchingLoadedMsg([$entry]));
        [$withBoth] = $withContinue->update(new BrowseMostWatchedLoadedMsg($items, 0));

        self::assertSame(['continue', 'most-watched', 'lib-a'], $withBoth->railIds());
    }

    public function testMostWatchedFailedClearsTheRail(): void
    {
        // Start with a populated rail.
        $items = [MediaItem::fromArray(['id' => 'mw1', 'name' => 'M', 'type' => 'movie'])];
        $screen = $this->screen()->update(new BrowseMostWatchedLoadedMsg($items, 0))[0];
        self::assertNotNull($screen->rail('most-watched'));

        // Failure clears it.
        [$cleared] = $screen->update(new BrowseMostWatchedFailedMsg('Could not load the most watched.'));

        self::assertNull($cleared->rail('most-watched'));
    }

    public function testMostWatchedFailedIsIgnoredWhenNoRailPresent(): void
    {
        // A failure with no rail already must not crash or add a rail.
        [$next] = $this->screen()->update(new BrowseMostWatchedFailedMsg('Could not load the most watched.'));

        self::assertNull($next->rail('most-watched'));
        self::assertSame([], $next->railIds());
    }

    // ---- [phlix-console-screens-013] the most-watched fetch is tagged ----

    public function testTheProducerStampsTheRefreshGenerationOntoTheCarrier(): void
    {
        // The producer half of the cure: 'R' bumps the Most Watched fetch
        // generation at ISSUE time and the resolution carries the bumped value,
        // so the consumer has something to compare against. A carrier built
        // before any refresh speaks generation 0.
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                     // continue
            ->json(200, ['items' => [['id' => 'mw-a', 'name' => 'A', 'type' => 'movie']]]) // most-watched
            ->json(200, ['items' => []])                                     // next-up
            ->json(200, ['libraries' => []]);                               // libraries
        $screen = $this->screenWith($transport);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        self::assertSame(1, $next->mostWatchedGeneration(), "'R' bumps the generation at issue time");

        $carrier = null;
        foreach ($this->runBatch($cmd) as $msg) {
            [$next] = $next->update($msg);
            if ($msg instanceof BrowseMostWatchedLoadedMsg) {
                $carrier = $msg;
            }
        }

        self::assertInstanceOf(BrowseMostWatchedLoadedMsg::class, $carrier, 'the refresh produced a most-watched carrier');
        self::assertSame(1, $carrier->generation, 'the resolution carries the generation its fetch was issued under');
        self::assertSame(['most-watched'], $next->railIds(), 'a current-generation arrival lands');
    }

    public function testTwoRapidRefreshesDropTheStaleMostWatchedArrival(): void
    {
        // The finding's headline race: press 'R' twice before either answer
        // settles. The first press issues generation 1, the second generation 2;
        // when generation 1's answer finally arrives it must be refused WHOLE —
        // no transient wrong items — and generation 2's must paint the rail.
        // Before the tag existed both answers were interchangeable and the
        // slower one won by arrival order.
        // The wire carries exactly six requests. The second 'R' invalidates the
        // continue + libraries stores, but its batch runs AFTER the first
        // batch's settles repopulated those caches, so only the two legs that
        // bypass the store (most-watched and next-up both go straight through
        // media->api()) reach the transport again. The most-watched leg is
        // served STALE items on generation 1 and FRESH items on generation 2.
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                     // #1 continue (gen-1 batch)
            ->json(200, ['items' => [['id' => 'stale-1', 'name' => 'Stale', 'type' => 'movie']]]) // #1 most-watched (gen 1)
            ->json(200, ['items' => []])                                     // #1 next-up (gen-1 batch)
            ->json(200, ['libraries' => []])                                 // #1 libraries (gen-1 batch)
            ->json(200, ['items' => [['id' => 'fresh-2', 'name' => 'Fresh', 'type' => 'movie']]]) // #2 most-watched (gen 2)
            ->json(200, ['items' => []]);                                    // #2 next-up (gen-2 batch)
        $screen = $this->screenWith($transport);

        [$afterFirst, $cmd1] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        [$afterSecond, $cmd2] = $afterFirst->update(new KeyMsg(KeyType::Char, 'R'));
        self::assertSame(2, $afterSecond->mostWatchedGeneration(), 'two presses leave exactly one live generation');

        // Both fetches were in flight across the second press; deliver the
        // FIRST one's answer to the screen that has already moved on.
        $stale = null;
        foreach ($this->runBatch($cmd1) as $msg) {
            [$afterSecond] = $afterSecond->update($msg);
            if ($msg instanceof BrowseMostWatchedLoadedMsg) {
                $stale = $msg;
            }
        }

        self::assertInstanceOf(BrowseMostWatchedLoadedMsg::class, $stale);
        self::assertSame(1, $stale->generation, 'the straggler is tagged to the superseded generation');
        self::assertNull(
            $afterSecond->rail('most-watched'),
            'the superseded arrival is refused whole — no transient wrong items on screen',
        );

        // The live generation's answer still lands.
        foreach ($this->runBatch($cmd2) as $msg) {
            [$afterSecond] = $afterSecond->update($msg);
        }

        $rail = $afterSecond->rail('most-watched');
        self::assertNotNull($rail, 'the current-generation arrival paints the rail');
        self::assertSame(
            ['fresh-2'],
            array_map(static fn ($c): string => $c->id, $rail->cards),
            'the rail holds exactly the newest fetch — the stale item never appears',
        );
    }

    public function testASupersededMostWatchedArrivalIsInertUnderTheLoadStateLaw(): void
    {
        // LoadState parity with LibraryScreen [review console__screens-042's
        // law for this family]: an arrival for a generation the screen has
        // moved past must not touch the load state — it neither ends the
        // first-load wait nor paints an error, and the screen comes back
        // IDENTICAL (same object), so nothing downstream re-renders off it.
        $screen = $this->screen();

        [$next, $cmd] = $screen->update(new BrowseMostWatchedLoadedMsg([
            MediaItem::fromArray(['id' => 'ghost', 'name' => 'Ghost', 'type' => 'movie']),
        ], 99));

        self::assertSame($screen, $next, 'a superseded arrival resolves to the receiver itself');
        self::assertNull($cmd, 'and dispatches nothing — no poster batch rides a dropped answer');
        self::assertTrue($next->isLoading(), 'the stale settle must not end the wait for the fetch still in flight');
        self::assertNull($next->error(), 'nor paint an error frame');
        self::assertSame([], $next->railIds(), 'and no rail from the dead generation');
    }

    public function testAFreshMostWatchedArrivalKeepsTheRailViewportTheUserMoved(): void
    {
        // The second half of the finding: the handler used to rebuild the rail
        // at cursor 0 on every arrival, so a refresh mid-scroll jumped the
        // cursor home. A RELOAD (rail already present) restores the live
        // (cursor, scroll) pair; only the FIRST load starts at the top.
        $items = [
            MediaItem::fromArray(['id' => 'mw1', 'name' => 'One', 'type' => 'movie']),
            MediaItem::fromArray(['id' => 'mw2', 'name' => 'Two', 'type' => 'movie']),
            MediaItem::fromArray(['id' => 'mw3', 'name' => 'Three', 'type' => 'movie']),
        ];

        [$screen] = $this->screen()->update(new BrowseMostWatchedLoadedMsg($items, 0));
        self::assertSame(0, $screen->rail('most-watched')?->cursorIndex(), 'the first load starts at the top');

        [$moved] = $screen->update(new KeyMsg(KeyType::Right));
        [$moved] = $moved->update(new KeyMsg(KeyType::Right));
        self::assertSame(2, $moved->rail('most-watched')?->cursorIndex(), 'the user scrolled to the third card');

        // A reload under the live generation answers with the same shape.
        [$reloaded] = $moved->update(new BrowseMostWatchedLoadedMsg($items, $moved->mostWatchedGeneration()));
        self::assertSame(
            2,
            $reloaded->rail('most-watched')?->cursorIndex(),
            'the reload keeps the focused card — no cursor jump under the generation check',
        );
        self::assertSame(
            ['mw1', 'mw2', 'mw3'],
            array_map(static fn ($c): string => $c->id, $reloaded->rail('most-watched')?->cards ?? []),
            'and still swaps in the fresh items',
        );
    }

    public function testFailedLibrariesShowsError(): void
    {
        [$next] = $this->screen()->update(new LibrariesFailedMsg('Could not load the libraries.'));

        self::assertStringContainsString('Could not load the libraries.', $next->view());
    }

    public function testViewRendersPopulatedRail(): void
    {
        $view = $this->withLibraryMedia('lib-a', 'Movies', 'm1')->view();

        self::assertStringContainsString('Movies', $view);
    }

    public function testResizeKeepsRendering(): void
    {
        [$next] = $this->screen()->update(new WindowSizeMsg(100, 30));

        self::assertInstanceOf(BrowseScreen::class, $next);
        self::assertIsString($next->view());
    }

    /**
     * [review console-screens-036] The height-shrink leg of the resize law: the
     * window is two rails tall at rows=40 and one at rows=27, so a cursor the
     * last ↓ parked at the bottom edge of the old window falls OUTSIDE the new
     * one. Before the re-anchor the frame painted no focused rail at all — the
     * ▶ row sat below the slice view() takes — and the user had to press an
     * arrow to make their own selection visible again.
     */
    public function testAHeightShrinkKeepsTheFocusedRailInsideTheWindow(): void
    {
        $libs = [];
        for ($i = 0; $i < 6; $i++) {
            $libs[] = $this->library("l{$i}", "Lib {$i}");
        }
        [$screen] = $this->screen()->update(new LibrariesLoadedMsg($libs));
        for ($i = 0; $i < 5; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }
        self::assertSame([5, 4], [$screen->railCursor(), $screen->railScroll()], 'two-rail window at rows=40');

        [$shrunk] = $screen->update(new WindowSizeMsg(120, 27));

        $visible = RailStack::visibleRailCount(27);
        self::assertSame(1, $visible, 'the shrink leaves room for a single rail');
        self::assertSame(5, $shrunk->railCursor(), 'the focus itself does not move');
        self::assertSame(
            5,
            $shrunk->railScroll(),
            'the window homes onto the stranded cursor — no arrow press needed',
        );
        self::assertGreaterThanOrEqual($shrunk->railScroll(), $shrunk->railCursor());
        self::assertLessThan(
            $shrunk->railScroll() + $visible,
            $shrunk->railCursor(),
            'the cursor row is inside the visible window immediately after WindowSizeMsg',
        );
        self::assertStringContainsString('●', $shrunk->view(), 'the frame paints a focused rail');
    }

    /**
     * The mirror leg: a resize that still fits the cursor must not disturb the
     * viewport — the window only moves when the cursor has walked off an edge,
     * the same law RailStack::move() serves.
     */
    public function testAGrowingResizeLeavesTheWindowAlone(): void
    {
        $libs = [];
        for ($i = 0; $i < 6; $i++) {
            $libs[] = $this->library("l{$i}", "Lib {$i}");
        }
        [$screen] = $this->screen()->update(new LibrariesLoadedMsg($libs));
        for ($i = 0; $i < 5; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }

        [$grown] = $screen->update(new WindowSizeMsg(120, 60));

        self::assertSame(
            [5, 4],
            [$grown->railCursor(), $grown->railScroll()],
            'a cursor already inside the taller window rides unchanged',
        );
    }

    public function testRailStackReanchorHomesAStrandedCursor(): void
    {
        // Window [4,5] of a six-rail set at two rails per screen.
        $stack = RailStack::start()->move(5, 6, 2);
        self::assertSame([5, 4], [$stack->cursor(), $stack->scroll()]);

        $shrunk = $stack->reanchorTo(6, 1);
        self::assertSame(
            [5, 5],
            [$shrunk->cursor(), $shrunk->scroll()],
            'the window follows the cursor it stranded',
        );

        $fits = $stack->reanchorTo(6, 2);
        self::assertSame($stack, $fits, 'a viewport that still holds the cursor is untouched');

        $empty = $stack->reanchorTo(0, 1);
        self::assertSame(
            [0, 0],
            [$empty->cursor(), $empty->scroll()],
            'the zero-rail guard cannot mint a negative index',
        );
    }

    // ---- running the async fetch/poster Cmds --------------------------

    public function testInitFetchesProduceLoadMessages(): void
    {
        // init() fires FOUR legs (continue-watching, most-watched, next-up,
        // libraries) — the third was never scripted and the libraries leg rode
        // the silent-200 default [review console-admin-007].
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                                   // continue-watching
            ->json(200, ['items' => []])                                                   // most-watched
            ->json(200, ['items' => []])                                                   // next-up
            ->json(200, ['libraries' => [['id' => 'lib-a', 'name' => 'Movies', 'type' => 'movie']]]);

        $msgs = $this->runBatch($this->screenWith($transport)->init());
        $types = array_map('get_class', $msgs);

        self::assertContains(ContinueWatchingLoadedMsg::class, $types);
        self::assertContains(LibrariesLoadedMsg::class, $types);
        self::assertSame(4, $transport->requestCount());
    }

    public function testInitAuthFailureProducesSessionExpired(): void
    {
        // No token set → each call 401s with no refresh → AuthError.
        $transport = (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])
            ->json(401, ['error' => 'Unauthorized'])
            ->json(401, ['error' => 'Unauthorized'])
            ->json(401, ['error' => 'Unauthorized']);

        $msgs = $this->runBatch($this->screenWith($transport)->init());

        self::assertNotEmpty($msgs);
        foreach ($msgs as $msg) {
            self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        }
    }

    public function testLibraryMediaFetchSuccess(): void
    {
        $transport = (new FakeTransport())->json(200, ['items' => [['id' => 'm1', 'name' => 'M', 'type' => 'movie']], 'total' => 1, 'limit' => 18, 'offset' => 0]);
        [, $cmd] = $this->screenWith($transport)->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]));

        $msgs = $this->runBatch($cmd);

        self::assertInstanceOf(LibraryMediaLoadedMsg::class, $msgs[0]);
        self::assertSame('lib-a', $msgs[0]->libraryId);
    }

    public function testLibraryMediaFetchAuthFailureProducesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        [, $cmd] = $this->screenWith($transport)->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]));

        $msgs = $this->runBatch($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msgs[0]);
    }

    public function testPosterCmdRendersAndProducesPosterLoadedMsg(): void
    {
        $port = $this->startPosterServer();
        $loader = new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}");
        $page = MediaPage::fromArray(['items' => [['id' => 'm1', 'name' => 'M', 'type' => 'movie', 'poster_url' => "http://127.0.0.1:{$port}/p.png"]], 'total' => 1, 'limit' => 18, 'offset' => 0]);

        $screen = $this->screenWith(new FakeTransport(), $loader)->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0];
        [, $posterCmd] = $screen->update(new LibraryMediaLoadedMsg('lib-a', $page));

        $msgs = $this->runBatch($posterCmd);

        self::assertInstanceOf(PosterLoadedMsg::class, $msgs[0]);
        self::assertSame('lib-a', $msgs[0]->railId);
        self::assertSame('m1', $msgs[0]->cardId);
        self::assertNotSame('', $msgs[0]->marker);
    }

    public function testPosterCmdFailureIsSilentlyDropped(): void
    {
        // Grab then release a port so the connection is reliably refused.
        $probe = new SocketServer('127.0.0.1:0');
        $port = (int) parse_url((string) $probe->getAddress(), PHP_URL_PORT);
        $probe->close();

        $page = MediaPage::fromArray(['items' => [['id' => 'm1', 'name' => 'M', 'type' => 'movie', 'poster_url' => "http://127.0.0.1:{$port}/nope.png"]], 'total' => 1, 'limit' => 18, 'offset' => 0]);
        $screen = $this->screen()->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0];
        [, $posterCmd] = $screen->update(new LibraryMediaLoadedMsg('lib-a', $page));

        self::assertSame([], $this->runBatch($posterCmd), 'a broken poster yields no Msg');
    }

    /**
     * An empty (or null) posterUrl is the ONLY case skipped by the rail poster
     * fill: after resolveUrl it stays empty, so no poster load Cmd is scheduled (a
     * crash-free skip — no "URL scheme unknown" from the loader).
     */
    public function testEmptyStringPosterUrlIsSkippedAndDoesNotCrash(): void
    {
        self::assertSame(0, $this->scheduledPosterLoads($this->posterCmdFor('')), 'an empty posterUrl schedules no poster load');
    }

    /**
     * A relative URL (no scheme, e.g. /poster.png) is resolved to an absolute URL
     * (baseUrl + path) and IS loaded — it is NOT dropped. The base IS the local
     * poster server, so the resolved URL genuinely loads and yields a poster msg,
     * proving the relative path was resolved against the base (an unresolved
     * "/poster.png" has no host and could not load).
     */
    public function testRelativeUrlPosterIsResolvedAndLoaded(): void
    {
        $port = $this->startPosterServer();
        $msgs = $this->runBatch($this->posterCmdFor('/poster.png', "http://127.0.0.1:{$port}"));

        self::assertCount(1, $msgs, 'the relative posterUrl is resolved against the base and loaded');
        self::assertInstanceOf(PosterLoadedMsg::class, $msgs[0]);
    }

    /**
     * A scheme-less string (e.g. not-a-valid-url) is treated as a relative path:
     * resolveUrl prefixes the base, so the resolved URL is http(s) and a load IS
     * scheduled against the base (it is not silently dropped).
     */
    public function testMalformedUrlPosterIsResolvedAgainstBase(): void
    {
        self::assertSame(1, $this->scheduledPosterLoads($this->posterCmdFor('not-a-valid-url')), 'a scheme-less posterUrl is base-prefixed and a load is scheduled');
    }

    /**
     * A non-http(s) scheme (e.g. ftp://…) does not match the absolute-URL guard,
     * so resolveUrl treats it as a relative path and prefixes the base; the
     * resolved URL is http(s) and a load IS scheduled against the base.
     */
    public function testNonHttpSchemePosterIsResolvedAgainstBase(): void
    {
        self::assertSame(1, $this->scheduledPosterLoads($this->posterCmdFor('ftp://cdn.example.com/file.jpg')), 'a non-http(s) posterUrl is base-prefixed and a load is scheduled');
    }

    /** Populate a one-item rail and return the poster-load Cmd for that item's poster_url. */
    private function posterCmdFor(string $posterUrl, string $base = 'https://srv'): ?\Closure
    {
        $page = MediaPage::fromArray(['items' => [['id' => 'm1', 'name' => 'M', 'type' => 'movie', 'poster_url' => $posterUrl]], 'total' => 1, 'limit' => 18, 'offset' => 0]);
        $screen = $this->screenWith(new FakeTransport(), new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => $base), $base)
            ->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]))[0];

        return $screen->update(new LibraryMediaLoadedMsg('lib-a', $page))[1];
    }

    /** Count the poster-load Cmds a (possibly null) batch schedules, without running them. */
    private function scheduledPosterLoads(?\Closure $cmd): int
    {
        if ($cmd === null) {
            return 0;
        }
        $result = $cmd();

        return $result instanceof BatchMsg ? count($result->cmds) : 1;
    }

    // ---- S-screens-09: failed rail/shuffle messages get real consumers ----

    public function testFavoritesFailureSurfacesTheErrorStateInsteadOfVanishing(): void
    {
        // fetchFavorites() used to raise FavoritesFailedMsg into a screen with
        // no consuming arm: the reason vanished and the empty welcome arm
        // claimed "No libraries yet." over a failed leg.
        [$screen] = $this->screen()->update(new FavoritesFailedMsg('Could not load the favorites.'));

        self::assertInstanceOf(BrowseScreen::class, $screen);
        self::assertStringContainsString('Could not load the favorites.', $screen->view(), 'the failure reason must render');
        self::assertStringNotContainsString('No libraries yet.', $screen->view(), '…instead of claiming an empty account');
        self::assertStringContainsString('R  refresh', $screen->view(), 'the retry hint rides the error state');
    }

    public function testFavoritesFailureIsRecoverableByRefresh(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                  // R: continue-watching
            ->json(200, ['items' => [['id' => 'mw1', 'name' => 'M', 'type' => 'movie', 'poster_url' => null]]]) // R: most-watched
            ->json(200, ['items' => []])                                  // R: next-up
            ->json(200, ['libraries' => [['id' => 'lib-a', 'name' => 'Movies', 'type' => 'movie']]]); // R: libraries

        $screen = $this->screenWith($transport)->update(new FavoritesFailedMsg('Could not load the favorites.'))[0];
        self::assertStringContainsString('Could not load the favorites.', $screen->view());

        [$pending, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the errored state keeps the refresh reachable');

        foreach ($this->runBatch($cmd) as $msg) {
            [$pending] = $pending->update($msg);
        }

        self::assertSame(['most-watched', 'lib-a'], $pending->railIds(), 'the refresh re-raised the rails');
        self::assertStringNotContainsString('Could not load the favorites.', $pending->view(), 'the recovered rails retire the error surface');
    }

    public function testContinueWatchingRejectToastsInsteadOfFallingSilent(): void
    {
        // The non-auth reject leg used to resolve null; the App-level
        // ShowToastMsg consumer must now surface the failure.
        $transport = (new FakeTransport())
            ->json(500, ['error' => 'boom'])                              // continue-watching
            ->json(200, ['items' => []])                                  // most-watched
            ->json(200, ['items' => []])                                  // next-up
            ->json(200, ['libraries' => []]);                             // libraries

        $msgs = $this->runBatch($this->screenWith($transport)->init());
        $toasts = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg));

        self::assertCount(1, $toasts, 'the continue-watching rejection produces exactly one toast');
        self::assertSame(ToastType::Error, $toasts[0]->type);
        self::assertSame('Could not load Continue Watching.', $toasts[0]->message);
    }

    public function testLibraryMediaRejectToastsInsteadOfFallingSilent(): void
    {
        $transport = (new FakeTransport())->json(500, ['error' => 'boom']); // fetchLibraryMedia

        [$screen, $cmd] = $this->screenWith($transport)->update(new LibrariesLoadedMsg([$this->library('lib-a', 'Movies')]));
        $msgs = $this->runBatch($cmd);
        $toasts = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg));

        self::assertCount(1, $toasts, 'the per-library media rejection produces exactly one toast');
        self::assertSame(ToastType::Error, $toasts[0]->type);
        self::assertSame('Could not load the library contents.', $toasts[0]->message);
    }

    /**
     * Run a Cmd::batch (or single Cmd), resolving async children, and collect
     * the non-null Msgs they produce. Batches may NEST [S-screens-016]: the
     * landing sites join a per-rail fill batch into the drain batch, and the
     * runtime dispatches nested BatchMsgs recursively (Program's BatchMsg arm),
     * so the harness unwraps to the same depth.
     *
     * @return list<Msg>
     */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();

        if ($result instanceof BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                self::assertInstanceOf(\Closure::class, $child);
                $msgs = [...$msgs, ...$this->runBatch($child)];
            }

            return $msgs;
        }

        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg === null ? [] : [$msg];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
    }

    private function startPosterServer(): int
    {
        $img = imagecreatetruecolor(8, 12);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 70, 120, 180));
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        $server = new HttpServer(static fn (ServerRequestInterface $r): Response => new Response(200, ['Content-Type' => 'image/png'], $png));
        $this->socket = new SocketServer('127.0.0.1:0');
        $server->listen($this->socket);

        return (int) parse_url((string) $this->socket->getAddress(), PHP_URL_PORT);
    }

    /** Build a screen with one library loaded and its media populated. */
    private function withLibraryMedia(string $libId, string $name, string ...$itemIds): BrowseScreen
    {
        $screen = $this->screen()->update(new LibrariesLoadedMsg([$this->library($libId, $name)]))[0];
        $result = $screen->update(new LibraryMediaLoadedMsg($libId, $this->page(...$itemIds)))[0];
        self::assertInstanceOf(BrowseScreen::class, $result);

        return $result;
    }

    // ---- next-up rail: emission + handling [S-msg-17, phlix-console-msg-014] ----

    /**
     * The up-next fetch's green half: a populated page from /users/me/next-up
     * surfaces as NextUpLoadedMsg carrying parsed MediaItems, and feeding it
     * registers the rail that the failure half later clears.
     */
    public function testInitNextUpSuccessEmitsLoadedAndRegistersTheRail(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                   // continue-watching
            ->json(200, ['items' => []])                                   // most-watched
            ->json(200, ['items' => [['id' => 'n1', 'name' => 'Up Next One', 'type' => 'movie']]]); // next-up

        $msgs = $this->runBatch($this->screenWith($transport)->init());

        $nextUp = null;
        foreach ($msgs as $msg) {
            if ($msg instanceof NextUpLoadedMsg) {
                $nextUp = $msg;
            }
        }
        self::assertInstanceOf(NextUpLoadedMsg::class, $nextUp, 'the next-up leg emits its loaded carrier');
        self::assertCount(1, $nextUp->items);
        self::assertSame('n1', $nextUp->items[0]->id, 'rows are parsed into MediaItems at the api boundary');

        $screen = $this->screen();
        foreach ($msgs as $msg) {
            [$screen] = $screen->update($msg);
        }

        self::assertNotNull($screen->rail('up-next'), 'a populated next-up list registers the rail');
        self::assertContains('up-next', $screen->railIds());
        self::assertStringContainsString('Up Next', $screen->view());
    }

    /**
     * The red half of the same leg: a transport failure (not an auth failure)
     * maps to NextUpFailedMsg with the catalogue sentence, and feeding it
     * clears a rail that was already on screen.
     */
    public function testInitNextUpFailureEmitsTheReasonMessage(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                   // continue-watching
            ->json(200, ['items' => []])                                   // most-watched
            ->fail(new \RuntimeException('next-up backend exploded'));    // next-up

        $msgs = $this->runBatch($this->screenWith($transport)->init());

        $failed = null;
        foreach ($msgs as $msg) {
            if ($msg instanceof NextUpFailedMsg) {
                $failed = $msg;
            }
        }
        self::assertInstanceOf(NextUpFailedMsg::class, $failed, 'the failing leg emits its failure carrier');
        self::assertSame('Could not load Up Next.', $failed->reason, 'the reason is the catalogue sentence, not the raw throw');
    }

    public function testNextUpFailureClearsTheRailAndAnEmptyListRendersNothing(): void
    {
        // Start with a populated rail...
        $items = [MediaItem::fromArray(['id' => 'n1', 'name' => 'N', 'type' => 'movie'])];
        $screen = $this->screen()->update(new NextUpLoadedMsg($items))[0];
        self::assertNotNull($screen->rail('up-next'));

        // ...failure clears it.
        [$cleared] = $screen->update(new NextUpFailedMsg('Could not load the up next.'));
        self::assertNull($cleared->rail('up-next'));

        // And a failure with no rail present must not fabricate one.
        [$ignored] = $this->screen()->update(new NextUpFailedMsg('Could not load the up next.'));
        self::assertNotContains('up-next', $ignored->railIds());

        // An empty list is inert: identity-preserving, no rail.
        [$empty] = $this->screen()->update(new NextUpLoadedMsg([]));
        self::assertNull($empty->rail('up-next'));
    }
}
