<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Msg\SearchDebouncedMsg;
use Phlix\Console\Screen\LibraryScreen;
use Phlix\Console\Screen\SearchScreen;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Socket\SocketServer;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\ImagePlacement;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Image\ImageLayer;
use SugarCraft\Image\Mosaic;
use PHPUnit\Framework\Attributes\DataProvider;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Msg\BooksRangeLoadedMsg;
use Phlix\Console\Msg\PhotoImageLoadedMsg;
use Phlix\Console\Msg\PhotoRangeLoadedMsg;
use Phlix\Console\Screen\BooksScreen;
use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Screen\PhotoAlbumScreen;
use Phlix\Console\Screen\PhotoViewerScreen;
use Phlix\Console\Screen\PhotosScreen;
use Phlix\Console\Screen\PosterAccept;
use Phlix\Console\Store\BooksStore;
use Phlix\Console\Store\PhotosStore;
use SugarCraft\Core\ImageOverlay;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Msg\ChildPosterLoadedMsg;
use Phlix\Console\Msg\ChildrenLoadedMsg;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\LibrariesLoadedMsg;
use Phlix\Console\Msg\LibraryMediaLoadedMsg;
use Phlix\Console\Msg\PosterLoadedMsg;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;

/**
 * Regression tests ensuring that {@see \SugarCraft\Gallery\PosterCard::withImage()}
 * is called with actual pixel bytes from the poster loader's image layer, NOT with
 * the ANSI marker block that {@see GridPosterLoadedMsg::$ansi} carries.
 *
 * @see https://github.com/phlix/phlix-console-client/issues/C4.7
 */
final class PosterCardCallSiteTest extends TestCase
{
    /**
     * Seeds the given PosterLoader's internal image layer with a single
     * {@see ImagePlacement} at the requested id, bypassing the normal async
     * load pipeline so we can test the call-site argument directly.
     *
     * @param PosterLoader&object $loader
     */
    private static function seedImageLayer(object $loader, int $imageId, string $bytes): void
    {
        $imagesProp = (new \ReflectionProperty($loader, 'images'));
        $imagesProp->setAccessible(true);
        /** @var ImageLayer $images */
        $images = $imagesProp->getValue($loader);

        $placementProp = (new \ReflectionProperty($images, 'placementById'));
        $placementProp->setAccessible(true);
        $placements = $placementProp->getValue($images);
        $placements[$imageId] = new ImagePlacement($bytes, 14, 9);
        $placementProp->setValue($images, $placements);
    }

    /**
     * Builds a one-item media page that the screen will consume.
     *
     * @return array{items: list<array{id:string,name:string,type:string,poster_url:string}>,total:int,limit:int,offset:int}
     */
    private function pageResponse(): array
    {
        return [
            'items' => [['id' => '0', 'name' => 'Movie', 'type' => 'movie', 'poster_url' => 'https://p/0.jpg']],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ];
    }

    // -------------------------------------------------------------------------
    // LibraryScreen
    // -------------------------------------------------------------------------

    private function libraryScreenWith(FakeTransport $transport, PosterLoader $posters): LibraryScreen
    {
        $api = new ApiClient('https://srv', $transport);
        // Use a separate transport for FacetsStore so it doesn't interfere with
        // MediaStore's response sequence.
        $facetsApi = new ApiClient('https://srv', new FakeTransport());

        return new LibraryScreen(
            'lib-a',
            'Movies',
            new MediaStore($api),
            new FacetsStore($facetsApi),
            $posters,
            'https://srv',
            cols: 120,
            rows: 40,
        );
    }

    #[DataProvider('libraryScreenOverlayModesProvider')]
    public function testLibraryScreenPassesPixelBytesToWithImageNotMarkerBlock(Mosaic $mosaic): void
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse());
        $loader = new PosterLoader($mosaic);

        // Pre-populate image id 3 with known pixel bytes.
        $expectedBytes = "\x1bP0;0;0;s14;9#0;0;0;0;0;0;0;0;0MM\xb0\x1b\\";
        self::seedImageLayer($loader, 3, $expectedBytes);

        $screen = $this->libraryScreenWith($transport, $loader);

        // Prime the screen with the range so the grid exists.
        $range = $this->runBatch($screen->init())[0];
        [$loaded] = $screen->update($range);

        // Dispatch a poster-loaded message with imageId=3 and a marker block.
        // The marker is NOT what should be passed to withImage().
        $markerBlock = "\x1b[0;1;0m░░░\x1b[0m";
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, $markerBlock, 3, 'digest'));

        // The card at index 0 must carry the pixel bytes, not the marker.
        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame($expectedBytes, $card->posterImage, 'withImage must receive pixel bytes from imageLayer, not the ANSI marker block');
        self::assertSame(3, $card->imageId);
    }

    /** @return array<array{Mosaic}> */
    public static function libraryScreenOverlayModesProvider(): array
    {
        return [
            'sixel' => [Mosaic::sixel()],
            'iterm2' => [Mosaic::iterm2()],
        ];
    }

    public function testLibraryScreenFallsBackToMarkerWhenImageIdNotInLayer(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse());
        $loader = new PosterLoader(Mosaic::sixel()); // overlay mode

        // No images seeded — imageId 99 will not be found.
        $screen = $this->libraryScreenWith($transport, $loader);

        $range = $this->runBatch($screen->init())[0];
        [$loaded] = $screen->update($range);

        $markerBlock = '░░░';
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, $markerBlock, 99, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        // Falls back to the marker block when imageId is not in the layer.
        self::assertSame($markerBlock, $card->posterImage);
        self::assertSame(99, $card->imageId);
    }

    // -------------------------------------------------------------------------
    // SearchScreen
    // -------------------------------------------------------------------------

    private function searchScreenWith(FakeTransport $transport, PosterLoader $posters): SearchScreen
    {
        $api = new ApiClient('https://srv', $transport);

        return new SearchScreen(
            new MediaStore($api),
            $posters,
            'https://srv',
            cols: 120,
            rows: 40,
        );
    }

    #[DataProvider('searchScreenOverlayModesProvider')]
    public function testSearchScreenPassesPixelBytesToWithImageNotMarkerBlock(Mosaic $mosaic): void
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse());
        $loader = new PosterLoader($mosaic);

        $expectedBytes = "\x1bP0;0;0;s14;9#0;0;0;0;0;0;0;0;0MM\xb0\x1b\\";
        self::seedImageLayer($loader, 7, $expectedBytes);

        $screen = $this->searchScreenWith($transport, $loader);

        // SearchScreen.init() returns null (no fetch until user types).
        // Simulate the search flow: type a char, fire debounce, run fetch.
        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$typed, $fetch] = $typed->update(new SearchDebouncedMsg(1));
        self::assertInstanceOf(\Closure::class, $fetch);
        $range = $this->runCmd($fetch);
        self::assertInstanceOf(\Phlix\Console\Msg\MediaRangeLoadedMsg::class, $range);
        [$loaded] = $typed->update($range);

        // Now the grid has items — dispatch GridPosterLoadedMsg to trigger onPoster.
        $markerBlock = "\x1b[0;1;0m▓▓▓\x1b[0m";
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, $markerBlock, 7, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame($expectedBytes, $card->posterImage, 'withImage must receive pixel bytes from imageLayer, not the ANSI marker block');
        self::assertSame(7, $card->imageId);
    }

    /** @return array<array{Mosaic}> */
    public static function searchScreenOverlayModesProvider(): array
    {
        return [
            'sixel' => [Mosaic::sixel()],
            'iterm2' => [Mosaic::iterm2()],
        ];
    }

    public function testSearchScreenFallsBackToMarkerWhenImageIdNotInLayer(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse());
        $loader = new PosterLoader(Mosaic::sixel());

        $screen = $this->searchScreenWith($transport, $loader);

        // SearchScreen.init() returns null (no fetch until user types).
        // Simulate the search flow: type a char, fire debounce, run fetch.
        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$typed, $fetch] = $typed->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);
        [$loaded] = $typed->update($range);

        // No images seeded — imageId 55 will not be found in the layer.
        $markerBlock = '▓▓▓';
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, $markerBlock, 55, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame($markerBlock, $card->posterImage);
        self::assertSame(55, $card->imageId);
    }

    // -------------------------------------------------------------------------
    // phlix-console-screens-014/-038: shared PosterAccept branch everywhere
    // -------------------------------------------------------------------------

    /**
     * Every grid-card screen must route poster results through the one shared
     * placement-mode branch — the screens-038 extraction is load-bearing only
     * while no consumer re-inlines its own copy.
     *
     * PhotoViewerScreen is deliberately absent: it paints a fullscreen image
     * body, not PosterCards, and takes the branch inside withImage().
     *
     * @return array<string, array{class-string}>
     */
    public static function cardScreenClassesProvider(): array
    {
        return [
            'Library' => [LibraryScreen::class],
            'Search' => [SearchScreen::class],
            'Books' => [BooksScreen::class],
            'Photos' => [PhotosScreen::class],
            'PhotoAlbum' => [PhotoAlbumScreen::class],
            'Browse' => [BrowseScreen::class],
            'Detail' => [DetailScreen::class],
        ];
    }

    #[DataProvider('cardScreenClassesProvider')]
    public function testEveryCardScreenAcceptsPostersThroughTheSharedTrait(string $class): void
    {
        self::assertContains(
            PosterAccept::class,
            class_uses($class),
            $class . ' must accept posters through PosterAccept (phlix-console-screens-038)',
        );
    }

    /**
     * Source census (phlix-console-screens-014/-038 r1, issue 1): the
     * overlay-vs-inline poster branch is owned by exactly two files —
     * PosterAccept for every PosterCard surface, PhotoViewerScreen for its
     * fullscreen body. Any `->withPoster(`/`->withImage(` call site that
     * re-appears anywhere else under src/Screen is a re-inlined copy-paste
     * of the branch and must go through PosterAccept::acceptPoster() instead.
     */
    public function testPosterBranchCallSitesAreConfinedToTheSharedTraitAndViewer(): void
    {
        $allowed = ['PosterAccept.php', 'PhotoViewerScreen.php'];
        $violations = [];

        foreach (glob(__DIR__ . '/../../src/Screen/*.php') ?: [] as $file) {
            if (in_array(basename($file), $allowed, true)) {
                continue;
            }

            foreach (explode("\n", (string) file_get_contents($file)) as $number => $line) {
                foreach (['->withPoster(', '->withImage('] as $needle) {
                    if (str_contains($line, $needle)) {
                        $violations[] = basename($file) . ':' . ($number + 1) . " '{$needle}'";
                    }
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            'poster branch call sites outside PosterAccept.php/PhotoViewerScreen.php: '
            . implode(', ', $violations),
        );
    }

    // ---- BooksScreen (screens-014 adopter) --------------------------------

    private function booksScreenWith(FakeTransport $transport, PosterLoader $posters): BooksScreen
    {
        return new BooksScreen(
            new BooksStore(new ApiClient('https://srv', $transport)),
            $posters,
            'https://srv',
            'lib-books',
            'Library',
            200,
            cols: 120,
            rows: 40,
        );
    }

    /** A `/books` page of 50 books at offset 0 against a total of 200. */
    private function booksPage(): array
    {
        $books = [];
        for ($i = 0; $i < 50; $i++) {
            $books[] = [
                'id' => (string) $i,
                'name' => "b{$i}.epub",
                'path' => "/x/b{$i}.epub",
                'metadata' => ['title' => "Book {$i}"],
            ];
        }

        return ['books' => $books, 'limit' => 50, 'offset' => 0];
    }

    /** @return array{0: BooksScreen} prime helper: range-loaded Books grid. */
    private function loadedBooksScreen(PosterLoader $loader): array
    {
        $transport = (new FakeTransport())->json(200, $this->booksPage());
        $screen = $this->booksScreenWith($transport, $loader);
        $range = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(BooksRangeLoadedMsg::class, $range);

        [$loaded] = $screen->update($range);

        return [$loaded];
    }

    #[DataProvider('libraryScreenOverlayModesProvider')]
    public function testBooksScreenPassesPixelBytesToWithImageNotMarkerBlock(Mosaic $mosaic): void
    {
        $loader = new PosterLoader($mosaic);
        $expectedBytes = "\x1bP0;0;0;s14;9#0;0;0;0;0;0;0;0;0MM\xb0\x1b\\";
        self::seedImageLayer($loader, 11, $expectedBytes);

        [$loaded] = $this->loadedBooksScreen($loader);
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, "▀▀▀\n▄▄▄", 11, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame($expectedBytes, $card->posterImage, 'BooksScreen must store pixel bytes, not the marker');
        self::assertSame(11, $card->imageId);
    }

    public function testBooksScreenFallsBackToMarkerWhenImageIdNotInLayer(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());

        [$loaded] = $this->loadedBooksScreen($loader);
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, '▀▀▀', 99, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame('▀▀▀', $card->posterImage);
        self::assertSame(99, $card->imageId);
    }

    public function testBooksScreenPaintsMarkerOnInlineModes(): void
    {
        $loader = new PosterLoader(Mosaic::halfBlock());

        [$loaded] = $this->loadedBooksScreen($loader);
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, "▀▀▀\n▄▄▄"));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame("▀▀▀\n▄▄▄", $card->poster);
    }

    // ---- PhotosScreen (screens-014 adopter) ------------------------------

    /** A `/photo/albums` envelope; $thumb null makes covers empty-cards. */
    private function photosScreenWith(int $count, ?string $thumb, PosterLoader $posters): PhotosScreen
    {
        $albums = [];
        for ($i = 0; $i < $count; $i++) {
            $photo = [
                'id' => "a{$i}-p0",
                'name' => "a{$i}.jpg",
                'thumbnail_url' => $thumb,
                'full_url' => $thumb,
            ];
            $albums[] = [
                'id' => "a{$i}",
                'date' => sprintf('2026-06-%02d', $count - $i),
                'photo_count' => 3,
                'cover_photo' => $thumb === null ? null : $photo,
                'photos' => $thumb === null ? [] : [$photo],
            ];
        }

        $transport = (new FakeTransport())->json(200, ['albums' => $albums]);
        $api = new ApiClient('https://srv', $transport);

        return new PhotosScreen(
            new PhotosStore($api),
            $posters,
            'https://srv',
            'lib-photos',
            'Photos',
            cols: 120,
            rows: 40,
        );
    }

    /** @return array{0: PhotosScreen} range-loaded Photos grid. */
    private function loadedPhotosScreen(PosterLoader $loader): array
    {
        $screen = $this->photosScreenWith(3, 'https://srv/t.png', $loader);
        $range = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(PhotoRangeLoadedMsg::class, $range);

        [$loaded] = $screen->update($range);

        return [$loaded];
    }

    #[DataProvider('libraryScreenOverlayModesProvider')]
    public function testPhotosScreenPassesPixelBytesToWithImageNotMarkerBlock(Mosaic $mosaic): void
    {
        $loader = new PosterLoader($mosaic);
        $expectedBytes = "\x1bP0;0;0;s14;9#0;0;0;0;0;0;0;0;0MM\xb0\x1b\\";
        self::seedImageLayer($loader, 12, $expectedBytes);

        [$loaded] = $this->loadedPhotosScreen($loader);
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, "▀▀▀\n▄▄▄", 12, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame($expectedBytes, $card->posterImage, 'PhotosScreen must store pixel bytes, not the marker');
        self::assertSame(12, $card->imageId);
    }

    public function testPhotosScreenFallsBackToMarkerWhenImageIdNotInLayer(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());

        [$loaded] = $this->loadedPhotosScreen($loader);
        [$next] = $loaded->update(new GridPosterLoadedMsg(0, '▀▀▀', 98, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame('▀▀▀', $card->posterImage);
        self::assertSame(98, $card->imageId);
    }

    // ---- PhotoAlbumScreen (screens-014 adopter) ---------------------------

    private function albumScreenWith(PosterLoader $posters, int $photoCount = 4): PhotoAlbumScreen
    {
        $photos = [];
        for ($i = 0; $i < $photoCount; $i++) {
            $photos[] = [
                'id' => "p{$i}",
                'name' => "p{$i}.jpg",
                'thumbnail_url' => 'https://srv/t.png',
                'full_url' => 'https://srv/t.png',
            ];
        }

        $album = PhotoAlbum::fromArray([
            'id' => 'a0',
            'date' => '2026-06-23',
            'photo_count' => $photoCount,
            'photos' => $photos,
        ]);

        return new PhotoAlbumScreen($album, $posters, 'https://srv', cols: 120, rows: 40);
    }

    #[DataProvider('libraryScreenOverlayModesProvider')]
    public function testPhotoAlbumScreenPassesPixelBytesToWithImageNotMarkerBlock(Mosaic $mosaic): void
    {
        $loader = new PosterLoader($mosaic);
        $expectedBytes = "\x1bP0;0;0;s14;9#0;0;0;0;0;0;0;0;0MM\xb0\x1b\\";
        self::seedImageLayer($loader, 13, $expectedBytes);

        $screen = $this->albumScreenWith($loader);
        [$next] = $screen->update(new GridPosterLoadedMsg(0, "▀▀▀\n▄▄▄", 13, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame(
            $expectedBytes,
            $card->posterImage,
            'PhotoAlbumScreen must store pixel bytes, not the marker',
        );
        self::assertSame(13, $card->imageId);
    }

    public function testPhotoAlbumScreenFallsBackToMarkerWhenImageIdNotInLayer(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());

        $screen = $this->albumScreenWith($loader);
        [$next] = $screen->update(new GridPosterLoadedMsg(0, '▀▀▀', 97, 'digest'));

        $card = $next->grid()->item(0);
        self::assertNotNull($card);
        self::assertSame('▀▀▀', $card->posterImage);
        self::assertSame(97, $card->imageId);
    }

    // ---- PhotoViewerScreen (screens-014 fullscreen body) ------------------

    private function viewerScreen(PosterLoader $posters, string $full = 'https://srv/f.png'): PhotoViewerScreen
    {
        $photos = [['id' => 'p0', 'name' => 'p0.jpg', 'thumbnail_url' => $full, 'full_url' => $full]];
        $album = PhotoAlbum::fromArray([
            'id' => 'a0',
            'date' => '2026-06-23',
            'photo_count' => 1,
            'photos' => $photos,
        ]);
        $transport = (new FakeTransport())->json(200, [
            'photo' => ['id' => 'p0', 'name' => 'p0.jpg', 'full_url' => $full],
        ]);

        return new PhotoViewerScreen(
            $album,
            0,
            new PhotosStore(new ApiClient('https://srv', $transport)),
            $posters,
            'https://srv',
            cols: 120,
            rows: 40,
        );
    }

    public function testPhotoViewerEmbedsMarkerBlockOverLiveLayerImageOnOverlayModes(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());
        self::seedImageLayer($loader, 4, "\x1bP4#0;0qq\x1b\\");

        $screen = $this->viewerScreen($loader);
        [$shown] = $screen->update(new PhotoImageLoadedMsg($screen->gen(), 'FALLBACK-BODY', 4, 'd4'));

        $view = $shown->view();
        self::assertStringContainsString(
            ImageOverlay::marker(4),
            $view,
            'overlay modes must embed the marker referencing the live layer image',
        );
        self::assertStringNotContainsString(
            'FALLBACK-BODY',
            $view,
            'raw marker text is not the paintable payload on overlay modes',
        );
    }

    public function testPhotoViewerKeepsMarkerBodyWhenLayerPlacementMissing(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());

        $screen = $this->viewerScreen($loader);
        [$shown] = $screen->update(new PhotoImageLoadedMsg($screen->gen(), 'MARKER-BODY', 42, 'd42'));

        self::assertStringContainsString('MARKER-BODY', $shown->view());
    }

    public function testPhotoViewerStillPaintsAnsiOnInlineModes(): void
    {
        $loader = new PosterLoader(Mosaic::halfBlock());

        $screen = $this->viewerScreen($loader);
        [$shown] = $screen->update(new PhotoImageLoadedMsg($screen->gen(), "▀▀▀\n▄▄▄"));

        self::assertStringContainsString('▀▀▀', $shown->view());
    }

    // ---- BrowseScreen (screens-038 converger, r1 issue 1) ----------------

    private function browseScreenWith(PosterLoader $posters): BrowseScreen
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return new BrowseScreen(
            AuthUser::fromArray(['id' => 'u', 'username' => 'joe', 'display_name' => 'Joe Huss']),
            new LibrariesStore($api),
            new MediaStore($api),
            new FavoritesStore($api),
            $posters,
            'https://srv',
            cols: 120,
            rows: 40,
        );
    }

    /** A BrowseScreen whose lib-a rail holds one placeholder card c1. */
    private function loadedBrowseScreen(PosterLoader $loader): BrowseScreen
    {
        $screen = $this->browseScreenWith($loader);
        [$withRails] = $screen->update(new LibrariesLoadedMsg([
            Library::fromArray(['id' => 'lib-a', 'name' => 'Movies', 'type' => 'movie']),
        ]));
        [$filled] = $withRails->update(new LibraryMediaLoadedMsg('lib-a', MediaPage::fromArray([
            'items' => [['id' => 'c1', 'name' => 'Card One', 'type' => 'movie', 'poster_url' => null]],
            'total' => 1,
            'limit' => 18,
            'offset' => 0,
        ])));

        return $filled;
    }

    public function testBrowseScreenPassesPixelBytesToWithImageNotMarkerBlock(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());
        $expectedBytes = "\x1bP0;0;0;s14;9#0;0;0;0;0;0;0;0;0MM\xb0\x1b\\";
        self::seedImageLayer($loader, 21, $expectedBytes);

        $screen = $this->loadedBrowseScreen($loader);
        [$next] = $screen->update(new PosterLoadedMsg('lib-a', 'c1', '▀▀▀', 21, 'd21'));

        $card = $next->rail('lib-a')?->cards[0] ?? null;
        self::assertNotNull($card);
        self::assertSame($expectedBytes, $card->posterImage, 'BrowseScreen must store pixel bytes, not the marker');
        self::assertSame(21, $card->imageId);
    }

    public function testBrowseScreenFallsBackToMarkerWhenImageIdNotInLayer(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());

        $screen = $this->loadedBrowseScreen($loader);
        [$next] = $screen->update(new PosterLoadedMsg('lib-a', 'c1', '▀▀▀', 91, 'd91'));

        $card = $next->rail('lib-a')?->cards[0] ?? null;
        self::assertNotNull($card);
        self::assertSame('▀▀▀', $card->posterImage);
        self::assertSame(91, $card->imageId);
    }

    // ---- DetailScreen (screens-038 converger, r1 issue 1) ----------------

    /** A loaded series container whose child grid holds the Season 1 card. */
    private function loadedDetailChildScreen(PosterLoader $loader): DetailScreen
    {
        $transport = (new FakeTransport())
            ->json(200, ['item' => [
                'id' => 'm1',
                'name' => 'My Show',
                'type' => 'series',
                'year' => 2020,
                'overview' => 'A test series.',
                'poster_url' => null,
                'stream_url' => 'https://srv/media/m1/stream?sig=x',
            ]])
            ->json(200, [
                'items' => [['id' => 's1', 'name' => 'Season 1', 'type' => 'season']],
                'total' => 1,
                'limit' => 50,
                'offset' => 0,
            ]);
        $api = new ApiClient('https://srv', $transport);
        $screen = new DetailScreen(
            'm1',
            'My Show',
            new MediaStore($api),
            new FavoritesStore($api),
            $loader,
            'https://srv',
            cols: 120,
            rows: 40,
        );

        $itemMsg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $itemMsg);
        [$withGrid, $childCmd] = $screen->update($itemMsg);
        self::assertInstanceOf(\Closure::class, $childCmd);

        $rangeMsg = null;
        foreach ($this->runBatch($childCmd) as $msg) {
            if ($msg instanceof ChildrenLoadedMsg) {
                $rangeMsg = $msg;
            }
        }
        self::assertInstanceOf(ChildrenLoadedMsg::class, $rangeMsg);

        [$loaded] = $withGrid->update($rangeMsg);

        return $loaded;
    }

    public function testDetailChildPosterPassesPixelBytesToWithImageNotMarkerBlock(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());
        $expectedBytes = "\x1bP0;0;0;s14;9#0;0;0;0;0;0;0;0;0MM\xb0\x1b\\";
        self::seedImageLayer($loader, 22, $expectedBytes);

        $screen = $this->loadedDetailChildScreen($loader);
        [$next] = $screen->update(new ChildPosterLoadedMsg('m1', 0, '▀▀▀', 22));

        $card = $next->childGrid()?->item(0);
        self::assertNotNull($card);
        self::assertSame($expectedBytes, $card->posterImage, 'child poster must store pixel bytes, not the marker');
        self::assertSame(22, $card->imageId);
    }

    public function testDetailChildPosterFallsBackToMarkerWhenImageIdNotInLayer(): void
    {
        $loader = new PosterLoader(Mosaic::sixel());

        $screen = $this->loadedDetailChildScreen($loader);
        [$next] = $screen->update(new ChildPosterLoadedMsg('m1', 0, '▀▀▀', 92));

        $card = $next->childGrid()?->item(0);
        self::assertNotNull($card);
        self::assertSame('▀▀▀', $card->posterImage);
        self::assertSame(92, $card->imageId);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Runs a batch of async commands and returns the resulting messages.
     * Mirrors the pattern used by LibraryScreenTest to properly handle BatchMsg.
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
        $timer = null;
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            function ($v) use (&$state, $settle): void {
                $state['value'] = $v;
                $state['done'] = true;
                $settle();
            },
            function ($e) use (&$state, $settle): void {
                $state['error'] = $e;
                $state['done'] = true;
                $settle();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            if ($timer !== null) {
                Loop::cancelTimer($timer);
            }
        }

        if (!$state['done']) {
            throw new \RuntimeException('cmd did not settle in time');
        }
        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }
}
