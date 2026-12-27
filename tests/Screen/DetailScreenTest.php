<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\Dto\MediaRatings;
use Phlix\Console\Api\Dto\Rating;
use Phlix\Console\Api\Dto\ShuffleResult;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\ChildPosterLoadedMsg;
use Phlix\Console\Msg\ChildrenFailedMsg;
use Phlix\Console\Msg\ChildrenLoadedMsg;
use Phlix\Console\Msg\DetailFailedMsg;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\DetailPosterLoadedMsg;
use Phlix\Console\Msg\DownloadCompleteMsg;
use Phlix\Console\Msg\DownloadFailedMsg;
use Phlix\Console\Msg\DownloadTickMsg;
use Phlix\Console\Msg\FavoriteToggleFailedMsg;
use Phlix\Console\Msg\FavoriteToggleDoneMsg;
use Phlix\Console\Msg\LikeToggleFailedMsg;
use Phlix\Console\Msg\LikeToggleDoneMsg;
use Phlix\Console\Msg\RatingSetFailedMsg;
use Phlix\Console\Msg\WatchedToggleFailedMsg;
use Phlix\Console\Msg\MissingEpisodesFailedMsg;
use Phlix\Console\Msg\MissingEpisodesLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\CastRequestedMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\PlayRequestedMsg;
use Phlix\Console\Msg\RatingsLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\ShufflePlayDoneMsg;
use Phlix\Console\Msg\ShufflePlayMode;
use Phlix\Console\Msg\SimilarFailedMsg;
use Phlix\Console\Msg\SimilarLoadedMsg;
use Phlix\Console\Msg\WatchedToggleDoneMsg;
use Phlix\Console\Route;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Screen\Shimmering;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\UserRatingPicker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\ImageOverlay;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SequenceMsg;
use SugarCraft\Core\TickRequest;
use SugarCraft\Image\Mosaic;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

final class DetailScreenTest extends TestCase
{
    use PromiseHarness;

    private ?SocketServer $socket = null;
    private ?FakeTransport $transport = null;
    private string $xdgDir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        // The App harness in the S-screens-011 legs constructs
        // TokenStore::default() (the AppDispatchMapTest precedent); keep any
        // config side effect out of the real home.
        $this->xdgDir = sys_get_temp_dir() . '/phlix-detailscreen-' . bin2hex(random_bytes(6));
        $this->prevXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->xdgDir);
    }

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        $this->transport = null;
        $this->prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $this->prevXdg);
        foreach (glob($this->xdgDir . '/phlix/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->xdgDir . '/phlix');
        @rmdir($this->xdgDir);
        parent::tearDown();
    }

    private function screenWith(FakeTransport $transport, ?PosterLoader $posters = null, string $base = 'https://srv', int $cols = 120, int $rows = 40): DetailScreen
    {
        $this->transport = $transport;
        $api = new ApiClient($base, $transport);

        return new DetailScreen(
            'm1',
            'The Matrix',
            new MediaStore($api),
            new FavoritesStore($api),
            $posters ?? new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: $cols,
            rows: $rows,
        );
    }

    /** The `{ "item": { … } }` detail envelope, with sensible movie defaults. */
    private function detailResponse(array $overrides = []): array
    {
        return ['item' => array_merge([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'year' => 1999,
            'rating' => 'R',
            'runtime' => 136,
            'genres' => ['Action', 'Sci-Fi'],
            'crew' => [
                ['name' => 'The Wachowskis', 'job' => 'Director', 'profile_url' => null],
            ],
            'cast' => [
                ['name' => 'Keanu Reeves', 'role' => 'Neo', 'profile_url' => null],
                ['name' => 'Laurence Fishburne', 'role' => 'Morpheus', 'profile_url' => null],
            ],
            'overview' => 'A hacker discovers the shocking truth about his reality.',
            'poster_url' => 'https://p/m1.jpg',
            'stream_url' => 'https://srv/media/m1/stream?sig=x',
        ], $overrides)];
    }

    /** Load an item into the screen (init → DetailLoadedMsg → update). */
    private function loaded(array $overrides = [], int $cols = 120, int $rows = 40): DetailScreen
    {
        $transport = (new FakeTransport())->json(200, $this->detailResponse($overrides));
        $screen = $this->screenWith($transport, cols: $cols, rows: $rows);
        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    public function testInitFetchesTheCorrectItemEndpoint(): void
    {
        $transport = (new FakeTransport())->json(200, $this->detailResponse());
        $screen = $this->screenWith($transport);

        $msg = $this->runBatch($screen->init())[0];

        self::assertInstanceOf(DetailLoadedMsg::class, $msg);
        self::assertSame('m1', $msg->item->id);
        self::assertStringContainsString('/api/v1/media/m1', $transport->requestAt(0)['url']);
    }

    public function testLoadedRendersTitleMetadataAndSynopsis(): void
    {
        $loaded = $this->loaded();

        self::assertTrue($loaded->isLoaded());
        self::assertSame('m1', $loaded->item()?->id);

        $view = $loaded->view();
        self::assertStringContainsString('The Matrix', $view);
        self::assertStringContainsString('Sci-Fi', $view);
        self::assertStringContainsString('1999', $view);
        self::assertStringContainsString('2h 16m', $view, '136 minutes → 2h 16m');
        self::assertStringContainsString('Directed by', $view);
        self::assertStringContainsString('Keanu', $view);
        self::assertStringContainsString('hacker', $view, 'the synopsis is rendered');
    }

    public function testResizeRewrapsTheSynopsisAtTheNewWidth(): void
    {
        $overview = str_repeat('The quick brown fox jumps over the lazy dog and keeps on running. ', 6);
        $wide = $this->loaded(['overview' => $overview], 120, 40);
        $wide->view(); // primes the synopsis renderer at the initial width

        [$resized] = $wide->update(new WindowSizeMsg(60, 40));

        $fresh = $this->loaded(['overview' => $overview], 60, 40);
        self::assertSame(
            $fresh->view(),
            $resized->view(),
            'after a resize the synopsis is re-wrapped at the new width, not served from the old width',
        );
    }

    public function testRefetchedOverviewReplacesTheSynopsisAtTheSameWidth(): void
    {
        // A retry re-dispatches fetchItem() on the same instance at the same width,
        // so the cache key must notice the overview changed even though the width did not.
        $loaded = $this->loaded(['overview' => 'Original synopsis about hackers.'], 120, 40);
        self::assertStringContainsString('hackers', $loaded->view());

        $refetch = (new FakeTransport())->json(
            200,
            $this->detailResponse(['overview' => 'Replacement synopsis about zeppelins.']),
        );
        $msg = $this->runBatch($this->screenWith($refetch, cols: 120, rows: 40)->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $msg);

        [$updated] = $loaded->update($msg);
        $view = $updated->view();

        self::assertStringContainsString('zeppelins', $view, 'the refetched overview is rendered');
        self::assertStringNotContainsString('hackers', $view, 'the stale synopsis is not served from the cache');
    }

    public function testRuntimeFallsBackToDurationSeconds(): void
    {
        // No TMDB runtime, but a probed duration of 5400s → 90m → 1h 30m.
        $view = $this->loaded(['runtime' => null, 'duration' => 5400])->view();

        self::assertStringContainsString('1h 30m', $view);
    }

    public function testEpisodeMetaLineShowsSeasonEpisodeAndTitle(): void
    {
        $view = $this->loaded([
            'name' => 'My Show',
            'type' => 'episode',
            'season_number' => 1,
            'episode_number' => 2,
            'episode_title' => 'The Return',
            'runtime' => 24,
        ])->view();

        self::assertStringContainsString('S01E02', $view);
        self::assertStringContainsString('The Return', $view);
    }

    public function testLoadingViewBeforeTheItemArrives(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());

        $view = $screen->view();
        self::assertStringContainsString('Loading', $view);
        self::assertStringContainsString('The Matrix', $view, 'the seed name fills the header during load');

        // [S-screens-035] the loading body is the shimmer skeleton, not the
        // old bare-text line: the same Skeleton::bars idiom BookDetail and
        // AudiobookDetail render, and the App can drive its phase.
        self::assertInstanceOf(Shimmering::class, $screen, 'the App hands it a shimmer phase');
        self::assertTrue($screen->isLoading(), 'a detail screen with no item yet reports loading');
        self::assertMatchesRegularExpression('/[░▒▓]{8,}/u', Ansi::strip($view), 'the loading body carries the skeleton bars');

        // A driven phase sweeps the band: the frame changes while the glyph
        // rows (and the text legs) stay put.
        $swept = Ansi::strip($screen->withShimmerPhase(31)->view());
        self::assertNotSame(Ansi::strip($view), $swept, 'a later phase renders a different band position');
        self::assertStringContainsString('Loading', $swept);
    }

    public function testEscapeNavigatesBack(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
    }

    public function testPlayKeyOnAPlayableItemRequestsPlayback(): void
    {
        // The default detailResponse carries a signed stream_url.
        $loaded = $this->loaded();

        [$same, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'p'));

        $msg = $cmd?->__invoke();
        self::assertInstanceOf(PlayRequestedMsg::class, $msg);
        self::assertSame('m1', $msg->item->id);
        self::assertSame('https://srv/media/m1/stream?sig=x', $msg->item->streamUrl);
        self::assertFalse($same->showsPlayNotice(), 'a playable item plays — no notice');
    }

    public function testPlayKeyWithoutAStreamShowsNoSourceNotice(): void
    {
        $loaded = $this->loaded(['stream_url' => null]);

        [$next, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'p'));

        self::assertNull($cmd, 'nothing to play');
        self::assertTrue($next->showsPlayNotice());
        self::assertStringContainsString('no playable source', $next->view());
    }

    public function testCastKeyOnAPlayableItemRequestsCast(): void
    {
        // The default detailResponse carries a signed stream_url.
        $loaded = $this->loaded();

        [$same, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'C'));

        $msg = $cmd?->__invoke();
        self::assertInstanceOf(CastRequestedMsg::class, $msg);
        self::assertSame('m1', $msg->item->id);
        self::assertSame('https://srv/media/m1/stream?sig=x', $msg->item->streamUrl);
        self::assertFalse($same->showsPlayNotice(), 'casting shows no play notice');
    }

    public function testCastKeyWithoutAStreamShowsNoSourceNotice(): void
    {
        // [review console-screens-030] `C` without a signed stream behaves
        // like `p`: the hint bar always advertises cast, so a silent return
        // was a dead keypress — show the no-playable-source notice instead.
        $loaded = $this->loaded(['stream_url' => null]);

        [$next, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'C'));

        self::assertNull($cmd, 'nothing to cast');
        self::assertTrue($next->showsPlayNotice());
        self::assertStringContainsString('no playable source', $next->view());
    }

    // ---- console-screens-023: the download press is a visible state -----

    /** A loaded screen with a download chain already in flight. */
    private function busyScreen(): DetailScreen
    {
        [$busy] = $this->loaded()->update(new KeyMsg(KeyType::Char, 'd'));

        return $busy;
    }

    public function testDownloadPressShowsBusyAndIgnoresDoublePress(): void
    {
        $screen = $this->loaded();

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));

        self::assertInstanceOf(\Closure::class, $cmd, 'the first press dispatches the chain');
        self::assertNotSame($screen, $busy, 'the press changes state, not just the screen');
        self::assertTrue($busy->isDownloadBusy());
        self::assertStringContainsString('Download in progress', $busy->view(), 'the waiting period says so out loud');

        [$again, $secondCmd] = $busy->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertSame($busy, $again, 'a second press cannot stack a second chain');
        self::assertNull($secondCmd);

        [, $upperCmd] = $busy->update(new KeyMsg(KeyType::Char, 'D'));
        self::assertNull($upperCmd, 'the uppercase binding is guarded too');
    }

    public function testDownloadPressWhileLoadingIsInert(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));

        self::assertNull($cmd, 'no item yet means no chain');
        self::assertSame($screen, $next);
        self::assertFalse($next->isDownloadBusy());
    }

    public function testTerminalDownloadMessagesClearTheBusyMarker(): void
    {
        $busy = $this->busyScreen();

        [$done, $doneCmd] = $busy->update(new DownloadCompleteMsg('m1', '/tmp/m1.mkv', 'm1.mkv', 2048));
        self::assertFalse($done->isDownloadBusy(), 'success releases the marker so the next press works');
        self::assertInstanceOf(\Closure::class, $doneCmd, 'the completion toast still fires');

        [$failed, $failedCmd] = $busy->update(new DownloadFailedMsg('m1', 'server said no'));
        self::assertFalse($failed->isDownloadBusy(), 'failure releases the marker too');
        self::assertInstanceOf(\Closure::class, $failedCmd, 'the failure toast still fires');
    }

    public function testForeignTerminalDownloadMessageKeepsTheBusyMarker(): void
    {
        $busy = $this->busyScreen();

        [$same, $cmd] = $busy->update(new DownloadCompleteMsg('z9', '/tmp/z9.mkv', 'z9.mkv', 1));

        self::assertSame($busy, $same, 'a sibling screen download must not release our marker');
        self::assertNull($cmd);
        self::assertTrue($same->isDownloadBusy());
    }

    /**
     * [S-msg-17c] The completion toast speaks the formatted size through
     * DownloadCompleteMsg::sizeFormatted() (the roster's named boundary
     * sub-item): the wording below is DetailScreen's terminal arm rendered
     * end-to-end, so the interpolation cannot drop or misformat the size.
     */
    public function testDownloadCompleteToastSpeaksTheFormattedSize(): void
    {
        $busy = $this->busyScreen();

        [$done, $toastCmd] = $busy->update(new DownloadCompleteMsg('m1', '/tmp/m1.mkv', 'm1.mkv', 1536));
        self::assertFalse($done->isDownloadBusy());
        self::assertInstanceOf(\Closure::class, $toastCmd);

        $toast = $this->runBatch($toastCmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Success, $toast->type, 'a completed download is a success toast');
        self::assertSame(
            'Download complete: m1.mkv (1.5 KiB) saved to /tmp/m1.mkv',
            $toast->message,
            'the toast carries the binary-stepped size label'
        );
    }

    /**
     * [step S-playback-37] The documented choice is fire-and-forget: leaving the
     * screen mid-transfer dispatches no cancel and does not strand the chain.
     * Escape emits navigation only; the chain runs to its terminal despite the
     * caller's absence. (The byte-completes-without-any-observer half of the
     * contract is pinned at the service level in
     * {@see \Phlix\Console\Tests\Download\DownloadServiceHardeningTest}.)
     *
     * The delivery half of this pin used to feed the terminal Msg straight to
     * the escaped frame — a false premise the real router never honours, and
     * the mask over [review console-screens-012]. That leg now lives in
     * {@see testTerminalDownloadMsgReachesItsCoveredOwnerThroughAppUpdate()},
     * which drives it through App::update.
     */
    public function testNavigatingAwayMidDownloadCancelsNothingAndTheChainStillReachesTerminal(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(200, ['url' => 'https://elsewhere.example/media/m1/show.mp4']);

        $screen = $this->screenWith($transport);
        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        $loaded = $screen->update($loadMsg)[0];

        [$busy, $chainCmd] = $loaded->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertInstanceOf(\Closure::class, $chainCmd, 'the press dispatches the chain');
        self::assertTrue($busy->isDownloadBusy());

        // Walk away: the screen emits navigation and nothing else — there is no
        // cancel instruction to emit, by design.
        [$left, $navCmd] = $busy->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(\Closure::class, $navCmd);
        self::assertInstanceOf(
            NavigateBackMsg::class,
            $navCmd->__invoke(),
            'Escape dispatches navigate-back only — the transfer is untouched [S-playback-37]'
        );
        self::assertTrue($left->isDownloadBusy(), 'walking away cancels nothing: the marker is still held');

        // The chain reaches its terminal with no screen watching. The URL is
        // outside the configured server, so the service's authority gate ends
        // the transfer there — that rejection standing in as the terminal is
        // the point: no cancellation path replaced it.
        $msg = $this->runCmd($chainCmd);
        self::assertInstanceOf(DownloadFailedMsg::class, $msg, 'the chain completes after the caller left');
        self::assertSame('m1', $msg->mediaId);
    }

    /**
     * [S-screens-011, review console-screens-012] The delivery leg, driven the
     * way the app actually routes: press 'd', COVER the owning screen with
     * another frame, let the terminal land. App resolves it by media id to the
     * buried owner — releasing the marker and firing the toast while covered —
     * so on re-entry 'd' is live again and the stale progress row is gone.
     *
     * Red at the parent: dispatch() offered the terminal to the TOP screen
     * only, the covering frame's own id arm ignored it, and the owner's marker
     * stranded forever.
     */
    public function testTerminalDownloadMsgReachesItsCoveredOwnerThroughAppUpdate(): void
    {
        [$busy, $chainCmd] = $this->loaded()->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertInstanceOf(\Closure::class, $chainCmd, 'the press dispatches the chain');
        self::assertTrue($busy->isDownloadBusy());

        $app = $this->appOverCoveredDetail($busy);
        self::assertSame(2, $app->stackDepth(), 'the owner is covered by a second frame');

        [$routed, $toast] = $app->update(new DownloadCompleteMsg('m1', '/tmp/m1.mkv', 'm1.mkv', 2048));
        self::assertInstanceOf(\Closure::class, $toast, 'the buried owner consumed the terminal and toasted');
        self::assertInstanceOf(ShowToastMsg::class, $this->runBatch($toast)[0]);

        [$afterPop] = $routed->update(new NavigateBackMsg());
        $reentered = $afterPop->screen();
        self::assertInstanceOf(DetailScreen::class, $reentered, 'the pop reveals the owning frame');
        self::assertSame('m1', $reentered->mediaId(), 'the revealed frame is the owner the terminal named');
        self::assertFalse($reentered->isDownloadBusy(), 'the id-routed terminal released the marker while covered');
        self::assertStringNotContainsString('Download in progress', $reentered->view(), 'no stale progress row survives the re-entry');

        [, $press] = $reentered->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertInstanceOf(\Closure::class, $press, 'the press dispatches a fresh chain — d is live on re-entry');
    }

    /**
     * [S-screens-011, review console-screens-012] A terminal naming an id no
     * stacked frame owns (its owner was popped for good) still falls through to
     * the top screen exactly as before — the id route must not swallow it.
     */
    public function testATerminalForAnUnownedIdFallsThroughToTheTopScreen(): void
    {
        [$busy] = $this->loaded()->update(new KeyMsg(KeyType::Char, 'd'));

        $api = new ApiClient('https://srv', new FakeTransport());
        $cover = new DetailScreen(
            'm2',
            'Cover Item',
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: 120,
            rows: 40,
        );
        $app = new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [
                ['route' => Route::Detail, 'screen' => $busy],
                ['route' => Route::Detail, 'screen' => $cover],
            ],
        );

        // m9 is owned by nobody on this stack: the route-by-id scan finds no
        // owner, so the msg falls through to the top frame exactly as it always
        // did — and the top frame's own id guard ignores it. The buried owner's
        // chain is untouched (no mis-delivery), and nothing toasted.
        [$same, $cmd] = $app->update(new DownloadFailedMsg('m9', 'gone'));
        self::assertSame(2, $same->stackDepth());
        self::assertSame($cover, $same->screen(), 'the fallback handed it to the top frame, which ignored it');
        foreach ($this->runBatch($cmd) as $landed) {
            self::assertNotInstanceOf(ShowToastMsg::class, $landed, 'no owner consumed a terminal for another id');
        }
    }

    /**
     * [S-screens-011, review console-screens-012] The re-show leg: the terminal
     * has NOT landed by the time the user pops back. The covered frame's
     * heartbeat died when it lost the top (a tick re-arms only while its own
     * arm sees the chain alive), so without the release the marker strands —
     * 'd' dead-keyed and the progress row frozen on the last sampled reading.
     * popScreen now hands the revealed DetailScreen its release; the
     * fire-and-forget transfer itself is untouched and its late terminal
     * simply no-ops (epoch retired, marker already clear).
     */
    public function testPoppingBackReleasesAStrandedBusyMarkerEvenWithNoTerminalLanded(): void
    {
        [$busy, $chainCmd] = $this->loaded()->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertTrue($busy->isDownloadBusy());
        self::assertNotNull($chainCmd, 'the chain is in flight — deliberately never executed');

        $app = $this->appOverCoveredDetail($busy);
        [$afterPop] = $app->update(new NavigateBackMsg());

        $reentered = $afterPop->screen();
        self::assertInstanceOf(DetailScreen::class, $reentered);
        self::assertFalse($reentered->isDownloadBusy(), 'the re-show release drops the stranded marker');
        self::assertSame(0, $reentered->downloadEpoch(), 'the dead generation is retired so a late tick stays inert');
        self::assertStringNotContainsString('Download in progress', $reentered->view(), 'the actions line returns to the hint');

        [, $press] = $reentered->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertInstanceOf(\Closure::class, $press, 'the press dispatches a fresh chain — d is live on re-entry');
    }

    /**
     * [S-screens-011] An App over a two-frame stack: the owning DetailScreen
     * beneath a covering frame. The cover is itself a DetailScreen for a
     * DIFFERENT item, so the id-routing leg proves the terminal travels by
     * media id, not merely by screen class. Built the AppDispatchMapTest way —
     * direct construction, no boot() side effects.
     */
    private function appOverCoveredDetail(DetailScreen $owner): App
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $cover = new DetailScreen(
            'm2',
            'Cover Item',
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: 120,
            rows: 40,
        );

        return new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [
                ['route' => Route::Detail, 'screen' => $owner],
                ['route' => Route::Detail, 'screen' => $cover],
            ],
        );
    }

    /**
     * [step S-playback-37] Shape pin: the delete-and-document branch of the
     * design was taken — the progress-carrier trio is gone from src/ entirely
     * and nothing references (let alone constructs) them. Resurrecting dead
     * progress messages would re-break the finding this step closes; the
     * terminal pair (DownloadCompleteMsg / DownloadFailedMsg) keeps its live
     * emitters and arms.
     */
    public function testTheProgressMsgShapeStaysDeletedFromTheSourceTree(): void
    {
        foreach (
            [
            'Phlix\\Console\\Msg\\DownloadStartedMsg',
            'Phlix\\Console\\Msg\\DownloadProgressMsg',
            'Phlix\\Console\\Msg\\DownloadAvailableMsg',
            ] as $gone
        ) {
            self::assertFalse(
                class_exists($gone),
                $gone . ' must not exist again — the download UX is fire-and-forget [S-playback-37]'
            );
        }

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            __DIR__ . '/../../src',
            \FilesystemIterator::SKIP_DOTS,
        ));
        $needle = 'Download(?:Started|Progress|Available)Msg';
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression(
                '~' . $needle . '~',
                (string) file_get_contents($file->getPathname()),
                $file->getPathname() . ' still references a deleted download-progress carrier [S-playback-37]'
            );
        }
    }

    /**
     * [review console-screens-023 r1: issue 1a] The signed-URL fetch leg —
     * downloadMedia() — had no rejection handler in the r1 commit: a
     * transport rejection (network down, 404, 5xx) escaped Cmd::promise,
     * the Program dispatched a generic ExceptionMsg neither terminal arm
     * consumes, and downloadBusy stranded true forever ('d' dead-keyed).
     * The rejection must now resolve to a terminal DownloadFailedMsg, its
     * dispatch must release the marker, and 'd' must be live again.
     */
    public function testUrlFetchRejectionResolvesToTerminalFailureAndReleasesMarker(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->fail(new \RuntimeException('network is unreachable'));

        $screen = $this->screenWith($transport);
        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        $loaded = $screen->update($loadMsg)[0];

        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the press dispatches the chain');

        // Pre-fix this await re-threw the unhandled rejection; post-fix the
        // chain resolves to the screen's own terminal failure Msg.
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(
            DownloadFailedMsg::class,
            $msg,
            'the fetch rejection became a terminal failure Msg'
        );
        self::assertSame('m1', $msg->mediaId);
        self::assertNotSame('', $msg->reason, 'the disclosure carries a user-safe sentence');

        [$after, $toast] = $loaded->update($msg);
        self::assertFalse($after->isDownloadBusy(), 'dispatching the resulting Msg releases the marker');
        self::assertInstanceOf(\Closure::class, $toast, 'the failure toast still fires');

        [, $again] = $after->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertInstanceOf(\Closure::class, $again, "'d' is live again — the failed chain cannot dead-key it");
    }

    /**
     * [review console-screens-023 r1: issue 1b] A 401 on the fetch leg must
     * release the marker AND still navigate to login. A bare
     * SessionExpiredMsg (the r1 mapping) never reaches this screen —
     * App::dispatch() handles it globally (goLogin) before the top-screen
     * fallback — so the marker would strand in the same class as 1a. The
     * chain now resolves to an ordered SequenceMsg [DownloadFailedMsg,
     * SessionExpiredMsg]; the runtime unpacks it before any model sees it,
     * so the test decomposes the sentinel and drives both cmds in order.
     */
    public function testUrlFetchAuthRejectionReleasesMarkerBeforeNavigating(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(401, ['error' => 'unauthorized']);

        $screen = $this->screenWith($transport);
        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        $loaded = $screen->update($loadMsg)[0];

        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'd'));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(
            SequenceMsg::class,
            $msg,
            'an Auth rejection resolves as a release-then-navigate pair'
        );
        self::assertCount(
            2,
            $msg->cmds,
            'strict order: release first, SessionExpired second (never BatchMsg concurrency)'
        );

        $release = ($msg->cmds[0])();
        self::assertInstanceOf(DownloadFailedMsg::class, $release, 'the first cmd is this screen’s release msg');
        self::assertSame('m1', $release->mediaId);
        [$after, $toast] = $loaded->update($release);
        self::assertFalse($after->isDownloadBusy(), 'the marker is released before any navigation happens');
        self::assertInstanceOf(\Closure::class, $toast, 'the failure toast still fires');

        $navigate = ($msg->cmds[1])();
        self::assertInstanceOf(SessionExpiredMsg::class, $navigate, 'the second cmd still drives goLogin');
        self::assertSame(
            Lang::t('auth.session_expired'),
            $navigate->reason,
            'the nav msg carries the same session-expired sentence'
        );
    }

    public function testHintMentionsCast(): void
    {
        self::assertStringContainsString('cast', $this->loaded()->view());
    }

    public function testUpAndDownScrollTheSynopsisAndClampAtTheTop(): void
    {
        $loaded = $this->loaded(['overview' => str_repeat('word ', 400)]);

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertNotSame($loaded, $down, 'down scrolls the synopsis');

        [$up] = $loaded->update(new KeyMsg(KeyType::Up));
        self::assertSame($loaded, $up, 'up at the top is a no-op (clamped at 0)');
    }

    public function testScrollingPastTheEndPinsAtTheLastPage(): void
    {
        // [review console-screens-033] bottom clamp: the offset may never run
        // past contentRows - viewportRows.
        $loaded = $this->loaded(['overview' => str_repeat('word ', 400) . 'THE-END']);

        $screen = $loaded;
        for ($i = 0; $i < 60; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }

        [$pinned] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame($screen, $pinned, '↓ at the bottom clamp is a no-op — the offset is pinned at the last page');

        $view = $screen->view();
        self::assertStringContainsString('THE-END', $view, 'the pinned window paints the tail of the synopsis, not a blank pane');

        [$up] = $screen->update(new KeyMsg(KeyType::Up));
        self::assertNotSame($screen, $up, '↑ from the pin moves the window immediately — no invisible drift to burn presses on');
    }

    public function testFetchFailureShowsAnError(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('boom'));
        $screen = $this->screenWith($transport);

        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailFailedMsg::class, $msg);

        [$failed] = $screen->update($msg);
        self::assertStringContainsString('Could not load', $failed->view());
        self::assertStringContainsString('Could not load', (string) $failed->error());
    }

    public function testLoadingFrameShowsTheTranslatedHintNotTheRawCatalogKey(): void
    {
        // Before the detail response lands, view() renders the loading frame.
        // Its status hint must be the translated 'detail.loading_hint' string,
        // never the raw snake_case catalog key (review console__copywriter C1:
        // the constant was passed to Chrome::frame() without Lang::t()).
        $screen = $this->screenWith(new FakeTransport());

        $view = $screen->view();

        self::assertStringNotContainsString('detail.loading_hint', $view, 'raw catalog key leaked to the status bar');
        self::assertStringContainsString('Esc  back', $view, 'English fallback of the loading hint');
    }

    public function testLoadingHintKeyIsPresentInEveryLocaleCatalog(): void
    {
        // The fix only renders text if the key exists in all seven catalogs;
        // LocaleCatalogsTest pins parity/order, this pins THIS key's presence.
        $files = glob(__DIR__ . '/../../resources/lang/*.php');
        self::assertIsArray($files);
        self::assertCount(7, $files, 'seven locale catalogs expected');

        foreach ($files as $file) {
            $catalog = require $file;
            self::assertIsArray($catalog);
            self::assertArrayHasKey('detail.loading_hint', $catalog, basename($file) . ' misses the loading hint');
            $value = $catalog['detail.loading_hint'];
            self::assertIsString($value);
            self::assertNotSame('', $value);
            self::assertStringNotContainsString('.', $value, basename($file) . ' stores a key-shaped value');
        }
    }

    public function testDownloadBusyKeyIsPresentInEveryLocaleCatalog(): void
    {
        // [review console-screens-023] the busy marker needs a localized line
        // in all seven catalogs; LocaleCatalogsTest pins parity/order, this
        // pins THIS key's presence.
        $files = glob(__DIR__ . '/../../resources/lang/*.php');
        self::assertIsArray($files);
        self::assertCount(7, $files, 'seven locale catalogs expected');

        foreach ($files as $file) {
            $catalog = require $file;
            self::assertIsArray($catalog);
            self::assertArrayHasKey('detail.download_busy', $catalog, basename($file) . ' misses the download busy marker');
            $value = $catalog['detail.download_busy'];
            self::assertIsString($value);
            self::assertNotSame('', $value);
            self::assertStringNotContainsString('.', $value, basename($file) . ' stores a key-shaped value');
        }
    }

    // ---- m47: the failed load is not a dead end -------------------------

    public function testErrorFrameHintsAtRetry(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('boom'));
        $screen = $this->screenWith($transport);

        $msg = $this->runBatch($screen->init())[0];
        [$failed] = $screen->update($msg);

        self::assertStringContainsString('r  retry', $failed->view(), 'the error frame names its retry affordance');
        self::assertStringContainsString('Esc  back', $failed->view());
        self::assertStringNotContainsString('detail.error_hint', $failed->view(), 'raw catalog key leaked to the status bar');
    }

    public function testErrorHintKeyIsPresentInEveryLocaleCatalog(): void
    {
        $files = glob(__DIR__ . '/../../resources/lang/*.php');
        self::assertIsArray($files);
        self::assertCount(7, $files);

        foreach ($files as $file) {
            $catalog = require $file;
            self::assertIsArray($catalog);
            self::assertArrayHasKey('detail.error_hint', $catalog, basename($file) . ' misses the error hint');
            $value = $catalog['detail.error_hint'];
            self::assertIsString($value);
            self::assertStringContainsString('r  ', $value, basename($file) . ' must keep the bare key token');
            self::assertStringContainsString('Esc', $value);
            self::assertStringNotContainsString('.', $value, basename($file) . ' stores a key-shaped value');
        }
    }

    public function testROnFailedLoadRetriesTheFetch(): void
    {
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('boom'))
            ->json(200, $this->detailResponse());
        $screen = $this->screenWith($transport);

        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailFailedMsg::class, $msg);
        [$failed] = $screen->update($msg);

        [$retrying, $retryCmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotNull($retryCmd, 'r over a failed load dispatches the retry');

        $msgs = $this->runBatch($retryCmd);
        self::assertInstanceOf(DetailLoadedMsg::class, $msgs[0]);

        [$done] = $retrying->update($msgs[0]);
        self::assertNull($done->error(), 'the error frame is gone');
        self::assertSame(2, count($transport->requests), 'the retry re-ran the item fetch');
    }

    public function testRWhileStillLoadingIsInertNotAPickerForNothing(): void
    {
        // [review m47] the arm used to open the rating picker with item===null
        // for every non-leaf state — a picker to rate nothing.
        $screen = $this->screenWith(new FakeTransport());

        [$after, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'R'));

        self::assertSame($screen, $after, 'no picker opens over an unloaded item');
        self::assertNull($cmd);
    }

    public function testUnhandledKeyAndMessageAreNoOps(): void
    {
        $loaded = $this->loaded();

        // A key the detail screen doesn't bind (e.g. ←) changes nothing.
        [$afterKey, $keyCmd] = $loaded->update(new KeyMsg(KeyType::Left));
        self::assertSame($loaded, $afterKey);
        self::assertNull($keyCmd);

        // A message it doesn't handle is ignored.
        [$afterMsg, $msgCmd] = $loaded->update(new SessionExpiredMsg('ignored here'));
        self::assertSame($loaded, $afterMsg);
        self::assertNull($msgCmd);
    }

    public function testLengthOmittedWhenNoRuntimeOrDuration(): void
    {
        // Neither TMDB minutes nor a probed duration → no length token, no crash.
        $view = $this->loaded(['runtime' => null, 'duration' => null])->view();

        self::assertStringContainsString('Movie', $view);
        self::assertStringContainsString('1999', $view);
    }

    public function testAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'unauthorized']);
        $screen = $this->screenWith($transport);

        $msg = $this->runBatch($screen->init())[0];

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testNoPosterSkipsTheHeroFetchAndStillRenders(): void
    {
        $transport = (new FakeTransport())->json(200, $this->detailResponse(['poster_url' => null]));
        $screen = $this->screenWith($transport);
        $msg = $this->runBatch($screen->init())[0];

        [$loaded, $cmd] = $screen->update($msg);

        self::assertFalse($loaded->hasHero());
        self::assertIsString($loaded->view(), 'the placeholder still renders');

        // [review console__screens-002] A missing poster skips ONLY the hero command —
        // ratings and similar are content-driven and must still dispatch.
        self::assertInstanceOf(\Closure::class, $cmd, 'a posterless item still dispatches the content batch');
        foreach ($this->runBatch($cmd) as $batchMsg) {
            self::assertNotInstanceOf(DetailPosterLoadedMsg::class, $batchMsg, 'no poster → no hero fetch');
        }
    }

    public function testMissingSynopsisFallsBack(): void
    {
        $view = $this->loaded(['overview' => null])->view();

        self::assertStringContainsString('No synopsis available', $view);
    }

    public function testHeroPosterFetchPopulatesTheHero(): void
    {
        $port = $this->startPosterServer();
        $transport = (new FakeTransport())->json(200, $this->detailResponse(['poster_url' => "http://127.0.0.1:{$port}/p.png"]));
        $loader = new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}");
        $screen = $this->screenWith($transport, $loader);

        $loadMsg = $this->runBatch($screen->init())[0];
        [$loaded, $heroCmd] = $screen->update($loadMsg);
        self::assertInstanceOf(\Closure::class, $heroCmd, 'a poster URL kicks off a hero fetch');

        $posterMsg = $this->runCmd($heroCmd);
        self::assertInstanceOf(DetailPosterLoadedMsg::class, $posterMsg);

        [$withHero] = $loaded->update($posterMsg);
        self::assertTrue($withHero->hasHero());
    }

    public function testHeroPosterCarrierIsStampedWithTheRequestedId(): void
    {
        // [review console-msg-001] the stacked-screen guard only has teeth if
        // the producer stamps the id at the request boundary.
        $port = $this->startPosterServer();
        $transport = (new FakeTransport())->json(200, $this->detailResponse(['poster_url' => "http://127.0.0.1:{$port}/p.png"]));
        $loader = new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}");
        $screen = $this->screenWith($transport, $loader);

        [, $heroCmd] = $screen->update($this->runBatch($screen->init())[0]);

        $posterMsg = $this->runCmd($heroCmd);
        self::assertInstanceOf(DetailPosterLoadedMsg::class, $posterMsg);
        self::assertSame('m1', $posterMsg->mediaId, 'the hero fetch stamps the item it asked for');
    }

    public function testHeroPosterForADifferentItemIsDropped(): void
    {
        // The App routes a resolved message to the TOP screen [review
        // console-msg-001]: a hero that resolved for item A while the screen
        // shows B must leave the hero exactly as it was — on the placeholder
        // when none had painted, and on the screen's own art when one had.
        $loaded = $this->loaded();

        [$stray, $cmd] = $loaded->update(new DetailPosterLoadedMsg('m2', 'STRAY'));

        self::assertSame($loaded, $stray, 'a mismatched hero resolves to the receiver itself');
        self::assertNull($cmd);
        self::assertFalse($stray->hasHero(), 'the placeholder survives a stray hero');

        [$withHero] = $loaded->update(new DetailPosterLoadedMsg('m1', 'MINE'));
        self::assertTrue($withHero->hasHero(), 'the matching hero still paints — the guard is not a blanket drop');

        [$after] = $withHero->update(new DetailPosterLoadedMsg('m2', 'STRAY'));

        self::assertSame($withHero, $after, 'a late hero for another item cannot repaint the hero');
        self::assertSame($withHero->view(), $after->view());
    }

    public function testHeroEmbedsTheLivePlacementOnOverlayModes(): void
    {
        // [review console-msg-002] On an overlay terminal the hero arm must
        // branch inline/overlay like PosterAccept and PhotoViewer's withImage:
        // the carrier's imageId names a live layer placement, so the hero
        // embeds a marker block referencing it instead of the raw marker text.
        // Red before the cure: the arm dropped $imageId and painted the
        // placeholder escape forever.
        $port = $this->startPosterServer();
        $loader = new PosterLoader(Mosaic::sixel(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}");
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->detailResponse()), $loader);
        [$loaded] = $screen->update($this->runBatch($screen->init())[0]);

        $result = $this->hAwait($loader->load("http://127.0.0.1:{$port}/p.png", 26, 16));
        self::assertNotNull($result->imageId, 'an overlay load hands back a placement id');

        [$withHero] = $loaded->update(new DetailPosterLoadedMsg('m1', 'RAW-MARKER-FALLBACK', $result->imageId, $result->digest));

        self::assertTrue($withHero->hasHero());
        self::assertSame($result->imageId, $withHero->heroImageId(), 'the hero arm stores the live placement id');
        $view = $withHero->view();
        self::assertStringContainsString(
            ImageOverlay::marker($result->imageId),
            $view,
            'the hero embeds the marker referencing the live layer image',
        );
        self::assertStringNotContainsString(
            'RAW-MARKER-FALLBACK',
            $view,
            'the raw marker text is not the paintable payload on overlay modes',
        );
    }

    public function testHeroDegradesToMarkerTextWhenThePlacementWasEvicted(): void
    {
        // The PosterAccept law for an id whose placement left the layer before
        // delivery: degrade to the marker text rather than lose the cover.
        $loader = new PosterLoader(Mosaic::sixel());
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->detailResponse()), $loader);
        [$loaded] = $screen->update($this->runBatch($screen->init())[0]);

        [$withHero] = $loaded->update(new DetailPosterLoadedMsg('m1', 'MARKER-BODY', 92, 'd92'));

        self::assertNull($withHero->heroImageId(), 'no live placement, no embed');
        self::assertStringContainsString('MARKER-BODY', $withHero->view());
    }

    public function testInlineHeroPaintsTheMarkerTextUnchanged(): void
    {
        // Acceptance: inline-mode behavior stays byte-identical — the marker IS
        // the poster text and nothing is embedded.
        $screen = $this->loaded();

        [$withHero] = $screen->update(new DetailPosterLoadedMsg('m1', "▀▀▀\n▄▄▄", null, null));

        self::assertNull($withHero->heroImageId());
        self::assertStringContainsString('▀▀▀', $withHero->view());
    }

    public function testHeroDigestKeepsItsPlacementAliveAcrossAReleasePass(): void
    {
        // The digest keep-set is still honored after the embed cure: a
        // container's keep-set pass (resize → afterChildGridChange →
        // releaseAllExcept) merges the hero digest into the child keep-set, so
        // the hero's placement survives even though the hero never renders in
        // container view.
        $port = $this->startPosterServer();
        $loader = new PosterLoader(Mosaic::sixel(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}");
        [$container] = $this->loadedContainerWithPosterCmd(
            [['id' => 's1', 'name' => 'Season 1', 'type' => 'season']],
            "http://127.0.0.1:{$port}",
            $loader,
        );

        $result = $this->hAwait($loader->load("http://127.0.0.1:{$port}/p.png", 26, 16));
        [$withHero] = $container->update(new DetailPosterLoadedMsg('m1', $result->marker, $result->imageId, $result->digest));
        self::assertArrayHasKey($result->imageId, $loader->imageLayer(), 'the hero placement is live');

        [$afterPass] = $withHero->update(new WindowSizeMsg(120, 40));

        self::assertArrayHasKey(
            $result->imageId,
            $loader->imageLayer(),
            'the hero digest joins the keep-set, so the release pass spares it',
        );
        self::assertSame($result->imageId, $afterPass->heroImageId(), 'the embed survives the pass');
    }

    public function testRatingsLoadedMsgIsEmittedAndRendered(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(200, [
                'item_id' => 'm1',
                'ratings' => [
                    ['id' => 1, 'media_item_id' => 'm1', 'source' => 'tmdb', 'type' => 'average', 'score' => 8.7, 'votes' => 1234],
                    ['id' => 2, 'media_item_id' => 'm1', 'source' => 'imdb', 'type' => 'average', 'score' => 8.5, 'votes' => 5678],
                ],
                'aggregate_score' => 8.6,
            ]);
        $screen = $this->screenWith($transport);

        // init() fetches the item detail
        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);

        // update(DetailLoadedMsg) returns a batch cmd for hero poster (if any) and ratings
        [$loaded, $batchCmd] = $screen->update($loadMsg);
        self::assertInstanceOf(\Closure::class, $batchCmd, 'update returns a cmd for async loads');

        // Run the batch to get the ratings msg
        $msgs = $this->runBatch($batchCmd);
        $ratingsMsg = null;
        foreach ($msgs as $msg) {
            if ($msg instanceof RatingsLoadedMsg) {
                $ratingsMsg = $msg;
                break;
            }
        }
        self::assertInstanceOf(RatingsLoadedMsg::class, $ratingsMsg, 'RatingsLoadedMsg is emitted');
        self::assertSame('m1', $ratingsMsg->ratings->itemId);
        self::assertCount(2, $ratingsMsg->ratings->ratings, 'two rating sources are present');

        // Update the model with ratings
        [$withRatings] = $loaded->update($ratingsMsg);

        // Verify the view renders the rating badges
        $view = $withRatings->view();
        self::assertStringContainsString('8.7/10', $view, 'TMDB rating score is rendered');
        self::assertStringContainsString('8.5/10', $view, 'IMDb rating score is rendered');
    }

    public function testRatingsFailureRendersNothing(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->fail(new \RuntimeException('ratings unavailable'));
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        [$loaded, $batchCmd] = $screen->update($loadMsg);

        // Run the batch - ratings will fail but the error handler returns null
        $msgs = $this->runBatch($batchCmd);

        // No RatingsLoadedMsg should be present (failure returns null)
        foreach ($msgs as $msg) {
            self::assertNotInstanceOf(RatingsLoadedMsg::class, $msg, 'RatingsLoadedMsg is not emitted on failure');
        }

        // The view should still render without error
        $view = $loaded->view();
        self::assertIsString($view);
        self::assertStringContainsString('The Matrix', $view, 'the title is still rendered');
    }

    /**
     * Empty string posterUrl must not produce a hero fetch command — it must
     * be skipped silently just like a null URL, to avoid "URL scheme unknown"
     * errors from the poster loader when an empty string is passed. [review
     * console__screens-002]: skipping the hero must not gate the content batch —
     * ratings and similar still dispatch for the poster-less item.
     */
    public function testEmptyStringPosterUrlForHeroIsSkippedAndDoesNotCrash(): void
    {
        $transport = (new FakeTransport())->json(200, $this->detailResponse(['poster_url' => '']));
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        [$loaded, $batchCmd] = $screen->update($loadMsg);

        // An empty-string poster URL must produce no hero fetch command, while the
        // content batch still rides on.
        self::assertInstanceOf(\Closure::class, $batchCmd);
        foreach ($this->runBatch($batchCmd) as $msg) {
            self::assertNotInstanceOf(DetailPosterLoadedMsg::class, $msg, 'empty string posterUrl for hero is skipped');
        }
        self::assertIsString($loaded->view());
    }

    public function testResizeStillRenders(): void
    {
        [$next] = $this->loaded()->update(new WindowSizeMsg(60, 20));

        self::assertIsString($next->view());
    }

    public function testNarrowTerminalDropsHeroAndNeverExceedsWidth(): void
    {
        [$narrow] = $this->loaded()->update(new WindowSizeMsg(40, 24));
        $view = $narrow->view();

        self::assertStringNotContainsString('░', $view, 'hero placeholder is dropped below 55 cols');
        foreach (explode("\n", $view) as $line) {
            self::assertLessThanOrEqual(40, \mb_strwidth(\preg_replace('/\e\[[0-9;]*m/', '', $line) ?? ''), 'no line overflows 40 cols');
        }

        [$wide] = $this->loaded()->update(new WindowSizeMsg(80, 24));
        self::assertStringContainsString('░', $wide->view(), 'hero still renders at 80 cols');
    }

    public function testLeafEnterIsANoOp(): void
    {
        // A movie has no children — Enter does nothing (only containers drill).
        $loaded = $this->loaded();
        [$same, $cmd] = $loaded->update(new KeyMsg(KeyType::Enter));

        self::assertSame($loaded, $same);
        self::assertFalse($same->isContainer());
        self::assertNull($cmd);
    }

    // ---- rating picker compositing (R-CONSOLE-18) ----------------------

    private function pickerOf(DetailScreen $screen): ?UserRatingPicker
    {
        $property = (new \ReflectionClass($screen))->getProperty('ratingPicker');
        /** @var UserRatingPicker|null $picker */
        $picker = $property->getValue($screen);

        return $picker;
    }

    private function pickerWinWidth(UserRatingPicker $picker): int
    {
        $property = (new \ReflectionClass($picker))->getProperty('winWidth');

        return (int) $property->getValue($picker);
    }

    public function testClosedPickerLeavesTheLeafFrameUnoverlaid(): void
    {
        $view = $this->loaded()->view();

        // The title box only exists in the composited frame; assert its absence.
        self::assertStringNotContainsString('Rate this title', $view);
    }

    public function testOpenPickerCompositesItsBoxOverTheLeafFrame(): void
    {
        $loaded = $this->loaded();
        [$withPicker] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNotNull($this->pickerOf($withPicker), 'the r arm opens the picker');

        $view = $withPicker->view();
        self::assertStringContainsString(
            'Rate this title',
            $view,
            'the open picker must ride over the frame it captures input from',
        );
        self::assertStringContainsString('The Matrix', $view, 'compositing dims the leaf, it does not replace it');
        self::assertStringContainsString(
            'confirm',
            $view,
            'the hint the key-capture law binds is visible (panel wrap reflows it at the 30-col cap)',
        );
        self::assertStringContainsString("\u{2715}", $view, 'a fresh open puts the cursor on clear');
        self::assertStringContainsString("\u{2606}", $view, 'all five stars are unfilled at the clear cursor');
    }

    public function testOpenWithAnExistingUserRatingOpensPreSelected(): void
    {
        $loaded = $this->loaded();
        $ratings = new MediaRatings(
            itemId: 'm1',
            ratings: [new Rating(id: 7, mediaItemId: 'm1', source: 'user', type: 'user', score: 6.0, votes: 0)],
            aggregateScore: null,
        );
        [$withRating] = $loaded->update(new RatingsLoadedMsg($ratings));
        [$opened] = $withRating->update(new KeyMsg(KeyType::Char, 'r'));

        $view = $opened->view();

        self::assertStringContainsString('Rate this title', $view);
        self::assertStringContainsString('6/10', $view, 'the picker opens at the existing user rating');
        self::assertStringContainsString("\u{2605}", $view, 'stars up to the cursor are filled');
    }

    public function testNumberKeysSelectAbsolutelyFromAPreSeededCursor(): void
    {
        // A stored 6.0 pre-seeds the cursor on three stars [review M14]: the
        // documented keys are direct selectors, so `2` must land on ONE star
        // (2/10) from that cursor — the superseded relative loop stepped
        // right() from wherever the cursor sat and produced 4 stars (8/10).
        $loaded = $this->loaded();
        $ratings = new MediaRatings(
            itemId: 'm1',
            ratings: [new Rating(id: 7, mediaItemId: 'm1', source: 'user', type: 'user', score: 6.0, votes: 0)],
            aggregateScore: null,
        );
        [$withRating] = $loaded->update(new RatingsLoadedMsg($ratings));
        [$opened] = $withRating->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertStringContainsString('6/10', $opened->view(), 'open pre-selects the existing rating');

        [$pressed] = $opened->update(new KeyMsg(KeyType::Char, '2'));
        self::assertStringContainsString(
            '2/10',
            $pressed->view(),
            '`2` selects one star directly — never one step right of the cursor',
        );

        [$cleared] = $opened->update(new KeyMsg(KeyType::Char, '1'));
        self::assertStringContainsString(
            "\u{2715}",
            $cleared->view(),
            '`1` lands on clear from the pre-seeded cursor',
        );

        [$topped] = $opened->update(new KeyMsg(KeyType::Char, '6'));
        self::assertStringContainsString(
            '10/10',
            $topped->view(),
            '`6` selects five stars directly from the pre-seeded cursor',
        );
    }

    /**
     * The digit gate is codepoint-exact [review CONSOLE-SCREENS-PHP-007]: the
     * byte range compare it replaces let a pasted "12" (and any rune trailed
     * by a selector) through, and the (int) cast behind it then truncated the
     * paste to its leading digit — the picker answered a key nobody pressed.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function digitSlotProvider(): array
    {
        return [
            '`1` clears' => ['1', 0],
            '`2` one star' => ['2', 1],
            '`3` two stars' => ['3', 2],
            '`4` three stars' => ['4', 3],
            '`5` four stars' => ['5', 4],
            '`6` five stars' => ['6', 5],
        ];
    }

    #[DataProvider('digitSlotProvider')]
    public function testEachDigitRuneRoutesToItsOwnPickerSlot(string $rune, int $slot): void
    {
        $loaded = $this->loaded();
        [$opened] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));
        [$picked] = $opened->update(new KeyMsg(KeyType::Char, $rune));

        $picker = $this->pickerOf($picked);
        self::assertNotNull($picker, 'the picker stays open on a digit key');
        self::assertSame($slot, $picker->cursor(), "`$rune` lands the cursor on slot $slot");
    }

    /** @return array<string, array{0: string}> */
    public static function rejectedRuneProvider(): array
    {
        return [
            'pasted "12"' => ['12'],
            'pasted "16"' => ['16'],
            'digit + variation selector' => ["1\u{FE0F}"],
            'digit + combining mark' => ["4\u{0301}"],
            'fullwidth one' => ['１'],
            'Arabic-Indic three' => ['٣'],
            'superscript three' => ['³'],
            'out-of-band digit' => ['7'],
            'zero' => ['0'],
        ];
    }

    #[DataProvider('rejectedRuneProvider')]
    public function testTheDigitGateRejectsAnythingButASingleAsciiDigit(string $rune): void
    {
        $loaded = $this->loaded();
        [$opened] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));
        $before = $this->pickerOf($opened);
        self::assertNotNull($before);

        [$after, $cmd] = $opened->update(new KeyMsg(KeyType::Char, $rune));

        self::assertNull($cmd, 'a rejected rune dispatches nothing');
        self::assertSame($opened, $after, 'the picker state is untouched — the rune is not a digit key');
        $afterPicker = $this->pickerOf($after);
        self::assertNotNull($afterPicker);
        self::assertSame($before->cursor(), $afterPicker->cursor(), 'the cursor did not move on a rejected rune');
    }

    public function testArrowMovesTheCompositedCursorAndReadout(): void
    {
        $loaded = $this->loaded();
        [$opened] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));
        [$moved] = $opened->update(new KeyMsg(KeyType::Right));

        self::assertStringContainsString(
            '2/10',
            $moved->view(),
            'one star right of clear reads 2/10 in the composited box',
        );
        self::assertStringNotContainsString(
            '2/10',
            $opened->view(),
            'the fresh clear cursor carries no numeric rating',
        );
    }

    public function testOpenPickerCapturesLeafKeysWhileVisible(): void
    {
        $loaded = $this->loaded();
        [$opened] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));

        [$same, $cmd] = $opened->update(new KeyMsg(KeyType::Char, 'p'));

        self::assertSame($opened, $same, 'the visible picker holds input: no new screen state');
        self::assertNull($cmd, 'no playback starts behind the overlay');
        self::assertStringContainsString('Rate this title', $same->view(), 'the overlay survives swallowed keys');
    }

    public function testEnterCommitsTheSelectionAndWithdrawsTheOverlay(): void
    {
        $loaded = $this->loaded();
        [$opened] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));
        [$moved] = $opened->update(new KeyMsg(KeyType::Right));
        self::assertStringContainsString('Rate this title', $moved->view());

        [$committed, $cmd] = $moved->update(new KeyMsg(KeyType::Enter));

        self::assertNotNull($cmd, 'confirm dispatches the rating request');
        self::assertNull($this->pickerOf($committed));
        self::assertStringNotContainsString('Rate this title', $committed->view());
    }

    public function testEscapeClosesTheVisiblePickerWithoutARequestOrNavigation(): void
    {
        $loaded = $this->loaded();
        [$opened] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertStringContainsString('Rate this title', $opened->view());

        [$closed, $cmd] = $opened->update(new KeyMsg(KeyType::Escape));

        self::assertNull($cmd, 'cancel dispatches nothing — it must not fall through to Esc-navigation');
        self::assertNull($this->pickerOf($closed));
        self::assertStringNotContainsString('Rate this title', $closed->view());
    }

    public function testResizeWhilePickerOpenRescalesTheCompositedBox(): void
    {
        $loaded = $this->loaded();
        [$opened] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));

        $openedPicker = $this->pickerOf($opened);
        self::assertNotNull($openedPicker);
        self::assertSame(30, $this->pickerWinWidth($openedPicker), 'opened at 120 cols the box sits at its 30-col cap');

        [$narrow] = $opened->update(new WindowSizeMsg(24, 20));

        $picker = $this->pickerOf($narrow);
        self::assertNotNull($picker, 'a WindowSizeMsg must not drop the open picker');
        self::assertSame(
            20,
            $this->pickerWinWidth($picker),
            'the box tracks the shrunk frame: max(20, min(24-8, 30)) = 20',
        );
        self::assertStringContainsString('Rate this title', $narrow->view());
    }

    // ---- container mode: series → season → episode ---------------------

    /**
     * Load a container item (series/season) and its first window of children.
     *
     * @param list<array<string,mixed>> $childRows
     */
    private function loadedContainer(string $type, array $childRows): DetailScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['type' => $type, 'name' => 'My Show']))
            ->json(200, ['items' => $childRows, 'total' => count($childRows), 'limit' => 50, 'offset' => 0]);
        $screen = $this->screenWith($transport);

        $itemMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $itemMsg);
        [$screen, $childCmd] = $screen->update($itemMsg);
        self::assertTrue($screen->isContainer(), 'a series/season loads as a container');
        self::assertInstanceOf(\Closure::class, $childCmd, 'a container fetches its children on load');

        $rangeMsg = $this->runBatch($childCmd)[0];
        self::assertInstanceOf(ChildrenLoadedMsg::class, $rangeMsg);

        return $screen->update($rangeMsg)[0];
    }

    /**
     * Build a loaded series container over $childRows using $base as the server
     * base and a real {@see PosterLoader}, returning [screen, posterCmd] where
     * posterCmd is the child-poster load batch scheduled by onChildren. Unlike
     * {@see loadedContainer} this keeps the poster Cmd so a test can inspect
     * exactly which child posters were scheduled/loaded. Pass $loader to drive
     * the loads through a specific render mode (overlay modes carry a digest).
     *
     * @param list<array<string,mixed>> $childRows
     * @return array{DetailScreen, ?\Closure}
     */
    private function loadedContainerWithPosterCmd(array $childRows, string $base, ?PosterLoader $loader = null): array
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['type' => 'series', 'name' => 'My Show']))
            ->json(200, ['items' => $childRows, 'total' => count($childRows), 'limit' => 50, 'offset' => 0]);
        $screen = $this->screenWith($transport, $loader ?? new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => $base), $base);

        $itemMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $itemMsg);
        [$screen, $childCmd] = $screen->update($itemMsg);
        $rangeMsg = $this->runBatch($childCmd)[0];
        self::assertInstanceOf(ChildrenLoadedMsg::class, $rangeMsg);

        return $screen->update($rangeMsg);
    }

    public function testSeriesRendersAsASeasonGrid(): void
    {
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season'],
            ['id' => 's2', 'name' => 'Season 2', 'type' => 'season'],
        ]);

        self::assertTrue($screen->isContainer());
        self::assertSame(2, $screen->childGrid()?->total());

        $view = $screen->view();
        self::assertStringContainsString('My Show', $view);
        self::assertStringContainsString('2 seasons', $view);
        self::assertStringContainsString('Season 1', $view, 'the season cards render');
    }

    public function testSeasonContainerLabelsEpisodesAndIsSingularForOne(): void
    {
        $view = $this->loadedContainer('season', [
            ['id' => 'e1', 'name' => 'Pilot', 'type' => 'episode'],
        ])->view();

        self::assertStringContainsString('1 episode', $view);
        self::assertStringNotContainsString('1 episodes', $view, 'singular when there is one child');
    }

    public function testEnterOnAChildOpensItsDetail(): void
    {
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season'],
        ]);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenDetailMsg::class, $msg, 'a season drills into its episodes');
        self::assertSame('s1', $msg->mediaId);
        self::assertSame('Season 1', $msg->name);
    }

    /**
     * [review console-once-025] `p` on a child-grid row direct-plays the
     * episode under the cursor — the leaf's own key, now without the
     * open-act-back rail detour. The row card is a list shape carrying no
     * stream_url, so the action must resolve the child through the detail
     * seam first: the third scripted response is the CHILD's detail.
     */
    public function testPlayKeyOnAChildRowDirectPlaysWithoutOpeningIt(): void
    {
        $screen = $this->loadedContainer('season', [
            ['id' => 'e1', 'name' => 'Pilot', 'type' => 'episode'],
        ]);

        $this->transport
            ->json(200, ['item' => [
                'id' => 'e1', 'name' => 'Pilot', 'type' => 'episode',
                'stream_url' => 'https://srv/media/e1/stream?sig=x',
            ]]);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the advertised p on a child row must reach the play seam');

        $msgs = $this->runBatch($cmd);
        self::assertCount(1, $msgs, 'the row plays with one message — no rail detour');
        self::assertInstanceOf(PlayRequestedMsg::class, $msgs[0]);
        self::assertNotInstanceOf(OpenDetailMsg::class, $msgs[0], 'playing must not open the leaf on the way');
        self::assertSame('e1', $msgs[0]->item->id);
        self::assertSame('https://srv/media/e1/stream?sig=x', $msgs[0]->item->streamUrl);
        // Requests: 0 container detail, 1 children page, 2 missing-episodes
        // (the season's load batch), 3 the child resolve the row action runs.
        self::assertStringEndsWith('/api/v1/media/e1', $this->transport->requestAt(3)['url'], 'the child detail is resolved by id');
    }

    /**
     * The no-dead-key half of the row-`p` arm [review console-screens-030]:
     * a row whose detail carries no stream_url (a season, a series) answers
     * with the player's own no-source sentence rather than silence.
     */
    public function testPlayKeyOnANonPlayableChildRowWarns(): void
    {
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season'],
        ]);

        $this->transport->json(200, ['item' => [
            'id' => 's1', 'name' => 'Season 1', 'type' => 'season',
        ]]);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertInstanceOf(\Closure::class, $cmd);

        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg, 'a non-playable row is answered, not ignored');
        self::assertSame(ToastType::Warning, $msg->type);
        self::assertSame(Lang::t('player.no_playable_source'), $msg->message, 'the leaf sentence, not a new coinage');
    }

    /**
     * [review console-once-025] `w` on a child-grid row flips the episode's
     * watched state without opening it: resolve the child, POST the opposite
     * of what the server says, toast the agreed state. The detail resolve is
     * the third response, the POST echo the fourth.
     */
    public function testWatchedKeyOnAChildRowMarksItWatchedWithoutOpeningIt(): void
    {
        $screen = $this->loadedContainer('season', [
            ['id' => 'e1', 'name' => 'Pilot', 'type' => 'episode'],
        ]);

        $this->transport
            ->json(200, ['item' => [
                'id' => 'e1', 'name' => 'Pilot', 'type' => 'episode',
                'user_data' => ['watched' => false],
            ]])
            ->json(200, ['message' => 'watched']);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'w'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the advertised w on a child row must reach the watched seam');

        $msgs = $this->runBatch($cmd);
        self::assertCount(1, $msgs, 'one toast, no rail detour');
        self::assertInstanceOf(ShowToastMsg::class, $msgs[0]);
        self::assertSame(ToastType::Success, $msgs[0]->type);
        self::assertSame(Lang::t('grid_row.marked_watched'), $msgs[0]->message);

        $post = $this->transport->requestAt(4);
        self::assertSame('POST', $post['method']);
        self::assertStringEndsWith('/api/v1/media/e1/watched', $post['url'], 'the POST names the CHILD, not the container');
        self::assertSame(5, $this->transport->requestCount(), 'resolve + POST, nothing else');
    }

    /**
     * The other direction of the row-`w` toggle: an already-watched child is
     * marked UNwatched, and the flip lands in the detail cache the next row
     * action reads through — a follow-up `p` plays without re-fetching.
     */
    public function testWatchedKeyOnAWatchedChildRowMarksItUnwatched(): void
    {
        $screen = $this->loadedContainer('season', [
            ['id' => 'e1', 'name' => 'Pilot', 'type' => 'episode'],
        ]);

        $this->transport
            ->json(200, ['item' => [
                'id' => 'e1', 'name' => 'Pilot', 'type' => 'episode',
                'stream_url' => 'https://srv/media/e1/stream?sig=x',
                'user_data' => ['watched' => true],
            ]])
            ->json(200, ['message' => 'unwatched']);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'W'));
        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg, 'shift-W reaches the same arm as lowercase w');
        self::assertSame(ToastType::Success, $msg->type);
        self::assertSame(Lang::t('grid_row.marked_unwatched'), $msg->message);

        $post = $this->transport->requestAt(4);
        self::assertSame('POST', $post['method']);
        self::assertStringEndsWith('/api/v1/media/e1/unwatched', $post['url']);

        [, $playCmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $play = $this->runBatch($playCmd)[0];
        self::assertInstanceOf(PlayRequestedMsg::class, $play);
        self::assertSame(5, $this->transport->requestCount(), 'the follow-up play rides the patched detail cache — no re-fetch');
    }

    /**
     * The auth half of the row arms [step S-screens-021]: a 401 answering the
     * child resolve must say the session-expired sentence, not the screen's
     * generic failure text — the TranslatesAuthErrors choke point the leaf's
     * arms already walk.
     */
    public function testRowActionAuthRejectSaysTheSessionExpiredSentence(): void
    {
        $screen = $this->loadedContainer('season', [
            ['id' => 'e1', 'name' => 'Pilot', 'type' => 'episode'],
        ]);

        $this->transport->json(401, ['error' => 'unauthorized']);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Error, $msg->type);
        self::assertSame(
            Lang::t('auth.session_expired'),
            $msg->message,
            'a dead session is named as such instead of a generic load failure',
        );
    }

    /**
     * The POST half of the row-`w` arm: the resolve answers fine, the
     * watched POST 401s, and the toast says session-expired.
     */
    public function testRowWatchedPostAuthRejectSaysTheSessionExpiredSentence(): void
    {
        $screen = $this->loadedContainer('season', [
            ['id' => 'e1', 'name' => 'Pilot', 'type' => 'episode'],
        ]);

        $this->transport
            ->json(200, ['item' => [
                'id' => 'e1', 'name' => 'Pilot', 'type' => 'episode',
                'user_data' => ['watched' => false],
            ]])
            ->json(401, ['error' => 'unauthorized']);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'w'));
        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Error, $msg->type);
        self::assertSame(Lang::t('auth.session_expired'), $msg->message);
    }

    /**
     * A non-auth transport failure keeps the row's own failure sentence —
     * the other half of expiredSentenceOr.
     */
    public function testRowActionTransportFailureKeepsTheScreenSentence(): void
    {
        $screen = $this->loadedContainer('season', [
            ['id' => 'e1', 'name' => 'Pilot', 'type' => 'episode'],
        ]);

        $this->transport->json(500, ['error' => 'boom']);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Error, $msg->type);
        self::assertSame(Lang::t('grid_row.load_failed'), $msg->message);
    }

    /**
     * The empty-grid guard: `p`/`w` on a container with no children dispatch
     * nothing instead of fataling on a null cursor card.
     */
    public function testPlayAndWatchedKeysOnAnEmptyContainerAreNoOps(): void
    {
        $screen = $this->loadedContainer('series', []);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertNull($cmd, 'no cursor card, no play request');

        [, $wCmd] = $screen->update(new KeyMsg(KeyType::Char, 'w'));
        self::assertNull($wCmd, 'no cursor card, no watched request');
    }

    public function testArrowMovesTheChildCursor(): void
    {
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season'],
            ['id' => 's2', 'name' => 'Season 2', 'type' => 'season'],
            ['id' => 's3', 'name' => 'Season 3', 'type' => 'season'],
        ]);
        self::assertSame(0, $screen->childGrid()?->cursorIndex());

        [$moved] = $screen->update(new KeyMsg(KeyType::Right));

        self::assertSame(1, $moved->childGrid()?->cursorIndex());
    }

    public function testContainerGridNavigationKeys(): void
    {
        // Enough children to span several rows so the movement keys actually move.
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = ['id' => "e{$i}", 'name' => "Ep {$i}", 'type' => 'episode'];
        }
        $screen = $this->loadedContainer('season', $rows);

        foreach ([KeyType::Down, KeyType::Right, KeyType::End, KeyType::PageUp, KeyType::Home, KeyType::PageDown, KeyType::Up, KeyType::Left] as $key) {
            [$screen] = $screen->update(new KeyMsg($key));
            self::assertInstanceOf(DetailScreen::class, $screen);
        }

        // A key the grid doesn't consume is a no-op.
        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame($screen, $same);
        self::assertNull($cmd);
    }

    public function testChildPosterForAnUnknownCellIsDropped(): void
    {
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season'],
        ]);

        [$after] = $screen->update(new ChildPosterLoadedMsg('m1', 999, 'POSTER'));

        self::assertSame($screen, $after, 'a poster for a non-existent cell is dropped');
    }

    public function testEnterOnAnEmptyContainerIsANoOp(): void
    {
        $screen = $this->loadedContainer('series', []);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd);
        self::assertStringContainsString('0 seasons', $screen->view());
    }

    public function testChildrenForADifferentParentAreIgnored(): void
    {
        // A late result tagged for another stacked DetailScreen must not touch
        // this grid (series → season → episode all reuse this screen).
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season'],
        ]);

        [$after] = $screen->update(new ChildrenLoadedMsg('SOME-OTHER-ID', new MediaRange([], 99)));

        self::assertSame($screen, $after, 'a mismatched parentId is ignored');
        self::assertSame(1, $after->childGrid()?->total(), 'the grid is unchanged');
    }

    public function testChildPosterForADifferentParentIsIgnored(): void
    {
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season', 'poster_url' => 'https://p/s1.jpg'],
        ]);

        [$after] = $screen->update(new ChildPosterLoadedMsg('SOME-OTHER-ID', 0, 'ANSI'));

        self::assertSame($screen, $after, 'a mismatched poster is ignored');
        self::assertFalse($after->childGrid()?->item(0)?->hasPoster() ?? true, 'the cell keeps its skeleton');
    }

    public function testChildPosterPopulatesTheCorrectCell(): void
    {
        // The series id is 'm1' (the detailResponse default), so a poster tagged
        // 'm1' belongs to this screen.
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season', 'poster_url' => 'https://p/s1.jpg'],
        ]);

        [$withPoster] = $screen->update(new ChildPosterLoadedMsg('m1', 0, 'POSTER-ANSI'));

        self::assertTrue($withPoster->childGrid()?->item(0)?->hasPoster() ?? false);
    }

    /**
     * An empty (or null) child posterUrl is the ONLY case skipped by
     * loadVisibleChildPosters: after resolveUrl it stays empty, so no child-poster
     * load Cmd is scheduled (a crash-free skip).
     */
    public function testEmptyStringPosterUrlForChildIsSkippedAndDoesNotCrash(): void
    {
        [, $posterCmd] = $this->loadedContainerWithPosterCmd([
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season', 'poster_url' => ''],
        ], 'https://srv');

        self::assertSame(0, $this->scheduledPosterLoads($posterCmd), 'an empty child posterUrl schedules no poster load');
    }

    /**
     * A relative URL (no scheme, e.g. /poster.png) on a child item IS resolved to
     * an absolute URL (baseUrl + path) and loaded — it is NOT dropped. The base
     * IS the local poster server, so the resolved URL genuinely loads and yields
     * a child-poster msg, proving the relative path was resolved before the
     * scheme check (an unresolved "/poster.png" has no host and could not load).
     */
    public function testRelativeUrlPosterForChildIsResolvedAndLoaded(): void
    {
        $port = $this->startPosterServer();
        [, $posterCmd] = $this->loadedContainerWithPosterCmd([
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season', 'poster_url' => '/poster.png'],
        ], "http://127.0.0.1:{$port}");

        $posterMsgs = array_filter($this->runBatch($posterCmd), static fn (Msg $m): bool => $m instanceof ChildPosterLoadedMsg);
        self::assertCount(1, $posterMsgs, 'the relative child poster is resolved against the base and loaded');
    }

    /**
     * [phlix-console-client__screens::S-screens-042] The child-poster producer
     * stamps the window digest onto the carrier at placement time — the main
     * (hero) path's shape — instead of the screen recomputing it from the
     * shared image layer on every landing. The carried digest must be the real
     * release key: a wrong or missing one would let the next keep-set pass
     * release the visible cell's art.
     */
    public function testChildPosterMsgCarriesTheDigestAndItsPlacementSurvivesAReleasePass(): void
    {
        $port = $this->startPosterServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        [$screen, $posterCmd] = $this->loadedContainerWithPosterCmd([
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season', 'poster_url' => '/poster.png'],
        ], "http://127.0.0.1:{$port}", $loader);

        $posterMsgs = array_values(array_filter(
            $this->runBatch($posterCmd),
            static fn (Msg $m): bool => $m instanceof ChildPosterLoadedMsg,
        ));
        self::assertCount(1, $posterMsgs);
        $msg = $posterMsgs[0];
        self::assertIsString($msg->digest, 'the producer stamps the digest on the carrier');
        self::assertNotNull($msg->imageId, 'overlay mode assigns an image id');

        [$withPoster] = $screen->update($msg);
        self::assertArrayHasKey($msg->imageId, $loader->imageLayer(), 'the fed poster is live');

        // A keep-set pass (resize → afterChildGridChange → releaseAllExcept):
        // the visible cell's digest, recorded from the carried value, must pin
        // its placement against the sweep.
        [$afterPass] = $withPoster->update(new WindowSizeMsg(120, 40));
        self::assertArrayHasKey(
            $msg->imageId,
            $loader->imageLayer(),
            'the digest carried on the msg joins the keep-set, so the visible placement survives the release pass',
        );
        self::assertTrue($afterPass->childGrid()?->item(0)?->hasPoster() ?? false);
    }

    /**
     * A scheme-less string (e.g. not-a-valid-url) is treated as a relative path:
     * resolveUrl prefixes the base, so the resolved URL is http(s) and a
     * child-poster load IS scheduled against the base (not silently dropped).
     */
    public function testMalformedUrlPosterForChildIsResolvedAgainstBase(): void
    {
        [, $posterCmd] = $this->loadedContainerWithPosterCmd([
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season', 'poster_url' => 'not-a-valid-url'],
        ], 'https://srv');

        self::assertSame(1, $this->scheduledPosterLoads($posterCmd), 'a scheme-less child posterUrl is base-prefixed and a load is scheduled');
    }

    /**
     * A non-http(s) scheme (e.g. ftp://…) does not match the absolute-URL guard,
     * so resolveUrl treats it as a relative path and prefixes the base; the
     * resolved URL is http(s) and a child-poster load IS scheduled.
     */
    public function testNonHttpSchemePosterForChildIsResolvedAgainstBase(): void
    {
        [, $posterCmd] = $this->loadedContainerWithPosterCmd([
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season', 'poster_url' => 'ftp://cdn.example.com/file.jpg'],
        ], 'https://srv');

        self::assertSame(1, $this->scheduledPosterLoads($posterCmd), 'a non-http(s) child posterUrl is base-prefixed and a load is scheduled');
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

    public function testContainerChildrenFailureShowsError(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['type' => 'series']))
            ->fail(new \RuntimeException('boom'));
        $screen = $this->screenWith($transport);

        $itemMsg = $this->runBatch($screen->init())[0];
        [$screen, $childCmd] = $screen->update($itemMsg);
        $failMsg = $this->runBatch($childCmd)[0];
        self::assertInstanceOf(ChildrenFailedMsg::class, $failMsg);

        [$failed] = $screen->update($failMsg);
        self::assertStringContainsString('Could not load', $failed->view());
    }

    public function testChildrenAuthErrorBecomesSessionExpired(): void
    {
        // The item loads, but the children fetch 401s (session expired mid-drill).
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['type' => 'series']))
            ->json(401, ['error' => 'unauthorized']);
        $screen = $this->screenWith($transport);

        $itemMsg = $this->runBatch($screen->init())[0];
        [, $childCmd] = $screen->update($itemMsg);
        $childMsg = $this->runBatch($childCmd)[0];

        self::assertInstanceOf(SessionExpiredMsg::class, $childMsg);
    }

    public function testScrollingRevealsAndLoadsMoreChildPosters(): void
    {
        // A container with many poster-bearing children; jumping to the end
        // reveals cells beyond the first window that must be fetched + rendered.
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = ['id' => "e{$i}", 'name' => "Ep {$i}", 'type' => 'episode', 'poster_url' => "https://p/e{$i}.jpg"];
        }
        $screen = $this->loadedContainer('season', $rows);

        [$moved, $cmd] = $screen->update(new KeyMsg(KeyType::End));

        self::assertSame(39, $moved->childGrid()?->cursorIndex());
        self::assertInstanceOf(\Closure::class, $cmd, 'the newly revealed window fetches range + posters');
    }

    public function testContainerResizeStillRenders(): void
    {
        $screen = $this->loadedContainer('series', [
            ['id' => 's1', 'name' => 'Season 1', 'type' => 'season'],
        ]);

        [$resized] = $screen->update(new WindowSizeMsg(60, 20));

        self::assertIsString($resized->view());
    }

    // ---- missing episodes (C8.3) ---------------------------------------

    /**
     * Load a series with a missing-episodes response queued, returning the
     * screen after both children and missing-episodes have been loaded.
     */
    private function loadedContainerWithMissingEpisodes(array $childRows, array $missingEpisodesResponse): DetailScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['type' => 'series', 'name' => 'My Show']))
            ->json(200, ['items' => $childRows, 'total' => count($childRows), 'limit' => 50, 'offset' => 0])
            ->json(200, $missingEpisodesResponse);
        $screen = $this->screenWith($transport);

        $itemMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $itemMsg);
        [$screen, $batchCmd] = $screen->update($itemMsg);
        self::assertTrue($screen->isContainer(), 'a series loads as a container');
        self::assertInstanceOf(\Closure::class, $batchCmd, 'a container batches child fetch + missing-episodes fetch');

        // The batch resolves both fetches; run until we get the MissingEpisodesLoadedMsg.
        $msgs = $this->runBatch($batchCmd);
        $missingMsg = null;
        foreach ($msgs as $msg) {
            if ($msg instanceof \Phlix\Console\Msg\MissingEpisodesLoadedMsg) {
                $missingMsg = $msg;
                break;
            }
        }
        self::assertInstanceOf(\Phlix\Console\Msg\MissingEpisodesLoadedMsg::class, $missingMsg, 'MissingEpisodesLoadedMsg is emitted');

        return $screen->update($missingMsg)[0];
    }

    public function testMissingEpisodesRequestLineIsCorrect(): void
    {
        $this->loadedContainerWithMissingEpisodes(
            [['id' => 's1', 'name' => 'Season 1', 'type' => 'season']],
            ['missing_episodes' => []],
        );

        // Assert the server GET path — the series id is 'm1' (from detailResponse default).
        self::assertSame('GET', $this->requests()[2]['method']);
        self::assertStringContainsString('/api/v1/media/m1/missing-episodes', $this->requests()[2]['url']);
    }

    public function testMissingEpisodesEmptyRendersNothing(): void
    {
        $screen = $this->loadedContainerWithMissingEpisodes(
            [['id' => 's1', 'name' => 'Season 1', 'type' => 'season']],
            ['missing_episodes' => []],
        );

        // Empty missing-episodes must not show the warning row.
        self::assertStringNotContainsString('missing', $screen->view());
    }

    public function testMissingEpisodesNonEmptyRendersCount(): void
    {
        $screen = $this->loadedContainerWithMissingEpisodes(
            [['id' => 's1', 'name' => 'Season 1', 'type' => 'season']],
            ['missing_episodes' => [
                ['episode_number' => 3],
                ['episode_number' => 7],
                ['episode_number' => 11],
            ]],
        );

        // Non-empty missing-episodes shows the count and "episodes missing".
        $view = $screen->view();
        self::assertStringContainsString('3 episodes missing', $view);
    }

    public function testMissingEpisodesSingularRendersCorrectly(): void
    {
        $screen = $this->loadedContainerWithMissingEpisodes(
            [['id' => 's1', 'name' => 'Season 1', 'type' => 'season']],
            ['missing_episodes' => [
                ['episode_number' => 5],
            ]],
        );

        // One missing episode uses singular "episode".
        self::assertStringContainsString('1 episode missing', $screen->view());
    }

    // ---- notice row viewport height law [phlix-console-screens-022] ----

    /**
     * Container on a $rows-row terminal that has fetched children and the
     * missing-episodes report; returns the screen BEFORE and AFTER the report
     * lands. The law pinned: the notice row, which renders only once the
     * report arrives, must be paid for out of the grid's viewport row budget
     * — otherwise it steals a row and the bottom of the last card row clips
     * against the panel border. 33 rows sits exactly on the quantization
     * boundary: bodyHeight(33) = 25, the unreserved budget of 23 yields two
     * visible card rows (2 * 11 + 1 = 23 lines), and the notice pushes the
     * body to 26 lines — one more than the panel shows.
     *
     * @param list<array<string,mixed>> $missingEpisodes
     *
     * @return array{DetailScreen, DetailScreen}
     */
    private function containerAroundMissingReport(int $rows, array $missingEpisodes): array
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['type' => 'series', 'name' => 'My Show']))
            ->json(200, ['items' => [
                ['id' => 's1', 'name' => 'Season 1', 'type' => 'season'],
                ['id' => 's2', 'name' => 'Season 2', 'type' => 'season'],
            ], 'total' => 2, 'limit' => 50, 'offset' => 0])
            ->json(200, ['missing_episodes' => $missingEpisodes]);
        $screen = $this->screenWith($transport, rows: $rows);

        $itemMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $itemMsg);
        [$screen, $batchCmd] = $screen->update($itemMsg);

        $report = null;
        foreach ($this->runBatch($batchCmd) as $msg) {
            if ($msg instanceof MissingEpisodesLoadedMsg) {
                $report = $msg;
            }
        }
        self::assertInstanceOf(MissingEpisodesLoadedMsg::class, $report);

        return [$screen, $screen->update($report)[0]];
    }

    public function testMissingEpisodesNoticeReservesItsViewportRow(): void
    {
        [$before, $after] = $this->containerAroundMissingReport(33, [['episode_number' => 3]]);

        // While no notice is pending the grid gets the whole budget…
        self::assertSame(2, $before->childGrid()?->visibleRows(), 'grid holds the full budget before any report lands');
        // …and once a non-empty report renders, the notice row comes out of it.
        self::assertSame(1, $after->childGrid()?->visibleRows(), 'the notice row is paid for by the grid');
        self::assertStringContainsString('1 episode missing', $after->view());
    }

    public function testEmptyMissingEpisodesReportReservesNothing(): void
    {
        [$before, $after] = $this->containerAroundMissingReport(33, []);

        self::assertSame(2, $before->childGrid()?->visibleRows());
        // An empty report never renders the notice, so the grid keeps every row.
        self::assertSame(2, $after->childGrid()?->visibleRows(), 'no notice, no reservation');
        self::assertStringNotContainsString('missing', $after->view());
    }

    public function testResizeRecomputesNoticeRowIntoViewport(): void
    {
        [, $after] = $this->containerAroundMissingReport(33, [['episode_number' => 3]]);

        // Resize with the notice still up: the re-derived budget stays notice-aware.
        // fitRows(45, 1) = 34 -> intdiv(35, 12) = 2 visible rows; a notice-blind
        // budget would grow to 3 and re-clip the bottom row.
        [$resized] = $after->update(new WindowSizeMsg(120, 45));
        self::assertSame(2, $resized->childGrid()?->visibleRows(), 'resized grid keeps paying for the notice row');
    }

    /** @return list<array{method:string,url:string,headers:array<string,string>,body:string}> */
    private function requests(): array
    {
        return $this->transport?->requests ?? [];
    }

    // ---- harness (mirrors LibraryScreenTest) ---------------------------

    /** @return list<Msg> */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();

        if ($result instanceof BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    $msgs[] = $msg;
                }
            }

            return $msgs;
        }

        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }
            if ($msg instanceof BatchMsg) {
                foreach ($msg->cmds as $child) {
                    $innerMsg = $this->runCmd($child);
                    if ($innerMsg !== null) {
                        return $innerMsg;
                    }
                }

                return null;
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

    /**
     * CU-047 [review console__uxdesign Major]: the "More Like This" section
     * rendered its FULL list — 30 similar items pushed the navigate hint and
     * the actions line off the panel bottom, and the wrapping ←/→ cursor
     * walked into clipped rows (invisible selection, unreachable tail). The
     * section must window itself around the cursor instead.
     */
    public function testSimilarSectionNeverWalksTheCursorIntoClippedRows(): void
    {
        $screen = $this->loaded();

        $items = [];
        for ($i = 0; $i < 30; $i++) {
            $items[] = MediaItem::fromArray([
                'id' => 's' . $i,
                'name' => sprintf('Similar %02d', $i + 1),
                'type' => 'movie',
                'year' => 2000,
            ]);
        }
        [$screen] = $screen->update(new SimilarLoadedMsg('m1', $items));

        $view = $screen->view();
        self::assertStringContainsString('More Like This', $view);
        self::assertStringContainsString(
            '←→  navigate      ↵  open',
            $view,
            'the navigate hint must not be pushed off the panel by an over-long similar list'
        );
        self::assertMatchesRegularExpression('/▶[^\n]*Similar 01/', $view, 'the cursor starts on the first similar item');

        for ($i = 2; $i <= 30; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Right));
            self::assertMatchesRegularExpression(
                '/▶[^\n]*' . preg_quote(sprintf('Similar %02d', $i), '/') . '/',
                $screen->view(),
                "stepping right onto item {$i} must keep it visible"
            );
        }

        [$screen] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertMatchesRegularExpression('/▶[^\n]*Similar 01/', $screen->view(), 'the wrap-around cursor stays visible');
        [$screen] = $screen->update(new KeyMsg(KeyType::Left));
        self::assertMatchesRegularExpression('/▶[^\n]*Similar 30/', $screen->view(), 'wrapping back to the tail stays visible');
    }

    private static function privatePropOf(DetailScreen $screen, string $name): mixed
    {
        // [step S-screens-022] The reaction/ratings fields this helper read
        // by name moved onto the DetailMetadata seam; every name it is called
        // with (isFavorited, favoriteRevert, isWatched, watchedRevert,
        // likeLevel, likeRevert, ratings, previousRatings) is a public
        // accessor on the seam carrying the same value the field held.
        return $screen->metadata()->{$name}();
    }

    /**
     * [review console__screens-001] The App routes every resolved message to the
     * TOP screen, so a response started by detail A lands on detail B when B was
     * stacked over A via More Like This. Every per-item arm must recognize the
     * foreign id and drop the message — never overwrite the item, apply foreign
     * ratings, or toast for a sibling screen's shuffle/download result.
     */
    public function testMessagesForAStackedSiblingScreenAreDropped(): void
    {
        $screen = $this->loaded();

        // A foreign detail result must not replace the shown item.
        $foreign = MediaItem::fromArray(['id' => 'z9', 'name' => 'Foreign Film', 'type' => 'movie', 'year' => 2020]);
        [$afterForeignLoad, $cmd] = $screen->update(new DetailLoadedMsg($foreign));
        self::assertSame($screen, $afterForeignLoad, 'a foreign DetailLoadedMsg is dropped');
        self::assertNull($cmd, 'a dropped detail result dispatches nothing');
        self::assertStringContainsString('The Matrix', $afterForeignLoad->view());

        // Foreign ratings must not be applied (identity rides the message via the fetch stamp).
        $foreignRatings = new MediaRatings(
            'z9',
            [new Rating(id: 5, mediaItemId: 'z9', source: 'tmdb', type: 'average', score: 9.9, votes: 10)],
            9.9,
        );
        [$afterForeignRatings] = $screen->update(new RatingsLoadedMsg($foreignRatings));
        self::assertSame($screen, $afterForeignRatings, 'a foreign RatingsLoadedMsg is dropped');
        self::assertStringNotContainsString('9.9/10', $afterForeignRatings->view());

        // A foreign shuffle result must not toast here; our own still does.
        [, $foreignCmd] = $screen->update(new ShufflePlayDoneMsg(
            'z9',
            new ShuffleResult(['a', 'b'], 'shuffle'),
            ShufflePlayMode::Shuffle
        ));
        self::assertNull($foreignCmd, 'a foreign ShufflePlayDoneMsg toasts nowhere');
        [, $ownCmd] = $screen->update(new ShufflePlayDoneMsg(
            'm1',
            new ShuffleResult(['a', 'b'], 'shuffle'),
            ShufflePlayMode::Shuffle
        ));
        self::assertInstanceOf(\Closure::class, $ownCmd, 'our own shuffle still toasts');

        // A foreign download failure must not toast here.
        [, $downloadCmd] = $screen->update(new DownloadFailedMsg('z9', 'sibling download died'));
        self::assertNull($downloadCmd, 'a foreign DownloadFailedMsg toasts nowhere');

        // A foreign missing-episodes report must not be stored here; ours is applied.
        [$afterForeignMissing] = $screen->update(new MissingEpisodesLoadedMsg('z9', [['episode_number' => 3]]));
        self::assertSame($screen, $afterForeignMissing, 'a foreign MissingEpisodesLoadedMsg is dropped');
        [$afterOwnMissing] = $screen->update(new MissingEpisodesLoadedMsg('m1', [['episode_number' => 3]]));
        self::assertNotSame($screen, $afterOwnMissing, 'our own missing-episodes report still lands');
    }

    /**
     * [review console__screens-001] A sibling screen's toggle FAILURE used to
     * revert whatever optimistic toggle the top screen happened to be holding —
     * the failed twins now carry mediaId and a foreign one must leave our
     * pending flip (and its revert snapshot) untouched.
     */
    public function testAFailedToggleFromAStackedSiblingDoesNotRevertThisScreensOptimisticState(): void
    {
        $screen = $this->loaded();

        // 'f' flips this screen optimistically and arms the revert snapshot.
        [$toggled] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertTrue(self::privatePropOf($toggled, 'isFavorited'), 'the optimistic flip applied');
        self::assertNotNull(self::privatePropOf($toggled, 'favoriteRevert'), 'the revert snapshot is armed');

        // A sibling screen's failure (foreign mediaId) neither reverts nor toasts…
        [$afterForeign, $foreignCmd] = $toggled->update(new FavoriteToggleFailedMsg('z9', 'a sibling failed'));
        self::assertNull($foreignCmd, 'no toast for a sibling failure');
        self::assertTrue(self::privatePropOf($afterForeign, 'isFavorited'), 'a foreign failure leaves the optimistic flip alone');
        self::assertNotNull(self::privatePropOf($afterForeign, 'favoriteRevert'), 'a foreign failure leaves our snapshot armed');

        // …while OUR failure still reverts with a toast.
        [$reverted, $ownCmd] = $toggled->update(new FavoriteToggleFailedMsg('m1', 'network died'));
        self::assertInstanceOf(\Closure::class, $ownCmd, 'our own failure still toasts');
        self::assertFalse(self::privatePropOf($reverted, 'isFavorited'), 'our own failure reverts the flip');
        self::assertNull(self::privatePropOf($reverted, 'favoriteRevert'), 'the revert clears the snapshot');
    }

    /**
     * [review console__screens-063] A confirmed watched toggle used to call
     * invalidate() on BOTH stores — every cached page/rail then refetched for
     * one checkmark. The arm now patches just the toggled item: the caches
     * stay resident (the requestCount pins below have teeth against the old
     * whole-store drop) and the flipped flag is readable from them.
     */
    public function testAConfirmedWatchedTogglePatchesTheStoresInsteadOfNukingThem(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(200, [
                'items' => [
                    ['id' => 'm1', 'name' => 'The Matrix', 'type' => 'movie'],
                    ['id' => 'm2', 'name' => 'Other Movie', 'type' => 'movie'],
                ],
                'total' => 2,
                'limit' => 18,
                'offset' => 0,
            ])
            ->json(200, [
                'items' => [['id' => 'm1', 'name' => 'The Matrix', 'type' => 'movie']],
                'total' => 1,
                'limit' => 100,
                'offset' => 0,
            ])
            ->json(200, ['message' => 'watched']);

        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('t', 'r'));
        $mediaStore = new MediaStore($api);
        $favoritesStore = new FavoritesStore($api);
        $screen = new DetailScreen(
            'm1',
            'The Matrix',
            $mediaStore,
            $favoritesStore,
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: 120,
            rows: 40,
        );

        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        [$loaded] = $screen->update($loadMsg);

        $query = MediaQuery::forLibrary('lib-1', limit: 18);
        $this->hAwait($mediaStore->page($query));
        $this->hAwait($favoritesStore->page());
        self::assertSame(3, $transport->requestCount());

        [$toggled, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'w'));
        self::assertTrue(self::privatePropOf($toggled, 'isWatched'), 'the optimistic flip applied');

        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(WatchedToggleDoneMsg::class, $msg);
        self::assertSame(4, $transport->requestCount(), 'the markWatched POST is the only new request');

        [$confirmed] = $toggled->update($msg);
        self::assertNull(self::privatePropOf($confirmed, 'watchedRevert'), 'the revert snapshot clears');

        $page = $this->hAwait($mediaStore->page($query));
        self::assertInstanceOf(MediaPage::class, $page);
        self::assertSame(4, $transport->requestCount(), 'the cached media page survived the toggle');
        self::assertTrue($page->items[0]->watched, 'the toggled item carries the new flag in cache');
        self::assertFalse($page->items[1]->watched, 'its page sibling is untouched');

        $favoritesPage = $this->hAwait($favoritesStore->page());
        self::assertSame(4, $transport->requestCount(), 'the cached favorites page survived the toggle');
        self::assertTrue($favoritesPage->items[0]->watched);
    }

    /**
     * [review console__screens-002] Ratings and More Like This are content, not
     * artwork: an item without a poster must still fetch, receive and render them.
     */
    public function testAPosterlessItemStillShowsRatingsAndMoreLikeThis(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['poster_url' => null]))
            ->json(200, [
                'ratings' => [
                    ['id' => 1, 'media_item_id' => 'm1', 'source' => 'tmdb', 'type' => 'average', 'score' => 8.7, 'votes' => 1234],
                ],
                'aggregate_score' => 8.7,
            ])
            ->json(200, ['items' => [['id' => 's1', 'name' => 'Similar One', 'type' => 'movie', 'year' => 2001]]]);
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        [$loaded, $batchCmd] = $screen->update($loadMsg);
        self::assertInstanceOf(\Closure::class, $batchCmd, 'a posterless item dispatches ratings + similar');

        $ratingsMsg = null;
        $similarMsg = null;
        foreach ($this->runBatch($batchCmd) as $msg) {
            if ($msg instanceof RatingsLoadedMsg) {
                $ratingsMsg = $msg;
            }
            if ($msg instanceof SimilarLoadedMsg) {
                $similarMsg = $msg;
            }
        }
        self::assertInstanceOf(RatingsLoadedMsg::class, $ratingsMsg);
        self::assertSame(
            'm1',
            $ratingsMsg->ratings->itemId,
            'the requested id rides the message even though the envelope lacks one',
        );
        self::assertInstanceOf(SimilarLoadedMsg::class, $similarMsg);

        [$withRatings] = $loaded->update($ratingsMsg);
        [$withBoth] = $withRatings->update($similarMsg);
        $view = $withBoth->view();

        self::assertStringContainsString('8.7/10', $view, 'the rating badge renders for a posterless item');
        self::assertStringContainsString('More Like This', $view, 'the similar section renders for a posterless item');
    }

    // ---- screens-024: pending markers + authoritative echo ----------------

    /**
     * [review console__screens-024] A second favorite press while the first
     * toggle is still in flight must be ignored: no second request and no
     * clobbered revert snapshot (the shared slot used to capture the already
     * flipped value, reverting the failure onto the optimistic state).
     */
    public function testAFavoriteDoublePressDuringFlightIsIgnored(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(200, ['message' => 'favorite']);
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        [$loaded] = $screen->update($loadMsg);

        [$toggled, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the first press dispatches');
        self::assertTrue(self::privatePropOf($toggled, 'isFavorited'), 'the optimistic flip applied');
        self::assertSame(false, self::privatePropOf($toggled, 'favoriteRevert'), 'the snapshot holds the PRE value');
        $requestsAfterFirst = $transport->requestCount();

        [$again, $secondCmd] = $toggled->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertSame($toggled, $again, 'a double press during flight is inert');
        self::assertNull($secondCmd, 'no second dispatch');
        self::assertSame($requestsAfterFirst, $transport->requestCount(), 'no second request fired');

        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(FavoriteToggleDoneMsg::class, $msg);
        [$confirmed] = $toggled->update($msg);
        self::assertTrue(self::privatePropOf($confirmed, 'isFavorited'), 'the single in-flight flip still confirms');
        self::assertNull(self::privatePropOf($confirmed, 'favoriteRevert'), 'the confirmation releases the pending slot');
    }

    /**
     * [review console__screens-024] Each toggle kind owns its pending slot:
     * a favorite failure reverts only the favorite, and the still-in-flight
     * watched flip (plus its snapshot) survives untouched in both directions.
     */
    public function testToggleKindsKeepIndependentPendingSlots(): void
    {
        $screen = $this->loaded();

        [$favorited] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        [$both] = $favorited->update(new KeyMsg(KeyType::Char, 'w'));
        self::assertTrue(self::privatePropOf($both, 'isFavorited'));
        self::assertTrue(self::privatePropOf($both, 'isWatched'), 'a watched press stacks on a pending favorite press');

        [$afterFail, $failCmd] = $both->update(new FavoriteToggleFailedMsg('m1', 'favorite call died'));
        self::assertInstanceOf(\Closure::class, $failCmd, 'the failure still toasts');
        self::assertFalse(self::privatePropOf($afterFail, 'isFavorited'), 'the favorite flip reverted');
        self::assertNull(self::privatePropOf($afterFail, 'favoriteRevert'), 'the favorite slot released');
        self::assertTrue(self::privatePropOf($afterFail, 'isWatched'), 'the watched flip survived the favorite revert');
        self::assertNotNull(self::privatePropOf($afterFail, 'watchedRevert'), 'the watched slot stays armed');

        [$afterConfirm] = $afterFail->update(new WatchedToggleDoneMsg('m1', true));
        self::assertNull(self::privatePropOf($afterConfirm, 'watchedRevert'), 'the watched echo releases only its own slot');
        self::assertTrue(self::privatePropOf($afterConfirm, 'isWatched'));

        [$late] = $afterConfirm->update(new FavoriteToggleFailedMsg('m1', 'a duplicate late failure'));
        self::assertFalse(self::privatePropOf($late, 'isFavorited'), 'a late duplicate failure finds no slot and reverts nothing');
        self::assertTrue(self::privatePropOf($late, 'isWatched'), 'and never touches the confirmed watched flag');
    }

    /**
     * [review console__screens-024] The success arms apply the authoritative
     * server echo instead of assuming the optimistic flip was right — an echo
     * contradicting the press wins.
     */
    public function testAConfirmedToggleAppliesTheServerEchoEvenWhenItContradictsTheOptimisticFlip(): void
    {
        $screen = $this->loaded();
        [$toggled] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertTrue(self::privatePropOf($toggled, 'isFavorited'), 'the optimistic flip applied');

        [$confirmed] = $toggled->update(new FavoriteToggleDoneMsg('m1', false));
        self::assertFalse(self::privatePropOf($confirmed, 'isFavorited'), 'the server truth overrules the optimistic flip');
        self::assertNull(self::privatePropOf($confirmed, 'favoriteRevert'), 'the pending slot releases');
    }

    /**
     * [review console__screens-024] In-flight toggles trail their meta-line
     * glyph with a marker; the resolved state (either direction) strips it.
     */
    public function testPendingTogglesRenderAMarkerWhileInFlight(): void
    {
        $screen = $this->loaded();

        [$favorited] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertStringContainsString('♥…', $favorited->view(), 'a pending favorite trails the marker');

        [$watched] = $screen->update(new KeyMsg(KeyType::Char, 'w'));
        self::assertStringContainsString('✓…', $watched->view(), 'a pending watched trails the marker');

        [$liked] = $screen->update(new KeyMsg(KeyType::Char, 'l'));
        self::assertStringContainsString('👍…', $liked->view(), 'a pending like trails the marker');

        [$likeConfirmed] = $liked->update(new LikeToggleDoneMsg('m1', 2));
        self::assertStringNotContainsString('👍…', $likeConfirmed->view(), 'the echo strips the marker');
        self::assertStringContainsString('👍', $likeConfirmed->view(), 'while the confirmed glyph stays');

        [$watchedReverted] = $watched->update(new WatchedToggleFailedMsg('m1', 'network died'));
        self::assertStringNotContainsString('✓…', $watchedReverted->view(), 'the revert strips the marker');
        self::assertStringNotContainsString('✓', $watchedReverted->view(), 'and the reverted flag renders nothing');
    }

    /**
     * [review console__screens-024] A press moving AWAY from a set flag is
     * still pending — the marker keeps the glyph visible while the server
     * decides, instead of silently blanking it.
     */
    public function testAnInFlightUnfavoriteStillShowsAPendingHeart(): void
    {
        $screen = $this->loaded(['user_data' => ['favorite' => true]]);
        self::assertStringContainsString('♥', $screen->view(), 'the loaded favorite renders');
        self::assertStringNotContainsString('♥…', $screen->view(), 'nothing is pending on a fresh load');

        [$toggled] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertFalse(self::privatePropOf($toggled, 'isFavorited'), 'the optimistic clear applied');
        self::assertStringContainsString('♥…', $toggled->view(), 'the in-flight removal keeps the heart, trailed');

        [$failed] = $toggled->update(new FavoriteToggleFailedMsg('m1', 'the server rejected the removal'));
        self::assertTrue(self::privatePropOf($failed, 'isFavorited'), 'the heart comes back');
        self::assertStringNotContainsString('♥…', $failed->view(), 'and the marker goes');
    }

    /**
     * [review console__screens-024] A rating save in flight blocks reopening
     * the picker (its result may still revert the optimistic stars); the
     * resolved failure releases it again.
     */
    public function testARatingInFlightBlocksReopeningThePicker(): void
    {
        $screen = $this->loaded();
        $ratings = new MediaRatings(
            itemId: 'm1',
            ratings: [new Rating(id: 7, mediaItemId: 'm1', source: 'user', type: 'user', score: 6.0, votes: 0)],
            aggregateScore: null,
        );
        [$withRating] = $screen->update(new RatingsLoadedMsg($ratings));

        [$opened] = $withRating->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotNull($this->pickerOf($opened), 'the picker opens normally');
        [$picked] = $opened->update(new KeyMsg(KeyType::Char, '2'));
        [$committed, $cmd] = $picked->update(new KeyMsg(KeyType::Enter));
        self::assertNull($this->pickerOf($committed), 'confirming closes the picker');
        self::assertInstanceOf(\Closure::class, $cmd, 'the rating save dispatches');
        self::assertNotNull(self::privatePropOf($committed, 'previousRatings'), 'the save is in flight');

        [$blocked] = $committed->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertSame($committed, $blocked, 'r is inert while a rating save is in flight');

        [$afterFail] = $blocked->update(new RatingSetFailedMsg('m1', 'server rejected the rating'));
        self::assertNull(self::privatePropOf($afterFail, 'previousRatings'), 'the revert clears the in-flight slot');
        [$reopened] = $afterFail->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotNull($this->pickerOf($reopened), 'a settled save releases the picker');
    }

    /**
     * [review console__screens-024] A fresh load supersedes in-flight flips:
     * the pending slots (favorite/watched/like, the rating snapshot, and an
     * open picker) drop, and a late failure for an old press only toasts
     * instead of overwriting the freshly loaded truth.
     */
    public function testAFreshLoadSupersedesInFlightToggleSlots(): void
    {
        $screen = $this->loaded();
        [$toggled] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertNotNull(self::privatePropOf($toggled, 'favoriteRevert'), 'the favorite press is in flight');

        [$reloaded] = $toggled->update(new DetailLoadedMsg(MediaItem::fromArray($this->detailResponse()['item'])));
        self::assertNull(self::privatePropOf($reloaded, 'favoriteRevert'), 'the fresh load drops the stale slot');
        self::assertFalse(self::privatePropOf($reloaded, 'isFavorited'), 'the loaded truth stands');

        [$late, $lateCmd] = $reloaded->update(new FavoriteToggleFailedMsg('m1', 'the in-flight press finally failed'));
        self::assertInstanceOf(\Closure::class, $lateCmd, 'the failure still toasts');
        self::assertFalse(self::privatePropOf($late, 'isFavorited'), 'a late failure with no slot never reverts the fresh truth');

        // Rating arm: the same late-result race survives for a rating save —
        // a RatingSetFailedMsg carries the same id, so the mediaId guard lets
        // it through and the restore arm would overwrite freshly loaded
        // ratings with the pre-reload snapshot [review console__screens-024].
        $ratings = new MediaRatings(
            itemId: 'm1',
            ratings: [new Rating(id: 7, mediaItemId: 'm1', source: 'user', type: 'user', score: 6.0, votes: 0)],
            aggregateScore: null,
        );
        [$withRating] = $screen->update(new RatingsLoadedMsg($ratings));
        [$opened] = $withRating->update(new KeyMsg(KeyType::Char, 'r'));
        [$picked] = $opened->update(new KeyMsg(KeyType::Char, '2'));
        [$committed] = $picked->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull(self::privatePropOf($committed, 'previousRatings'), 'the rating save is in flight');

        [$rReloaded] = $committed->update(new DetailLoadedMsg(MediaItem::fromArray($this->detailResponse()['item'])));
        self::assertNull(self::privatePropOf($rReloaded, 'previousRatings'), 'the fresh load drops the stale rating slot too');

        // The reload re-fetches ratings and the server truth lands fresh —
        // a value distinct from the dropped snapshot, so a surviving restore
        // could not pass as "the optimistic flip standing".
        [$rFresh] = $rReloaded->update(new RatingsLoadedMsg(new MediaRatings(
            itemId: 'm1',
            ratings: [new Rating(id: 7, mediaItemId: 'm1', source: 'user', type: 'user', score: 3.0, votes: 0)],
            aggregateScore: null,
        )));

        [$rLate, $rLateCmd] = $rFresh->update(new RatingSetFailedMsg('m1', 'the in-flight save finally failed'));
        self::assertInstanceOf(\Closure::class, $rLateCmd, 'the late rating failure still toasts');
        self::assertSame(3.0, self::privatePropOf($rLate, 'ratings')?->userRating()?->score, 'the late failure restores nothing over the freshly loaded rating');
        self::assertNull(self::privatePropOf($rLate, 'previousRatings'), 'no rating slot survives the supersede');

        // Picker arm: an overlay left open across a fresh load was seeded
        // from pre-reload data — the supersede drops it with the pending
        // slots instead of letting it commit over the replaced model.
        [$rReopened] = $rLate->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotNull($this->pickerOf($rReopened), 'the picker reopens once nothing is in flight');
        [$rClosed] = $rReopened->update(new DetailLoadedMsg(MediaItem::fromArray($this->detailResponse()['item'])));
        self::assertNull($this->pickerOf($rClosed), 'a fresh load closes a stale-seeded picker');
    }

    /**
     * [step S-console-once-16] The press now dispatches the transfer chain AND
     * a render-loop heartbeat together. Order is load-bearing for every harness
     * (and the runtime) that unwraps the batch expecting the terminal first:
     * the chain child must stay at index 0.
     */
    public function testDownloadPressBatchesTheChainWithAProgressTick(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(200, ['url' => 'https://elsewhere.example/media/m1/show.mp4']);

        $screen = $this->screenWith($transport);
        $loadMsg = $this->runBatch($screen->init())[0];
        $loaded = $screen->update($loadMsg)[0];

        [$busy, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'd'));
        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch, 'the press dispatches chain and heartbeat together');
        self::assertCount(2, $batch->cmds);

        $terminal = $this->runCmd($batch->cmds[0]);
        self::assertInstanceOf(DownloadFailedMsg::class, $terminal, 'the first child is the transfer chain');

        $tick = ($batch->cmds[1])();
        self::assertInstanceOf(TickRequest::class, $tick, 'the second child arms the render-loop heartbeat');
        self::assertTrue($busy->isDownloadBusy());
    }

    /**
     * [step S-console-once-16] The service callback only mutates a live counter;
     * bytes reach the view through a tick — one render-loop hop, never a write
     * from the observer itself.
     */
    public function testTickSamplesTheLiveCounterIntoTheView(): void
    {
        $busy = $this->busyScreen();
        $busy->downloadProgress()->report(512, 2048);

        self::assertStringNotContainsString('512 B', $busy->view(), 'no tick means no redraw [S-console-once-16]');

        [$ticked, $cmd] = $busy->update(new DownloadTickMsg('m1', $busy->downloadEpoch()));
        self::assertStringContainsString('512 B', $ticked->view(), 'the tick carries the live count');
        self::assertStringContainsString('2.0 KiB', $ticked->view(), 'the declared total rides along');
        self::assertStringContainsString('(25%)', $ticked->view(), 'the fraction is computed, not dressed up');
        self::assertInstanceOf(\Closure::class, $cmd, 'the chain re-arms while busy');
    }

    /** [step S-console-once-16] Zero bytes keeps the honest waiting wording; an undeclared total says "so far". */
    public function testZeroByteTickKeepsBusyWordingAndOpenTotalIsHonest(): void
    {
        $busy = $this->busyScreen();
        [$ticked, $cmd] = $busy->update(new DownloadTickMsg('m1', $busy->downloadEpoch()));
        self::assertStringContainsString('Download in progress', $ticked->view(), 'nothing received yet keeps the plain busy line');
        self::assertInstanceOf(\Closure::class, $cmd);

        $busy->downloadProgress()->report(700, null);
        [$open] = $busy->update(new DownloadTickMsg('m1', $busy->downloadEpoch()));
        self::assertStringContainsString('700 B', $open->view());
        self::assertStringContainsString('so far', $open->view(), 'an undeclared length is never guessed at');
    }

    /** [step S-console-once-16] Generation and identity guards: a tick cannot revive or cross chains. */
    public function testStaleEpochAndForeignMediaTicksAreDropped(): void
    {
        $busy = $this->busyScreen();

        [$same, $cmd] = $busy->update(new DownloadTickMsg('m1', $busy->downloadEpoch() + 1));
        self::assertSame($busy, $same, 'a tick from a dead generation is inert');
        self::assertNull($cmd, 'and it does not re-arm the chain');

        [$kept, $otherCmd] = $busy->update(new DownloadTickMsg('z9', $busy->downloadEpoch()));
        self::assertSame($busy, $kept, 'a tick stamped for a stacked sibling is dropped');
        self::assertNull($otherCmd);
    }

    /** [step S-console-once-16] A terminal clears the counter and ends the tick chain. */
    public function testTerminalClearsProgressAndEndsTheTickChain(): void
    {
        $busy = $this->busyScreen();
        $busy->downloadProgress()->report(900, 900);

        [$done, $toast] = $busy->update(new DownloadCompleteMsg('m1', '/tmp/m1.mkv', 'm1.mkv', 900));
        self::assertInstanceOf(\Closure::class, $toast);
        self::assertFalse($done->isDownloadBusy());
        self::assertSame(0, $done->downloadProgress()->bytes(), 'the live counter resets at the terminal');

        [$after, $cmd] = $done->update(new DownloadTickMsg('m1', $done->downloadEpoch()));
        self::assertNull($cmd, 'the chain dies with the busy marker — no re-arm past the terminal');
        self::assertStringNotContainsString('Downloading', $after->view());

        [$failed] = $busy->update(new DownloadFailedMsg('m1', 'server said no'));
        self::assertSame(0, $failed->downloadProgress()->bytes(), 'failure resets the counter too');
    }

    /** [step S-console-once-16] The two new keys exist in all seven catalogs with their placeholders intact. */
    public function testDownloadProgressKeysArePresentInEveryLocaleCatalog(): void
    {
        $files = glob(__DIR__ . '/../../resources/lang/*.php');
        self::assertIsArray($files);
        self::assertCount(7, $files, 'seven catalogs is the estate floor for this client');

        foreach ($files as $file) {
            /** @var array<string,mixed> $catalog */
            $catalog = require $file;
            foreach (['detail.download_progress', 'detail.download_progress_open'] as $key) {
                self::assertArrayHasKey($key, $catalog, basename($file) . ' misses ' . $key);
                self::assertIsString($catalog[$key]);
                self::assertStringNotContainsString('.', $catalog[$key], $key . ' must end without a period');
                self::assertStringContainsString('{bytes}', $catalog[$key], $key . ' must keep the bytes placeholder');
            }

            self::assertStringContainsString('{total}', $catalog['detail.download_progress'], 'the declared-total form keeps its total slot');
            self::assertStringContainsString('{percent}', $catalog['detail.download_progress'], 'and the percent slot');
        }
    }

    // ---- like / similar / missing-episodes failure paths [S-msg-17, phlix-console-msg-014] ----

    /**
     * The like round-trip's red half: a rejected PUT must surface a
     * LikeToggleFailedMsg carrying the media id and a non-empty reason —
     * the arm the green-path pins never walk.
     */
    public function testAFailedLikeRequestEmitsTheToggleFailure(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->fail(new \RuntimeException('like backend exploded'));
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        [$loaded] = $screen->update($loadMsg);

        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'l'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the optimistic press dispatches the like PUT');

        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(LikeToggleFailedMsg::class, $msg, 'the rejected PUT lands on the failure arm');
        self::assertSame('m1', $msg->mediaId);
        self::assertNotSame('', $msg->reason, 'the failure carries a sentence for the toast');
    }

    /**
     * The failure reverts the optimistic flip onto the snapshot, releases the
     * pending slot, and always toasts the reason (law: the revert and the
     * toast are unconditional for the screen's own id).
     */
    public function testALikeFailureRevertsTheOptimisticLevelAndToasts(): void
    {
        $screen = $this->loaded();

        [$pending, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'l'));
        self::assertInstanceOf(\Closure::class, $cmd);
        self::assertSame(2, self::privatePropOf($pending, 'likeLevel'), 'the optimistic flip is applied while in flight');
        self::assertSame(0, self::privatePropOf($pending, 'likeRevert'), 'the pre-press level is snapshotted for the revert');

        [$reverted, $toastCmd] = $pending->update(new LikeToggleFailedMsg('m1', 'the like call died'));
        self::assertNull(self::privatePropOf($reverted, 'likeRevert'), 'the pending slot releases');
        self::assertSame(0, self::privatePropOf($reverted, 'likeLevel'), 'the optimistic flip reverts to the snapshot');
        self::assertInstanceOf(\Closure::class, $toastCmd, 'the own-id failure always toasts');

        $toast = $this->runBatch($toastCmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type, 'a failed like is an error toast');
        self::assertSame('the like call died', $toast->message, 'the toast speaks the failure reason');
    }

    /**
     * Law (shared with the favorite/watched family): a failure answering a
     * DIFFERENT stacked detail screen is inert — no revert, no toast.
     */
    public function testALikeFailureForAnotherItemIsInert(): void
    {
        $screen = $this->loaded();

        [$pending] = $screen->update(new KeyMsg(KeyType::Char, 'l'));
        [$after, $cmd] = $pending->update(new LikeToggleFailedMsg('z9', 'a foreign failure'));

        self::assertSame($pending, $after, 'the foreign failure never touches this screen');
        self::assertNull($cmd, 'and produces no dispatch at all — not even a toast');
    }

    /**
     * A late duplicate failure (slot already released by a first answer or a
     * confirm) still toasts but reverts nothing: there is no snapshot to
     * trust, so the displayed state stands.
     */
    public function testALateDuplicateLikeFailureToastsWithoutReverting(): void
    {
        $screen = $this->loaded();
        $levelBefore = self::privatePropOf($screen, 'likeLevel');

        [$after, $cmd] = $screen->update(new LikeToggleFailedMsg('m1', 'a duplicate late failure'));
        self::assertNull(self::privatePropOf($after, 'likeRevert'));
        self::assertSame($levelBefore, self::privatePropOf($after, 'likeLevel'), 'with no armed slot the displayed state is left alone');
        self::assertInstanceOf(\Closure::class, $cmd, 'the toast is unconditional for the own id');
        [$lateToast] = $this->runBatch($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $lateToast);
        self::assertSame(ToastType::Error, $lateToast->type);
    }

    /**
     * The pending slot doubles as the in-flight guard: a second press while
     * the first like is unresolved dispatches nothing (no double PUT, no
     * second snapshot to corrupt the revert).
     */
    public function testALikeDoublePressDuringFlightIsIgnored(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(200, ['level' => 2]);
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        [$loaded] = $screen->update($loadMsg);

        [$toggled, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'l'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the first press dispatches');
        $requestsAfterFirst = $transport->requestCount();

        [$again, $secondCmd] = $toggled->update(new KeyMsg(KeyType::Char, 'l'));
        self::assertSame($toggled, $again, 'a double press during flight is inert');
        self::assertNull($secondCmd, 'no second dispatch');
        self::assertSame($requestsAfterFirst, $transport->requestCount(), 'no second request fired');

        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(LikeToggleDoneMsg::class, $msg, 'the single in-flight press still confirms');
    }

    /**
     * Similar-content failures are SILENT by design (the rail just stays
     * empty) — and the silent arm is still an arm: feed identity plus the
     * emission that reaches it.
     */
    public function testASimilarFailureIsSilentlyDropped(): void
    {
        $screen = $this->loaded(['poster_url' => null]);

        [$after, $cmd] = $screen->update(new SimilarFailedMsg('m1', 'the similar call died'));

        self::assertSame($screen, $after, 'the arm returns the screen untouched');
        self::assertNull($cmd, 'no toast, no batch — the failure is deliberately invisible');
    }

    public function testAFailedSimilarFetchEmitsTheSilentFailureMessage(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['poster_url' => null]))
            ->fail(new \RuntimeException('ratings backend exploded')) // ratings arm resolves to null anyway
            ->fail(new \RuntimeException('similar backend exploded'));
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        [, $batchCmd] = $screen->update($loadMsg);
        self::assertInstanceOf(\Closure::class, $batchCmd, 'the leaf batches ratings + similar (no poster, no hero leg)');

        $classes = array_map('get_class', $this->runBatch($batchCmd));
        self::assertContains(SimilarFailedMsg::class, $classes, 'the failing similar leg emits its failure carrier');
    }

    /**
     * The missing-episodes report is advisory: its failure arm must be silent
     * AND identity-preserving — an unrendered warning row must never steal
     * focus or toast over the season grid.
     */
    public function testAMissingEpisodesFailureIsSilentlyDropped(): void
    {
        $screen = $this->loaded(['type' => 'series']);

        [$after, $cmd] = $screen->update(new MissingEpisodesFailedMsg('m1', 'the report call died'));

        self::assertSame($screen, $after, 'the silent arm holds identity');
        self::assertNull($cmd);
    }

    public function testAFailedMissingEpisodesFetchEmitsTheSilentFailureMessage(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['type' => 'series', 'name' => 'My Show']))
            ->json(200, ['items' => [['id' => 's1', 'name' => 'Season 1', 'type' => 'season']], 'total' => 1, 'limit' => 50, 'offset' => 0])
            ->fail(new \RuntimeException('missing-episodes backend exploded'));
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        [, $batchCmd] = $screen->update($loadMsg);
        self::assertInstanceOf(\Closure::class, $batchCmd, 'the container batches children + missing-episodes');

        $msgs = $this->runBatch($batchCmd);
        $classes = array_map('get_class', $msgs);
        self::assertContains(MissingEpisodesFailedMsg::class, $classes, 'the failing report leg emits its silent carrier');
        $carrier = $msgs[array_search(MissingEpisodesFailedMsg::class, $classes, true)];
        self::assertInstanceOf(MissingEpisodesFailedMsg::class, $carrier);
        self::assertSame('m1', $carrier->mediaId);
    }

    /**
     * [step S-screens-021 / finding console-screens-023] The toggle-family
     * failure arms build their fallback through self::expiredOr: a 401
     * mid-action escalates to SessionExpiredMsg — the App routes it back to
     * the login screen — instead of toasting a failure sentence over a dead
     * session. The finding's four cited arms are favorite/watched/like/rating
     * (the acceptance text names shuffle, which was already on the choke
     * point); all five now share the shape, so the pin walks every rail. The
     * non-auth half of each arm stays pinned above (a transport failure still
     * lands on the screen's own failure message).
     *
     * @return array<string, array{0:string, 1:string, 2:string}>
     */
    public static function authRejectToggleArmProvider(): array
    {
        return [
            'favorite toggle' => ['f', 'POST', '/api/v1/media/m1/favorite'],
            'watched toggle' => ['w', 'POST', '/api/v1/media/m1/watched'],
            'like toggle' => ['l', 'PUT', '/api/v1/media/m1/like'],
            'shuffle' => ['s', 'POST', '/api/v1/shuffle'],
        ];
    }

    #[DataProvider('authRejectToggleArmProvider')]
    public function testAToggleAuthRejectEscalatesToSessionExpired(string $rune, string $method, string $path): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(401, ['error' => 'unauthorized']);
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        [$loaded] = $screen->update($loadMsg);

        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, $rune));
        self::assertInstanceOf(\Closure::class, $cmd, "the '$rune' press dispatches the request");

        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(
            SessionExpiredMsg::class,
            $msg,
            "a 401 on the $path rail escalates to SessionExpiredMsg, not the screen's failure VO",
        );
        self::assertSame($method, $transport->lastRequest()['method'], 'one request, on the named rail');
        self::assertStringEndsWith($path, $transport->lastRequest()['url']);
        self::assertSame(2, $transport->requestCount(), 'the escalation issues no retry beyond the 401 itself');
    }

    /**
     * The rating arm's 401 half [step S-screens-021]: committing the picker
     * over a dead session navigates to login instead of reverting with a
     * toast. The picker flow (open with 'r', move, Enter) is the same one
     * the commit pins above walk.
     */
    public function testARatingCommitAuthRejectEscalatesToSessionExpired(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse())
            ->json(401, ['error' => 'unauthorized']);
        $screen = $this->screenWith($transport);

        $loadMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $loadMsg);
        [$loaded] = $screen->update($loadMsg);

        [$opened] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));
        [$moved] = $opened->update(new KeyMsg(KeyType::Right));
        [, $cmd] = $moved->update(new KeyMsg(KeyType::Enter));
        self::assertInstanceOf(\Closure::class, $cmd, 'Enter dispatches the rating POST');

        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(
            SessionExpiredMsg::class,
            $msg,
            'a 401 on the rating rail escalates to SessionExpiredMsg, not RatingSetFailedMsg',
        );
        self::assertStringEndsWith('/api/v1/media/m1/ratings', $transport->lastRequest()['url']);
    }

    /**
     * [phlix-console-client__screens::S-screens-003] The container's child grid
     * shares the eviction law: after paging ten windows into a long season the
     * child item map is pruned to the overscan window (its digest keyset
     * follows — pinned at the planner in GridSweepTest), while the hero digest,
     * which lives outside the sweep, keeps the hero alive through the release.
     */
    public function testPagingTheChildGridEvictsTheItemMapToTheVisibleWindow(): void
    {
        $childRows = [];
        for ($i = 0; $i < 50; $i++) {
            $childRows[] = ['id' => "e{$i}", 'name' => "Ep {$i}", 'type' => 'episode'];
        }
        $transport = (new FakeTransport())
            ->json(200, $this->detailResponse(['type' => 'season', 'name' => 'My Season']))
            ->json(200, ['items' => $childRows, 'total' => 2000, 'limit' => 50, 'offset' => 0]);
        $screen = $this->screenWith($transport);

        $itemMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $itemMsg);
        [$screen, $childCmd] = $screen->update($itemMsg);
        $rangeMsg = $this->runBatch($childCmd)[0];
        self::assertInstanceOf(ChildrenLoadedMsg::class, $rangeMsg);
        [$screen] = $screen->update($rangeMsg);

        $grid = $screen->childGrid();
        self::assertNotNull($grid, 'the season loaded as a child grid');

        for ($page = 0; $page < 10; $page++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::PageDown));
            $grid = $screen->childGrid();
            self::assertNotNull($grid);
            [$start, $end] = $grid->visibleRange(\Phlix\Console\Screen\GridSweep::OVERSCAN);
            $items = [];
            for ($i = $start; $i <= $end; $i++) {
                $items[$i] = MediaItem::fromArray(['id' => "e{$i}", 'name' => "Ep {$i}", 'type' => 'episode']);
            }
            [$screen] = $screen->update(new ChildrenLoadedMsg('m1', new MediaRange($items, 2000)));
        }

        $grid = $screen->childGrid();
        self::assertNotNull($grid);
        [$start, $end] = $grid->visibleRange(\Phlix\Console\Screen\GridSweep::OVERSCAN);
        $span = $end - $start + 1;

        self::assertGreaterThan($span, $end, 'the burst paged far from the start, so the bound is real');
        self::assertLessThanOrEqual($span, $grid->loadedCount(), 'after 10 pages the child item map is pruned to the overscan window');
        self::assertNull($grid->item(0), 'the page-0 child card is evicted, not carried forever');
    }
}
