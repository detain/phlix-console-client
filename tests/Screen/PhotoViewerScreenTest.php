<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\PhotoExifLoadedMsg;
use Phlix\Console\Msg\PhotoImageFailedMsg;
use Phlix\Console\Msg\PhotoImageLoadedMsg;
use Phlix\Console\Msg\PhotoSlideTickMsg;
use Phlix\Console\Msg\PhotoViewerSettleMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\PhotoViewerScreen;
use Phlix\Console\Store\PhotosStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Socket\SocketServer;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Image\Mosaic;

final class PhotoViewerScreenTest extends TestCase
{
    private ?SocketServer $socket = null;

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    /** An album of $photoCount photos, each with the same thumbnail/full URL. */
    private function album(int $photoCount, ?string $full = 'https://srv/f.png', string $date = '2026-06-23'): PhotoAlbum
    {
        $photos = [];
        for ($i = 0; $i < $photoCount; $i++) {
            $photos[] = [
                'id' => "p{$i}",
                'name' => "p{$i}.jpg",
                'thumbnail_url' => $full,
                'full_url' => $full,
            ];
        }

        return PhotoAlbum::fromArray([
            'id' => 'a0',
            'date' => $date,
            'photo_count' => $photoCount,
            'photos' => $photos,
        ]);
    }

    /** A `/photo/photos/{id}` detail response with a full EXIF block. */
    private function exifResponse(string $id = 'p0'): array
    {
        return ['photo' => [
            'id' => $id,
            'name' => "{$id}.jpg",
            'full_url' => 'https://srv/f.png',
            'exif' => [
                'camera_make' => 'Canon',
                'camera_model' => 'EOS R5',
                'lens' => 'RF 50mm F1.2',
                'aperture' => 'f/2.8',
                'iso' => 400,
                'shutter_speed' => '1/200',
                'focal_length' => '50mm',
                'width' => 8192,
                'height' => 5464,
                'date_taken_formatted' => '2026-06-23 10:30',
                'gps_display' => '48.8584, 2.2945',
            ],
        ]];
    }

    /** A `/photo/photos/{id}` detail response carrying NO exif block. */
    private function noExifResponse(string $id = 'p0'): array
    {
        return ['photo' => ['id' => $id, 'name' => "{$id}.jpg", 'full_url' => 'https://srv/f.png']];
    }

    private function store(?FakeTransport $transport = null): PhotosStore
    {
        $transport ??= (new FakeTransport())->json(200, $this->exifResponse());

        return new PhotosStore(new ApiClient('https://srv', $transport));
    }

    private function screen(
        PhotoAlbum $album,
        int $index = 0,
        ?PhotosStore $store = null,
        ?PosterLoader $posters = null,
        string $base = 'https://srv',
    ): PhotoViewerScreen {
        return new PhotoViewerScreen(
            $album,
            $index,
            $store ?? $this->store(),
            $posters ?? new PosterLoader(Mosaic::halfBlock()),
            $base,
            cols: 120,
            rows: 40,
        );
    }

    // ---- construction / clamp ------------------------------------------

    public function testIndexIsClampedIntoBounds(): void
    {
        self::assertSame(2, $this->screen($this->album(3), 99)->index(), 'an over-range index clamps to the last');
        self::assertSame(0, $this->screen($this->album(3), -5)->index(), 'a negative index clamps to 0');
        self::assertSame(0, $this->screen($this->album(0), 4)->index(), 'an empty album floors to 0');
    }

    // ---- init: image eager, EXIF lazy ------------------------------------

    public function testInitLoadsTheImageAndTheFirstPanelOpenFetchesTheExif(): void
    {
        // [phlix-console-screens-020] init with the panel closed loads the image
        // only; the EXIF detail rides the first open.
        $port = $this->startImageServer();
        $transport = (new FakeTransport())->json(200, $this->exifResponse('p0'));
        $screen = $this->screen(
            $this->album(3, "http://127.0.0.1:{$port}/f.png"),
            store: $this->wrap($transport),
            posters: new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}"),
        );

        $msgs = $this->runBatch($screen->init());

        $image = $this->firstOf($msgs, PhotoImageLoadedMsg::class);
        self::assertInstanceOf(PhotoImageLoadedMsg::class, $image, 'the full image rendered');
        self::assertSame($screen->gen(), $image->generation);
        self::assertNull(
            $this->firstOf($msgs, PhotoExifLoadedMsg::class),
            'init fetches no EXIF while the panel is closed',
        );
        self::assertSame(0, $transport->requestCount(), 'zero EXIF round-trips before the first open');

        [$withImage] = $screen->update($image);
        self::assertTrue($withImage->hasImage());

        [$open, $openCmd] = $withImage->update(new KeyMsg(KeyType::Char, 'i'));
        $exif = $this->firstOf($this->runBatch($openCmd), PhotoExifLoadedMsg::class);
        self::assertInstanceOf(PhotoExifLoadedMsg::class, $exif, 'the first open fetches the EXIF detail');
        self::assertSame('Canon EOS R5', $exif->exif?->displayPairs()[0][1] ?? null);
        self::assertSame(1, $transport->requestCount(), 'the first open costs exactly one round-trip');
    }

    public function testInitResolvesARelativeFullUrlAgainstTheBase(): void
    {
        $port = $this->startImageServer();
        $base = "http://127.0.0.1:{$port}";
        $screen = $this->screen($this->album(1, '/f.png'), posters: new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => $base), base: $base);

        $image = $this->firstOf($this->runBatch($screen->init()), PhotoImageLoadedMsg::class);
        self::assertInstanceOf(PhotoImageLoadedMsg::class, $image, 'a relative full_url resolved against the base and rendered');
    }

    public function testInitSkipsAMalformedFullUrlWithoutBuildingTheImageCmd(): void
    {
        // [phlix-console-screens-016] The transport policy runs BEFORE the
        // promise is constructed: a malformed full_url (an unparseable port that
        // parse_url cannot give a scheme) is not fetchable, so the dead load is
        // never built, let alone rejected inside its closure. [phlix-console-
        // screens-020] With the panel closed there is nothing to build at all —
        // init returns null — and the batch the panel open arms carries exactly
        // one cmd: the EXIF detail fetch.
        $store = $this->store((new FakeTransport())->json(200, $this->noExifResponse()));
        $screen = $this->screen($this->album(1, 'http://srv:BAD/f.png'), store: $store);

        self::assertNull($screen->init(), 'a closed panel over a malformed full_url builds no load Cmd');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'i'));
        self::assertInstanceOf(\Closure::class, $cmd);
        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(1, $batch->cmds, 'the malformed full_url never reaches a load closure');

        $msgs = $this->runBatch($cmd);
        self::assertNull($this->firstOf($msgs, PhotoImageLoadedMsg::class), 'no image result without a fetchable full_url');
    }

    public function testViewerTransportRunsTheFetchPolicyBeforeTheLoadPromise(): void
    {
        // Structural law mirroring the behavioral pin above: PhotoViewerScreen
        // registers with PosterFetchPolicy and the image closure is never handed
        // a raw resolveUrl() result — the scheme check precedes construction.
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Screen/PhotoViewerScreen.php');
        self::assertStringContainsString('use PosterFetchPolicy;', $src, 'PhotoViewerScreen is a PosterFetchPolicy adopter');
        self::assertStringNotContainsString('posters->load($this->resolveUrl', $src, 'no resolve-inside-the-closure load [screens-016]');
    }

    public function testPlaceholderShowsBeforeTheImageArrives(): void
    {
        // No image applied yet → the body carries the dim ░ placeholder block.
        $view = $this->screen($this->album(3))->view();

        self::assertStringContainsString('░', $view, 'the placeholder block renders until the image loads');
        self::assertStringContainsString('p0.jpg', $view, 'the caption shows the photo name');
        self::assertStringContainsString('1/3', $view, 'the caption shows position/total');
    }

    public function testImageReplacesThePlaceholderOnceLoaded(): void
    {
        $screen = $this->screen($this->album(3));
        self::assertFalse($screen->hasImage());

        [$withImage] = $screen->update(new PhotoImageLoadedMsg($screen->gen(), "▀▀▀\n▄▄▄"));

        self::assertTrue($withImage->hasImage());
        self::assertStringContainsString('▀▀▀', $withImage->view());
    }

    public function testFullUrlNullLoadsNoImageAndKeepsThePlaceholder(): void
    {
        // A photo with no full_url → the open panel builds only the EXIF cmd (no
        // image load). [phlix-console-screens-020] With the panel closed init
        // builds nothing.
        $store = $this->store((new FakeTransport())->json(200, $this->noExifResponse()));
        $screen = $this->screen($this->album(1, null), store: $store);

        self::assertNull($screen->init(), 'a closed panel over a null full_url builds no load Cmd');

        [, $openCmd] = $screen->update(new KeyMsg(KeyType::Char, 'i'));
        $msgs = $this->runBatch($openCmd);

        self::assertNull($this->firstOf($msgs, PhotoImageLoadedMsg::class), 'no image is loaded with a null full_url');
        self::assertInstanceOf(
            PhotoExifLoadedMsg::class,
            $this->firstOf($msgs, PhotoExifLoadedMsg::class),
            'the panel open fetches EXIF',
        );
        self::assertFalse($screen->hasImage());
        self::assertStringContainsString('░', $screen->view(), 'the placeholder stays');
    }

    // ---- EXIF panel ----------------------------------------------------

    public function testExifPanelRendersTheDisplayPairsWhenLoaded(): void
    {
        $screen = $this->screen($this->album(1));
        [$withExif] = $screen->update(new PhotoExifLoadedMsg($screen->gen(), $this->loadedExif($screen)));

        // i toggles the panel on; the panel shows the EXIF header + pairs.
        [$shown] = $withExif->update(new KeyMsg(KeyType::Char, 'i'));
        self::assertTrue($shown->showExif());

        $view = $shown->view();
        self::assertStringContainsString('EXIF', $view);
        self::assertStringContainsString('Camera', $view);
        self::assertStringContainsString('Canon EOS R5', $view);
        self::assertStringContainsString('Aperture', $view);
        self::assertStringContainsString('f/2.8', $view);
    }

    public function testExifPanelShowsLoadingBeforeExifResolves(): void
    {
        $screen = $this->screen($this->album(1));
        [$shown] = $screen->update(new KeyMsg(KeyType::Char, 'i'));

        self::assertStringContainsString('Loading EXIF', $shown->view(), 'before EXIF resolves the panel shows a loading notice');
    }

    public function testExifPanelShowsNoDataWhenExifIsNull(): void
    {
        $screen = $this->screen($this->album(1));
        [$loaded] = $screen->update(new PhotoExifLoadedMsg($screen->gen(), null));
        [$shown] = $loaded->update(new KeyMsg(KeyType::Char, 'i'));

        self::assertNull($shown->exif());
        self::assertStringContainsString('No EXIF data', $shown->view());
    }

    public function testTogglingExifBumpsTheGenerationAndDropsTheStaleImage(): void
    {
        $screen = $this->screen($this->album(1));
        // An image is showing at the wide width.
        [$wide] = $screen->update(new PhotoImageLoadedMsg($screen->gen(), 'WIDE'));
        self::assertTrue($wide->hasImage());
        $oldGen = $wide->gen();

        // Toggle EXIF on: the generation bumps, the image is invalidated, and a
        // reload Cmd is returned (the image reloads at the narrower width).
        [$shown, $cmd] = $wide->update(new KeyMsg(KeyType::Char, 'i'));
        self::assertTrue($shown->showExif());
        self::assertFalse($shown->hasImage(), 'the old-width image is dropped');
        self::assertGreaterThan($oldGen, $shown->gen(), 'the load generation advanced');
        self::assertInstanceOf(\Closure::class, $cmd, 'the image reloads at the new width');

        // A stale image from the OLD generation is ignored; the live one applies.
        [$afterStale] = $shown->update(new PhotoImageLoadedMsg($oldGen, 'STALE'));
        self::assertFalse($afterStale->hasImage(), 'the stale-gen image is dropped');
        [$afterLive] = $shown->update(new PhotoImageLoadedMsg($shown->gen(), 'NARROW'));
        self::assertTrue($afterLive->hasImage());
        self::assertStringContainsString('NARROW', $afterLive->view());
    }

    // ---- lazy EXIF (phlix-console-screens-020) --------------------------

    public function testAdvancingSlidesWithThePanelClosedSpendsZeroExifRoundTrips(): void
    {
        // The acceptance law, on a request spy: EXIF rides the PANEL, not the
        // slide. Manual paging (settles applied) plus two slideshow advances that
        // never open the panel must leave the transport's request log empty; the
        // first open then spends the one and only round-trip.
        $transport = (new FakeTransport())->json(200, $this->exifResponse('p3'));
        $screen = $this->screen($this->album(4, null), store: $this->wrap($transport));

        self::assertNull($screen->init(), 'a closed panel over a photo with no fetchable image arms nothing');

        [$at1, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        $settle = $this->settleTick($cmd);
        self::assertInstanceOf(PhotoViewerSettleMsg::class, $settle);
        [$at1, $cmd] = $at1->update($settle);
        $this->runBatch($cmd);

        [$on, $cmd] = $at1->update(new KeyMsg(KeyType::Char, 's'));
        $this->runBatch($cmd);
        [$slide, $cmd] = $on->update(new PhotoSlideTickMsg($on->slideEpoch()));
        $this->runBatch($cmd);
        [$slide, $cmd] = $slide->update(new PhotoSlideTickMsg($slide->slideEpoch()));
        $this->runBatch($cmd);

        self::assertSame(3, $slide->index(), 'precondition: the slides really moved');
        self::assertSame(0, $transport->requestCount(), 'zero EXIF round-trips while the panel stays closed');

        [, $openCmd] = $slide->update(new KeyMsg(KeyType::Char, 'i'));
        $exif = $this->firstOf($this->runBatch($openCmd), PhotoExifLoadedMsg::class);
        self::assertInstanceOf(PhotoExifLoadedMsg::class, $exif, 'the first open fetches the detail');
        self::assertSame(1, $transport->requestCount(), 'the first open spends exactly one round-trip');
    }

    public function testReopeningThePanelRendersFromTheCacheWithoutRefetching(): void
    {
        $transport = (new FakeTransport())->json(200, $this->exifResponse('p0'));
        $screen = $this->screen($this->album(1, null), store: $this->wrap($transport));

        [$open, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'i'));
        $exif = $this->firstOf($this->runBatch($cmd), PhotoExifLoadedMsg::class);
        self::assertInstanceOf(PhotoExifLoadedMsg::class, $exif, 'precondition: the first open fetched the detail');
        [$shown] = $open->update($exif);
        self::assertSame(1, $transport->requestCount(), 'one round-trip for the first open');

        [$closed] = $shown->update(new KeyMsg(KeyType::Char, 'i'));
        self::assertFalse($closed->showExif());

        [$again, $againCmd] = $closed->update(new KeyMsg(KeyType::Char, 'i'));

        self::assertNull($againCmd, 'a cached reopen arms no load at all');
        self::assertSame(1, $transport->requestCount(), 'the reopen spent no round-trip');
        self::assertStringContainsString('Canon EOS R5', $again->view(), 'the cached EXIF renders on the reopen');
    }

    public function testPagingBackToAVisitedPhotoRendersThePanelFromCache(): void
    {
        // The panel stays OPEN across the paging, so each unvisited slide still
        // demands its own detail — but the revisit to a cached photo spends
        // nothing and paints without waiting.
        $transport = (new FakeTransport())
            ->json(200, $this->exifResponse('p0'))
            ->json(200, ['photo' => ['id' => 'p1', 'name' => 'p1.jpg', 'full_url' => 'https://srv/f.png', 'exif' => ['camera_make' => 'Nikon']]]);
        $screen = $this->screen($this->album(2, null), store: $this->wrap($transport));

        [$open, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'i'));
        $p0 = $this->firstOf($this->runBatch($cmd), PhotoExifLoadedMsg::class);
        self::assertInstanceOf(PhotoExifLoadedMsg::class, $p0, 'precondition: p0 fetched on the first open');
        [$onP0] = $open->update($p0);
        self::assertStringContainsString('Canon EOS R5', $onP0->view());

        [$right, $rightCmd] = $onP0->update(new KeyMsg(KeyType::Right));
        $settle = $this->settleTick($rightCmd);
        self::assertInstanceOf(PhotoViewerSettleMsg::class, $settle);
        [$settled, $loadCmd] = $right->update($settle);
        $p1 = $this->firstOf($this->runBatch($loadCmd), PhotoExifLoadedMsg::class);
        self::assertInstanceOf(PhotoExifLoadedMsg::class, $p1, 'an unvisited slide under an open panel still fetches');
        self::assertSame(2, $transport->requestCount());
        [$onP1] = $settled->update($p1);
        self::assertStringContainsString('Nikon', $onP1->view());

        [$left, $leftCmd] = $onP1->update(new KeyMsg(KeyType::Left));
        $back = $this->settleTick($leftCmd);
        self::assertInstanceOf(PhotoViewerSettleMsg::class, $back);
        [$landed, $againCmd] = $left->update($back);

        self::assertNull($againCmd, 'the revisit arms no load — p0 is cached');
        self::assertSame(2, $transport->requestCount(), 'paging back spent no round-trip');
        self::assertStringContainsString(
            'Canon EOS R5',
            $landed->view(),
            'the revisit renders the cached EXIF at once',
        );
    }

    public function testAResizeWhileTheLazyExifIsInFlightReArmsTheFetch(): void
    {
        // The lazy fetch is armed on an OPEN panel and an UNloaded detail, so a
        // generation bump from a resize re-arms it: the in-flight result would
        // otherwise drop as stale and the panel would hang on "Loading EXIF…".
        $transport = (new FakeTransport())->pending();
        $screen = $this->screen($this->album(1, null), store: $this->wrap($transport));

        [$open, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'i'));
        self::assertInstanceOf(\Closure::class, $cmd);
        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        foreach ($batch->cmds as $child) {
            $child();
        }
        self::assertSame(1, $transport->requestCount(), 'the first open put one detail request on the wire');

        [, $resizeCmd] = $open->update(new WindowSizeMsg(80, 24));

        self::assertInstanceOf(\Closure::class, $resizeCmd);
        $reArmed = $resizeCmd();
        self::assertInstanceOf(BatchMsg::class, $reArmed);
        self::assertCount(1, $reArmed->cmds, 'the unresolved EXIF fetch rides the resize reload');
    }

    // ---- navigation ----------------------------------------------------

    public function testRightAndLeftMoveAndClampAtTheEnds(): void
    {
        $screen = $this->screen($this->album(3), 0);

        [$right, $rightCmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $right->index());
        self::assertInstanceOf(\Closure::class, $rightCmd, 'moving arms the settle tick that loads the new photo');

        [$left] = $right->update(new KeyMsg(KeyType::Left));
        self::assertSame(0, $left->index());

        // Left at the first photo clamps (no-op).
        [$clampedLeft, $clampCmd] = $left->update(new KeyMsg(KeyType::Left));
        self::assertSame($left, $clampedLeft, 'clamped at the first photo');
        self::assertNull($clampCmd);

        // Right at the last photo clamps (no-op).
        [$last] = $screen->update(new KeyMsg(KeyType::Right));
        [$last] = $last->update(new KeyMsg(KeyType::Right));
        self::assertSame(2, $last->index());
        [$clampedRight, $rClampCmd] = $last->update(new KeyMsg(KeyType::Right));
        self::assertSame($last, $clampedRight, 'clamped at the last photo');
        self::assertNull($rClampCmd);
    }

    public function testNavigationLoadsTheNewPhotoAfterTheSettleTick(): void
    {
        $port = $this->startImageServer();
        // One EXIF detail response: the p1 the panel open after the settle demands.
        $transport = (new FakeTransport())
            ->json(200, ['photo' => ['id' => 'p1', 'name' => 'p1.jpg', 'full_url' => 'https://srv/f.png', 'exif' => ['camera_make' => 'Nikon']]]);
        $screen = $this->screen(
            $this->album(3, "http://127.0.0.1:{$port}/f.png"),
            store: $this->wrap($transport),
            posters: new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}"),
        );
        $this->runBatch($screen->init()); // the image loads; [screens-020] no EXIF fetch

        $staleGen = $screen->gen();
        [$right, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $right->index());
        self::assertGreaterThan($staleGen, $right->gen(), 'the generation advanced for the new photo');

        // [phlix-console-screens-062] navigation defers the fetch to a settle tick;
        // applying the tick under the live generation runs the load batch.
        $settle = $this->settleTick($cmd);
        self::assertInstanceOf(PhotoViewerSettleMsg::class, $settle, 'navigation arms a settle tick, not a fetch');
        self::assertSame($right->gen(), $settle->generation);

        [$settled, $loadCmd] = $right->update($settle);
        $msgs = $this->runBatch($loadCmd);
        $image = $this->firstOf($msgs, PhotoImageLoadedMsg::class);
        self::assertInstanceOf(PhotoImageLoadedMsg::class, $image);
        self::assertSame($settled->gen(), $image->generation, 'the new image carries the new generation');
        self::assertNull(
            $this->firstOf($msgs, PhotoExifLoadedMsg::class),
            'a settle with the panel closed fetches no EXIF',
        );
        self::assertSame(
            0,
            $transport->requestCount(),
            'no detail round-trip rides the slide while the panel stays closed',
        );

        // [phlix-console-screens-020] Opening the panel on the new photo is what
        // spends the one round-trip.
        [$open, $openCmd] = $settled->update(new KeyMsg(KeyType::Char, 'i'));
        $exif = $this->firstOf($this->runBatch($openCmd), PhotoExifLoadedMsg::class);
        self::assertInstanceOf(
            PhotoExifLoadedMsg::class,
            $exif,
            'the first open fetches the new photo EXIF',
        );
        self::assertSame('Nikon', $exif->exif?->displayPairs()[0][1] ?? null, 'the new photo EXIF loaded');
        self::assertSame(1, $transport->requestCount(), 'the open spent exactly one round-trip');

        // A leftover image from the previous photo's generation is dropped.
        [$afterStale] = $settled->update(new PhotoImageLoadedMsg($staleGen, 'STALE'));
        self::assertFalse($afterStale->hasImage(), 'a stale-gen image is ignored after navigating');
    }

    public function testNarrowExifCollapsesToOneLinePairsWithoutClipping(): void
    {
        // [phlix-console-screens-050] 42 columns cannot fit the two-column join
        // (image floor 20 + gap 2 + panel 30 + chrome 4 = 56); the old layout let
        // Chrome clip the panel tail silently. The collapsed view keeps every pair
        // intact as one full-width `Label: value` line.
        $screen = new PhotoViewerScreen(
            $this->album(1),
            0,
            $this->store(),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
            cols: 42,
            rows: 40,
        );
        [$loaded] = $screen->update(new PhotoExifLoadedMsg($screen->gen(), $this->loadedExif($screen)));
        [$shown] = $loaded->update(new KeyMsg(KeyType::Char, 'i'));

        $view = $shown->view();
        self::assertStringContainsString('Camera: Canon EOS R5', $view, 'the pair survives collapsed on one line');
        self::assertStringContainsString('Taken: 2026-06-23 10:30', $view, 'the widest pair is not clipped away');
        self::assertStringContainsString('GPS: 48.8584, 2.2945', $view);

        $plain = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $view);
        foreach (explode("\n", $plain) as $line) {
            self::assertLessThanOrEqual(
                42,
                \SugarCraft\Core\Util\Width::of($line),
                'no line overruns the 42-column terminal',
            );
        }

        // Toggling off restores the image body (placeholder until it loads).
        [$hidden] = $shown->update(new KeyMsg(KeyType::Char, 'i'));
        self::assertFalse($hidden->showExif());
        self::assertStringContainsString('░', $hidden->view(), 'the image body returns when EXIF is off');
    }

    public function testFailedImageDecodeShowsCannotDisplayNotice(): void
    {
        // [phlix-console-screens-056] a rejected image load used to leave the dim
        // placeholder forever — indistinguishable from a load still in flight. It
        // now surfaces a distinct notice instead.
        $port = $this->startImageServer();
        $screen = $this->screen(
            $this->album(1, "http://127.0.0.1:{$port}/nope.png"),
            posters: new PosterLoader(
                Mosaic::halfBlock(),
                serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
            ),
        );

        $msgs = $this->runBatch($screen->init());
        $fail = $this->firstOf($msgs, PhotoImageFailedMsg::class);
        self::assertInstanceOf(PhotoImageFailedMsg::class, $fail, 'the 404 image resolves a failed-display message');

        [$shown] = $screen->update($fail);
        self::assertFalse($shown->hasImage());
        $view = $shown->view();
        self::assertStringContainsString('This image cannot be displayed.', $view, 'the localized notice renders');
        self::assertStringNotContainsString('░', $view, 'the eternal loading placeholder is gone');

        // A stale-generation failure stays inert (the placeholder law still holds).
        [$same] = $screen->update(new PhotoImageFailedMsg($screen->gen() + 7));
        self::assertStringContainsString('░', $same->view(), 'a stale failure does not notice over a live load');
    }

    public function testArrowBurstCoalescesIntoASingleSettledFetch(): void
    {
        // [phlix-console-screens-062] arrow key-repeat paged through every
        // intermediate and queued a full fetch + decode for EACH of them. A burst
        // now arms only settle timers; the load fires once, under the final
        // generation.
        $port = $this->startImageServer();
        // One detail response, queued for the panel open on the settled slide.
        $transport = (new FakeTransport())->json(200, $this->noExifResponse('p3'));
        $screen = $this->screen(
            $this->album(4, "http://127.0.0.1:{$port}/f.png"),
            store: $this->wrap($transport),
            posters: new PosterLoader(
                Mosaic::halfBlock(),
                serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
            ),
        );
        $this->runBatch($screen->init()); // p0 loads

        $burst = [];
        for ($i = 0; $i < 3; $i++) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
            $burst[] = $cmd;
        }
        self::assertSame(3, $screen->index(), 'the burst still pages every intermediate');

        foreach ($burst as $cmd) {
            self::assertInstanceOf(\Closure::class, $cmd);
            $result = $cmd();
            $children = $result instanceof BatchMsg ? $result->cmds : [static fn () => $result];
            foreach ($children as $child) {
                $produced = $child instanceof \Closure ? $child() : $child;
                self::assertInstanceOf(
                    \SugarCraft\Core\TickRequest::class,
                    $produced,
                    'a burst keystroke arms only timers — no fetch is ever built for an intermediate slide',
                );
            }
        }

        // The settle for the FINAL generation performs exactly one load…
        [$settled, $loadCmd] = $screen->update(new PhotoViewerSettleMsg($screen->gen()));
        $msgs = $this->runBatch($loadCmd);
        self::assertInstanceOf(PhotoImageLoadedMsg::class, $this->firstOf($msgs, PhotoImageLoadedMsg::class));
        self::assertNull(
            $this->firstOf($msgs, PhotoExifLoadedMsg::class),
            'the settled slide loads no EXIF while the panel is closed [screens-020]',
        );
        self::assertSame(0, $transport->requestCount(), 'the burst plus its settle spent zero detail round-trips');

        // The panel open is what asks for p3's detail.
        [, $openCmd] = $settled->update(new KeyMsg(KeyType::Char, 'i'));
        self::assertInstanceOf(
            PhotoExifLoadedMsg::class,
            $this->firstOf($this->runBatch($openCmd), PhotoExifLoadedMsg::class),
            'the first open loads EXIF once (p3 consumes the queued response)',
        );

        // …and the superseded settles from the burst are inert.
        [$inert, $inertCmd] = $settled->update(new PhotoViewerSettleMsg($settled->gen() - 1));
        self::assertSame($settled, $inert);
        self::assertNull($inertCmd, 'a stale settle never fetches');
    }

    // ---- slideshow -----------------------------------------------------

    public function testSlideshowArmsATickThatAdvancesAndReArms(): void
    {
        $screen = $this->screen($this->album(3), 0);

        // s arms the first tick.
        [$on, $tickCmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        self::assertTrue($on->slideshow());
        $armed = $this->slideTick($tickCmd);
        self::assertInstanceOf(PhotoSlideTickMsg::class, $armed, 'the slideshow arms a tick');
        self::assertSame($on->slideEpoch(), $armed->epoch);

        // The tick advances the index and re-arms the next (same epoch).
        [$advanced, $next] = $on->update(new PhotoSlideTickMsg($on->slideEpoch()));
        self::assertSame(1, $advanced->index());
        self::assertSame($on->slideEpoch(), $advanced->slideEpoch(), 'an auto-advance keeps the same epoch');
        $reArmed = $this->slideTick($next);
        self::assertInstanceOf(PhotoSlideTickMsg::class, $reArmed, 'the next tick is re-armed');
        self::assertSame($advanced->slideEpoch(), $reArmed->epoch);
    }

    public function testSlideshowWrapsPastTheLastPhoto(): void
    {
        $screen = $this->screen($this->album(2), 1); // start on the last photo
        [$on] = $screen->update(new KeyMsg(KeyType::Char, 's'));

        [$advanced] = $on->update(new PhotoSlideTickMsg($on->slideEpoch()));
        self::assertSame(0, $advanced->index(), 'the slideshow wraps to the first photo');
    }

    public function testTogglingTheSlideshowOffDropsThePendingTick(): void
    {
        $screen = $this->screen($this->album(3), 0);
        [$on] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        $liveEpoch = $on->slideEpoch();

        // s again turns it off and bumps the epoch.
        [$off, $cmd] = $on->update(new KeyMsg(KeyType::Char, 's'));
        self::assertFalse($off->slideshow());
        self::assertNull($cmd, 'turning the slideshow off arms no tick');
        self::assertGreaterThan($liveEpoch, $off->slideEpoch(), 'the epoch bumped');

        // The pending tick from the live epoch is now stale and dropped (the
        // slideshow is off anyway).
        [$afterTick, $tickCmd] = $off->update(new PhotoSlideTickMsg($liveEpoch));
        self::assertSame($off, $afterTick, 'a tick while stopped is inert');
        self::assertNull($tickCmd);
    }

    public function testManualNavDuringSlideshowResetsTheTimer(): void
    {
        $screen = $this->screen($this->album(3), 0);
        [$on] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        $oldEpoch = $on->slideEpoch();

        // Manual right while the slideshow runs: the epoch bumps (resetting the
        // countdown) and a fresh tick is armed from the new photo.
        [$moved, $cmd] = $on->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $moved->index());
        self::assertGreaterThan($oldEpoch, $moved->slideEpoch(), 'manual nav resets (bumps) the slide epoch');

        $tick = $this->slideTick($cmd);
        self::assertInstanceOf(PhotoSlideTickMsg::class, $tick, 'a fresh tick is armed');
        self::assertSame($moved->slideEpoch(), $tick->epoch);

        // The tick from the OLD epoch is now stale and dropped.
        [$afterStale, $staleCmd] = $moved->update(new PhotoSlideTickMsg($oldEpoch));
        self::assertSame($moved, $afterStale, 'a stale slide tick does not advance');
        self::assertNull($staleCmd, 'a stale slide tick does not re-arm');
    }

    public function testSlideTickOnASinglePhotoKeepsTheTimerWithoutChanging(): void
    {
        $screen = $this->screen($this->album(1), 0);
        [$on] = $screen->update(new KeyMsg(KeyType::Char, 's'));

        [$same, $cmd] = $on->update(new PhotoSlideTickMsg($on->slideEpoch()));

        self::assertSame(0, $same->index(), 'a single photo does not advance');
        $tick = $this->slideTick($cmd);
        self::assertInstanceOf(PhotoSlideTickMsg::class, $tick, 'the timer stays alive on a single photo');
        self::assertSame($on->slideEpoch(), $tick->epoch);
    }

    public function testStaleSlideTickFromASupersededEpochIsDropped(): void
    {
        $screen = $this->screen($this->album(3), 0);
        [$on] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        $staleEpoch = $on->slideEpoch();

        // Toggle off then on → the epoch advances twice.
        [$off] = $on->update(new KeyMsg(KeyType::Char, 's'));
        [$reOn] = $off->update(new KeyMsg(KeyType::Char, 's'));
        self::assertGreaterThan($staleEpoch, $reOn->slideEpoch());

        [$afterStale, $cmd] = $reOn->update(new PhotoSlideTickMsg($staleEpoch));
        self::assertSame($reOn, $afterStale, 'a stale-epoch slide tick is dropped');
        self::assertNull($cmd);
    }

    public function testSlideshowCaptionShowsTheRunningIndicator(): void
    {
        $screen = $this->screen($this->album(3), 0);
        [$on] = $screen->update(new KeyMsg(KeyType::Char, 's'));

        self::assertStringContainsString('slideshow', $on->view(), 'the caption flags the running slideshow');
    }

    public function testDefaultSlideIntervalArmsAFourSecondTick(): void
    {
        $screen = $this->screen($this->album(3), 0); // no slideInterval → default 4.0
        [$on, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));

        self::assertSame(4.0, $this->tickSeconds($cmd), 'the default slideshow tick fires every 4s');
    }

    public function testCustomSlideIntervalArmsATickAtThatInterval(): void
    {
        $screen = new PhotoViewerScreen(
            $this->album(3),
            0,
            $this->store(),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
            cols: 120,
            rows: 40,
            slideInterval: 12.5,
        );

        [$on, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        self::assertSame(12.5, $this->tickSeconds($cmd), 'the configured interval drives the slide tick');

        // An auto-advance re-arms at the SAME custom interval.
        [, $next] = $on->update(new PhotoSlideTickMsg($on->slideEpoch()));
        self::assertSame(12.5, $this->tickSeconds($next), 'the re-armed tick keeps the custom interval');
    }

    // ---- exif auth / failure -------------------------------------------

    public function testExifAuthErrorSurfacesSessionExpired(): void
    {
        // [phlix-console-screens-020] The lazy fetch rides the panel open, so the
        // auth arm is reached there — and only there.
        $screen = $this->screen($this->album(1, null), store: $this->store((new FakeTransport())->json(401, ['error' => 'unauthorized'])));
        self::assertNull($screen->init(), 'a closed panel fetches no EXIF, so no auth error either');

        [, $openCmd] = $screen->update(new KeyMsg(KeyType::Char, 'i'));
        $msgs = $this->runBatch($openCmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $this->firstOf($msgs, SessionExpiredMsg::class), 'an EXIF auth error becomes a session expiry');
    }

    public function testExifNonAuthErrorBecomesNullExif(): void
    {
        $screen = $this->screen($this->album(1, null), store: $this->store((new FakeTransport())->fail(new \RuntimeException('boom'))));

        [$open, $openCmd] = $screen->update(new KeyMsg(KeyType::Char, 'i'));
        $exif = $this->firstOf($this->runBatch($openCmd), PhotoExifLoadedMsg::class);
        self::assertInstanceOf(PhotoExifLoadedMsg::class, $exif, 'a non-auth EXIF error still resolves a (null) result');
        self::assertNull($exif->exif);

        // Applying it marks EXIF loaded with a null value → "No EXIF data".
        [$loaded] = $open->update($exif);
        self::assertNull($loaded->exif());
        self::assertStringContainsString('No EXIF data', $loaded->view());

        // [phlix-console-screens-020] The null is a cached result too: a close/
        // reopen cycle renders the notice with no second round-trip.
        [$closed] = $loaded->update(new KeyMsg(KeyType::Char, 'i'));
        [$reopened, $reopenCmd] = $closed->update(new KeyMsg(KeyType::Char, 'i'));
        self::assertNull($reopenCmd, 'the cached null EXIF reopens without a fetch');
        self::assertStringContainsString('No EXIF data', $reopened->view());
    }

    public function testStaleExifIsDropped(): void
    {
        $screen = $this->screen($this->album(1));

        [$afterStale] = $screen->update(new PhotoExifLoadedMsg($screen->gen() + 99, $this->loadedExif($screen)));

        self::assertNull($afterStale->exif(), 'a stale-gen EXIF result is ignored');
    }

    // ---- esc / resize / empty / misc -----------------------------------

    public function testEscEmitsNavigateBack(): void
    {
        [, $cmd] = $this->screen($this->album(3))->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
    }

    public function testResizeReloadsTheImageAtTheNewSize(): void
    {
        $screen = $this->screen($this->album(1));
        [$withImage] = $screen->update(new PhotoImageLoadedMsg($screen->gen(), 'OLD'));
        self::assertTrue($withImage->hasImage());
        $oldGen = $withImage->gen();

        [$resized, $cmd] = $withImage->update(new WindowSizeMsg(80, 24));

        self::assertInstanceOf(PhotoViewerScreen::class, $resized);
        self::assertFalse($resized->hasImage(), 'the old-size image is invalidated');
        self::assertGreaterThan($oldGen, $resized->gen(), 'the generation advanced on resize');
        self::assertInstanceOf(\Closure::class, $cmd, 'the image reloads at the new size');
        self::assertIsString($resized->view());
    }

    public function testEmptyAlbumRendersNoPhotos(): void
    {
        $screen = $this->screen($this->album(0));

        self::assertNull($screen->init(), 'nothing to load for an empty album');
        self::assertStringContainsString('No photos', $screen->view());
        self::assertNull($screen->currentPhoto());
    }

    public function testEmptyAlbumMoveIsANoOp(): void
    {
        $screen = $this->screen($this->album(0));

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Right));

        self::assertSame($screen, $same);
        self::assertNull($cmd);
    }

    public function testUnhandledKeyAndMessageAreNoOps(): void
    {
        $screen = $this->screen($this->album(3));

        [$afterKey, $keyCmd] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertSame($screen, $afterKey);
        self::assertNull($keyCmd);

        [$afterMsg, $msgCmd] = $screen->update(new \Phlix\Console\Msg\OpenSearchMsg());
        self::assertSame($screen, $afterMsg);
        self::assertNull($msgCmd);
    }

    public function testBreadcrumbLabelIsThePhotoNameOrAlbumDate(): void
    {
        self::assertSame('p0.jpg', $this->screen($this->album(3))->crumbLabel());
        self::assertSame('2026-06-23', $this->screen($this->album(0))->crumbLabel(), 'an empty album falls back to the date');

        $view = $this->screen($this->album(3))->withCrumbs(['Home', 'Photos', '2026-06-23', 'p0.jpg'])->view();
        self::assertStringContainsString('p0.jpg', $view);
    }

    // ---- helpers -------------------------------------------------------

    /** The cached/forced EXIF from the default detail response (for direct update()s). */
    private function loadedExif(PhotoViewerScreen $screen): \Phlix\Console\Api\Dto\PhotoExif
    {
        $exif = \Phlix\Console\Api\Dto\PhotoExif::fromArray($this->exifResponse()['photo']['exif']);
        self::assertFalse($exif->isEmpty());

        return $exif;
    }

    private function wrap(FakeTransport $transport): PhotosStore
    {
        return new PhotosStore(new ApiClient('https://srv', $transport));
    }

    /**
     * Extract the {@see PhotoSlideTickMsg} a Cmd arms — handling either a bare
     * tick Cmd or a batch (image + EXIF + tick). `Cmd::tick` produces a
     * {@see \SugarCraft\Core\TickRequest} whose `produce` closure yields the Msg;
     * the batch's other children are async loads (not ticks) and are skipped.
     */
    private function slideTick(?\Closure $cmd): ?PhotoSlideTickMsg
    {
        if ($cmd === null) {
            return null;
        }

        $result = $cmd();
        $children = $result instanceof BatchMsg ? $result->cmds : [static fn () => $result];

        foreach ($children as $child) {
            $produced = $child instanceof \Closure ? $child() : $child;
            if ($produced instanceof \SugarCraft\Core\TickRequest) {
                $msg = ($produced->produce)();
                if ($msg instanceof PhotoSlideTickMsg) {
                    return $msg;
                }
            }
        }

        return null;
    }

    /**
     * Extract the {@see PhotoViewerSettleMsg} a navigation Cmd arms — handling
     * either a bare tick Cmd or a batch (settle + slide tick); other children are
     * ticks/slides and are skipped.
     */
    private function settleTick(?\Closure $cmd): ?PhotoViewerSettleMsg
    {
        if ($cmd === null) {
            return null;
        }

        $result = $cmd();
        $children = $result instanceof BatchMsg ? $result->cmds : [static fn () => $result];

        foreach ($children as $child) {
            $produced = $child instanceof \Closure ? $child() : $child;
            if ($produced instanceof \SugarCraft\Core\TickRequest) {
                $msg = ($produced->produce)();
                if ($msg instanceof PhotoViewerSettleMsg) {
                    return $msg;
                }
            }
        }

        return null;
    }

    /**
     * The wall-clock delay (seconds) of the slide {@see \SugarCraft\Core\TickRequest}
     * a Cmd arms — handling either a bare tick Cmd or a batch (image + EXIF +
     * tick); the non-tick children are async loads and are skipped. Returns null
     * when no slide tick is present.
     */
    private function tickSeconds(?\Closure $cmd): ?float
    {
        if ($cmd === null) {
            return null;
        }

        $result = $cmd();
        $children = $result instanceof BatchMsg ? $result->cmds : [static fn () => $result];

        foreach ($children as $child) {
            $produced = $child instanceof \Closure ? $child() : $child;
            if ($produced instanceof \SugarCraft\Core\TickRequest && ($produced->produce)() instanceof PhotoSlideTickMsg) {
                return $produced->seconds;
            }
        }

        return null;
    }

    // ---- image-layer release (screens-015) ------------------------------

    public function testPhotoChangeReleasesTheRetiredPlacement(): void
    {
        // The viewer holds exactly one image; navigating away retires its shared
        // layer placement via a targeted release (never the grids' window prune).
        $port = $this->startImageServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $screen = $this->screen($this->album(3, "http://127.0.0.1:{$port}/f.png"), posters: $loader);

        // Land one image under the current generation, digest from the real load.
        $loaded = $this->await($loader->load("http://127.0.0.1:{$port}/f.png", 14, 9));
        self::assertNotNull($loaded->digest);
        [$shown] = $screen->update(
            new PhotoImageLoadedMsg($screen->gen(), $loaded->marker, $loaded->imageId, $loaded->digest),
        );
        self::assertTrue($shown->hasImage());
        self::assertArrayHasKey($loaded->imageId, $loader->imageLayer(), 'the displayed placement is live');

        [$next] = $shown->update(new KeyMsg(KeyType::Right));
        self::assertNotSame($shown->gen(), $next->gen(), 'navigation bumps the generation');
        self::assertSame(
            [],
            $loader->imageLayer(),
            'the retired photo placement was released on navigation',
        );
    }

    public function testLeaveReleasesTheDisplayedPlacement(): void
    {
        // Escaping the viewer releases the image being displayed with it.
        $port = $this->startImageServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $screen = $this->screen($this->album(2, "http://127.0.0.1:{$port}/f.png"), posters: $loader);

        $loaded = $this->await($loader->load("http://127.0.0.1:{$port}/f.png", 14, 9));
        [$shown] = $screen->update(
            new PhotoImageLoadedMsg($screen->gen(), $loaded->marker, $loaded->imageId, $loaded->digest),
        );
        self::assertArrayHasKey($loaded->imageId, $loader->imageLayer());

        [, $cmd] = $shown->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(
            NavigateBackMsg::class,
            $cmd?->__invoke(),
            'Escape still pops the viewer',
        );
        self::assertSame([], $loader->imageLayer(), 'the displayed placement was released on leave');
    }

    /**
     * @template T of Msg
     * @param list<Msg> $msgs
     * @param class-string<T> $class
     * @return T|null
     */
    private function firstOf(array $msgs, string $class): ?Msg
    {
        foreach ($msgs as $msg) {
            if ($msg instanceof $class) {
                return $msg;
            }
        }

        return null;
    }

    // ---- async Cmd runners (mirror AlbumScreenTest's flushing await) ----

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
            $msg = $this->await($result->promise);

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof AsyncCmd) {
            return $this->await($result->promise);
        }

        return $result instanceof Msg ? $result : null;
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($v) use (&$state): void {
                $state['value'] = $v;
                $state['done'] = true;
                Loop::stop();
            },
            function ($e) use (&$state): void {
                $state['error'] = $e;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if ($state['done']) {
            // The promise settled synchronously (the PhotosStore wraps the sync
            // FakeTransport in a Deferred). React may still have enqueued the
            // Deferred's handler on the loop's futureTick queue — flush it with a
            // single immediate tick so no residual work leaks into a later test's
            // Loop::run(); a futureTick stop returns at once (no blocking wait).
            Loop::futureTick(static fn () => Loop::stop());
            Loop::run();
        } else {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if (!$state['done']) {
            throw new \RuntimeException('cmd did not settle in time');
        }
        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }

    private function startImageServer(): int
    {
        $img = imagecreatetruecolor(16, 12);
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
     * [S-screens-23b / review r1 law] every PhotoViewerScreen rail and notice
     * rides the catalog: the empty-album label, the hint rail, the slideshow
     * badge, and both EXIF panel notices. The EXIF header itself is an
     * international acronym pinned identical by LocaleCatalogsTest's whitelist,
     * so it carries no render delta to assert. Under German each listed leg must
     * translate; reverting a leg to its raw literal reddens this pin.
     */
    public function testTheViewerNoticesAndRailSpeakTheActiveLocale(): void
    {
        \SugarCraft\Core\I18n\T::setLocale('de');

        try {
            $empty = $this->screen($this->album(0))->view();

            $screen = $this->screen($this->album(1));
            [$loading] = $screen->update(new KeyMsg(KeyType::Char, 'i'));
            $loadingView = $loading->view();

            [$nullLoaded] = $screen->update(new PhotoExifLoadedMsg($screen->gen(), null));
            [$nullShown] = $nullLoaded->update(new KeyMsg(KeyType::Char, 'i'));
            $nullView = $nullShown->view();

            [$slideshow] = $screen->update(new KeyMsg(KeyType::Char, 's'));
            self::assertTrue($slideshow->slideshow(), 'precondition: s arms the slideshow');
            $badgeView = $slideshow->view();

            // 42 columns collapse the EXIF panel (screens-050 layout): the
            // notice sites in exifPanel() differ from the wide column's, so
            // they render under German too.
            $narrow = new PhotoViewerScreen(
                $this->album(1),
                0,
                $this->store(),
                new PosterLoader(Mosaic::halfBlock()),
                'https://srv',
                cols: 42,
                rows: 40,
            );
            [$narrowShown] = $narrow->update(new KeyMsg(KeyType::Char, 'i'));
            $narrowLoading = $narrowShown->view();
            [$narrowNull] = $narrowShown->update(new PhotoExifLoadedMsg($narrowShown->gen(), null));
            $narrowNullView = $narrowNull->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('Keine Fotos.', $empty, 'the empty album label resolves through the catalog');
        self::assertStringNotContainsString('No photos.', $empty);
        self::assertStringContainsString('vorher/nächste', $empty, 'the hint rail translates its movement verb');
        self::assertStringNotContainsString('prev/next', $empty);

        self::assertStringContainsString('EXIF wird geladen', $loadingView, 'the loading notice is a catalog string');
        self::assertStringNotContainsString('Loading EXIF', $loadingView);

        self::assertStringContainsString('Keine EXIF-Daten', $nullView, 'the no-data notice is a catalog string');
        self::assertStringNotContainsString('No EXIF data', $nullView);

        self::assertStringContainsString('▶ Diashow', $badgeView, 'the running-slideshow badge translates');
        self::assertStringNotContainsString('▶ slideshow', $badgeView);
        self::assertStringContainsString('vorher/nächste', $badgeView, 'the wide frame rail translates at its own site');
        self::assertStringNotContainsString('prev/next', $badgeView);

        self::assertStringContainsString('EXIF wird geladen', $narrowLoading, 'the collapsed panel notice translates');
        self::assertStringNotContainsString('Loading EXIF', $narrowLoading);
        self::assertStringContainsString('Keine EXIF-Daten', $narrowNullView, 'the collapsed no-data notice translates');
        self::assertStringNotContainsString('No EXIF data', $narrowNullView);
    }
}
