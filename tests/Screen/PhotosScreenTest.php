<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Photo;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenPhotoAlbumMsg;
use Phlix\Console\Msg\PhotoRangeLoadedMsg;
use Phlix\Console\Msg\PhotosFailedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\PhotosScreen;
use Phlix\Console\Store\PhotoRange;
use Phlix\Console\Store\PhotosStore;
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
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Image\Mosaic;
use Phlix\Console\Tests\Support\PromiseHarness;

final class PhotosScreenTest extends TestCase
{
    use PromiseHarness;

    private ?SocketServer $socket = null;

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    private function screenWith(
        FakeTransport $transport,
        ?PosterLoader $posters = null,
        string $base = 'https://srv',
        int $cols = 120,
        int $rows = 40,
    ): PhotosScreen {
        $api = new ApiClient($base, $transport);

        return new PhotosScreen(
            new PhotosStore($api),
            $posters ?? new PosterLoader(Mosaic::halfBlock()),
            $base,
            'lib-photos',
            'Photos',
            cols: $cols,
            rows: $rows,
        );
    }

    /**
     * A PhotoAlbum DTO for direct range feeds. With $thumb set, the album's
     * cover card is fillable (the seam can load its poster); without, coverless.
     */
    private function albumDto(string $id, ?string $thumb = null): PhotoAlbum
    {
        $cover = $thumb === null ? null : new Photo("{$id}-p0", "{$id}.jpg", $thumb, $thumb, null);

        return new PhotoAlbum($id, '2026-06-01', 3, $cover, $cover === null ? [] : [$cover]);
    }

    /**
     * A `/photo/albums` envelope. Each album's cover thumbnail (and its photos'
     * thumbnails) default to $thumb; pass null for a coverless album.
     */
    private function albumsEnvelope(int $count, ?string $thumb = 'https://srv/t.png'): array
    {
        $albums = [];
        for ($i = 0; $i < $count; $i++) {
            $albums[] = $this->album("a{$i}", sprintf('2026-06-%02d', $count - $i), $thumb);
        }

        return ['albums' => $albums];
    }

    private function album(string $id, string $date, ?string $thumb): array
    {
        $photo = [
            'id' => "{$id}-p0",
            'name' => "{$id}.jpg",
            'thumbnail_url' => $thumb,
            'full_url' => $thumb,
        ];

        return [
            'id' => $id,
            'date' => $date,
            'photo_count' => 3,
            'cover_photo' => $thumb === null ? null : $photo,
            'photos' => [$photo],
        ];
    }

    /** Build a screen whose albums have loaded (covers never resolve here — no cover server). */
    private function loadedScreen(int $count = 30): PhotosScreen
    {
        $transport = (new FakeTransport())->json(200, $this->albumsEnvelope($count, null));
        $screen = $this->screenWith($transport);
        $msgs = $this->runBatch($screen->init());
        self::assertInstanceOf(PhotoRangeLoadedMsg::class, $msgs[0]);

        // Feed the albums; the returned cover Cmd is ignored (coverless albums →
        // no covers to load).
        return $screen->update($msgs[0])[0];
    }

    public function testInitFetchesAlbumsWithTheLibraryIdAndBuildsTheGrid(): void
    {
        $transport = (new FakeTransport())->json(200, $this->albumsEnvelope(5, null));
        $screen = $this->screenWith($transport);

        $msgs = $this->runBatch($screen->init());
        self::assertInstanceOf(PhotoRangeLoadedMsg::class, $msgs[0]);
        self::assertCount(5, $msgs[0]->range->albums);
        self::assertStringContainsString('/api/v1/photo/albums?', $transport->requestAt(0)['url']);
        self::assertStringContainsString('library_id=lib-photos', $transport->requestAt(0)['url']);

        [$loaded] = $screen->update($msgs[0]);
        self::assertTrue($loaded->isLoaded());
        self::assertSame(5, $loaded->grid()->total(), 'the grid total is the album count');
    }

    public function testLoadingViewBeforeData(): void
    {
        $view = $this->screenWith(new FakeTransport())->view();

        self::assertStringContainsString('Loading', $view);
        self::assertStringContainsString('Photos', $view);
    }

    public function testLoadingBodyShowsTheShimmerSkeleton(): void
    {
        // The shimmer band's mid glyph (▒) is unique to the Skeleton; at a
        // mid-sweep phase it is on screen in the loading body.
        $view = $this->screenWith(new FakeTransport())->withShimmerPhase(5)->view();

        self::assertStringContainsString('▒', $view, 'the loading body renders the shimmer band');
    }

    public function testTheSkeletonIsGoneOnceLoaded(): void
    {
        $view = $this->loadedScreen(30)->withShimmerPhase(5)->view();

        self::assertStringNotContainsString('▒', $view, 'the shimmer band disappears once the albums are loaded');
        self::assertStringContainsString('30 albums', $view);
    }

    public function testIsLoadingIsTrueBeforeLoadAndFalseAfter(): void
    {
        self::assertTrue($this->screenWith(new FakeTransport())->isLoading(), 'a fresh screen is loading');
        self::assertFalse($this->loadedScreen(30)->isLoading(), 'a populated screen is not loading');
    }

    public function testWithShimmerPhaseAdvancesTheLoadingBody(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        self::assertNotSame(
            $screen->withShimmerPhase(0)->view(),
            $screen->withShimmerPhase(5)->view(),
            'the loading skeleton reflects the shimmer phase',
        );
    }

    public function testAlbumsLoadedPopulatesTheGrid(): void
    {
        $loaded = $this->loadedScreen(30);

        self::assertTrue($loaded->isLoaded());
        self::assertSame(30, $loaded->grid()->total());
        self::assertSame('a0', $loaded->grid()->item(0)?->id);
        self::assertStringContainsString('30 albums', $loaded->view());
        // [review console__screens-021] the first window is one rows×cols
        // screenful plus an overscan row — computed off the grid's own geometry
        // (at 120x40: 7 cols x (2 rows + 1) = 21), replacing the 30 the old
        // rows-only estimate requested by mis-counting terminal rows as cells.
        self::assertCount(
            $loaded->grid()->columns() * ($loaded->grid()->visibleRows() + 1),
            $loaded->albums(),
        );
    }

    public function testTheCardTitleCarriesTheDateAndPhotoCount(): void
    {
        $transport = (new FakeTransport())->json(200, ['albums' => [$this->album('a0', '2026-06-23', null)]]);
        $screen = $this->screenWith($transport);
        $msgs = $this->runBatch($screen->init());
        [$loaded] = $screen->update($msgs[0]);

        self::assertSame('2026-06-23 (3)', $loaded->grid()->item(0)?->title);
    }

    public function testEmptyLibraryRendersNoPhotoAlbums(): void
    {
        $transport = (new FakeTransport())->json(200, ['albums' => []]);
        $screen = $this->screenWith($transport);
        $msgs = $this->runBatch($screen->init());
        [$loaded] = $screen->update($msgs[0]);

        self::assertStringContainsString('No photo albums', $loaded->view());
    }

    /**
     * [S-screens-23 fix1 / review r1 MINOR-2] The empty-albums header must come
     * from the catalog in the active locale — a silent English re-hardcode of
     * the photos.* conversion (parts 2-4 regression class) reddens this pin.
     */
    public function testTheEmptyAlbumsHeaderSpeaksTheActiveLocale(): void
    {
        $transport = (new FakeTransport())->json(200, ['albums' => []]);
        $screen = $this->screenWith($transport);
        $msgs = $this->runBatch($screen->init());
        [$loaded] = $screen->update($msgs[0]);

        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            $view = $loaded->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('Keine Fotoalben', $view, 'in the German locale the empty header renders the catalog label');
        self::assertStringNotContainsString('No photo albums', $view, 'the English literal must not survive into a localized render');
    }

    public function testNavigationMovesTheCursor(): void
    {
        $loaded = $this->loadedScreen(30);

        [$right] = $loaded->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $right->grid()->cursorIndex());

        [$down] = $right->update(new KeyMsg(KeyType::Down));
        self::assertSame(1 + $loaded->grid()->columns(), $down->grid()->cursorIndex());

        [$end] = $down->update(new KeyMsg(KeyType::End));
        self::assertSame(29, $end->grid()->cursorIndex());

        [$home] = $end->update(new KeyMsg(KeyType::Home));
        self::assertSame(0, $home->grid()->cursorIndex());
    }

    public function testNavigationLoadsNewlyVisibleCovers(): void
    {
        // A grid taller than one screen: paging to the bottom must load the covers
        // for the cells now on screen (the thumbnails are known upfront).
        //
        // [S-screens-015] The old markTestSkipped escape ("PosterLoader needs a live
        // cover server") is dead: this file's in-process cover server makes the demand
        // deterministic. Every card's thumbnail points at it, so navigation MUST
        // schedule the fills for the newly visible cells, they MUST resolve, and the
        // cursor cell must end up with a poster — any cover-loading regression on the
        // navigation path reddens this pin (repo no-vacuous-tests law).
        $port = $this->startCoverServer();
        $thumb = "http://127.0.0.1:{$port}/cover.png";
        $loader = new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}");
        $screen = $this->screenWith((new FakeTransport())->pending(), $loader);

        // 30 albums against a two-row viewport: the first window (cells 0..20 at
        // 120x40) lands covered, the last row is off screen until End pages
        // there. The transport never answers — the page is fed directly, so the
        // second cover demand can only come from navigation.
        $cards = [];
        for ($i = 0; $i < 30; $i++) {
            $cards[$i] = $this->albumDto("a{$i}", $thumb);
        }
        [$loaded, $firstWindow] = $screen->update(new PhotoRangeLoadedMsg(new PhotoRange($cards, 30), 0));
        self::assertNotNull($firstWindow, 'premise: the landing page demands covers for its visible cells');
        foreach ($this->runBatch($firstWindow) as $poster) {
            self::assertInstanceOf(GridPosterLoadedMsg::class, $poster);
            [$loaded] = $loaded->update($poster);
        }
        [, $preWindowEnd] = $loaded->grid()->visibleRange(1);
        self::assertLessThan(29, $preWindowEnd, 'premise: the last cell is off screen before the page');
        self::assertTrue($loaded->grid()->item($preWindowEnd)?->hasPoster(), 'premise: the last visible cell is covered');

        [$atEnd, $coverCmd] = $loaded->update(new KeyMsg(KeyType::End));
        self::assertSame(29, $atEnd->grid()->cursorIndex());
        self::assertNotNull($coverCmd, 'paging to the bottom demands cover loads for the newly visible cells');

        $posterMsgs = array_values(array_filter(
            $this->runBatch($coverCmd),
            static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg,
        ));
        self::assertNotEmpty($posterMsgs, 'the demanded covers resolved against the cover server');

        $withCovers = $atEnd;
        foreach ($posterMsgs as $poster) {
            self::assertInstanceOf(GridPosterLoadedMsg::class, $poster);
            self::assertGreaterThan($preWindowEnd, $poster->index, 'navigation queues only the newly visible cells');
            [$withCovers] = $withCovers->update($poster);
        }

        self::assertTrue($withCovers->grid()->item(29)?->hasPoster(), 'the cursor cell ends up with its cover');
    }

    public function testEnterOpensTheFocusedAlbum(): void
    {
        $loaded = $this->loadedScreen(30);

        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenPhotoAlbumMsg::class, $msg);
        self::assertInstanceOf(PhotoAlbum::class, $msg->album);
        self::assertSame('a0', $msg->album->id, 'the cursor album is carried');
    }

    public function testEnterCarriesTheCursorAlbumAfterMoving(): void
    {
        $loaded = $this->loadedScreen(30);
        [$right] = $loaded->update(new KeyMsg(KeyType::Right));

        [, $cmd] = $right->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenPhotoAlbumMsg::class, $msg);
        self::assertSame('a1', $msg->album->id);
    }

    public function testEnterOnAnEmptyLibraryIsANoOp(): void
    {
        $transport = (new FakeTransport())->json(200, ['albums' => []]);
        $screen = $this->screenWith($transport);
        $msgs = $this->runBatch($screen->init());
        [$loaded] = $screen->update($msgs[0]);

        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd, 'no album opens when the library is empty');
    }

    public function testEnterBeforeAlbumsLoadIsANoOp(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd, 'no album opens before the albums have loaded');
    }

    public function testEscEmitsNavigateBack(): void
    {
        [, $cmd] = $this->loadedScreen(30)->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
    }

    public function testInitAuthFailureProducesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $msgs = $this->runBatch($this->screenWith($transport)->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msgs[0]);
    }

    public function testInitFailureProducesPhotosFailed(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('boom'));
        $msgs = $this->runBatch($this->screenWith($transport)->init());

        self::assertInstanceOf(PhotosFailedMsg::class, $msgs[0]);
    }

    public function testPhotosFailedShowsTheErrorBody(): void
    {
        [$next] = $this->screenWith(new FakeTransport())->update(new PhotosFailedMsg('Could not load this library.'));

        self::assertStringContainsString('Could not load this library.', $next->view());
        self::assertStringContainsString('Could not load this library.', (string) $next->error());
    }

    // ---- load-more failure model [review console__screens-020] ----------

    /**
     * Load two albums against a huge total, scroll the cursor out of the
     * loaded window (arming a page fetch over a pending transport), then fail
     * that page: returns [armed-screen, failed-window, partial-state].
     *
     * @return array{PhotosScreen, array{0:int,1:int}, PhotosScreen}
     */
    private function partialPhotosState(): array
    {
        $a0 = new PhotoAlbum('a0', '2026-06-01', 3, null, []);
        $a1 = new PhotoAlbum('a1', '2026-06-02', 3, null, []);
        $screen = $this->screenWith((new FakeTransport())->pending());

        [$loaded] = $screen->update(new PhotoRangeLoadedMsg(new PhotoRange([0 => $a0, 1 => $a1], 5000), 0));
        [$stepped] = $loaded->update(new KeyMsg(KeyType::Right));
        [$armed, $fetchCmd] = $stepped->update(new KeyMsg(KeyType::Right));
        self::assertNotNull($fetchCmd, 'scrolling past the loaded window arms a page fetch');
        $failedWindow = $armed->requestedRange();

        [$partial] = $armed->update(new PhotosFailedMsg('Could not load more albums.'));

        return [$armed, $failedWindow, $partial];
    }

    public function testScrollFailureKeepsTheGridAndDisclosesTheHole(): void
    {
        [, $failedWindow, $partial] = $this->partialPhotosState();

        self::assertNull($partial->error(), 'a load-more failure never becomes the whole-frame error');
        self::assertTrue($partial->isLoaded());

        $view = $partial->view();
        self::assertStringContainsString('5000 albums', $view, 'the loaded count line is kept, not an error frame');
        self::assertStringNotContainsString('r  retry', $view, 'the whole-frame error hint never shows here');
        self::assertStringContainsString('Could not load more albums.', $view);
        self::assertStringContainsString('press r to retry', $view);

        self::assertSame('Could not load more albums.', $partial->partialError());
        self::assertSame($failedWindow, $partial->retryWindow(), 'the failed window is queued for r');
        self::assertSame([0, 1], $partial->requestedRange(), 'the dedup window rewinds over the hole');
    }

    public function testBareRRefetchesTheFailedWindowAndClearsTheDisclosure(): void
    {
        [, $failedWindow, $partial] = $this->partialPhotosState();

        [$retried, $cmd] = $partial->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNotNull($cmd, "'r' re-issues exactly the failed window");
        self::assertNull($retried->partialError(), 'the disclosure clears at dispatch');
        self::assertNull($retried->retryWindow());
        self::assertSame($failedWindow, $retried->requestedRange());
        self::assertStringNotContainsString('press r to retry', $retried->view());
    }

    public function testWholeFrameErrorPublishesRetryAndBareRReissues(): void
    {
        [$errored] = $this->screenWith(new FakeTransport())->update(new PhotosFailedMsg('boom'));

        $view = $errored->view();
        self::assertStringContainsString('r  retry', $view);
        self::assertStringContainsString('Press r to retry.', $view);

        [$retried, $cmd] = $errored->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotNull($cmd);
        self::assertNull($retried->error());
        self::assertTrue($retried->isLoading(), 'the retry re-runs the first window from scratch');
    }

    public function testRetryArmsIgnoreModifierChords(): void
    {
        [, , $partial] = $this->partialPhotosState();
        [$errored] = $this->screenWith(new FakeTransport())->update(new PhotosFailedMsg('boom'));

        foreach ([['ctrl', ['ctrl' => true]], ['alt', ['alt' => true]]] as [$name, $flags]) {
            [$kept, $cmd] = $partial->update(new KeyMsg(KeyType::Char, 'r', ...$flags));
            self::assertNull($cmd, "{$name}-r must not fire the hole retry");
            self::assertSame($partial, $kept);

            [$still, $cmd] = $errored->update(new KeyMsg(KeyType::Char, 'r', ...$flags));
            self::assertNull($cmd, "{$name}-r must not fire the whole-frame retry");
            self::assertSame($errored, $still);
        }
    }

    public function testHealthyGridIgnoresBareR(): void
    {
        [$same, $cmd] = $this->loadedScreen(30)->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd, "'r' is inert while no failure is on screen");
    }

    public function testResizeReflowsTheGridAndKeepsRendering(): void
    {
        $loaded = $this->loadedScreen(30);

        [$resized] = $loaded->update(new WindowSizeMsg(80, 24));

        self::assertInstanceOf(PhotosScreen::class, $resized);
        self::assertIsString($resized->view());
        self::assertLessThan($loaded->grid()->columns(), $resized->grid()->columns(), 'narrower viewport → fewer columns');
    }

    public function testGridPosterLoadedAttachesCover(): void
    {
        $loaded = $this->loadedScreen(30);
        self::assertFalse($loaded->grid()->item(0)?->hasPoster());

        [$next] = $loaded->update(new GridPosterLoadedMsg(0, "▀▀▀\n▄▄▄", 0));

        self::assertTrue($next->grid()->item(0)?->hasPoster());
    }

    public function testGridPosterForUnknownCellIsIgnored(): void
    {
        $loaded = $this->loadedScreen(30);

        [$next] = $loaded->update(new GridPosterLoadedMsg(9999, 'X', 0));

        self::assertSame($loaded->grid()->total(), $next->grid()->total());
    }

    public function testUnhandledKeyAndMessageAreNoOps(): void
    {
        $loaded = $this->loadedScreen(30);

        [$afterKey, $keyCmd] = $loaded->update(new KeyMsg(KeyType::Tab));
        self::assertSame($loaded, $afterKey);
        self::assertNull($keyCmd);

        [$afterMsg, $msgCmd] = $loaded->update(new SessionExpiredMsg('ignored here'));
        self::assertSame($loaded, $afterMsg);
        self::assertNull($msgCmd);
    }

    public function testBreadcrumbLabelIsTheLibraryName(): void
    {
        self::assertSame('Photos', $this->loadedScreen(30)->crumbLabel());

        $view = $this->loadedScreen(30)->withCrumbs(['Home', 'Photos'])->view();
        self::assertStringContainsString('Photos', $view);
    }

    public function testNameAccessorReturnsTheLibraryName(): void
    {
        self::assertSame('Photos', $this->loadedScreen(30)->name());
    }

    // ---- direct covers (thumbnail known upfront) -----------------------

    public function testAlbumCoverLoadsFromTheSignedThumbnailDirectly(): void
    {
        // One album whose cover thumbnail is the test cover server: the albums
        // load → the returned cover Cmd renders the thumbnail to ANSI directly
        // (no detail fetch) → a GridPosterLoadedMsg attaches it to the cell.
        $port = $this->startCoverServer();
        $transport = (new FakeTransport())
            ->json(200, ['albums' => [$this->album('a0', '2026-06-23', "http://127.0.0.1:{$port}/cover.png")]]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}"));

        $msgs = $this->runBatch($screen->init());
        [$loaded, $coverCmd] = $screen->update($msgs[0]);
        self::assertInstanceOf(\Closure::class, $coverCmd, 'a visible album with a cover triggers a cover load');
        self::assertFalse($loaded->grid()->item(0)?->hasPoster());

        $posterMsgs = array_filter($this->runBatch($coverCmd), static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg);
        self::assertNotEmpty($posterMsgs, 'the cover resolved to a GridPosterLoadedMsg');
        $poster = array_values($posterMsgs)[0];
        self::assertInstanceOf(GridPosterLoadedMsg::class, $poster);
        self::assertSame(0, $poster->index);
        self::assertNotSame('', $poster->marker);

        [$withCover] = $loaded->update($poster);
        self::assertTrue($withCover->grid()->item(0)?->hasPoster());
    }

    public function testAlbumCoverResolvesARelativeThumbnailAgainstTheBase(): void
    {
        // The signed thumbnail is a relative path; it is resolved against the base
        // (here the base IS the test cover server) before rendering.
        $port = $this->startCoverServer();
        $base = "http://127.0.0.1:{$port}";
        $transport = (new FakeTransport())->json(200, ['albums' => [$this->album('a0', '2026-06-23', '/cover.png')]]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => $base), $base);

        $msgs = $this->runBatch($screen->init());
        [, $coverCmd] = $screen->update($msgs[0]);

        $posterMsgs = array_filter($this->runBatch($coverCmd), static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg);
        self::assertNotEmpty($posterMsgs, 'a relative thumbnail resolved against the base and rendered');
    }

    public function testAlbumWithNoCoverYieldsNoPoster(): void
    {
        // An album with a null cover thumbnail → no cover load (the card is
        // skipped) and the cell keeps its placeholder.
        $transport = (new FakeTransport())->json(200, ['albums' => [$this->album('a0', '2026-06-23', null)]]);
        $screen = $this->screenWith($transport);

        $msgs = $this->runBatch($screen->init());
        [$loaded, $coverCmd] = $screen->update($msgs[0]);

        self::assertNull($coverCmd, 'a coverless album triggers no cover load');
        self::assertFalse($loaded->grid()->item(0)?->hasPoster(), 'the cell keeps its placeholder');
    }

    /**
     * An empty cover thumbnail URL is the ONLY case skipped by loadVisibleCovers: after
     * resolveUrl it stays empty, so no cover load Cmd is scheduled (a crash-free
     * skip — no "URL scheme unknown" from the loader).
     */
    public function testEmptyStringCoverThumbnailIsSkippedAndDoesNotCrash(): void
    {
        self::assertSame(0, $this->scheduledPosterLoads($this->coverCmdFor('')), 'an empty cover thumbnail schedules no cover load');
    }

    /**
     * A relative URL (no scheme, e.g. /cover.jpg) is resolved against the base
     * (baseUrl + path) and IS scheduled for load — it is NOT dropped.
     */
    public function testRelativeUrlCoverIsResolvedAgainstBase(): void
    {
        self::assertSame(1, $this->scheduledPosterLoads($this->coverCmdFor('/cover.jpg')), 'a relative cover thumbnail is base-prefixed and a load is scheduled');
    }

    /**
     * A scheme-less string (e.g. not-a-valid-url) is treated as a relative path:
     * resolveUrl prefixes the base, so the resolved URL is http(s) and a cover load
     * IS scheduled against the base (it is not silently dropped).
     */
    public function testMalformedUrlCoverIsResolvedAgainstBase(): void
    {
        self::assertSame(1, $this->scheduledPosterLoads($this->coverCmdFor('not-a-valid-url')), 'a scheme-less cover thumbnail is base-prefixed and a load is scheduled');
    }

    /**
     * A non-http(s) scheme (e.g. ftp://…) does not match the absolute-URL guard,
     * so resolveUrl treats it as a relative path and prefixes the base; the
     * resolved URL is http(s) and a cover load IS scheduled against the base.
     */
    public function testNonHttpSchemeCoverIsResolvedAgainstBase(): void
    {
        self::assertSame(1, $this->scheduledPosterLoads($this->coverCmdFor('ftp://cdn.example.com/file.jpg')), 'a non-http(s) cover thumbnail is base-prefixed and a load is scheduled');
    }

    /** Build a one-album screen and return the cover-load Cmd its albums-loaded update schedules (null if none). */
    private function coverCmdFor(string $thumb, string $base = 'https://srv'): ?\Closure
    {
        $transport = (new FakeTransport())->json(200, ['albums' => [$this->album('a0', '2026-06-23', $thumb)]]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock()), $base);
        $msgs = $this->runBatch($screen->init());

        return $screen->update($msgs[0])[1];
    }

    /** Count the cover-load Cmds a (possibly null) batch schedules, without running them. */
    private function scheduledPosterLoads(?\Closure $cmd): int
    {
        if ($cmd === null) {
            return 0;
        }
        $result = $cmd();

        return $result instanceof BatchMsg ? count($result->cmds) : 1;
    }

    public function testBrokenCoverIsSwallowed(): void
    {
        // The thumbnail points at a path the cover server 404s → the render fails
        // and is swallowed best-effort (no poster, no crash, placeholder kept).
        $port = $this->startCoverServer();
        $transport = (new FakeTransport())
            ->json(200, ['albums' => [$this->album('a0', '2026-06-23', "http://127.0.0.1:{$port}/nope.png")]]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock()));

        $msgs = $this->runBatch($screen->init());
        [$loaded, $coverCmd] = $screen->update($msgs[0]);

        $posterMsgs = array_filter($this->runBatch($coverCmd), static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg);
        self::assertEmpty($posterMsgs, 'a broken cover yields no poster');
        self::assertFalse($loaded->grid()->item(0)?->hasPoster());
    }

    // ---- grid window discipline [review console__screens-009/021] ------

    public function testCursorSurvivesAPageLanding(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());
        [$loaded] = $screen->update(new PhotoRangeLoadedMsg(
            new PhotoRange([0 => $this->albumDto('a0'), 1 => $this->albumDto('a1')], 5000),
            0,
        ));
        [$atOne] = $loaded->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $atOne->grid()->cursorIndex());

        [$afterPage] = $atOne->update(new PhotoRangeLoadedMsg(
            new PhotoRange([40 => $this->albumDto('a40'), 41 => $this->albumDto('a41')], 5000),
            0,
        ));

        self::assertSame(1, $afterPage->grid()->cursorIndex(), 'a later page never drops the cursor to the top');
        [, $enter] = $afterPage->update(new KeyMsg(KeyType::Enter));
        $msg = $enter?->__invoke();
        self::assertInstanceOf(OpenPhotoAlbumMsg::class, $msg, 'pointer and highlight still agree after the landing');
        self::assertSame('a1', $msg->album->id);
    }

    public function testLaterPageKeepsLoadedCardsAndStampsNoPlaceholders(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());
        [$loaded] = $screen->update(new PhotoRangeLoadedMsg(
            new PhotoRange([0 => $this->albumDto('a0'), 1 => $this->albumDto('a1')], 5000),
            0,
        ));
        $card0 = $loaded->grid()->item(0);
        self::assertNotNull($card0);

        [$afterPage] = $loaded->update(new PhotoRangeLoadedMsg(
            new PhotoRange([40 => $this->albumDto('a40'), 41 => $this->albumDto('a41')], 5000),
            0,
        ));

        self::assertSame(
            $card0,
            $afterPage->grid()->item(0),
            'loaded cards survive a later page untouched (no rebuild)',
        );
        self::assertNull(
            $afterPage->grid()->item(300),
            'unloaded slots stay seam skeletons — no placeholder cards are stamped',
        );
        self::assertSame(5000, $afterPage->grid()->total(), 'the landing page still carries the total forward');
    }

    public function testLaterPageDoesNotReQueueLoadedCovers(): void
    {
        // Counter spy: how many cover loads a page landing (re)schedules. The
        // old full rebuild blanked every card, so each page re-queued the
        // visible covers for another decode; the withTotal window must schedule
        // zero once the visible art is already attached.
        $screen = $this->screenWith((new FakeTransport())->pending());
        $withCovers = [0 => $this->albumDto('a0', 'https://srv/t.png'), 1 => $this->albumDto('a1', 'https://srv/t.png')];
        [$loaded] = $screen->update(new PhotoRangeLoadedMsg(new PhotoRange($withCovers, 5000), 0));
        [$posted] = $loaded->update(new GridPosterLoadedMsg(0, '▀▀▀', 0));
        [$posted] = $posted->update(new GridPosterLoadedMsg(1, '▄▄▄', 0));
        self::assertTrue($posted->grid()->item(0)?->hasPoster());

        [, $coverCmd] = $posted->update(new PhotoRangeLoadedMsg(
            new PhotoRange([40 => $this->albumDto('a40'), 41 => $this->albumDto('a41')], 5000),
            0,
        ));

        self::assertSame(
            0,
            $this->scheduledPosterLoads($coverCmd),
            'a page landing schedules no re-decode of loaded covers',
        );
    }

    public function testEnterOnUnloadedSlotFetchesItsWindow(): void
    {
        $transport = (new FakeTransport())->json(200, $this->albumsEnvelope(5, null));
        $screen = $this->screenWith($transport);
        // Land a SPARSE page: index 1 missing although the dedup window covers
        // it — the cursor can walk onto the hole without arming any fetch.
        [$loaded] = $screen->update(new PhotoRangeLoadedMsg(
            new PhotoRange([0 => $this->albumDto('a0'), 2 => $this->albumDto('a2')], 5),
            0,
        ));
        [$atHole] = $loaded->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $atHole->grid()->cursorIndex());
        self::assertArrayNotHasKey(1, $atHole->albums(), 'the cursor sits on an unloaded slot');

        [, $cmd] = $atHole->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd, 'Enter on a skeleton slot re-issues its window instead of vanishing');

        $msgs = $this->runBatch($cmd);
        self::assertInstanceOf(PhotoRangeLoadedMsg::class, $msgs[0]);
        [$filled] = $atHole->update($msgs[0]);
        [, $enter] = $filled->update(new KeyMsg(KeyType::Enter));
        $msg = $enter?->__invoke();
        self::assertInstanceOf(OpenPhotoAlbumMsg::class, $msg, 'once the window lands, Enter opens the cursor album');
        self::assertSame('a1', $msg->album->id);
    }

    public function testInitialWindowCoversARowByColumnScreenful(): void
    {
        // The screens-021 geometry: a tall, wide terminal where the old
        // rows-only estimate under-covered the grid. The first window must
        // span at least one full rows×cols screenful of cells.
        $screen = $this->screenWith((new FakeTransport())->pending(), cols: 240, rows: 96);
        $grid = $screen->grid();
        self::assertGreaterThanOrEqual(2, $grid->columns(), 'premise: a multi-column grid');
        self::assertGreaterThanOrEqual(2, $grid->visibleRows(), 'premise: a multi-row screen');

        [$start, $end] = $screen->requestedRange();

        self::assertSame(0, $start);
        self::assertGreaterThanOrEqual(
            $grid->columns() * $grid->visibleRows(),
            $end + 1,
            'the first window covers at least one full rows×cols screenful of cards',
        );
    }

    // ---- image-layer release (screens-015) ------------------------------

    public function testWindowChangeReleasesOffWindowImagePlacements(): void
    {
        // The prune law: a cursor move releases the shared-layer placements whose
        // cards left the visible window; the keep-set is the visible cards' digests.
        $port = $this->startCoverServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $transport = (new FakeTransport())->json(200, $this->albumsEnvelope(30, null));
        $screen = $this->screenWith($transport, $loader);
        [$screen] = $screen->update($this->runBatch($screen->init())[0]);

        // Hand-drive two landed covers so their digests are known. The same bytes
        // at different cell footprints render to distinct images (dedupe keys on
        // bytes), giving two independently releasable placements. The far card is
        // the last materialized slot (20) — indices past the loaded window are
        // skeletons with no card to attach.
        $near = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        $far = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 16, 10));
        self::assertNotNull($near->imageId);
        self::assertNotNull($far->imageId);

        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $near->marker, 0, $near->imageId, $near->digest));
        self::assertArrayHasKey($near->imageId, $loader->imageLayer(), 'the cursor-cell placement is live');
        [$screen] = $screen->update(new GridPosterLoadedMsg(20, $far->marker, 0, $far->imageId, $far->digest));
        self::assertArrayHasKey($far->imageId, $loader->imageLayer(), 'the tail-cell placement is live');

        [$end] = $screen->update(new KeyMsg(KeyType::End));
        self::assertSame(29, $end->grid()->cursorIndex());

        self::assertArrayNotHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the home-cell placement left the window and was released',
        );
        self::assertArrayHasKey(
            $far->imageId,
            $loader->imageLayer(),
            'the in-window placement stays pinned by its card inside the overscan window',
        );
    }

    // ---- async Cmd runners (mirror BooksScreenTest) --------------------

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
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
    }

    private function startCoverServer(): int
    {
        $img = imagecreatetruecolor(8, 12);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 70, 120, 180));
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        $server = new HttpServer(static function (ServerRequestInterface $r) use ($png): Response {
            // A 404 path lets a "broken cover" test exercise the best-effort swallow.
            return str_contains((string) $r->getUri()->getPath(), 'nope')
                ? new Response(404, [], 'not found')
                : new Response(200, ['Content-Type' => 'image/png'], $png);
        });
        $this->socket = new SocketServer('127.0.0.1:0');
        $server->listen($this->socket);

        return (int) parse_url((string) $this->socket->getAddress(), PHP_URL_PORT);
    }

    /**
     * [phlix-console-client__screens::S-screens-003] The album grid's eviction
     * pair runs on every grid move: after paging ten windows into a long album
     * list the item map is pruned to the overscan window (its digest keyset
     * follows — pinned at the planner in GridSweepTest). The $albums data map
     * deliberately keeps its entries: it is the Enter/fetch bookkeeping, not
     * the grid's render surface.
     */
    public function testPagingEvictsTheItemMapToTheVisibleWindow(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());
        [$start, $end] = $screen->grid()->visibleRange(\Phlix\Console\Screen\GridSweep::OVERSCAN);
        $first = [];
        for ($i = $start; $i <= $end; $i++) {
            $first[$i] = $this->albumDto("a{$i}");
        }
        [$screen] = $screen->update(new PhotoRangeLoadedMsg(new PhotoRange($first, 2000), 0));

        for ($page = 0; $page < 10; $page++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::PageDown));
            [$start, $end] = $screen->grid()->visibleRange(\Phlix\Console\Screen\GridSweep::OVERSCAN);
            $albums = [];
            for ($i = $start; $i <= $end; $i++) {
                $albums[$i] = $this->albumDto("a{$i}");
            }
            [$screen] = $screen->update(new PhotoRangeLoadedMsg(new PhotoRange($albums, 2000), 0));
        }

        [$start, $end] = $screen->grid()->visibleRange(\Phlix\Console\Screen\GridSweep::OVERSCAN);
        $span = $end - $start + 1;

        self::assertGreaterThan($span, $end, 'the burst paged far from the start, so the bound is real');
        self::assertLessThanOrEqual($span, $screen->grid()->loadedCount(), 'after 10 pages the item map is pruned to the overscan window');
        self::assertNull($screen->grid()->item(0), 'the page-0 card is evicted, not carried forever');
    }
}
