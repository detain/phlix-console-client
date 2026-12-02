<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Msg\MusicArtistsFailedMsg;
use Phlix\Console\Msg\MusicArtistsRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenMusicForArtistMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\MusicArtistsScreen;
use Phlix\Console\Store\MusicArtistsRange;
use Phlix\Console\Store\MusicArtistsStore;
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
 * [review phlix-console-screens-010] Behaviour tests for the Music → Artists
 * leg. Mirrors the LibraryScreenTest/MusicScreenTest structure: init paging,
 * selection movement with clamps, the merged loaded-window bounds (the
 * [screens-061] min/max pattern), superseded-generation drops, the Enter/Esc/q
 * arms, and the failure/session-expired error arms.
 */
final class MusicArtistsScreenTest extends TestCase
{
    /** Chrome height is 8, so rows=40 → body 32 → viewport 30 rows. */
    private const VIEWPORT_ROWS = 30;
    /** viewportRows - 1 + OVERSCAN(5): index the initial window ends at. */
    private const INITIAL_WINDOW_END = 34;

    private function screenWith(FakeTransport $transport): MusicArtistsScreen
    {
        $api = new ApiClient('https://srv', $transport);

        return new MusicArtistsScreen(new MusicArtistsStore($api), cols: 120, rows: 40);
    }

    /** A `/music/artists` page whose artist names carry their absolute index. */
    private function artistPage(int $offset, int $count, int $total): array
    {
        $artists = [];
        for ($i = 0; $i < $count; $i++) {
            $abs = $offset + $i;
            $artists[] = ['name' => 'Artist ' . $abs, 'album_count' => $abs % 40];
        }

        return ['artists' => $artists, 'total' => $total, 'limit' => 100, 'offset' => $offset];
    }

    /** A screen whose first window has loaded over a $total-artist library. */
    private function loaded(int $total = 300): MusicArtistsScreen
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->artistPage(0, 100, $total)));
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(MusicArtistsRangeLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    private function artist(int $albumCount = 1): \Phlix\Console\Api\Dto\MusicArtist
    {
        return new \Phlix\Console\Api\Dto\MusicArtist('Splice', null, $albumCount, 0, false, []);
    }

    // ---- init / loading -------------------------------------------------

    public function testInitFetchesTheArtistWindowAndStampsItsGeneration(): void
    {
        $transport = (new FakeTransport())->json(200, $this->artistPage(0, 100, 300));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(MusicArtistsRangeLoadedMsg::class, $msg);
        self::assertSame(0, $msg->generation);
        self::assertSame(300, $msg->range->total);
        self::assertStringContainsString('/api/v1/music/artists', $transport->requestAt(0)['url']);
    }

    public function testInitWindowIsClippedToViewportPlusOverscan(): void
    {
        $msg = $this->runCmd($this->screenWith((new FakeTransport())->json(200, $this->artistPage(0, 100, 300)))->init());
        self::assertInstanceOf(MusicArtistsRangeLoadedMsg::class, $msg);

        // The store slices to the requested [0, initialWindowEnd] window: the
        // page carried 100 artists, the range carries 35 (indices 0..34).
        self::assertSame(0, array_key_first($msg->range->artists));
        self::assertSame(self::INITIAL_WINDOW_END, array_key_last($msg->range->artists));
        self::assertCount(self::INITIAL_WINDOW_END + 1, $msg->range->artists);
    }

    public function testLoadingViewBeforeData(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());

        self::assertFalse($screen->isLoaded());
        self::assertStringContainsString('Loading artists', $screen->view());
        self::assertStringContainsString('Music Artists', $screen->view(), 'the title fills the header during load');
    }

    public function testLoadedScreenClearsTheLoadingState(): void
    {
        $loaded = $this->loaded();

        self::assertTrue($loaded->isLoaded());
        self::assertSame(300, $loaded->total());
        self::assertStringContainsString('Artist 0', $loaded->view());
    }

    // ---- table rendering -------------------------------------------------

    public function testTheArtistTableRendersWithHeaders(): void
    {
        $view = $this->loaded()->view();

        self::assertStringContainsString('Artist', $view);
        self::assertStringContainsString('Albums', $view);
        self::assertStringContainsString('Artist 1', $view);
    }

    public function testTheSelectedArtistRowRendersReverseVideo(): void
    {
        $loaded = $this->loaded();

        self::assertTrue(self::hasReverse($this->lineContaining($loaded->view(), 'Artist 0')), 'the selected artist row is reversed');
        self::assertFalse(self::hasReverse($this->lineContaining($loaded->view(), 'Artist 1')), 'the unselected row is not reversed');

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertTrue(self::hasReverse($this->lineContaining($down->view(), 'Artist 1')), 'the highlight follows the selection');
        self::assertFalse(self::hasReverse($this->lineContaining($down->view(), 'Artist 0')));
    }

    public function testTheHintCarriesThePositionTail(): void
    {
        $loaded = $this->loaded();
        self::assertStringContainsString('1/300', $loaded->view());

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertStringContainsString('2/300', $down->view());
    }

    public function testTheBodyIsAViewportWindowNotTheWholeLoadedMap(): void
    {
        // 35 artists are loaded (indices 0..34) but only 30 viewport rows show.
        $loaded = $this->loaded();
        self::assertStringNotContainsString('Artist 34', $loaded->view(), 'rows below the fold stay unrendered');

        [$at30] = $this->walkDown($loaded, 30);
        self::assertStringContainsString('Artist 34', $at30->view(), 'the window scrolls to follow the selection');
        self::assertStringNotContainsString('Artist 0', $at30->view(), 'the top of the list scrolled off');
    }

    // ---- selection / paging ---------------------------------------------

    public function testDownAndUpMoveTheSelectionAndClamp(): void
    {
        $loaded = $this->loaded();
        self::assertSame(0, $loaded->selectedIndex());

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex());
        self::assertSame('Artist 1', $down->selectedArtist()?->name);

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
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->artistPage(0, 100, 300)));
        $loaded = $screen->update($this->runCmd($screen->init()))[0]; // window [0,34]

        // Walk one past the loaded window: index 35.
        [$next, $cmd] = $this->walkDown($loaded, self::INITIAL_WINDOW_END + 1 - $loaded->selectedIndex(), stopOnFetch: true);

        self::assertNotNull($cmd, 'a selection past the window arms a fetch');
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(MusicArtistsRangeLoadedMsg::class, $msg);

        [$grown] = $next->update($msg);
        $artists = $grown->artistsByIndex();
        self::assertArrayHasKey(69, $artists, 'the new window reached further down the list');
        self::assertSame(35, $grown->selectedIndex());
    }

    public function testPagingCrossesAStorePageBoundaryWithASecondRequest(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->artistPage(0, 100, 300))    // init → offset 0
            ->json(200, $this->artistPage(100, 100, 300)); // the boundary fetch → offset 100
        $screen = $this->screenWith($transport);
        $loaded = $screen->update($this->runCmd($screen->init()))[0]; // window [0,34]

        // First refetch (index 35): still inside store page 0 → served from cache.
        [$at35, $cmd1] = $this->walkDown($loaded, 35, stopOnFetch: true);
        $msg1 = $this->runCmd($cmd1);
        self::assertInstanceOf(MusicArtistsRangeLoadedMsg::class, $msg1);
        [$grown] = $at35->update($msg1); // window [0,69]

        // Walk to index 70: the fetch window [36,104] straddles the 100-item
        // page boundary, so the store must issue a second HTTP request.
        [$at70, $cmd2] = $this->walkDown($grown, 70 - $grown->selectedIndex(), stopOnFetch: true);
        self::assertNotNull($cmd2);
        $msg2 = $this->runCmd($cmd2);
        self::assertInstanceOf(MusicArtistsRangeLoadedMsg::class, $msg2);

        [$deep] = $at70->update($msg2);

        self::assertSame(2, $transport->requestCount(), 'only the boundary-crossing window hit the wire again');
        self::assertStringContainsString('offset=100', $transport->requestAt(1)['url']);
        self::assertArrayHasKey(100, $deep->artistsByIndex(), 'the second page spliced in at its absolute indices');
        self::assertSame(70, $deep->selectedIndex());
    }

    public function testLoadedWindowBoundsUnionAcrossArrivals(): void
    {
        // The per-arrival bounds merge incrementally [screens-061]: a distant
        // window landing later extends the tracked window, it never replaces
        // it. Walking between the two pages stays inside the union, so no
        // refetch is armed. A "last arrival wins" bound would arm one at 0 -> 1.
        $screen = $this->screenWith((new FakeTransport())->pending());
        $a = $this->artist();

        [$near] = $screen->update(new MusicArtistsRangeLoadedMsg(new MusicArtistsRange([0 => $a, 1 => $a], 5000), 0));
        [$wide] = $near->update(new MusicArtistsRangeLoadedMsg(new MusicArtistsRange([100 => $a, 101 => $a], 5000), 0));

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

        [$distant] = $screen->update(new MusicArtistsRangeLoadedMsg(new MusicArtistsRange([100 => $this->artist(), 101 => $this->artist()], 5000), 0));

        [, $cmd] = $distant->update(new KeyMsg(KeyType::Down));
        self::assertNotNull($cmd, '1 sits below the loaded window [100, 101]: a fetch is armed');
    }

    public function testSupersededRangeResultIsDropped(): void
    {
        $loaded = $this->loaded();
        $stale = new MusicArtistsRangeLoadedMsg(new MusicArtistsRange([], 999), 5);

        [$same] = $loaded->update($stale);

        self::assertSame($loaded, $same, 'a result from another generation is ignored');
        self::assertSame(300, $same->total());
    }

    public function testSelectionClampsWhenAReloadReturnsFewerArtists(): void
    {
        $loaded = $this->loaded();
        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex());

        [$reloaded] = $down->update(new MusicArtistsRangeLoadedMsg(new MusicArtistsRange([0 => $this->artist()], 1), 0));

        self::assertSame(0, $reloaded->selectedIndex(), 'the cursor is clamped into the smaller list');
    }

    // ---- navigation arms -------------------------------------------------

    public function testEnterOpensTheSelectedArtist(): void
    {
        $loaded = $this->loaded();
        [$down] = $loaded->update(new KeyMsg(KeyType::Down));

        [$same, $cmd] = $down->update(new KeyMsg(KeyType::Enter));

        $msg = $cmd?->__invoke();
        self::assertInstanceOf(OpenMusicForArtistMsg::class, $msg);
        self::assertSame('Artist 1', $msg->artistName);
        self::assertSame($down, $same, 'opening does not mutate the screen');
    }

    public function testEnterOnAnUnloadedCellIsANoOp(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd, 'no album list opens for a not-yet-loaded row');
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

    public function testEmptyArtistListRendersTheEmptyStateAndArmsNothing(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->artistPage(0, 0, 0)));
        [$loaded] = $screen->update($this->runCmd($screen->init()));

        self::assertTrue($loaded->isLoaded());
        self::assertNull($loaded->selectedArtist());
        self::assertStringContainsString('No artists in this library.', $loaded->view());

        [$down, $downCmd] = $loaded->update(new KeyMsg(KeyType::Down));
        [, $enterCmd] = $loaded->update(new KeyMsg(KeyType::Enter));
        self::assertSame($loaded, $down, 'no artists → no movement');
        self::assertNull($downCmd);
        self::assertNull($enterCmd);
    }

    // ---- error arms -------------------------------------------------------

    public function testInitFailureShowsTheErrorLine(): void
    {
        $screen = $this->screenWith((new FakeTransport())->fail(new \RuntimeException('boom')));

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(MusicArtistsFailedMsg::class, $msg);

        [$failed] = $screen->update($msg);
        self::assertTrue($failed->isLoaded(), 'the error frame replaces the skeleton');
        self::assertStringContainsString('Could not load more artists.', $failed->view());
        self::assertStringContainsString('Could not load more artists.', (string) $failed->error());
    }

    public function testFailedMessageArmsTheErrorFrameDirectly(): void
    {
        [$failed] = $this->loaded()->update(new MusicArtistsFailedMsg('Could not load more artists.'));

        self::assertStringContainsString('Could not load more artists.', $failed->view());
    }

    public function testASuccessfulRangeAfterAnErrorClearsTheFrame(): void
    {
        [$failed] = $this->loaded()->update(new MusicArtistsFailedMsg('boom'));

        [$next] = $failed->update(new MusicArtistsRangeLoadedMsg(new MusicArtistsRange([0 => $this->artist()], 300), 0));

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

        self::assertInstanceOf(MusicArtistsScreen::class, $resized);
        self::assertIsString($resized->view());
        self::assertStringContainsString('Artist 0', $resized->view());
    }

    public function testBreadcrumbLabelAndWithCrumbs(): void
    {
        $loaded = $this->loaded();
        self::assertSame('Artists', $loaded->crumbLabel());

        $withCrumbs = $loaded->withCrumbs(['Home', 'Music']);
        self::assertStringContainsString('Home', $withCrumbs->view());
        self::assertStringContainsString('›', $withCrumbs->view());
    }

    // ---- helpers ----------------------------------------------------------

    /**
     * Press Down $steps times, optionally halting at the first step that arms
     * a fetch. Returns [screen, armedCmd-or-null].
     *
     * @return array{0: MusicArtistsScreen, 1: ?\Closure}
     */
    private function walkDown(MusicArtistsScreen $screen, int $steps, bool $stopOnFetch = false): array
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
