<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Screen\BooksScreen;
use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Screen\GridSweep;
use Phlix\Console\Screen\LibraryScreen;
use Phlix\Console\Screen\PhotoAlbumScreen;
use Phlix\Console\Screen\PhotosScreen;
use Phlix\Console\Screen\ReleasesGridArt;
use Phlix\Console\Screen\SearchScreen;
use Phlix\Console\Screen\Teardownable;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\PromiseHarness;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Image\Mosaic;

/**
 * [phlix-console-client__screens::S-screens-041, finding console-screens-043]
 * The grid-art screens compose poster sessions — image-layer placements tracked
 * in their {@see GridSweep} digest maps — and every exit door the App owns
 * (pop of a covered frame, quit walk, stack replace) drives them through
 * {@see Teardownable}. Before this step only DetailScreen released anything,
 * and only on its own Esc arm: a covered loading screen popped by the App kept
 * its whole poster session pinned in the shared loader forever.
 *
 * The companion law is the PlayerScreen console-playback-029 idiom: teardown
 * LATCHES, and a latched frame drops late arrivals — the poster arms write the
 * digest map through GridSweep::recordDigest() with no torn-down check, so a
 * fetch resolving after the release would re-splice dead digests into the
 * cleared map. That is what "popping a covered loading screen cancels its
 * in-flight fetches" means at the screen boundary: the result still lands in
 * the loop, but it changes nothing and pins nothing.
 */
final class GridArtScreensComposeTeardownTest extends TestCase
{
    use PromiseHarness;

    private ?SocketServer $socket = null;

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    /**
     * The seven screens the seat names: each must implement Teardownable and
     * compose it through the one concern (latch + arm + gate single-sourced in
     * {@see ReleasesGridArt}), not hand-roll its own teardown body.
     */
    public function testEveryGridArtScreenComposesTheSharedTeardown(): void
    {
        $screens = [
            BooksScreen::class,
            BrowseScreen::class,
            DetailScreen::class,
            LibraryScreen::class,
            PhotoAlbumScreen::class,
            PhotosScreen::class,
            SearchScreen::class,
        ];

        foreach ($screens as $class) {
            self::assertTrue(
                is_a($class, Teardownable::class, true),
                $class . ' must implement Teardownable so the App pop/quit/replace walk releases its poster session',
            );
            self::assertContains(
                ReleasesGridArt::class,
                self::traitsOf($class),
                $class . ' must compose the shared ReleasesGridArt concern (latch + update gate), not a hand-rolled teardown — '
                . 'directly or through its grid-sweep sibling ReleasesSweepArt',
            );
        }
    }

    /**
     * Every trait a class composes, transitively (class_uses answers only the
     * direct list, and the sweep screens reach the latch through
     * {@see ReleasesSweepArt}).
     *
     * @return list<string>
     */
    private static function traitsOf(string $class): array
    {
        $seen = [];
        $queue = array_values(class_uses($class));
        while ($queue !== []) {
            $trait = array_shift($queue);
            if (isset($seen[$trait])) {
                continue;
            }
            $seen[$trait] = true;
            foreach (array_values(class_uses($trait)) as $inner) {
                $queue[] = $inner;
            }
        }

        return array_keys($seen);
    }

    /**
     * The pinned screen leg (the seat's "pin one screen's teardown test"), on
     * LibraryScreen — the poster-session shape all five sweep screens share:
     * teardown releases the live placement, is idempotent, and a late poster
     * arrival on the torn-down frame changes nothing.
     */
    public function testTeardownReleasesThePosterSessionAndLateArrivalsDieOnTheLatch(): void
    {
        $port = $this->startPosterServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $screen = $this->loadedScreen($loader);

        $near = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $near->marker, 0, $near->imageId, $near->digest));
        self::assertArrayHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the fed poster is live before the teardown',
        );

        // The App's pop of this covered frame drives exactly this call.
        $screen->teardown();
        self::assertArrayNotHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'teardown releases the screen\'s whole poster session — the finding-043 leak closed',
        );

        // Idempotent: the quit walk may call it again after the pop already did.
        $screen->teardown();
        self::assertArrayNotHasKey($near->imageId, $loader->imageLayer(), 'a repeat teardown is a no-op, not an error');

        // The cancel law: the in-flight arrival that lands after teardown is
        // dropped untouched — it must not re-record its digest into the map
        // the release just cleared, and it must not move the dying frame.
        [$after, $cmd] = $screen->update(new GridPosterLoadedMsg(5, $near->marker, 0, $near->imageId, $near->digest));
        self::assertSame($screen, $after, 'the latched frame answers a late arrival with the untouched instance');
        self::assertNull($cmd, 'the late arrival dispatches nothing');

        // Even the back key is inert on a torn-down frame: it is not on top,
        // and a stray late dispatch must not emit a second NavigateBackMsg.
        [, $navCmd] = $after->update(new KeyMsg(KeyType::Escape));
        self::assertNull($navCmd, 'a torn-down frame emits no navigation — the pop it already took is not repeated');
    }

    /** A LibraryScreen with its first window loaded against $transport. */
    private function loadedScreen(PosterLoader $loader): LibraryScreen
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 50, 200, 50));
        $api = new ApiClient('https://srv', $transport);
        $screen = new LibraryScreen(
            'lib-a',
            'Movies',
            new MediaStore($api),
            new FacetsStore(new ApiClient('https://srv', new FakeTransport())),
            $loader,
            'https://srv',
            cols: 120,
            rows: 40,
        );

        $msgs = $this->runBatch($screen->init());
        self::assertNotEmpty($msgs);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $msgs[0]);
        foreach ($msgs as $msg) {
            [$screen] = $screen->update($msg);
        }

        return $screen;
    }

    /** A `/media` page whose item ids equal their absolute index. */
    private function pageResponse(int $offset, int $count, int $total, int $limit): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $abs = $offset + $i;
            $items[] = ['id' => (string) $abs, 'name' => 'Item ' . $abs, 'type' => 'movie'];
        }

        return ['items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /**
     * @return list<\SugarCraft\Core\Msg>
     */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();
        if ($result instanceof \SugarCraft\Core\BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    $msgs[] = $msg;
                }
            }

            return $msgs;
        }

        if ($result instanceof \SugarCraft\Core\AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof \SugarCraft\Core\Msg ? [$msg] : [];
        }

        return $result instanceof \SugarCraft\Core\Msg ? [$result] : [];
    }

    private function runCmd(\Closure $cmd): ?\SugarCraft\Core\Msg
    {
        $result = $cmd();
        if ($result instanceof \SugarCraft\Core\AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg;
        }

        return $result instanceof \SugarCraft\Core\Msg ? $result : null;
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
}
