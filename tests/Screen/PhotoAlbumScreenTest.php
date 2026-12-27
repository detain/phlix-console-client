<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenPhotoMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\GridSweep;
use Phlix\Console\Screen\PhotoAlbumScreen;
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

final class PhotoAlbumScreenTest extends TestCase
{
    use PromiseHarness;

    private ?SocketServer $socket = null;

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    private function album(int $photoCount, ?string $thumb = 'https://srv/t.png', string $date = '2026-06-23'): PhotoAlbum
    {
        $photos = [];
        for ($i = 0; $i < $photoCount; $i++) {
            $photos[] = [
                'id' => "p{$i}",
                'name' => "p{$i}.jpg",
                'thumbnail_url' => $thumb,
                'full_url' => $thumb,
            ];
        }

        return PhotoAlbum::fromArray([
            'id' => 'a0',
            'date' => $date,
            'photo_count' => $photoCount,
            'photos' => $photos,
        ]);
    }

    private function screen(PhotoAlbum $album, ?PosterLoader $posters = null, string $base = 'https://srv'): PhotoAlbumScreen
    {
        return new PhotoAlbumScreen(
            $album,
            $posters ?? new PosterLoader(Mosaic::halfBlock()),
            $base,
            cols: 120,
            rows: 40,
        );
    }

    public function testCtorBuildsTheGridFromTheAlbumPhotos(): void
    {
        $screen = $this->screen($this->album(12, null));

        self::assertSame(12, $screen->grid()->total(), 'the grid total is the photo count');
        self::assertSame('p0', $screen->grid()->item(0)?->id);
        self::assertSame('p0.jpg', $screen->grid()->item(0)?->title);
    }

    public function testInitLoadsTheVisibleThumbnailsDirectly(): void
    {
        // The album carries signed thumbnails → init renders the visible ones
        // directly (no data fetch) → GridPosterLoadedMsgs.
        $port = $this->startCoverServer();
        $screen = $this->screen($this->album(3, "http://127.0.0.1:{$port}/cover.png"), new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}"));

        $cmd = $screen->init();
        self::assertInstanceOf(\Closure::class, $cmd, 'init loads the visible thumbnails');

        $posterMsgs = array_filter($this->runBatch($cmd), static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg);
        self::assertNotEmpty($posterMsgs, 'the visible thumbnails resolved');
        $poster = array_values($posterMsgs)[0];
        self::assertInstanceOf(GridPosterLoadedMsg::class, $poster);

        [$withThumb] = $screen->update($poster);
        self::assertTrue($withThumb->grid()->item($poster->index)?->hasPoster());
    }

    public function testInitResolvesARelativeThumbnailAgainstTheBase(): void
    {
        $port = $this->startCoverServer();
        $base = "http://127.0.0.1:{$port}";
        $screen = $this->screen($this->album(1, '/cover.png'), new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => $base), $base);

        $posterMsgs = array_filter($this->runBatch($screen->init()), static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg);
        self::assertNotEmpty($posterMsgs, 'a relative thumbnail resolved against the base and rendered');
    }

    public function testInitWithNoThumbnailsLoadsNothing(): void
    {
        // Photos with null thumbnails → no thumbnail load, cells keep placeholders.
        $screen = $this->screen($this->album(3, null));

        self::assertNull($screen->init(), 'no thumbnails to load');
        self::assertFalse($screen->grid()->item(0)?->hasPoster());
    }

    /**
     * An empty thumbnail URL is the ONLY case skipped by loadVisibleCovers: after
     * resolveUrl it stays empty, so no load Cmd is scheduled (a crash-free skip —
     * no "URL scheme unknown" from the loader).
     */
    public function testEmptyStringThumbnailUrlIsSkippedAndDoesNotCrash(): void
    {
        self::assertSame(0, $this->scheduledPosterLoads($this->thumbCmdFor('')), 'an empty thumbnail_url schedules no poster load');
    }

    /**
     * A relative URL (no scheme, e.g. /thumbnail.jpg) is resolved against the base
     * (baseUrl + path) and IS scheduled for load — it is NOT dropped.
     */
    public function testRelativeUrlThumbnailIsResolvedAgainstBase(): void
    {
        self::assertSame(1, $this->scheduledPosterLoads($this->thumbCmdFor('/thumbnail.jpg')), 'a relative thumbnail_url is base-prefixed and a load is scheduled');
    }

    /**
     * A scheme-less string (e.g. not-a-valid-url) is treated as a relative path:
     * resolveUrl prefixes the base, so the resolved URL is http(s) and a load IS
     * scheduled against the base (it is not silently dropped).
     */
    public function testMalformedUrlThumbnailIsResolvedAgainstBase(): void
    {
        self::assertSame(1, $this->scheduledPosterLoads($this->thumbCmdFor('not-a-valid-url')), 'a scheme-less thumbnail_url is base-prefixed and a load is scheduled');
    }

    /**
     * A non-http(s) scheme (e.g. ftp://…) does not match the absolute-URL guard,
     * so resolveUrl treats it as a relative path and prefixes the base; the
     * resolved URL is http(s) and a load IS scheduled against the base.
     */
    public function testNonHttpSchemeThumbnailIsResolvedAgainstBase(): void
    {
        self::assertSame(1, $this->scheduledPosterLoads($this->thumbCmdFor('ftp://cdn.example.com/file.jpg')), 'a non-http(s) thumbnail_url is base-prefixed and a load is scheduled');
    }

    /** Build a one-photo album and return the poster-load Cmd its init schedules (null if none). */
    private function thumbCmdFor(string $thumb, string $base = 'https://srv'): ?\Closure
    {
        $album = PhotoAlbum::fromArray([
            'id' => 'a0',
            'date' => '2026-06-23',
            'photo_count' => 1,
            'photos' => [
                ['id' => 'p0', 'name' => 'p0.jpg', 'thumbnail_url' => $thumb, 'full_url' => $thumb],
            ],
        ]);

        return $this->screen($album, new PosterLoader(Mosaic::halfBlock()), $base)->init();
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

    public function testBrokenThumbnailIsSwallowed(): void
    {
        $port = $this->startCoverServer();
        $screen = $this->screen($this->album(1, "http://127.0.0.1:{$port}/nope.png"), new PosterLoader(Mosaic::halfBlock()));

        $posterMsgs = array_filter($this->runBatch($screen->init()), static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg);
        self::assertEmpty($posterMsgs, 'a broken thumbnail yields no poster');
        self::assertFalse($screen->grid()->item(0)?->hasPoster());
    }

    public function testRendersThePhotoCountHeader(): void
    {
        $view = $this->screen($this->album(12, null))->view();

        self::assertStringContainsString('12 photos', $view);
        self::assertStringContainsString('2026-06-23', $view, 'the album date titles the frame');
    }

    public function testEmptyAlbumRendersNoPhotos(): void
    {
        $view = $this->screen($this->album(0))->view();

        self::assertStringContainsString('No photos', $view);
    }

    /**
     * [phlix-console-screens-051] Every cursor key ran a full
     * releaseAllExcept() pass, so a burst of ←→ churned the image layer even when
     * the overscan keep-set never changed — the loader turnover finding -053
     * measured. The release now runs only when the keep-set changed since the
     * last sweep: two cursor moves that settle on the same window pay one pass,
     * while a jump that shifts the window still releases the scrolled-out art.
     */
    public function testUnchangedKeepSetSkipsTheReleasePass(): void
    {
        $port = $this->startCoverServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        // 300 photos over a 7-column viewport: the grid scrolls, so End leaves
        // row 0's window. (A small album fits one screen and its keep-set never
        // changes at all — nothing for this test to pin.)
        $screen = $this->screen($this->album(300, "http://127.0.0.1:{$port}/cover.png"), $loader);

        $cover = $this->hAwait($loader->load("http://127.0.0.1:{$port}/cover.png", 14, 9));
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $cover->marker, 0, $cover->imageId, $cover->digest));
        self::assertArrayHasKey($cover->imageId, $loader->imageLayer(), 'the fed thumbnail is live');

        $sweepsBefore = PosterLoader::releaseSweepCount();

        [$right] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $right->grid()->cursorIndex(), 'the cursor still moves');

        // ← back to index 0: the overscan window is unchanged, so no second pass.
        [$left] = $right->update(new KeyMsg(KeyType::Left));
        self::assertSame(0, $left->grid()->cursorIndex());
        self::assertSame(
            $sweepsBefore + 1,
            PosterLoader::releaseSweepCount(),
            'two cursor moves inside one settled window pay a single release pass',
        );

        // End jumps far outside the window: the keep-set changed, so it releases.
        [$end] = $left->update(new KeyMsg(KeyType::End));
        self::assertSame(299, $end->grid()->cursorIndex());
        self::assertSame(
            $sweepsBefore + 2,
            PosterLoader::releaseSweepCount(),
            'a window-shifting move still runs the release',
        );
        self::assertArrayNotHasKey(
            $cover->imageId,
            $loader->imageLayer(),
            'the scrolled-out thumbnail is released on the changed keep-set',
        );
    }

    public function testNavigationMovesTheCursor(): void
    {
        $screen = $this->screen($this->album(30, null));

        [$right] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $right->grid()->cursorIndex());

        [$end] = $right->update(new KeyMsg(KeyType::End));
        self::assertSame(29, $end->grid()->cursorIndex());

        [$home] = $end->update(new KeyMsg(KeyType::Home));
        self::assertSame(0, $home->grid()->cursorIndex());
    }

    public function testEnterEmitsOpenPhotoForTheCursorPhoto(): void
    {
        $album = $this->album(12, null);
        $screen = $this->screen($album);

        // Move the cursor first, so the emitted index is the cursor's, not 0.
        [$moved] = $screen->update(new KeyMsg(KeyType::Right));
        [, $cmd] = $moved->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenPhotoMsg::class, $msg);
        self::assertSame($album, $msg->album, 'the whole album is carried');
        self::assertSame(1, $msg->index, 'the cursor index is carried');
    }

    public function testEnterOnAnEmptyAlbumIsANoOp(): void
    {
        $screen = $this->screen($this->album(0));

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertSame($screen, $same);
        self::assertNull($cmd, 'no viewer opens when the album is empty');
    }

    public function testEscEmitsNavigateBack(): void
    {
        [, $cmd] = $this->screen($this->album(12, null))->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
    }

    public function testResizeReflowsTheGridAndKeepsRendering(): void
    {
        $screen = $this->screen($this->album(30, null));

        [$resized] = $screen->update(new WindowSizeMsg(80, 24));

        self::assertInstanceOf(PhotoAlbumScreen::class, $resized);
        self::assertIsString($resized->view());
        self::assertLessThan($screen->grid()->columns(), $resized->grid()->columns(), 'narrower viewport → fewer columns');
    }

    public function testGridPosterLoadedAttachesThumbnail(): void
    {
        $screen = $this->screen($this->album(12, null));
        self::assertFalse($screen->grid()->item(0)?->hasPoster());

        [$next] = $screen->update(new GridPosterLoadedMsg(0, "▀▀▀\n▄▄▄", 0));

        self::assertTrue($next->grid()->item(0)?->hasPoster());
    }

    public function testGridPosterForUnknownCellIsIgnored(): void
    {
        $screen = $this->screen($this->album(12, null));

        [$next] = $screen->update(new GridPosterLoadedMsg(9999, 'X', 0));

        self::assertSame($screen->grid()->total(), $next->grid()->total());
    }

    public function testUnhandledKeyAndMessageAreNoOps(): void
    {
        $screen = $this->screen($this->album(12, null));

        [$afterKey, $keyCmd] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertSame($screen, $afterKey);
        self::assertNull($keyCmd);

        [$afterMsg, $msgCmd] = $screen->update(new SessionExpiredMsg('ignored here'));
        self::assertSame($screen, $afterMsg);
        self::assertNull($msgCmd);
    }

    public function testBreadcrumbLabelIsTheAlbumDate(): void
    {
        self::assertSame('2026-06-23', $this->screen($this->album(12, null))->crumbLabel());

        $view = $this->screen($this->album(12, null))->withCrumbs(['Home', 'Photos', '2026-06-23'])->view();
        self::assertStringContainsString('2026-06-23', $view);
    }

    public function testAlbumAccessorReturnsTheAlbum(): void
    {
        $album = $this->album(12, null);

        self::assertSame($album, $this->screen($album)->album());
    }

    // ---- lazy per-window card construction [phlix-console-screens-021] ----

    /**
     * [phlix-console-client__screens::S-screens-019] The constructor used to run
     * the card factory over EVERY photo, so opening a large album paid a
     * construction cost proportional to its length before the first frame — the
     * grid's sparse map was defeated by the wholesale pre-splice. Cards are now
     * built only for the initial window: every cell the first frame can see
     * (the overscan window) is built, and the first index beyond it is still a
     * skeleton the seam renders on its own.
     */
    public function testCtorBuildsCardsOnlyForTheInitialWindow(): void
    {
        $grid = $this->screen($this->album(300, null))->grid();

        [$start, $end] = $grid->visibleRange(GridSweep::OVERSCAN);
        self::assertSame(0, $start, 'the album opens at the top');
        for ($i = $start; $i <= $end; $i++) {
            self::assertNotNull($grid->item($i), "the initial window's cell {$i} is built");
        }

        self::assertSame(300, $grid->total(), 'the length is known without building it');
        self::assertSame(
            $end - $start + 1,
            $grid->loadedCount(),
            'exactly the initial window is built — not one card more',
        );
        self::assertNull($grid->item($end + 1), 'the first cell outside the window stays a skeleton');
    }

    /**
     * The acceptance law stated directly: first paint is independent of album
     * length. A ten-times-longer album constructs the same number of cards.
     */
    public function testFirstPaintIsIndependentOfAlbumLength(): void
    {
        $small = $this->screen($this->album(300, null))->grid();
        $large = $this->screen($this->album(3000, null))->grid();

        self::assertSame(
            $small->loadedCount(),
            $large->loadedCount(),
            'a 10x longer album builds no extra cards before the first frame',
        );
        self::assertSame(3000, $large->total(), 'the larger album still reports its length');
        self::assertIsString($this->screen($this->album(3000, null))->view(), 'the large album renders');
    }

    /**
     * Scrolling builds more: a move inside the settled window re-builds nothing
     * (the dedup rides the planner's requested range), while End jumps outside
     * it and the covering window arrives — with the cursor's own cell built, so
     * Enter can still open the photo.
     */
    public function testScrollingBuildsTheCardsItNeedsAndNoOthers(): void
    {
        $screen = $this->screen($this->album(300, null));
        $built = $screen->grid()->loadedCount();

        [$right] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertSame(
            $built,
            $right->grid()->loadedCount(),
            'a cursor move inside the built window re-builds nothing',
        );

        [$jumped, $cmd] = $right->update(new KeyMsg(KeyType::End));
        $grid = $jumped->grid();
        [$start, $end] = $grid->visibleRange(GridSweep::OVERSCAN);

        self::assertSame(299, $grid->cursorIndex());
        self::assertGreaterThan($built, $grid->loadedCount(), 'a move outside the window builds more cards');
        self::assertLessThan($grid->total(), $grid->loadedCount(), 'jumping to the end still does not build the album');
        self::assertNotNull($grid->cursorCard(), 'the jumped-to cell is built, so Enter can open it');
        for ($i = $start; $i <= $end; $i++) {
            self::assertNotNull($grid->item($i), "the covering window's cell {$i} is built");
        }
        self::assertNull($cmd, 'the local build is not a fetch — nothing is dispatched but the fill');
    }

    /**
     * The lazy build must not strand cells without art: the thumbnails of the
     * cells that ARE built (and fillable) are queued on the first paint and on
     * every move into a freshly built window.
     */
    public function testBuiltCellsQueueTheirThumbnailsOnPaintAndOnScroll(): void
    {
        $screen = $this->screen($this->album(300, 'https://srv/t.png'));

        self::assertSame(
            $screen->grid()->loadedCount(),
            $this->scheduledPosterLoads($screen->init()),
            'init queues exactly the built cells — a skeleton is never queued',
        );

        [, $cmd] = $screen->update(new KeyMsg(KeyType::End));
        self::assertGreaterThan(
            0,
            $this->scheduledPosterLoads($cmd),
            'the cells built for the covering window are queued for their thumbnails',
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
            return str_contains((string) $r->getUri()->getPath(), 'nope')
                ? new Response(404, [], 'not found')
                : new Response(200, ['Content-Type' => 'image/png'], $png);
        });
        $this->socket = new SocketServer('127.0.0.1:0');
        $server->listen($this->socket);

        return (int) parse_url((string) $this->socket->getAddress(), PHP_URL_PORT);
    }
    /**
     * [S-screens-23b / review r1 law] the album header count line, the empty
     * label and the hint rail all ride the catalog: German declines its own
     * noun and translates the rail. Reverting any leg to the old concat/raw
     * literal turns the matching assertion red.
     */
    public function testTheAlbumHeaderAndRailSpeakTheActiveLocale(): void
    {
        \SugarCraft\Core\I18n\T::setLocale('de');

        try {
            $grid = $this->screen($this->album(12, null))->view();
            $empty = $this->screen($this->album(0))->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('12 Fotos   ·   1/12', $grid, 'the count line interpolates through the catalog');
        self::assertStringNotContainsString('12 photos', $grid);
        self::assertStringContainsString('↵  ansehen', $grid, 'the hint rail translates its action verb');
        self::assertStringNotContainsString('↵  view', $grid);

        self::assertStringContainsString('Keine Fotos', $empty, 'the empty-album label resolves through the catalog');
        self::assertStringNotContainsString('No photos', $empty);
    }
}
