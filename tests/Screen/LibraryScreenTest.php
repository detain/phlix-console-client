<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Msg\FacetsLoadedMsg;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\LibraryFailedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\PlayRequestedMsg;
use Phlix\Console\Msg\SearchDebouncedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShufflePlayFailedMsg;
use Phlix\Console\Msg\ShufflePlayDoneMsg;
use Phlix\Console\Msg\ShufflePlayMode;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Screen\GridSweep;
use Phlix\Console\Screen\LibraryScreen;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\LetterRail;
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
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Image\Mosaic;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

final class LibraryScreenTest extends TestCase
{
    use PromiseHarness;

    private ?SocketServer $socket = null;

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    private function screenWith(FakeTransport $transport, ?PosterLoader $posters = null, string $baseUrl = 'https://srv', ?FakeTransport $facetsTransport = null): LibraryScreen
    {
        $api = new ApiClient($baseUrl, $transport);
        // Use a separate transport for FacetsStore so it doesn't interfere with
        // MediaStore's response sequence. The FacetsStore is only used when the
        // user enters filter mode (pressing '/'), which most tests don't exercise;
        // the facet-chain tests (S-screens-37) script that transport explicitly.
        $facetsApi = new ApiClient($baseUrl, $facetsTransport ?? new FakeTransport());

        return new LibraryScreen(
            'lib-a',
            'Movies',
            new MediaStore($api),
            new FacetsStore($facetsApi),
            $posters ?? new PosterLoader(Mosaic::halfBlock()),
            $baseUrl,
            cols: 120,
            rows: 40,
        );
    }

    /** A `/media` page whose item ids equal their absolute index. */
    private function pageResponse(int $offset, int $count, int $total, int $limit, bool $posters = false): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $abs = $offset + $i;
            $row = ['id' => (string) $abs, 'name' => 'Item ' . $abs, 'type' => 'movie'];
            if ($posters) {
                $row['poster_url'] = "https://p/{$abs}.jpg";
            }
            $items[] = $row;
        }

        return ['items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /** Build a screen whose initial window has loaded $total items (range only). */
    private function loadedScreen(int $total = 200, bool $posters = false): LibraryScreen
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 50, $total, 50, $posters));
        $screen = $this->screenWith($transport);
        $range = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);

        return $screen->update($range)[0];
    }

    /** An A–Z index where #=0/10, A=10/90, M=100/100 (the rest empty), total 200. */
    private function letterIndexResponse(): array
    {
        $letters = [['letter' => '#', 'offset' => 0, 'count' => 10]];
        foreach (range('A', 'Z') as $letter) {
            if ($letter === 'A') {
                $letters[] = ['letter' => 'A', 'offset' => 10, 'count' => 90];
            } elseif ($letter === 'M') {
                $letters[] = ['letter' => 'M', 'offset' => 100, 'count' => 100];
            } else {
                $letters[] = ['letter' => $letter, 'offset' => 200, 'count' => 0];
            }
        }

        return ['letters' => $letters, 'total' => 200];
    }

    /** Build a screen with both the first window and the A–Z index loaded. */
    private function loadedWithIndex(): LibraryScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse());
        $screen = $this->screenWith($transport);
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$screen] = $screen->update($msg);
        }

        return $screen;
    }

    public function testInitFetchesTheFirstWindowClippedToTheViewport(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 50, 200, 50));
        $msgs = $this->runBatch($this->screenWith($transport)->init());

        self::assertInstanceOf(MediaRangeLoadedMsg::class, $msgs[0]);
        self::assertSame(200, $msgs[0]->range->total);
        self::assertArrayHasKey(0, $msgs[0]->range->items);
        self::assertArrayNotHasKey(49, $msgs[0]->range->items, 'clipped to the visible window, not the whole page');
    }

    public function testLoadingViewBeforeData(): void
    {
        $view = $this->screenWith(new FakeTransport())->view();

        self::assertStringContainsString('Loading', $view);
        self::assertStringContainsString('Movies', $view);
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
        $view = $this->loadedScreen(200)->withShimmerPhase(5)->view();

        self::assertStringNotContainsString('▒', $view, 'the shimmer band disappears once the grid is loaded');
        self::assertStringContainsString('200 items', $view);
    }

    public function testIsLoadingIsTrueBeforeLoadAndFalseAfter(): void
    {
        self::assertTrue($this->screenWith(new FakeTransport())->isLoading(), 'a fresh screen is loading');
        self::assertFalse($this->loadedScreen(200)->isLoading(), 'a populated screen is not loading');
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

    public function testRangeLoadedPopulatesTheGrid(): void
    {
        $loaded = $this->loadedScreen(200);

        self::assertTrue($loaded->isLoaded());
        self::assertSame(200, $loaded->grid()->total());
        self::assertSame('0', $loaded->grid()->item(0)?->id);
        self::assertStringContainsString('200 items', $loaded->view());
    }

    public function testEmptyLibraryRenders(): void
    {
        $loaded = $this->loadedScreen(0);

        self::assertStringContainsString('No items', $loaded->view());
    }

    public function testNavigationMovesTheCursor(): void
    {
        $loaded = $this->loadedScreen(200);

        [$right] = $loaded->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $right->grid()->cursorIndex());

        [$down] = $right->update(new KeyMsg(KeyType::Down));
        self::assertSame(1 + $loaded->grid()->columns(), $down->grid()->cursorIndex());

        [$end] = $down->update(new KeyMsg(KeyType::End));
        self::assertSame(199, $end->grid()->cursorIndex());

        [$home] = $end->update(new KeyMsg(KeyType::Home));
        self::assertSame(0, $home->grid()->cursorIndex());
    }

    public function testMovingWithinTheLoadedWindowDoesNotRefetch(): void
    {
        $loaded = $this->loadedScreen(200);

        // Right stays in row 0 (already requested at init) → no fetch, no posters.
        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Right));

        self::assertNull($cmd, 'no Cmd when the window is already covered and there are no posters to load');
    }

    public function testScrollingToANewWindowIssuesAFetch(): void
    {
        $loaded = $this->loadedScreen(200);

        [$end, $cmd] = $loaded->update(new KeyMsg(KeyType::End));
        self::assertSame(199, $end->grid()->cursorIndex());
        self::assertInstanceOf(\Closure::class, $cmd, 'the bottom window (a new range) must be fetched');
    }

    public function testSupersededRangeResultIsDropped(): void
    {
        $loaded = $this->loadedScreen(200);
        $stale = new MediaRangeLoadedMsg(new \Phlix\Console\Store\MediaRange([], 999), 999);

        [$same] = $loaded->update($stale);

        self::assertSame(200, $same->grid()->total(), 'a result from a superseded generation is ignored');
    }

    public function testEscEmitsNavigateBack(): void
    {
        [, $cmd] = $this->loadedScreen()->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
    }

    public function testEnterOpensTheFocusedCellDetail(): void
    {
        // loadedScreen() seeds items whose id == their absolute index; the cursor
        // starts on the first cell.
        [, $cmd] = $this->loadedScreen()->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd?->__invoke();

        self::assertInstanceOf(OpenDetailMsg::class, $msg);
        self::assertSame('0', $msg->mediaId);
        self::assertSame('Item 0', $msg->name);
    }

    public function testEnterOnAnUnloadedCellIsANoOp(): void
    {
        // A fresh screen before any range resolves has only skeleton cells.
        $screen = $this->screenWith((new FakeTransport())->pending());

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd, 'no detail opens for a not-yet-loaded cell');
    }

    public function testLetterKeyIsAJumpNotAQuit(): void
    {
        // In a library, letters jump (quit is Ctrl-C / Esc-then-Browse), so 'q'
        // must NOT quit. With no index loaded it is simply consumed.
        [, $cmd] = $this->loadedScreen()->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertNotInstanceOf(QuitMsg::class, $cmd?->__invoke());
    }

    public function testInitFetchesTheLetterIndex(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse());

        $msgs = $this->runBatch($this->screenWith($transport)->init());
        $types = array_map('get_class', $msgs);

        self::assertContains(MediaRangeLoadedMsg::class, $types);
        self::assertContains(\Phlix\Console\Msg\LetterIndexLoadedMsg::class, $types);
    }

    public function testLetterKeyJumpsTheGridToThatBucket(): void
    {
        $screen = $this->loadedWithIndex();
        self::assertSame(0, $screen->grid()->cursorIndex());

        [$jumped] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        self::assertSame(100, $jumped->grid()->cursorIndex(), 'M begins at offset 100');

        [$back] = $jumped->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertSame(10, $back->grid()->cursorIndex(), 'A begins at offset 10');
    }

    /**
     * [review console-once-047] An A–Z index whose J and K buckets are
     * populated (#=0/10, J=20/10, K=30/10, the rest empty) — the fixture the
     * j/k split pins below need, since the shared fixture enables only A and M.
     */
    private function loadedWithJkIndex(): LibraryScreen
    {
        $letters = [['letter' => '#', 'offset' => 0, 'count' => 10]];
        foreach (range('A', 'Z') as $letter) {
            $letters[] = match ($letter) {
                'J' => ['letter' => 'J', 'offset' => 20, 'count' => 10],
                'K' => ['letter' => 'K', 'offset' => 30, 'count' => 10],
                default => ['letter' => $letter, 'offset' => 200, 'count' => 0],
            };
        }

        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, ['letters' => $letters, 'total' => 200]);
        $screen = $this->screenWith($transport);
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$screen] = $screen->update($msg);
        }

        return $screen;
    }

    /**
     * [review console-once-047] The split the manual's Navigation table states:
     * on a LIBRARY grid j and k are letters — they jump the A–Z rail like every
     * other letter — not the list screens' ↑/↓ aliases. Binding them to a
     * one-row move (the rails idiom FavoritesScreen et al. use) would silently
     * eat the J and K buckets, so the documented behaviour is pinned here: a
     * future bind must move the docs with it or redden this test.
     */
    public function testJAndKJumpTheRailLikeEveryOtherLetter(): void
    {
        $screen = $this->loadedWithJkIndex();
        self::assertSame(0, $screen->grid()->cursorIndex());

        [$onJ] = $screen->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(20, $onJ->grid()->cursorIndex(), 'j is the J bucket, not one row down');

        [$onK] = $onJ->update(new KeyMsg(KeyType::Char, 'k'));
        self::assertSame(30, $onK->grid()->cursorIndex(), 'k is the K bucket, not one row up');
    }

    /**
     * The contrast arm: the arrows are the one-row move on this screen, the
     * letters are the rail. A j/k nav bind would blur the two.
     */
    public function testArrowsStepTheGridWhileJAndKJumpTheRail(): void
    {
        $screen = $this->loadedWithJkIndex();

        [$right] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $right->grid()->cursorIndex(), 'the arrow steps one cell');

        [$onK] = $right->update(new KeyMsg(KeyType::Char, 'k'));
        self::assertSame(30, $onK->grid()->cursorIndex(), 'k jumps to its bucket, it does not step');
    }

    public function testDigitJumpsToTheNonAlphabeticBucket(): void
    {
        $screen = $this->loadedWithIndex()->update(new KeyMsg(KeyType::Char, 'm'))[0]; // cursor 100
        [$hash] = $screen->update(new KeyMsg(KeyType::Char, '7'));

        self::assertSame(0, $hash->grid()->cursorIndex(), 'digits jump to the # bucket at offset 0');
    }

    public function testAPastedMultiCharRuneIsNotALetterKey(): void
    {
        // [review CONSOLE-SCREENS-PHP-007] the sibling of DetailScreen's
        // rating gate: ctype_digit("77") is true, so a paste used to classify
        // on its leading character and jump the rail as if `7` had been
        // pressed. The A–Z gate is single-codepoint now, like every keyed
        // shortcut that reads a rune as a command.
        $screen = $this->loadedWithIndex()->update(new KeyMsg(KeyType::Char, 'm'))[0]; // cursor 100

        [$pasted, $cmd] = $screen->update(new KeyMsg(KeyType::Char, '77'));

        self::assertSame($screen, $pasted, 'a pasted pair of digits is not the key `7`');
        self::assertNull($cmd);
        self::assertSame(100, $pasted->grid()->cursorIndex(), 'the cursor stays where the last real key left it');

        [$selector, $cmd] = $screen->update(new KeyMsg(KeyType::Char, "m\u{FE0F}"));
        self::assertSame($screen, $selector, 'a letter trailed by a selector is not the key `m`');
        self::assertNull($cmd);
    }

    public function testDisabledLetterDoesNotJump(): void
    {
        $screen = $this->loadedWithIndex();

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z')); // Z has no items

        self::assertSame(0, $next->grid()->cursorIndex());
        self::assertNull($cmd, 'a letter with no bucket stays silent — the rail itself shows it dimmed');
    }

    public function testLetterKeyUnderNonNameSortDisclosesWhy(): void
    {
        // [review console__enduser m4] A–Z letters used to vanish without a
        // word once the sort left name-ascending (jumpToLetter bails on
        // !isNameAscending, and applyFilters drops the index). Silent dead
        // input is the most confusing class — the press now answers with a
        // notice naming the condition, matching the manual's qualified row.
        [$filtering] = $this->loadedWithIndex()->update(new KeyMsg(KeyType::Char, '/'));
        [$onSort] = $filtering->update(new KeyMsg(KeyType::Tab));
        [$sorted] = $onSort->update(new KeyMsg(KeyType::Right));       // name → year
        [$closed] = $sorted->update(new KeyMsg(KeyType::Escape));      // leave the filter bar

        self::assertSame('year', $closed->query()->sort);

        [, $cmd] = $closed->update(new KeyMsg(KeyType::Char, 'm'));
        self::assertNotNull($cmd, 'the dead letter must disclose itself');

        $toast = $cmd();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('name', strtolower((string) $toast->message), 'the notice names the name-sort condition');
        // [review phlix-console-once-015] isNameAscending() requires sort ∈
        // {null,name} AND order ∈ {null,asc}: the copy must name the order
        // condition too, or a name+descending user loops the sort field
        // forever without unlocking the rail. The catalog reworded the order
        // condition as 'A to Z' (key library.letter_needs_name_ascending);
        // the law is the ORDER NAMING, so the check accepts either phrasing
        // and still convicts a notice that says only 'sorted by name'.
        self::assertMatchesRegularExpression(
            '/asc|a to z|a–z/u',
            strtolower((string) $toast->message),
            'the notice names the ascending-order condition',
        );
    }

    public function testLetterRailRendersInTheView(): void
    {
        // The rail dims disabled letters (faint SGR). A screen whose index hasn't
        // loaded shows no rail, so no such styling. (Exact bytes aren't asserted —
        // sugar-panels re-flows the content box's ANSI.)
        $withRail = $this->loadedWithIndex()->view();
        $withoutRail = $this->loadedScreen(200)->view();

        self::assertStringContainsString("\033[2m", $withRail, 'the A–Z rail dims its empty letters');
        self::assertStringNotContainsString("\033[2m", $withoutRail);
    }

    public function testNoRailBeforeTheIndexLoads(): void
    {
        $loaded = $this->loadedScreen(200); // range only, no letter index fed

        self::assertNull($loaded->letterIndex());
    }

    public function testTheLetterRailModelIsBuiltOnceAndOnlyItsSelectionMoves(): void
    {
        // [S-screens-052] The rail's glyph model is built when the index
        // arrives; a cursor move mutates the selection in place instead of
        // allocating a fresh rail per view(). The pin is object identity.
        $loaded = $this->loadedWithIndex();
        $rail = $loaded->letterRail();
        self::assertInstanceOf(LetterRail::class, $rail);

        $loaded->view();
        self::assertSame('#', $rail->current, 'cursor 0 sits in the # bucket');

        [$end] = $loaded->update(new KeyMsg(KeyType::End));
        self::assertSame(199, $end->grid()->cursorIndex());
        self::assertSame($rail, $end->letterRail(), 'the screen hands back the same rail object');

        $end->view();
        self::assertSame('M', $rail->current, 'cursor 199 sits in the M bucket');

        // The rendered rail is identical to the old per-frame construction.
        $fresh = new LetterRail($end->letterIndex(), 'M');
        self::assertSame($fresh->render(), $rail->render());
    }

    // ---- filter mode ---------------------------------------------------

    public function testSlashEntersFilterMode(): void
    {
        [$filtering] = $this->loadedScreen(200)->update(new KeyMsg(KeyType::Char, '/'));

        self::assertTrue($filtering->isFiltering());
        self::assertStringContainsString('Search:', $filtering->view());
    }

    public function testSlashEntersFilterRatherThanJumping(): void
    {
        [$filtering] = $this->loadedWithIndex()->update(new KeyMsg(KeyType::Char, '/'));

        self::assertTrue($filtering->isFiltering());
        self::assertSame(0, $filtering->grid()->cursorIndex(), 'slash did not move the grid');
    }

    public function testSearchDebouncesThenAppliesOnTheMatchingSeq(): void
    {
        [$filtering] = $this->loadedScreen(200)->update(new KeyMsg(KeyType::Char, '/'));
        [$typed, $cmd] = $filtering->update(new KeyMsg(KeyType::Char, 'm'));

        self::assertSame('m', $typed->filterBar()->search);
        self::assertNull($typed->query()->search, 'search is not applied until the debounce fires');
        self::assertInstanceOf(\Closure::class, $cmd, 'a debounce tick is scheduled');

        [$applied, $fetch] = $typed->update(new SearchDebouncedMsg(1)); // seq 1 after one keystroke
        self::assertSame('m', $applied->query()->search);
        self::assertFalse($applied->isLoaded(), 'the grid is reset for the new query');
        self::assertInstanceOf(\Closure::class, $fetch);

        [, $none] = $applied->update(new SearchDebouncedMsg(0)); // stale
        self::assertNull($none);
    }

    public function testSortChangeAppliesImmediately(): void
    {
        [$filtering] = $this->loadedScreen(200)->update(new KeyMsg(KeyType::Char, '/'));
        [$onSort] = $filtering->update(new KeyMsg(KeyType::Tab));        // focus Sort
        [$sorted, $cmd] = $onSort->update(new KeyMsg(KeyType::Right));   // name → year

        self::assertSame('year', $sorted->query()->sort);
        self::assertFalse($sorted->isLoaded(), 'grid reset for the new sort');
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testFilterChangeBumpsGenerationDroppingStaleRanges(): void
    {
        [$filtering] = $this->loadedScreen(200)->update(new KeyMsg(KeyType::Char, '/'));
        [$onSort] = $filtering->update(new KeyMsg(KeyType::Tab));
        [$sorted] = $onSort->update(new KeyMsg(KeyType::Right)); // applyFilters → generation 1

        // A late range from the pre-filter query (generation 0) must be dropped.
        [$next] = $sorted->update(new MediaRangeLoadedMsg(new MediaRange([], 999), 0));

        self::assertFalse($next->isLoaded());
        self::assertSame(0, $next->grid()->total());
    }

    public function testEscExitsFilterModeKeepingTheFilter(): void
    {
        [$filtering] = $this->loadedScreen(200)->update(new KeyMsg(KeyType::Char, '/'));
        [$typed] = $filtering->update(new KeyMsg(KeyType::Char, 'm'));
        [$exited] = $typed->update(new KeyMsg(KeyType::Escape));

        self::assertFalse($exited->isFiltering());
        self::assertSame('m', $exited->filterBar()->search, 'the typed filter is retained');
        self::assertStringContainsString('(filtered)', $exited->view());
    }

    public function testTabCyclesControlsWithoutChangingTheQuery(): void
    {
        [$filtering] = $this->loadedScreen(200)->update(new KeyMsg(KeyType::Char, '/'));

        [$next, $cmd] = $filtering->update(new KeyMsg(KeyType::Tab));

        self::assertSame(1, $next->filterBar()->active, 'Tab moved focus to Sort');
        self::assertNull($cmd, 'moving focus issues no fetch');
    }

    public function testFailureBeforeLoadShowsError(): void
    {
        [$next] = $this->screenWith(new FakeTransport())->update(new LibraryFailedMsg('Could not load this library.'));

        self::assertStringContainsString('Could not load this library.', $next->view());
    }

    public function testTransientFailureAfterLoadIsIgnored(): void
    {
        $loaded = $this->loadedScreen(200);

        [$next] = $loaded->update(new LibraryFailedMsg('blip'));

        self::assertNull($next->error(), 'a scroll-time error does not blow away a populated grid');
        self::assertStringContainsString('200 items', $next->view());
    }

    public function testTransientFailureAfterLoadSurfacesAToast(): void
    {
        $loaded = $this->loadedScreen(200);

        [$next, $cmd] = $loaded->update(new LibraryFailedMsg('blip'));

        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the previously-silent error is now surfaced');
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('load more', $toast->message);
        // ... and the populated grid is left intact.
        self::assertNull($next->error());
        self::assertStringContainsString('200 items', $next->view());
    }

    // [review console__screens-042] the failure leg was the untagged one: its
    // producer named nothing and the handler checked nothing, so a late arrival
    // cleared the first-load wait for whatever page happened to be on screen.
    // The legs now mirror the success path — generation AND window.

    public function testAFailedFetchNamesItsGenerationAndWindow(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('wire down'));
        $screen = $this->screenWith($transport);

        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(LibraryFailedMsg::class, $msg, 'a rejection surfaces as a failure msg');
        self::assertSame(0, $msg->generation, 'failures carry the query generation');
        self::assertSame([0, GridSweep::windowEnd($screen->grid())], $msg->window, 'failures name the window they belong to');
    }

    public function testALateFailureForAnotherWindowNeverEndsTheFirstLoadWait(): void
    {
        // The opening fetch is in flight on a failing wire, so its real arrival
        // names generation 0 and the screen's own first window.
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('wire down'))
            ->json(200, $this->letterIndexResponse());
        $screen = $this->screenWith($transport);
        $current = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(LibraryFailedMsg::class, $current);

        // A late arrival for a page the user has moved past answers the same
        // query under a foreign window [review console__screens-042]: it may
        // neither blank the loading page nor drop its spinner.
        [$stayed, $cmd] = $screen->update(new LibraryFailedMsg($current->reason, $current->generation, [900, 999]));

        self::assertNull($cmd, 'the stale failure dispatches nothing');
        self::assertNull($stayed->error(), 'a failure for a window nobody waits on paints no error frame');
        self::assertTrue($stayed->isLoading(), 'and it never ends the wait for the window in flight');
        self::assertStringContainsString(Lang::t('detail.loading'), $stayed->view(), 'the page keeps its loading body');

        // The window actually in flight may still fail, and says so: the guard
        // is a stamp check, not a mute.
        [$errored] = $screen->update($current);
        self::assertSame($current->reason, $errored->error());
        self::assertFalse($errored->isLoading(), 'the current window\'s failure ends the wait');
    }

    public function testAFailureTaggedToASupersededGenerationNeverToastsOverTheGrid(): void
    {
        $loaded = $this->loadedScreen(200);

        [$next, $cmd] = $loaded->update(new LibraryFailedMsg('an old query gave up', 7, [0, GridSweep::windowEnd($loaded->grid())]));

        self::assertNull($cmd, 'a failure from a replaced query cannot toast');
        self::assertStringContainsString('200 items', $next->view(), 'and it cannot touch the populated grid');
    }

    // [review console__enduser CONSOLIDATED M18] the error frame must be
    // escapable: R refetches, and both a retry and any later successful load
    // clear the stale error (view() short-circuits on it).

    public function testRefreshEscapesTheErrorFrame(): void
    {
        [$errored] = $this->screenWith(new FakeTransport())->update(new LibraryFailedMsg('Could not load this library.'));
        self::assertStringContainsString('Could not load this library.', $errored->view());

        [$next, $cmd] = $errored->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($next->error(), 'a retry must not carry the stale error forward');
        self::assertStringNotContainsString('Could not load this library.', $next->view(), 'the retry shows the loading skeleton, not the old error');
        self::assertNotNull($cmd, 'the retry actually refetches');
    }

    public function testASuccessfulLoadAfterAnErrorReplacesTheErrorFrame(): void
    {
        [$errored] = $this->screenWith(new FakeTransport())->update(new LibraryFailedMsg('boom'));

        [$next] = $errored->update(new MediaRangeLoadedMsg(new MediaRange([], 300), 0));

        self::assertNull($next->error());
        self::assertStringContainsString('300 items', $next->view());
        self::assertStringNotContainsString('boom', $next->view());
    }

    public function testInitAuthFailureProducesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $msgs = $this->runBatch($this->screenWith($transport)->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msgs[0]);
    }

    public function testResizeReflowsTheGridAndKeepsRendering(): void
    {
        $loaded = $this->loadedScreen(200);

        [$resized] = $loaded->update(new WindowSizeMsg(80, 24));

        self::assertInstanceOf(LibraryScreen::class, $resized);
        self::assertIsString($resized->view());
        // Narrower viewport → fewer columns.
        self::assertLessThan($loaded->grid()->columns(), $resized->grid()->columns());
    }

    public function testWidenResizeFetchesTheNewlyRevealedWindow(): void
    {
        $loaded = $this->loadedScreen(200); // 120×40

        [$resized, $cmd] = $loaded->update(new WindowSizeMsg(200, 60));

        self::assertGreaterThan($loaded->grid()->columns(), $resized->grid()->columns(), 'wider viewport → more columns');
        self::assertInstanceOf(\Closure::class, $cmd, 'a grown viewport must fetch the cells it newly exposes');
    }

    public function testGridPosterLoadedAttachesPoster(): void
    {
        $loaded = $this->loadedScreen(200);
        self::assertFalse($loaded->grid()->item(0)?->hasPoster());

        [$next] = $loaded->update(new GridPosterLoadedMsg(0, "▀▀▀\n▄▄▄", 0));

        self::assertTrue($next->grid()->item(0)?->hasPoster());
    }

    public function testGridPosterForUnknownCellIsIgnored(): void
    {
        $loaded = $this->loadedScreen(200);

        [$next] = $loaded->update(new GridPosterLoadedMsg(9999, 'X', 0));

        self::assertSame($loaded->grid()->total(), $next->grid()->total());
    }

    /**
     * [phlix-console-screens-026] Refresh rebuilt the grid but left the digest
     * map standing: the old index-0 entry pinned the pre-refresh placement alive
     * through every later releaseAllExcept. The refresh now trims the map (and
     * onRange unsets spliced indices), so one cursor move releases the
     * superseded art instead of keeping it forever.
     */
    public function testRefreshTrimsDigestMapSoSupersededArtIsReleased(): void
    {
        $port = $this->startPosterServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse());
        $screen = $this->screenWith($transport, $loader);

        $range = $this->runBatch($screen->init())[0];
        [$screen] = $screen->update($range);

        $near = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $near->marker, 0, $near->imageId, $near->digest));
        self::assertArrayHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the fed poster is live before the refresh',
        );

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        foreach ($this->runBatch($cmd) as $msg) {
            [$screen] = $screen->update($msg);
        }

        [$screen] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertArrayNotHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the refresh trimmed the digest map, so the superseded placement is released on the next keep-set pass',
        );
    }

    /**
     * [phlix-console-screens-051] The debounce coalesces a keystroke burst into
     * one settle, but a settle that lands on the query ALREADY applied wiped the
     * grid anyway: generation bump, digest drop, a reset grid and a refetch of
     * identical data — the churn finding -053 measured. Type a rune and delete it
     * before the debounce fires: nothing is cancelled and nothing is refetched.
     * The bar still rides out (the settle must paint) and a changed query still
     * refetches, so final cancellation behavior is unchanged.
     */
    public function testUnchangedSettledFilterCancelsNothing(): void
    {
        $port = $this->startPosterServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse());
        $screen = $this->screenWith($transport, $loader);

        foreach ($this->runBatch($screen->init()) as $msg) {
            [$screen] = $screen->update($msg);
        }

        $near = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $near->marker, 0, $near->imageId, $near->digest));
        self::assertArrayHasKey($near->imageId, $loader->imageLayer(), 'the fed poster is live before the burst');

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, '/'));
        $requestsBefore = count($transport->requests);
        $sweepsBefore = PosterLoader::releaseSweepCount();

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen] = $screen->update(new KeyMsg(KeyType::Backspace));
        [$screen, $refetch] = $screen->update(new SearchDebouncedMsg(2));

        self::assertNull($refetch, 'an unchanged settled filter schedules no refetch');
        self::assertCount($requestsBefore, $transport->requests, 'zero churn: the unchanged settle sent no request');
        self::assertSame($sweepsBefore, PosterLoader::releaseSweepCount(), 'zero churn: no release pass ran');
        self::assertTrue($screen->isLoaded(), 'the applied result set is still on screen');
        self::assertNull($screen->query()->search, 'the settled (empty) query is the applied one');

        [$screen] = $screen->update(new KeyMsg(KeyType::Escape));
        [$screen] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertArrayHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the digest map survived the no-op settle, so the still-visible card keeps its art',
        );

        // Control: a settle that changes the query still refetches.
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, '/'));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $changed] = $screen->update(new SearchDebouncedMsg(3));
        self::assertInstanceOf(\Closure::class, $changed, 'a changed filter still refetches');
        self::assertSame('m', $screen->query()->search);
        self::assertFalse($screen->isLoaded(), 'a real query change still resets the grid');
    }

    /**
     * [phlix-console-screens-027] The spread-rebuild renumbered integer keys,
     * storing a sparse index-15 digest (the first page covers 0..20 at 7x2)
     * under a positional key the keep-set never consults once the window
     * scrolls past row 0 — the live card's art was wrongly released. Keyed
     * writes keep the entry addressable at its true index.
     */
    public function testSparsePosterDigestsKeepTheirCardIndex(): void
    {
        $port = $this->startPosterServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 50, 50))
            ->json(200, $this->letterIndexResponse());
        $screen = $this->screenWith($transport, $loader);

        $range = $this->runBatch($screen->init())[0];
        [$screen] = $screen->update($range);

        $near = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        $far = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 16, 10));
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $near->marker, 0, $near->imageId, $near->digest));
        [$screen] = $screen->update(new GridPosterLoadedMsg(15, $far->marker, 0, $far->imageId, $far->digest));
        self::assertArrayHasKey($near->imageId, $loader->imageLayer());
        self::assertArrayHasKey($far->imageId, $loader->imageLayer());

        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertArrayNotHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the scrolled-out index-0 card releases its art',
        );
        self::assertArrayHasKey(
            $far->imageId,
            $loader->imageLayer(),
            'index 15 keeps its own key: the still-visible card holds its art alive',
        );
    }

    /**
     * [phlix-console-client__screens::S-screens-003] The sparse item map only
     * ever grew: every window a user paged into spliced cards in and nothing
     * took them out, so ten pages of a 2,000-item library left every page's
     * cards resident forever, and each paged-past digest kept pinning art the
     * keep-set could never drop. Every grid move now prunes the item map to the
     * overscan-widened visible window through the planner's eviction pair, and
     * the digest keyset shrinks to follow (its bounded counts are pinned at the
     * planner in GridSweepTest).
     */
    public function testPagingEvictsTheItemMapToTheVisibleWindow(): void
    {
        $screen = $this->loadedScreen(2000);

        for ($page = 0; $page < 10; $page++) {
            // The move dispatches a range fetch that is not run here: the
            // arrival is fed at the window the sweep just recorded, so the grid
            // holds a full page of cards at every step of the burst.
            [$screen] = $screen->update(new KeyMsg(KeyType::PageDown));
            [$start, $end] = $screen->grid()->visibleRange(GridSweep::OVERSCAN);
            [$screen] = $screen->update(new MediaRangeLoadedMsg($this->rangeAt($start, $end, 2000), 0));
        }

        [$start, $end] = $screen->grid()->visibleRange(GridSweep::OVERSCAN);
        $span = $end - $start + 1;

        self::assertGreaterThan($span, $end, 'the burst paged far from the start, so the bound is real');
        self::assertLessThanOrEqual($span, $screen->grid()->loadedCount(), 'after 10 pages the item map is pruned to the overscan window');
        self::assertNull($screen->grid()->item(0), 'the page-0 card is evicted, not carried forever');
    }

    /** A MediaRange whose items cover the absolute indices $start..$end. */
    private function rangeAt(int $start, int $end, int $total): MediaRange
    {
        $items = [];
        for ($i = $start; $i <= $end; $i++) {
            $items[$i] = MediaItem::fromArray(['id' => (string) $i, 'name' => "Item {$i}", 'type' => 'movie']);
        }

        return new MediaRange($items, $total);
    }

    /**
     * [phlix-console-screens-025] A poster resolution tagged to a generation
     * the screen has moved past must not land (its card belongs to a replaced
     * query). The tag is a required int on the carrier [phlix-console-msg-008],
     * so every producer stamps the dispatch-time generation and a current tag
     * lands normally.
     */
    public function testPosterTaggedToSupersededGenerationIsRefused(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse());
        $screen = $this->screenWith($transport);

        $range = $this->runBatch($screen->init())[0];
        [$screen] = $screen->update($range);

        // Refreshing bumps the generation; the in-flight old tag is now stale.
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        foreach ($this->runBatch($cmd) as $msg) {
            [$screen] = $screen->update($msg);
        }

        [$screen] = $screen->update(new GridPosterLoadedMsg(0, 'x', 0, 7, 'digest-stale'));
        self::assertFalse(
            $screen->grid()->item(0)?->hasPoster() ?? false,
            'a poster tagged to the superseded generation cannot land on the fresh grid',
        );

        [$screen] = $screen->update(new GridPosterLoadedMsg(0, 'x', 1, 7, 'digest-now'));
        self::assertTrue($screen->grid()->item(0)?->hasPoster() ?? false, 'a current-generation tag lands');

        [$screen] = $screen->update(new GridPosterLoadedMsg(1, 'x', 1, 8, 'digest-any'));
        self::assertTrue($screen->grid()->item(1)?->hasPoster() ?? false, 'a tag matching the live generation lands');
    }

    public function testPosterCmdRendersAndProducesGridPosterLoaded(): void
    {
        $port = $this->startPosterServer();
        $page = [
            'items' => [['id' => '0', 'name' => 'M', 'type' => 'movie', 'poster_url' => "http://127.0.0.1:{$port}/p.png"]],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ];
        $transport = (new FakeTransport())->json(200, $page);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}"));

        $range = $this->runBatch($screen->init())[0];
        [$loaded, $cmd] = $screen->update($range);

        self::assertInstanceOf(\Closure::class, $cmd, 'posters are loaded for the visible window');
        $posterMsgs = array_filter($this->runBatch($cmd), static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg);
        self::assertNotEmpty($posterMsgs);
        $msg = array_values($posterMsgs)[0];
        self::assertInstanceOf(GridPosterLoadedMsg::class, $msg);
        self::assertSame(0, $msg->index);
        self::assertNotSame('', $msg->marker);
        // [phlix-console-screens-025 producer half, review S-screens-16-r1 M2]
        // The produced message carries the dispatch-time generation — a fresh
        // screen dispatches generation 0.
        self::assertSame(
            0,
            $msg->generation,
            'the producer tags its resolution with the dispatch-time generation (fresh screen: 0)',
        );

        // Refresh bumps the generation; the next produced resolution must
        // carry the NEW value (dropping the tag would leave the stale-poster
        // race unpinned and this suite green).
        $transport->json(200, $page)->json(200, $this->letterIndexResponse());
        [$loaded, $refreshCmd] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));
        $refreshPosterCmd = null;
        foreach ($this->runBatch($refreshCmd) as $refreshMsg) {
            [$loaded, $nextCmd] = $loaded->update($refreshMsg);
            if ($refreshMsg instanceof MediaRangeLoadedMsg) {
                $refreshPosterCmd = $nextCmd;
            }
        }
        self::assertInstanceOf(\Closure::class, $refreshPosterCmd, 'the refreshed grid schedules its own poster loads');
        $refreshMsgs = array_filter(
            $this->runBatch($refreshPosterCmd),
            static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg,
        );
        self::assertNotEmpty($refreshMsgs);
        self::assertSame(
            1,
            array_values($refreshMsgs)[0]->generation,
            'the producer captures the bumped generation',
        );
    }

    /**
     * Empty string posterUrl must not produce a poster load command — it must
     * be skipped silently just like a null URL, to avoid "URL scheme unknown"
     * errors from the poster loader when an empty string is passed.
     */
    public function testEmptyStringPosterUrlIsSkippedAndDoesNotCrash(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'items' => [['id' => '0', 'name' => 'M', 'type' => 'movie', 'poster_url' => '']],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock()));

        $range = $this->runBatch($screen->init())[0];
        [$loaded, $cmd] = $screen->update($range);

        // An empty-string poster URL must produce no poster load command.
        self::assertSame([], $this->runBatch($cmd), 'empty string posterUrl produces no poster load');
    }

    public function testResolveUrlConvertsRelativeToAbsolute(): void
    {
        $transport = new FakeTransport();
        $screen = $this->screenWith($transport);

        $refl = new \ReflectionClass(LibraryScreen::class);
        $method = $refl->getMethod('resolveUrl');

        // Relative URL should be resolved
        $result = $method->invoke($screen, '/posters/abc.jpg');
        $this->assertSame('https://srv/posters/abc.jpg', $result);

        // Absolute URL should pass through unchanged
        $result = $method->invoke($screen, 'https://other.com/img.jpg');
        $this->assertSame('https://other.com/img.jpg', $result);

        // Empty URL should pass through
        $result = $method->invoke($screen, '');
        $this->assertSame('', $result);
    }

    public function testResolveUrlHandlesTrailingSlashes(): void
    {
        $transport = new FakeTransport();
        // Test with a baseUrl that has trailing slash
        $screen = $this->screenWith($transport, null, 'https://srv/');

        $refl = new \ReflectionClass(LibraryScreen::class);
        $method = $refl->getMethod('resolveUrl');

        // When baseUrl has trailing slash, resolveUrl should handle it correctly (rtrim removes trailing slash)
        $result = $method->invoke($screen, '/posters/abc.jpg');
        $this->assertSame('https://srv/posters/abc.jpg', $result);
    }

    /**
     * Relative URL poster is resolved to absolute and loaded (not skipped).
     */
    public function testRelativeUrlPosterIsLoaded(): void
    {
        $port = $this->startPosterServer();
        $transport = (new FakeTransport())->json(200, [
            'items' => [['id' => '0', 'name' => 'M', 'type' => 'movie', 'poster_url' => "/p.png"]],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}"), "http://127.0.0.1:{$port}");

        $range = $this->runBatch($screen->init())[0];
        [$loaded, $cmd] = $screen->update($range);

        self::assertInstanceOf(\Closure::class, $cmd, 'relative URL posterUrl produces a poster load command');
        $posterMsgs = array_filter($this->runBatch($cmd), static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg);
        self::assertNotEmpty($posterMsgs, 'relative URL poster should be resolved to absolute and loaded');
    }

    /**
     * A malformed URL (e.g. not-a-valid-url) must not produce a poster load
     * command — it is skipped silently, treated the same as a missing poster.
     */
    public function testMalformedUrlPosterIsSkippedSilently(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'items' => [['id' => '0', 'name' => 'M', 'type' => 'movie', 'poster_url' => 'not-a-valid-url']],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock()));

        $range = $this->runBatch($screen->init())[0];
        [$loaded, $cmd] = $screen->update($range);

        self::assertSame([], $this->runBatch($cmd), 'malformed URL posterUrl produces no poster load');
    }

    /**
     * A URL with a non-http(s) scheme (e.g. ftp:// or javascript:) must not
     * produce a poster load command — it is skipped silently, treated the same
     * as a missing poster.
     */
    public function testNonHttpSchemePosterIsSkippedSilently(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'items' => [['id' => '0', 'name' => 'M', 'type' => 'movie', 'poster_url' => 'ftp://cdn.example.com/file.jpg']],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock()));

        $range = $this->runBatch($screen->init())[0];
        [$loaded, $cmd] = $screen->update($range);

        self::assertSame([], $this->runBatch($cmd), 'non-http scheme posterUrl produces no poster load');
    }

    // ---- S-screens-09: the 's' shuffle dispatch gets real consumers ----

    public function testShuffleSuccessToastsTheItemCount(): void
    {
        // The 's' key dispatched ShufflePlayDoneMsg with no arm consuming it; the
        // outcome now toasts with the BrowseScreen/DetailScreen wording.
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))              // init: window
            ->json(200, $this->letterIndexResponse())                     // init: A–Z index
            ->json(200, ['shuffled_ids' => ['7', '8', '9'], 'mode' => 'shuffle']); // 's'

        $screen = $this->screenWith($transport);
        $range = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);
        $screen = $screen->update($range)[0];

        [, $shuffleCmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        self::assertInstanceOf(\Closure::class, $shuffleCmd);
        $shuffle = $this->runBatch($shuffleCmd)[0];
        self::assertInstanceOf(ShufflePlayDoneMsg::class, $shuffle);

        [$screen, $toastCmd] = $screen->update($shuffle);
        $toast = $this->runBatch($toastCmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Success, $toast->type);
        self::assertSame('Shuffled 3 items', $toast->message);
    }

    public function testShuffleDegradedPayloadToastsZeroInsteadOfFataling(): void
    {
        // [S-screens-44] The four shuffle success handlers read
        // $result['shuffled_ids']/$result['mode'] raw off the wire array into
        // the strict-typed ShufflePlayDoneMsg constructor; a degraded 200 that
        // omits the keys reached them as missing-key reads fed to a
        // (list<string>, string) signature. shufflePlay now resolves the
        // totalised ShuffleResult DTO, so this drives the REAL
        // keypress -> promise -> message -> toast path on the empty payload.
        // What this pin CAN convict: stripping ShuffleResult::fromArray's
        // '?? null' tolerance (or handing the closure the raw wire array)
        // fatals this test with a TypeError instead of passing silently.
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))              // init: window
            ->json(200, $this->letterIndexResponse())                     // init: A–Z index
            ->json(200, []);                                              // 's' — degraded: no keys at all

        $screen = $this->screenWith($transport);
        $range = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);
        $screen = $screen->update($range)[0];

        [, $shuffleCmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        self::assertInstanceOf(\Closure::class, $shuffleCmd);
        $shuffle = $this->runBatch($shuffleCmd)[0];
        self::assertInstanceOf(ShufflePlayDoneMsg::class, $shuffle);
        self::assertSame([], $shuffle->result->shuffledIds, 'the degraded payload totalises to an empty list');
        self::assertSame('shuffle', $shuffle->result->mode, 'the missing mode takes the default');
        // [S-msg-13b r2 fix] the enum carrier mirrors the string default on
        // the live path: a missing wire mode totalises to ShufflePlayMode::
        // Shuffle through ShufflePlayMode::fromWire(), not a stray string.
        self::assertSame(ShufflePlayMode::Shuffle, $shuffle->mode, 'the carrier mode totalises to the Shuffle case');

        [$screen, $toastCmd] = $screen->update($shuffle);
        $toast = $this->runBatch($toastCmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Success, $toast->type);
        self::assertSame('Shuffled 0 items', $toast->message);
    }

    public function testShuffleFailureToastsTheReason(): void
    {
        // The non-auth reject leg built ShufflePlayFailedMsg that fell through
        // update() unheard; the server-supplied sentence now reaches the user.
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))              // init: window
            ->json(200, $this->letterIndexResponse())                     // init: A–Z index
            ->json(500, ['error' => 'boom']);                             // 's' shuffle (non-auth)

        $screen = $this->screenWith($transport);
        $range = $this->runBatch($screen->init())[0];
        $screen = $screen->update($range)[0];

        [, $shuffleCmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        $failed = $this->runBatch($shuffleCmd)[0];
        self::assertInstanceOf(ShufflePlayFailedMsg::class, $failed);

        [$screen, $toastCmd] = $screen->update($failed);
        $toast = $this->runBatch($toastCmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame($failed->reason, $toast->message, 'the failure sentence rides the toast');
    }

    // ---- review console-once-025: row `p` / `w` without the rail detour ----

    /**
     * [review console-once-025] `p` on a library-grid card direct-plays it:
     * the key resolves the card through the detail seam (the list shape
     * carries no stream_url), then hands the item to PlayRequestedMsg — no
     * OpenDetailMsg, no leaf round-trip. The resolve is the third request
     * after the init window + A–Z index.
     */
    public function testPlayKeyOnARowDirectPlaysWithoutOpeningDetail(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))   // init: window
            ->json(200, $this->letterIndexResponse())           // init: A–Z index
            ->json(200, ['item' => [                            // 'p': child resolve
                'id' => '0', 'name' => 'Item 0', 'type' => 'movie',
                'stream_url' => 'https://srv/media/0/stream?sig=x',
            ]]);

        $screen = $this->loadedScreenOn($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the advertised p on a row must reach the play seam');

        $msgs = $this->runBatch($cmd);
        self::assertCount(1, $msgs, 'one message: play, not open-then-play');
        self::assertInstanceOf(PlayRequestedMsg::class, $msgs[0]);
        self::assertNotInstanceOf(OpenDetailMsg::class, $msgs[0], 'the rail detour is gone');
        self::assertSame('0', $msgs[0]->item->id);
        self::assertSame('https://srv/media/0/stream?sig=x', $msgs[0]->item->streamUrl);
        self::assertStringEndsWith('/api/v1/media/0', $transport->requestAt(2)['url'], 'the cursor card is resolved by id');
    }

    /**
     * The no-dead-key half [review console-screens-030]: a row whose detail
     * carries no stream_url answers with the player's own no-source
     * sentence, not silence.
     */
    public function testPlayKeyOnANonPlayableRowWarns(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(200, ['item' => ['id' => '0', 'name' => 'Item 0', 'type' => 'movie']]);

        $screen = $this->loadedScreenOn($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Warning, $msg->type);
        self::assertSame(Lang::t('player.no_playable_source'), $msg->message, 'the leaf sentence, not a new coinage');
    }

    /**
     * [review console-once-025] `w` on a row flips its watched state:
     * resolve, POST the opposite of what the server says, toast the agreed
     * state — and the next read of the cached page already agrees.
     */
    public function testWatchedKeyOnARowMarksItWatchedWithoutOpeningDetail(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(200, ['item' => [                            // 'w': resolve
                'id' => '0', 'name' => 'Item 0', 'type' => 'movie',
                'user_data' => ['watched' => false],
            ]])
            ->json(200, ['message' => 'watched']);              // POST /watched

        $screen = $this->loadedScreenOn($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'w'));
        self::assertInstanceOf(\Closure::class, $cmd, 'the advertised w on a row must reach the watched seam');

        $msgs = $this->runBatch($cmd);
        self::assertCount(1, $msgs);
        self::assertInstanceOf(ShowToastMsg::class, $msgs[0]);
        self::assertSame(ToastType::Success, $msgs[0]->type);
        self::assertSame(Lang::t('grid_row.marked_watched'), $msgs[0]->message);

        $post = $transport->requestAt(3);
        self::assertSame('POST', $post['method']);
        self::assertStringEndsWith('/api/v1/media/0/watched', $post['url'], 'the POST names the cursor card');
        self::assertSame(4, $transport->requestCount(), 'resolve + POST, nothing else — no rail detour');
    }

    /**
     * The other direction: an already-watched card is marked unwatched
     * (shift-W reaches the same arm), and the flip lands in the media
     * store's cached detail slot — a follow-up `p` on the same row plays
     * without re-fetching.
     */
    public function testWatchedKeyOnAWatchedRowMarksItUnwatchedAndPatchesTheCache(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(200, ['item' => [
                'id' => '0', 'name' => 'Item 0', 'type' => 'movie',
                'stream_url' => 'https://srv/media/0/stream?sig=x',
                'user_data' => ['watched' => true],
            ]])
            ->json(200, ['message' => 'unwatched']);            // POST /unwatched

        $screen = $this->loadedScreenOn($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'W'));
        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Success, $msg->type);
        self::assertSame(Lang::t('grid_row.marked_unwatched'), $msg->message);
        self::assertStringEndsWith('/api/v1/media/0/unwatched', $transport->requestAt(3)['url']);

        [, $playCmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $play = $this->runBatch($playCmd)[0];
        self::assertInstanceOf(PlayRequestedMsg::class, $play);
        self::assertSame(4, $transport->requestCount(), 'the follow-up play rides the patched detail cache — no re-fetch');
    }

    /**
     * The auth half [step S-screens-021]: a 401 answering the row resolve
     * names the dead session instead of toasting a generic failure.
     */
    public function testRowActionAuthRejectSaysTheSessionExpiredSentence(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(401, ['error' => 'unauthorized']);           // 'p': resolve 401s

        $screen = $this->loadedScreenOn($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Error, $msg->type);
        self::assertSame(Lang::t('auth.session_expired'), $msg->message);
    }

    /**
     * A non-auth failure keeps the row's own sentence — the other half of
     * expiredSentenceOr.
     */
    public function testRowActionTransportFailureKeepsTheScreenSentence(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(500, ['error' => 'boom']);

        $screen = $this->loadedScreenOn($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'w'));
        $msg = $this->runBatch($cmd)[0];
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Error, $msg->type);
        self::assertSame(Lang::t('grid_row.load_failed'), $msg->message);
    }

    /**
     * The letters p and w spend their A–Z buckets for the action — like the
     * `s` shuffle and `R` refresh above — while every other letter still
     * jumps. (The bucket guard: a jump on 'm' must still reach LetterRail.)
     */
    public function testRowActionLettersSpendOnlyTheirOwnBuckets(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse());

        $screen = $this->loadedScreenOn($transport);

        [$jumped] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        self::assertNotSame($screen, $jumped, 'an untouched letter still jumps the rail');
    }

    /** Load a screen whose window AND A–Z index come from $transport. */
    private function loadedScreenOn(FakeTransport $transport): LibraryScreen
    {
        $screen = $this->screenWith($transport);
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$screen] = $screen->update($msg);
        }

        return $screen;
    }

    // ---- async Cmd runners (shared shape with BrowseScreenTest) ---------

    /**
     * Run a Cmd and collect the Msg(s) it yields. Invokes the closure exactly
     * once: a batch fans out to its child Cmds; a single async/sync Cmd resolves
     * from the result we already have (re-invoking would re-run the fetch).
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
     * [review console__copywriter, CU-011] the item count rides the catalog
     * _one/_many keys — the old line appended bare ' items' even for one
     * item, and no locale ever saw its own noun.
     */
    public function testTheItemCountInflectsInTheActiveLocale(): void
    {
        \SugarCraft\Core\I18n\T::setLocale('de');

        $one = '';
        $empty = '';

        try {
            // view() resolves the catalog at call time — render inside the locale window.
            $one = $this->loadedScreen(1)->view();
            $empty = $this->loadedScreen(0)->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('1 Eintrag ', $one, 'singular inflects (the old line said "1 items")');
        self::assertStringNotContainsString('1 items', $one);
        self::assertStringContainsString('Keine Einträge', $empty, 'the empty state is translated too');
    }

    // ---- S-screens-37: shuffle dispatch arms, facet chain, dual-'c' ----
    // [phlix-console-screens-042/043/064] What the S-screens-09 toast pins left
    // unexercised: the 's' key's dispatch legs (guard, auth escalation, payload
    // fidelity to the FOCUSED card), the whole '/' → fetchFacets →
    // FacetsLoadedMsg → filter-bar chain, and the dual-'c' fork. All driven
    // through real keypress → command → message → state paths.

    /** A screen with its first window (and the optional A–Z index) loaded. */
    private function initialized(FakeTransport $media, ?FakeTransport $facets = null): LibraryScreen
    {
        $screen = $this->screenWith($media, facetsTransport: $facets);
        $msgs = $this->runBatch($screen->init());
        self::assertNotEmpty($msgs);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $msgs[0]);
        foreach ($msgs as $msg) {
            [$screen] = $screen->update($msg);
        }

        return $screen;
    }

    public function testShuffleOnAnUnloadedCellIsANoOp(): void
    {
        // The guard at the top of the 's' arm: a skeleton cell must dispatch
        // nothing (the whole key had zero coverage before this step).
        $screen = $this->screenWith((new FakeTransport())->pending());

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));

        self::assertNull($cmd, 'shuffle on a not-yet-loaded cell stays silent');
    }

    public function testShuffleDispatchesTheFocusedItemAndCarriesItsPayload(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))              // init: window
            ->json(200, $this->letterIndexResponse())                     // init: A–Z index
            ->json(200, ['shuffled_ids' => ['7', '8', '9'], 'mode' => 'single']); // 'S'

        $screen = $this->initialized($transport);
        [$screen] = $screen->update(new KeyMsg(KeyType::Right)); // cursor 1, inside the loaded window
        self::assertSame(1, $screen->grid()->cursorIndex());

        [, $shuffleCmd] = $screen->update(new KeyMsg(KeyType::Char, 'S')); // uppercase shares the arm
        self::assertInstanceOf(\Closure::class, $shuffleCmd);

        $msg = $this->runBatch($shuffleCmd)[0];
        self::assertInstanceOf(ShufflePlayDoneMsg::class, $msg);
        self::assertSame('1', $msg->mediaId, 'the message names the FOCUSED item, not the first cell');
        self::assertSame(['7', '8', '9'], $msg->result->shuffledIds);
        self::assertSame('single', $msg->result->mode, 'the server mode rides through to the message');
        // [S-msg-13b r2 fix] real-path teeth for the enum: the server's
        // 'single' must reach the carrier as ShufflePlayMode::Single — a
        // hard-coded Shuffle at the emitter site reddens this pin.
        self::assertSame(ShufflePlayMode::Single, $msg->mode, 'the wire mode parses to the Single case');

        $request = $transport->lastRequest();
        self::assertStringContainsString('/api/v1/shuffle', (string) $request['url']);
        self::assertSame('1', json_decode((string) $request['body'], true)['media_id'], 'the request carries the focused card id');
    }

    public function testShuffleAuthFailureEscalatesToSessionExpired(): void
    {
        // The reject handler has two legs; S-screens-09 pinned only the
        // ShufflePlayFailedMsg one. The auth leg must still escalate.
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $this->letterIndexResponse())
            ->json(401, ['error' => 'Unauthorized']);

        $screen = $this->initialized($transport);
        [, $shuffleCmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));

        $msg = $this->runBatch($shuffleCmd)[0];

        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'a 401 shuffle is a session event, not a silent failure');
    }

    public function testSlashFetchesFacetsAndTheLoadedMsgFillsTheFilterBar(): void
    {
        $media = (new FakeTransport())->json(200, $this->pageResponse(0, 50, 200, 50));
        $facets = (new FakeTransport())->json(200, ['genres' => ['Action', 'Comedy']]);
        $screen = $this->initialized($media, $facets);
        self::assertSame([], $screen->filterBar()->availableGenres, 'no facets before /');

        [$filtering, $cmd] = $screen->update(new KeyMsg(KeyType::Char, '/'));
        self::assertTrue($filtering->isFiltering());
        self::assertInstanceOf(\Closure::class, $cmd, "'/' must fetch facets, not only open the bar");

        $msg = $this->runBatch($cmd)[0];
        self::assertSame(1, $facets->requestCount(), 'the fetch hits the facets transport once');
        self::assertInstanceOf(FacetsLoadedMsg::class, $msg);
        self::assertSame(['Action', 'Comedy'], $msg->facets['genres']);
        self::assertSame(0, $msg->generation, 'the message carries the generation it was fetched under');

        [$filled] = $filtering->update($msg);
        self::assertSame(['Action', 'Comedy'], $filled->filterBar()->availableGenres, 'the payload lands on the bar');
        self::assertSame(4, $filled->filterBar()->cycleSize(), 'the GENRE chip joins the Tab cycle once facets land');
    }

    public function testStaleGenerationFacetsAreDropped(): void
    {
        $media = (new FakeTransport())->json(200, $this->pageResponse(0, 50, 200, 50));
        $screen = $this->initialized($media, (new FakeTransport())->json(200, ['genres' => ['Action']]));
        [$filtering] = $screen->update(new KeyMsg(KeyType::Char, '/'));

        [$same, $cmd] = $filtering->update(new FacetsLoadedMsg(['genres' => ['Ghost']], 7));

        self::assertSame($filtering, $same, 'a facets result from a superseded generation cannot touch the bar');
        self::assertNull($cmd);
        self::assertSame([], $same->filterBar()->availableGenres);
    }

    public function testFacetFetchFailureFailsQuietly(): void
    {
        $media = (new FakeTransport())->json(200, $this->pageResponse(0, 50, 200, 50));
        $facets = (new FakeTransport())->json(500, ['error' => 'boom']);
        $screen = $this->initialized($media, $facets);

        [$filtering, $cmd] = $screen->update(new KeyMsg(KeyType::Char, '/'));

        self::assertSame([], $this->runBatch($cmd), 'a failed facet fetch yields no message — the bar still opens');
        self::assertTrue($filtering->isFiltering());
    }

    public function testTogglingAFacetChipAppliesItToTheQuery(): void
    {
        $media = (new FakeTransport())->json(200, $this->pageResponse(0, 50, 200, 50));
        $facets = (new FakeTransport())->json(200, ['genres' => ['Action', 'Comedy']]);
        $screen = $this->initialized($media, $facets);
        [$filtering, $slashCmd] = $screen->update(new KeyMsg(KeyType::Char, '/'));
        [$withFacets] = $filtering->update($this->runBatch($slashCmd)[0]);

        [$next] = $withFacets->update(new KeyMsg(KeyType::Tab));   // SORT
        [$next] = $next->update(new KeyMsg(KeyType::Tab));         // ORDER
        [$next] = $next->update(new KeyMsg(KeyType::Tab));         // GENRE (cycle grew to 4)
        self::assertSame(3, $next->filterBar()->active);

        [$applied, $cmd] = $next->update(new KeyMsg(KeyType::Space));

        self::assertSame(['Action'], $applied->filterBar()->genres);
        self::assertSame(['Action'], $applied->query()->genres, 'the selected facet reaches the query at once');
        self::assertFalse($applied->isLoaded(), 'the grid resets for the faceted query');
        self::assertInstanceOf(\Closure::class, $cmd, 'the facet toggle refetches');
    }

    public function testClearInsideFilterModeRestoresDefaultsAndKeepsTheBarOpen(): void
    {
        // The filter-mode half of the dual-'c' fork (src/Screen/LibraryScreen.php
        // :379-382): 'c' while the bar is open clears every filter, rebuilds the
        // query from a default FilterBar, resets the grid, refetches, and stays
        // in the bar — intercepted BEFORE the search-edit path could eat the key.
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))       // init: window
            ->json(200, $this->letterIndexResponse())              // init: A–Z index
            ->json(200, $this->pageResponse(0, 50, 200, 50))       // 'c' clear: window refetch (cache or transport)
            ->json(200, $this->letterIndexResponse());             // 'c' clear: A–Z refetch — defaults are name-ascending

        $screen = $this->initialized($transport);

        [$filtering] = $screen->update(new KeyMsg(KeyType::Char, '/'));
        [$onSort] = $filtering->update(new KeyMsg(KeyType::Tab));                    // focus Sort
        [$sorted] = $onSort->update(new KeyMsg(KeyType::Right));                     // name → year (applies at once)
        self::assertSame('year', $sorted->query()->sort, 'a sort applied inside the bar is what the clear must undo');

        [$cleared, $cmd] = $sorted->update(new KeyMsg(KeyType::Char, 'c'));         // still filtering

        self::assertNull($cleared->query()->sort, "'c' in the bar rebuilds the query from a default FilterBar");
        self::assertNull($cleared->query()->search, 'the rebuilt query carries no search');
        self::assertSame([], $cleared->query()->genres, 'the rebuilt query carries no genres');
        self::assertFalse($cleared->isLoaded(), 'the clear resets the grid for the defaulted query');
        self::assertSame('', $cleared->filterBar()->search, "'c' is intercepted before the search-box edit path");
        self::assertTrue($cleared->isFiltering(), 'applyFilters clones the screen; the bar stays open');

        self::assertInstanceOf(\Closure::class, $cmd, 'the clear refetches');
        $types = array_map('get_class', $this->runBatch($cmd));
        self::assertContains(MediaRangeLoadedMsg::class, $types, 'the refetch batch lands the defaulted window');
    }

    public function testClearOutsideFilterModeReappliesTheUnfilteredQuery(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))   // init: window
            ->json(200, $this->letterIndexResponse());         // init: A–Z index
        $screen = $this->initialized($transport);

        [$filtering] = $screen->update(new KeyMsg(KeyType::Char, '/'));
        [$onSort] = $filtering->update(new KeyMsg(KeyType::Tab));
        [$sorted] = $onSort->update(new KeyMsg(KeyType::Right));   // name → year (applies at once)
        [$browse] = $sorted->update(new KeyMsg(KeyType::Escape));  // leave the bar, keep the filter
        self::assertSame('year', $browse->query()->sort);

        [$cleared, $cmd] = $browse->update(new KeyMsg(KeyType::Char, 'C'));

        self::assertNull($cleared->query()->sort, "'C' with an active filter clears it instead of jumping");
        self::assertNull($cleared->query()->search);
        self::assertSame([], $cleared->query()->genres);
        self::assertFalse($cleared->isLoaded(), 'the clear resets the grid for the unfiltered query');
        self::assertInstanceOf(\Closure::class, $cmd, 'the clear refetches');
    }

    public function testClearWithNoActiveFiltersFallsThroughToTheLetterJump(): void
    {
        // Same index as the shared helper, but the C bucket has items (offset
        // 20, count 30) so the letter-jump branch has somewhere to land.
        $letters = $this->letterIndexResponse();
        foreach ($letters['letters'] as $i => $bucket) {
            if ($bucket['letter'] === 'C') {
                $letters['letters'][$i] = ['letter' => 'C', 'offset' => 20, 'count' => 30];
            }
        }
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 200, 50))
            ->json(200, $letters);

        $screen = $this->initialized($transport);
        [$jumped] = $screen->update(new KeyMsg(KeyType::Char, 'c'));

        self::assertSame(20, $jumped->grid()->cursorIndex(), 'with nothing to clear, c jumps to the C bucket');
    }

    public function testClearLetterJumpStaysSilentWhenTheBucketIsEmpty(): void
    {
        $screen = $this->loadedWithIndex(); // C has count 0 in the shared index

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));

        self::assertSame(0, $next->grid()->cursorIndex());
        self::assertNull($cmd, 'a disabled bucket is consumed silently, matching the other letters');
    }
}
