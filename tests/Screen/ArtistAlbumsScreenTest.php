<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Album;
use Phlix\Console\Msg\MusicFailedMsg;
use Phlix\Console\Msg\MusicRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAlbumMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\ArtistAlbumsScreen;
use Phlix\Console\Store\ArtistAlbumsStore;
use Phlix\Console\Store\MusicRange;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;

/**
 * [review phlix-console-screens-010] Behaviour tests for the Artists → Albums
 * leg (the discography of one artist). Mirrors the LibraryScreenTest /
 * MusicScreenTest structure: the artist-scoped init fetch, selection movement
 * with clamps, the merged loaded-window bounds (the [screens-061] min/max
 * pattern), superseded-generation drops, the Enter/Esc/q arms, and the
 * failure/session-expired error arms.
 */
final class ArtistAlbumsScreenTest extends TestCase
{
    private const ARTIST = 'Metallica';
    /** Chrome height is 8, so rows=40 → body 32 → viewport 30 rows. */
    private const INITIAL_WINDOW_END = 34;

    private function screenWith(FakeTransport $transport): ArtistAlbumsScreen
    {
        $api = new ApiClient('https://srv', $transport);

        return new ArtistAlbumsScreen(new ArtistAlbumsStore($api, self::ARTIST), self::ARTIST, cols: 120, rows: 40);
    }

    /** A `/music/albums?artist=…` page whose album names carry their absolute index. */
    private function albumPage(int $offset, int $count, int $total): array
    {
        $albums = [];
        for ($i = 0; $i < $count; $i++) {
            $abs = $offset + $i;
            $albums[] = [
                'name' => 'Album ' . $abs,
                'artist' => self::ARTIST,
                'year' => $abs === 3 ? null : 1980 + ($abs % 40),
                'track_count' => $abs % 15,
                'tracks' => [],
            ];
        }

        return ['albums' => $albums, 'total' => $total, 'limit' => 100, 'offset' => $offset];
    }

    /** A screen whose first window has loaded over a $total-album discography. */
    private function loaded(int $total = 300): ArtistAlbumsScreen
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->albumPage(0, 100, $total)));
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(MusicRangeLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    private function album(string $name = 'Ride the Lightning'): Album
    {
        return new Album($name, self::ARTIST, 1984, 10, []);
    }

    // ---- init / loading -------------------------------------------------

    public function testInitFetchesTheArtistScopedAlbumWindow(): void
    {
        $transport = (new FakeTransport())->json(200, $this->albumPage(0, 100, 300));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(MusicRangeLoadedMsg::class, $msg);
        self::assertSame(0, $msg->generation);
        self::assertSame(300, $msg->range->total);
        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/music/albums', $url);
        self::assertStringContainsString('artist=' . self::ARTIST, $url, 'the discography fetch is scoped to the artist');
    }

    public function testInitWindowIsClippedToViewportPlusOverscan(): void
    {
        $msg = $this->runCmd($this->screenWith((new FakeTransport())->json(200, $this->albumPage(0, 100, 300)))->init());
        self::assertInstanceOf(MusicRangeLoadedMsg::class, $msg);

        // The store slices to the requested [0, initialWindowEnd] window: the
        // page carried 100 albums, the range carries 35 (indices 0..34).
        self::assertSame(0, array_key_first($msg->range->albums));
        self::assertSame(self::INITIAL_WINDOW_END, array_key_last($msg->range->albums));
        self::assertCount(self::INITIAL_WINDOW_END + 1, $msg->range->albums);
    }

    public function testLoadingViewBeforeData(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());

        self::assertFalse($screen->isLoaded());
        self::assertStringContainsString('Loading albums', $screen->view());
        self::assertStringContainsString(self::ARTIST, $screen->view(), 'the artist fills the header during load');
    }

    public function testLoadedScreenClearsTheLoadingState(): void
    {
        $loaded = $this->loaded();

        self::assertTrue($loaded->isLoaded());
        self::assertSame(300, $loaded->total());
        self::assertStringContainsString('Album 0', $loaded->view());
    }

    // ---- table rendering -------------------------------------------------

    public function testTheAlbumTableRendersWithHeaders(): void
    {
        $view = $this->loaded()->view();

        self::assertStringContainsString('Album', $view);
        self::assertStringContainsString('Year', $view);
        self::assertStringContainsString('Tracks', $view);
        self::assertStringContainsString('Album 1', $view);
        self::assertStringContainsString('1981', $view, 'the year renders');
    }

    public function testAMissingYearRendersAsADash(): void
    {
        // albumPage() nulls the year of index 3 → the row shows an em dash.
        self::assertStringContainsString('—', $this->loaded()->view());
    }

    public function testTheSelectedAlbumRowRendersReverseVideo(): void
    {
        $loaded = $this->loaded();

        self::assertTrue(self::hasReverse($this->lineContaining($loaded->view(), 'Album 0')), 'the selected album row is reversed');
        self::assertFalse(self::hasReverse($this->lineContaining($loaded->view(), 'Album 1')), 'the unselected row is not reversed');

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertTrue(self::hasReverse($this->lineContaining($down->view(), 'Album 1')), 'the highlight follows the selection');
        self::assertFalse(self::hasReverse($this->lineContaining($down->view(), 'Album 0')));
    }

    public function testTheStaticHintLineRenders(): void
    {
        self::assertStringContainsString('Esc  back', $this->loaded()->view());
    }

    public function testTheBodyIsAViewportWindowNotTheWholeLoadedMap(): void
    {
        // 35 albums are loaded (indices 0..34) but only 30 viewport rows show.
        $loaded = $this->loaded();
        self::assertStringNotContainsString('Album 34', $loaded->view(), 'rows below the fold stay unrendered');

        [$at30] = $this->walkDown($loaded, 30);
        self::assertStringContainsString('Album 34', $at30->view(), 'the window scrolls to follow the selection');
        self::assertStringNotContainsString('Album 0', $at30->view(), 'the top of the list scrolled off');
    }

    // ---- selection / paging ---------------------------------------------

    public function testDownAndUpMoveTheSelectionAndClamp(): void
    {
        $loaded = $this->loaded();
        self::assertSame(0, $loaded->selectedIndex());

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex());
        self::assertSame('Album 1', $down->selectedAlbum()?->name);

        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->selectedIndex());

        [$clamped] = $up->update(new KeyMsg(KeyType::Up));
        self::assertSame($up, $clamped, 'up at the top is a no-op');
    }

    public function testMovingWithinTheLoadedWindowDoesNotRefetch(): void
    {
        $loaded = $this->loaded();

        [$down, $cmd] = $loaded->update(new KeyMsg(KeyType::Down));

        self::assertSame(1, $down->selectedIndex());
        self::assertNull($cmd, 'no fetch when the selection stays inside the requested window');
    }

    public function testScrollingToANewWindowIssuesAFetchThatExtendsTheLoadedMap(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->albumPage(0, 100, 300)));
        $loaded = $screen->update($this->runCmd($screen->init()))[0]; // window [0,34]

        // Walk one past the loaded window: index 35.
        [$next, $cmd] = $this->walkDown($loaded, self::INITIAL_WINDOW_END + 1, stopOnFetch: true);

        self::assertNotNull($cmd, 'a selection past the window arms a fetch');
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(MusicRangeLoadedMsg::class, $msg);

        [$grown] = $next->update($msg);
        $albums = $grown->albumsByIndex();
        self::assertArrayHasKey(69, $albums, 'the new window reached further down the discography');
        self::assertSame(35, $grown->selectedIndex());
    }

    public function testPagingCrossesAStorePageBoundaryWithASecondRequest(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->albumPage(0, 100, 300))    // init → offset 0
            ->json(200, $this->albumPage(100, 100, 300)); // the boundary fetch → offset 100
        $screen = $this->screenWith($transport);
        $loaded = $screen->update($this->runCmd($screen->init()))[0]; // window [0,34]

        // First refetch (index 35): still inside store page 0 → served from cache.
        [$at35, $cmd1] = $this->walkDown($loaded, 35, stopOnFetch: true);
        $msg1 = $this->runCmd($cmd1);
        self::assertInstanceOf(MusicRangeLoadedMsg::class, $msg1);
        [$grown] = $at35->update($msg1); // window [0,69]

        // Walk to index 70: the fetch window [36,104] straddles the 100-item
        // page boundary, so the store must issue a second HTTP request.
        [$at70, $cmd2] = $this->walkDown($grown, 70 - $grown->selectedIndex(), stopOnFetch: true);
        self::assertNotNull($cmd2);
        $msg2 = $this->runCmd($cmd2);
        self::assertInstanceOf(MusicRangeLoadedMsg::class, $msg2);

        [$deep] = $at70->update($msg2);

        self::assertSame(2, $transport->requestCount(), 'only the boundary-crossing window hit the wire again');
        self::assertStringContainsString('offset=100', $transport->requestAt(1)['url']);
        self::assertArrayHasKey(100, $deep->albumsByIndex(), 'the second page spliced in at its absolute indices');
        self::assertSame(70, $deep->selectedIndex());
    }

    public function testLoadedWindowBoundsUnionAcrossArrivals(): void
    {
        // The per-arrival bounds merge incrementally [screens-061]: a distant
        // window landing later extends the tracked window, it never replaces
        // it. Walking between the two pages stays inside the union, so no
        // refetch is armed. A "last arrival wins" bound would arm one at 0 -> 1.
        $screen = $this->screenWith((new FakeTransport())->pending());
        $a = $this->album();

        [$near] = $screen->update(new MusicRangeLoadedMsg(new MusicRange([0 => $a, 1 => $a], 5000), 0));
        [$wide] = $near->update(new MusicRangeLoadedMsg(new MusicRange([100 => $a, 101 => $a], 5000), 0));

        [$step1, $cmd1] = $wide->update(new KeyMsg(KeyType::Down));
        self::assertNull($cmd1, '0 -> 1 stays inside the merged window [0, 101]');

        [$step2, $cmd2] = $step1->update(new KeyMsg(KeyType::Down));
        self::assertNull($cmd2, 'the gap between the windows is covered by the union bounds');
        self::assertSame(2, $step2->selectedIndex());
    }

    public function testFirstArrivalBoundsComeFromThePageNotFromTheSentinel(): void
    {
        // A first page that does not include index 0 must not leave 0 treated
        // as loaded (a plain min-merge over the [0,0] sentinel would arm no
        // fetch here; the exact bounds arm one).
        $screen = $this->screenWith((new FakeTransport())->pending());

        [$distant] = $screen->update(new MusicRangeLoadedMsg(new MusicRange([100 => $this->album(), 101 => $this->album()], 5000), 0));

        [, $cmd] = $distant->update(new KeyMsg(KeyType::Down));
        self::assertNotNull($cmd, '1 sits below the loaded window [100, 101]: a fetch is armed');
    }

    public function testSupersededRangeResultIsDropped(): void
    {
        $loaded = $this->loaded();
        $stale = new MusicRangeLoadedMsg(new MusicRange([], 999), 5);

        [$same] = $loaded->update($stale);

        self::assertSame($loaded, $same, 'a result from another generation is ignored');
        self::assertSame(300, $same->total());
    }

    public function testSelectionClampsWhenAReloadReturnsFewerAlbums(): void
    {
        $loaded = $this->loaded();
        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex());

        [$reloaded] = $down->update(new MusicRangeLoadedMsg(new MusicRange([0 => $this->album()], 1), 0));

        self::assertSame(0, $reloaded->selectedIndex(), 'the cursor is clamped into the smaller list');
    }

    // ---- navigation arms -------------------------------------------------

    public function testEnterOpensTheSelectedAlbum(): void
    {
        $loaded = $this->loaded();
        [$down] = $loaded->update(new KeyMsg(KeyType::Down));

        [$same, $cmd] = $down->update(new KeyMsg(KeyType::Enter));

        $msg = $cmd?->__invoke();
        self::assertInstanceOf(OpenAlbumMsg::class, $msg);
        self::assertSame('Album 1', $msg->album->name);
        self::assertSame($down, $same, 'opening does not mutate the screen');
    }

    public function testEnterOnAnUnloadedCellIsANoOp(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd, 'no track list opens for a not-yet-loaded row');
    }

    public function testEscapeAndQNavigateBack(): void
    {
        $loaded = $this->loaded();

        [, $escCmd] = $loaded->update(new KeyMsg(KeyType::Escape));
        [, $qCmd] = $loaded->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertInstanceOf(NavigateBackMsg::class, $escCmd?->__invoke());
        self::assertInstanceOf(NavigateBackMsg::class, $qCmd?->__invoke(), 'q is a back key here (unlike the browse grids)');
    }

    public function testUnhandledKeyAndMessageAreNoOps(): void
    {
        $loaded = $this->loaded();

        [$afterKey, $keyCmd] = $loaded->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame($loaded, $afterKey);
        self::assertNull($keyCmd);

        [$afterMsg, $msgCmd] = $loaded->update(new SessionExpiredMsg('ignored here'));
        self::assertSame($loaded, $afterMsg);
        self::assertNull($msgCmd);
    }

    // ---- empty state ------------------------------------------------------

    public function testEmptyDiscographyRendersTheEmptyStateAndArmsNothing(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->albumPage(0, 0, 0)));
        [$loaded] = $screen->update($this->runCmd($screen->init()));

        self::assertTrue($loaded->isLoaded());
        self::assertNull($loaded->selectedAlbum());
        self::assertStringContainsString('No albums by ' . self::ARTIST . '.', $loaded->view());

        [$down, $downCmd] = $loaded->update(new KeyMsg(KeyType::Down));
        [, $enterCmd] = $loaded->update(new KeyMsg(KeyType::Enter));
        self::assertSame($loaded, $down, 'no albums → no movement');
        self::assertNull($downCmd);
        self::assertNull($enterCmd);
    }

    // ---- error arms -------------------------------------------------------

    public function testInitFailureShowsTheErrorLine(): void
    {
        $screen = $this->screenWith((new FakeTransport())->fail(new \RuntimeException('boom')));

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(MusicFailedMsg::class, $msg);

        [$failed] = $screen->update($msg);
        self::assertTrue($failed->isLoaded(), 'the error frame replaces the skeleton');
        self::assertStringContainsString('Could not load more albums.', $failed->view());
        self::assertStringContainsString('Could not load more albums.', (string) $failed->error());
    }

    public function testFailedMessageArmsTheErrorFrameDirectly(): void
    {
        [$failed] = $this->loaded()->update(new MusicFailedMsg('Could not load more albums.'));

        self::assertStringContainsString('Could not load more albums.', $failed->view());
    }

    public function testASuccessfulRangeAfterAnErrorClearsTheFrame(): void
    {
        [$failed] = $this->loaded()->update(new MusicFailedMsg('boom'));

        [$next] = $failed->update(new MusicRangeLoadedMsg(new MusicRange([0 => $this->album()], 300), 0));

        self::assertNull($next->error());
        self::assertStringNotContainsString('boom', $next->view());
    }

    public function testAuthFailureBecomesSessionExpired(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(401, ['error' => 'unauthorized']));

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    // ---- resize / chrome --------------------------------------------------

    public function testResizeReflowsAndKeepsRendering(): void
    {
        $loaded = $this->loaded();

        [$resized] = $loaded->update(new WindowSizeMsg(80, 24));

        self::assertInstanceOf(ArtistAlbumsScreen::class, $resized);
        self::assertIsString($resized->view());
        self::assertStringContainsString('Album 0', $resized->view());
    }

    public function testBreadcrumbLabelIsTheArtistAndWithCrumbsRendersTheTrail(): void
    {
        $loaded = $this->loaded();
        self::assertSame(self::ARTIST, $loaded->crumbLabel());

        $withCrumbs = $loaded->withCrumbs(['Home', 'Music', 'Artists']);
        self::assertStringContainsString('Home', $withCrumbs->view());
        self::assertStringContainsString('›', $withCrumbs->view());
    }

    // ---- helpers ----------------------------------------------------------

    /**
     * Press Down $steps times, optionally halting at the first step that arms
     * a fetch. Returns [screen, armedCmd-or-null].
     *
     * @return array{0: ArtistAlbumsScreen, 1: ?\Closure}
     */
    private function walkDown(ArtistAlbumsScreen $screen, int $steps, bool $stopOnFetch = false): array
    {
        $cmd = null;
        for ($i = 0; $i < $steps; $i++) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Down));
            if ($stopOnFetch && $cmd !== null) {
                return [$screen, $cmd];
            }
        }

        return [$screen, $cmd];
    }

    /** True if a rendered line carries the SGR reverse attribute (7), however encoded. */
    private static function hasReverse(string $line): bool
    {
        return preg_match('/\e\[(?:[0-9;]*;)?7(?:;[0-9;]*)?m/', $line) === 1;
    }

    private function lineContaining(string $view, string $needle): string
    {
        foreach (explode("\n", $view) as $line) {
            if (str_contains($line, $needle)) {
                return $line;
            }
        }
        self::fail("no line contains [{$needle}]");
    }

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }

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
            $msg = $this->await($result->promise);

            return $msg instanceof Msg ? $msg : null;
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
