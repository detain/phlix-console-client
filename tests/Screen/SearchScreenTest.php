<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\LibraryFailedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\SearchDebouncedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\CapturesSlash;
use Phlix\Console\Screen\SearchScreen;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\CountingFuzzyMatcher;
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
use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Image\Mosaic;
use Phlix\Console\Tests\Support\PromiseHarness;

final class SearchScreenTest extends TestCase
{
    use PromiseHarness;

    private ?SocketServer $socket = null;
    private ?FakeTransport $lastTransport = null;

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    public function testImplementsCapturesSlashSoSlashTypesInsteadOfReopening(): void
    {
        self::assertInstanceOf(CapturesSlash::class, $this->screenWith(new FakeTransport()));
    }

    public function testInitShowsThePromptAndFetchesNothing(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        self::assertNull($screen->init(), 'no fetch until the user types');
        self::assertFalse($screen->hasSearched());
        self::assertStringContainsString('Type to search', $screen->view());
    }

    public function testTypingDebouncesAndAppliesOnTheMatchingSequence(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->pageResponse(0, 3, 3, 50)));

        [$typed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        self::assertSame('m', $typed->searchText());
        self::assertInstanceOf(\Closure::class, $cmd, 'a debounce tick is scheduled');

        // The debounce fires → the query is built and a fetch issued.
        [$applied, $fetch] = $typed->update(new SearchDebouncedMsg(1));
        self::assertSame('m', $applied->query()->search);
        self::assertTrue($applied->hasSearched());
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $this->runCmd($fetch));
    }

    /**
     * [review console__tuispec, M-CONSOLE-65] the search field accepts text,
     * never modifier combos: ctrl/alt+Char (and ctrl/alt+Space) must not inject
     * the rune the terminal reports under the modifier.
     */
    public function testModifierTypedCharactersDoNotEnterTheSearchField(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        [$ctrlChar] = $screen->update(new KeyMsg(KeyType::Char, 'm', ctrl: true));
        self::assertSame('', $ctrlChar->searchText(), 'ctrl+m is a command, not text');

        [$altChar] = $screen->update(new KeyMsg(KeyType::Char, 'm', alt: true));
        self::assertSame('', $altChar->searchText(), 'alt+m is a command, not text');

        [$ctrlSpace] = $screen->update(new KeyMsg(KeyType::Space, '', alt: false, ctrl: true));
        self::assertSame('', $ctrlSpace->searchText(), 'ctrl+Space is a command, not text');
    }

    public function testAStaleDebounceTickIsIgnored(): void
    {
        $screen = $this->screenWith(new FakeTransport());
        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm')); // seq 1

        // A debounce for an older keystroke (seq 0) is a no-op.
        [$same, $cmd] = $typed->update(new SearchDebouncedMsg(0));

        self::assertFalse($same->hasSearched());
        self::assertNull($cmd);
    }

    public function testResultsPopulateTheGrid(): void
    {
        $screen = $this->runSearch('matrix', 3);

        self::assertSame(3, $screen->grid()->total());
        self::assertStringContainsString('3 results', $screen->view());
    }

    public function testSingularResultCount(): void
    {
        $screen = $this->runSearch('matrix', 1);

        self::assertStringContainsString('1 result', $screen->view());
        self::assertStringNotContainsString('1 results', $screen->view());
    }

    public function testMatchingResultTitlesAreFuzzyHighlighted(): void
    {
        // Titles are 'Item 0', 'Item 1', … so searching 'Item' matches the run.
        $screen = $this->runSearch('Item', 3);
        $card = $screen->grid()->item(0);

        self::assertNotNull($card);
        self::assertNotNull($card->styledTitle, 'a matching result carries a highlighted title');
        self::assertStringContainsString("\e[1m", $card->styledTitle, 'the matched run is styled (bold)');
        self::assertStringContainsString('Item', $card->styledTitle);
        self::assertSame('Item 0', $card->title, 'the plain title is kept for identity/sort');
    }

    public function testNonMatchingTitlesAreLeftPlain(): void
    {
        // 'zzzz' has no alignment in 'Item N' → no fuzzy match → no styled title.
        $screen = $this->runSearch('zzzz', 2);
        $card = $screen->grid()->item(0);

        self::assertNotNull($card);
        self::assertNull($card->styledTitle, 'an unmatched title is left plain');
    }

    /**
     * [review console__screens-020] A result set is scored ONCE: the first
     * window's titles each hit the matcher, and re-landing the same window
     * (the exact 'r' retry path) is served from the memo — zero new scorings.
     */
    public function testAResultSetIsScoredOnceAndAReLandedWindowAddsZeroScores(): void
    {
        $spy = new CountingFuzzyMatcher();
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 3, 3, 50));
        $screen = $this->screenWith($transport, matcher: $spy);

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);

        [$screen] = $screen->update($range);
        self::assertSame(3, $spy->matchCalls, 'each of the three titles is scored once on first landing');

        // Re-land the SAME window: the memo answers every title, so the matcher
        // is not touched again. This is the retry-the-failed-hole path.
        [$screen] = $screen->update($range);
        self::assertSame(3, $spy->matchCalls, 'a re-landed window is served from the memo — zero re-scores');
    }

    /**
     * [review console__screens-020] A poster burst over a loaded grid must not
     * re-score: each arrival clones the grid and swaps one card's art, but the
     * fuzzy match was done when the range landed, so the matcher stays idle.
     */
    public function testPosterBurstOverALoadedGridTriggersZeroReScores(): void
    {
        $spy = new CountingFuzzyMatcher();
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 3, 3, 50, posters: true));
        $screen = $this->screenWith($transport, matcher: $spy);

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);
        [$screen] = $screen->update($range);

        $beforeBurst = $spy->matchCalls;
        self::assertSame(3, $beforeBurst, 'the range landing scored the window once');

        // The poster landings: three arrivals, none of them a re-score.
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, "\e[7m \e[0m", 1));
        [$screen] = $screen->update(new GridPosterLoadedMsg(1, "\e[7m \e[0m", 1));
        [$screen] = $screen->update(new GridPosterLoadedMsg(2, "\e[7m \e[0m", 1));

        self::assertSame($beforeBurst, $spy->matchCalls, 'a poster burst triggers zero re-scores');
        self::assertTrue($screen->grid()->item(0)?->hasPoster() ?? false, 'the art still lands');
    }

    /**
     * [review console__screens-020] The memo is keyed by the query: a fresh
     * search is a fresh result set and re-scores, so a surviving highlight from
     * the previous query can never paint onto the new one's cards.
     */
    public function testAChangedQueryReScoresWhileTheSameQueryIsMemoised(): void
    {
        $spy = new CountingFuzzyMatcher();
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 3, 3, 50))
            ->json(200, $this->pageResponse(0, 3, 3, 50));
        $screen = $this->screenWith($transport, matcher: $spy);

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $first = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $first);
        [$screen] = $screen->update($first);
        self::assertSame(3, $spy->matchCalls, 'first query scores its window');

        // Edit the query (append a rune) → the debounce fires a NEW search seq.
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        [$screen, $refetch] = $screen->update(new SearchDebouncedMsg(2));
        $second = $this->runCmd($refetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $second);
        [$screen] = $screen->update($second);

        self::assertSame(6, $spy->matchCalls, 'a changed query is a new result set: the same three titles score again');
    }

    public function testNoResultsShowsTheEmptyState(): void
    {
        $screen = $this->runSearch('zzzz', 0);

        self::assertStringContainsString('No results for "zzzz"', $screen->view());
    }

    public function testEnterOpensTheFocusedResult(): void
    {
        $screen = $this->runSearch('matrix', 3);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(OpenDetailMsg::class, $msg);
        self::assertSame('0', $msg->mediaId, 'the first result is focused');
    }

    public function testEscapeNavigatesBack(): void
    {
        [, $cmd] = $this->screenWith(new FakeTransport())->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($cmd));
    }

    public function testClearingTheQueryReturnsToThePrompt(): void
    {
        $screen = $this->runSearch('matrix', 3);
        self::assertTrue($screen->hasSearched());

        // Backspace the whole query, then let the debounce settle.
        foreach (range(1, 6) as $i) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Backspace));
        }
        self::assertSame('', $screen->searchText());

        [$cleared] = $screen->update(new SearchDebouncedMsg(12)); // 6 chars typed + 6 backspaces
        self::assertFalse($cleared->hasSearched());
        self::assertStringContainsString('Type to search', $cleared->view());
    }

    public function testBackspaceOnAnEmptyQueryIsANoOp(): void
    {
        [$next, $cmd] = $this->screenWith(new FakeTransport())->update(new KeyMsg(KeyType::Backspace));

        self::assertSame('', $next->searchText());
        self::assertNull($cmd);
    }

    /**
     * [review console__screens-031] Backspace deletes one VISIBLE grapheme,
     * not one codepoint. The old mb_substr(...,0,-1) cut on 👨‍💻 (man+ZWJ+
     * laptop = 3 codepoints, 1 glyph) left half a family and a dangling joiner
     * on the first press. SearchScreen cuts with DisplayCells::backspace —
     * the same splitter every Width path measures with, so the edit field and
     * the grid never disagree on what one glyph is.
     */
    public function testBackspaceRemovesWholeGraphemeClusters(): void
    {
        $family = "\u{1F468}\u{200D}\u{1F4BB}"; // 👨‍💻 — 3 codepoints, 1 glyph

        $screen = $this->screenWith(new FakeTransport());
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, $family));
        self::assertSame($family, $screen->searchText(), 'one key puts the WHOLE cluster into the query');

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Backspace));
        self::assertSame('', $screen->searchText(), 'one press removes the whole family, not half of it');
        self::assertInstanceOf(\Closure::class, $cmd, 'the removal still re-arms the debounce');
    }

    /**
     * The same cut must not strand a lone combining mark or half a regional
     * pair: code-point deletion on "e + U+0301" left the bare mark (renders
     * as a floating accent), and on 🇧🇷 left U+1F1E7 alone (renders as a
     * letter, not a flag). Deleting an ASCII tail first proves the cluster is
     * atomic in either direction.
     */
    public function testBackspaceNeverStrandsCombiningMarksOrFlagHalves(): void
    {
        $screen = $this->screenWith(new FakeTransport());
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, "e\u{0301}"));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        [$screen] = $screen->update(new KeyMsg(KeyType::Backspace));
        self::assertSame(
            "e\u{0301}",
            $screen->searchText(),
            'the ASCII tail goes first; the accented cluster stays intact'
        );

        [$screen] = $screen->update(new KeyMsg(KeyType::Backspace));
        self::assertSame('', $screen->searchText(), 'one more press takes the whole cluster — no lone combining mark');

        $screen = $this->screenWith(new FakeTransport());
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, "\u{1F1E7}\u{1F1F7}")); // 🇧🇷
        [$screen] = $screen->update(new KeyMsg(KeyType::Backspace));
        self::assertSame('', $screen->searchText(), 'a regional-pair flag leaves whole, never as half a pair');
    }

    public function testAuthErrorDuringSearchBecomesSessionExpired(): void
    {
        $screen = $this->screenWith((new FakeTransport())->fail(new \Phlix\Console\Api\AuthError('nope')));
        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));

        [, $fetch] = $typed->update(new SearchDebouncedMsg(1));

        self::assertInstanceOf(SessionExpiredMsg::class, $this->runCmd($fetch));
    }

    public function testTransientFailureBeforeLoadShowsAnError(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        [$next] = $screen->update(new LibraryFailedMsg('Could not run your search.'));

        self::assertStringContainsString('Could not run your search.', $next->view());
    }

    public function testArrowKeyMovesTheResultGrid(): void
    {
        $screen = $this->runSearch('matrix', 200);
        $before = $screen->grid()->cursorIndex();

        [$moved] = $screen->update(new KeyMsg(KeyType::Down));

        self::assertNotSame($before, $moved->grid()->cursorIndex(), 'Down moves the grid cursor');
    }

    /**
     * [review console-once-047] The split the manual's Navigation table states,
     * search arm: on the SEARCH screen every letter types into the query — j
     * and k included, because "jaws" and "kite" are searches — while the arrows
     * move the grid. The list screens' j/k ↑/↓ alias (FavoritesScreen et al.)
     * is deliberately absent here; binding it would eat the letters from the
     * query box, so the documented behaviour is pinned: a future bind must
     * move the docs with it or redden this test.
     */
    public function testJAndKTypeIntoTheQueryAndNeverMoveTheGrid(): void
    {
        $screen = $this->runSearch('matri', 200);

        [$onJ] = $screen->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame('matrij', $onJ->searchText(), 'j is query text, not one row down');
        self::assertSame($screen->grid()->cursorIndex(), $onJ->grid()->cursorIndex(), 'the cursor does not move');

        [$onK] = $onJ->update(new KeyMsg(KeyType::Char, 'k'));
        self::assertSame('matrijk', $onK->searchText(), 'k is query text, not one row up');
        self::assertSame($screen->grid()->cursorIndex(), $onK->grid()->cursorIndex(), 'the cursor does not move');

        // The contrast arm: the arrows are the grid move on this screen.
        [$moved] = $onK->update(new KeyMsg(KeyType::Down));
        self::assertNotSame($screen->grid()->cursorIndex(), $moved->grid()->cursorIndex(), 'Down still moves the grid cursor');
    }

    public function testResizeReflowsTheGrid(): void
    {
        $screen = $this->runSearch('matrix', 200);

        [$resized] = $screen->update(new WindowSizeMsg(80, 24));

        self::assertStringContainsString('Search', $resized->view());
    }

    public function testSpaceTypesIntoTheQuery(): void
    {
        [$typed, $cmd] = $this->screenWith(new FakeTransport())->update(new KeyMsg(KeyType::Space));

        self::assertSame(' ', $typed->searchText());
        self::assertInstanceOf(\Closure::class, $cmd, 'a space also debounces');
    }

    public function testSearchingIndicatorBeforeResultsArrive(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->pageResponse(0, 3, 3, 50)));
        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));

        // applySearch has run but the range hasn't resolved yet.
        [$applied] = $typed->update(new SearchDebouncedMsg(1));

        self::assertTrue($applied->hasSearched());
        self::assertStringContainsString('Searching', $applied->view());
    }

    /** A screen with a query issued but its first page still in flight. */
    private function searching(): \Phlix\Console\Screen\SearchScreen
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->pageResponse(0, 3, 3, 50)));
        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$applied] = $typed->update(new SearchDebouncedMsg(1));

        return $applied;
    }

    public function testTheInitialPromptIsNotALoadingState(): void
    {
        // Before any search, the "type to search" prompt is shown — not loading,
        // so no shimmer band (▒) and isLoading() is false.
        $screen = $this->screenWith(new FakeTransport())->withShimmerPhase(5);

        self::assertFalse($screen->isLoading(), 'the prompt is not a loading state');
        self::assertStringNotContainsString('▒', $screen->view(), 'no shimmer before a search runs');
    }

    public function testTheSearchingBodyShowsTheShimmerSkeleton(): void
    {
        $view = $this->searching()->withShimmerPhase(5)->view();

        self::assertStringContainsString('Searching', $view, 'the input + status lines remain');
        self::assertStringContainsString('▒', $view, 'the in-flight results area shows the shimmer band');
    }

    public function testSearchScreenIsLoadingWhileAQueryIsInFlight(): void
    {
        self::assertTrue($this->searching()->isLoading(), 'a query in flight is a loading state');
    }

    public function testTheSkeletonIsGoneOnceResultsLand(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->pageResponse(0, 3, 3, 50)));
        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$applied, $fetch] = $typed->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);
        [$loaded] = $applied->update($range);

        self::assertFalse($loaded->isLoading(), 'results landed → no longer loading');
        self::assertStringNotContainsString('▒', $loaded->withShimmerPhase(5)->view(), 'the shimmer band is gone');
        self::assertStringContainsString('3 results', $loaded->view());
    }

    public function testVisibleResultsSchedulePosterLoadsAndAttach(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 3, 3, 50, posters: true));
        $screen = $this->screenWith($transport);
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);

        [$loaded, $posterCmd] = $screen->update($range);
        self::assertInstanceOf(\Closure::class, $posterCmd, 'visible cells with posters are scheduled');

        // A resolved poster attaches to its card; an unknown index is a no-op.
        [$withPoster] = $loaded->update(new GridPosterLoadedMsg(0, "\e[7m \e[0m", 1));
        self::assertTrue($withPoster->grid()->item(0)?->hasPoster());

        [$same] = $loaded->update(new GridPosterLoadedMsg(9999, 'x', 1));
        self::assertFalse($same->grid()->item(0)?->hasPoster() ?? false);

        // Moving within the loaded window still schedules loads for poster-less cells.
        [, $moveCmd] = $loaded->update(new KeyMsg(KeyType::Right));
        self::assertInstanceOf(\Closure::class, $moveCmd);
    }

    /**
     * [phlix-console-screens-026] A superseded search resets the grid but used
     * to leave the digest map untouched: the old index-0 entry kept the
     * first-query placement alive through releaseAllExcept forever. After the
     * reset-trim the keep-set is honest, so a scroll releases the superseded art.
     */
    public function testSearchReplaceTrimsDigestMapSoSupersededArtIsReleased(): void
    {
        $port = $this->startCoverServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 50, 50, posters: true))
            ->json(200, $this->pageResponse(0, 50, 50, 50, posters: true));
        $screen = $this->screenWith($transport, $loader);

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);
        [$screen] = $screen->update($range);

        $near = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $near->marker, 1, $near->imageId, $near->digest));
        self::assertArrayHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the fed poster is live before the replacement search',
        );

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'b'));
        [$screen, $refetch] = $screen->update(new SearchDebouncedMsg(2));
        $second = $this->runCmd($refetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $second);
        [$screen] = $screen->update($second);

        [$screen] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertArrayNotHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the reset grid trimmed the digest map, so superseded art is no longer pinned alive',
        );
    }

    /**
     * [phlix-console-screens-051] A keystroke burst that ends on the query that
     * is already applied used to wipe the result set anyway: the generation bump
     * and digest drop left the next keep-set pass to release every live poster,
     * and the refetch of identical data re-requested them — the flicker cadence
     * and loader turnover finding -053 measured. Typing a rune and deleting it
     * before the debounce fires must cancel nothing. A settle that DOES change
     * the query still refetches: final cancellation behavior unchanged.
     */
    public function testUnchangedSettledQueryCancelsNothing(): void
    {
        $port = $this->startCoverServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 50, 50, posters: true))
            ->json(200, $this->pageResponse(0, 50, 50, 50, posters: true));
        $screen = $this->screenWith($transport, $loader);

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);
        [$screen] = $screen->update($range);

        $near = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $near->marker, 1, $near->imageId, $near->digest));
        self::assertArrayHasKey($near->imageId, $loader->imageLayer(), 'the fed poster is live before the burst');

        $requestsBefore = count($transport->requests);
        $sweepsBefore = PosterLoader::releaseSweepCount();

        // Two keystrokes, one settle: the burst lands back on the applied 'm'.
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'b'));
        [$screen] = $screen->update(new KeyMsg(KeyType::Backspace));
        [$screen, $refetch] = $screen->update(new SearchDebouncedMsg(3));

        self::assertNull($refetch, 'an unchanged settled query schedules no refetch');
        self::assertCount($requestsBefore, $transport->requests, 'zero churn: the unchanged settle sent no request');
        self::assertSame($sweepsBefore, PosterLoader::releaseSweepCount(), 'zero churn: no release pass ran');
        self::assertSame('m', $screen->query()->search, 'the applied query is the settled one');
        self::assertTrue($screen->hasSearched());

        [$screen] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertArrayHasKey(
            $near->imageId,
            $loader->imageLayer(),
            'the digest map survived the no-op settle, so the still-visible card keeps its art',
        );

        // Control: a settle that changes the query still churns (and must).
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'z'));
        [$screen, $changed] = $screen->update(new SearchDebouncedMsg(4));
        self::assertInstanceOf(\Closure::class, $changed, 'a changed query still refetches');
        self::assertSame('mz', $screen->query()->search);
    }

    /**
     * [phlix-console-screens-027] The spread-rebuild of digestByIndex renumbered
     * integer keys when an index below the cursor was already held: a poster
     * landing on sparse index 15 (the first page covers 0..20 at 7x2) was stored
     * under positional key 1 — the keep-set then missed the LIVE card once the
     * window scrolled past row 0 and released its art. Keyed writes keep index
     * 15 addressable: scrolling three rows down must release index 0 (out of
     * the overscan window) and hold the visible card's placement alive.
     */
    public function testSparsePosterDigestsKeepTheirCardIndex(): void
    {
        $port = $this->startCoverServer();
        $loader = new PosterLoader(
            Mosaic::sixel(),
            null,
            serverBaseUrl: static fn (): string => "http://127.0.0.1:{$port}",
        );
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 50, 50, 50, posters: true));
        $screen = $this->screenWith($transport, $loader);

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);
        [$screen] = $screen->update($range);

        $near = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 14, 9));
        $far = $this->hAwait($loader->load("http://127.0.0.1:{$port}/poster.png", 16, 10));
        [$screen] = $screen->update(new GridPosterLoadedMsg(0, $near->marker, 1, $near->imageId, $near->digest));
        [$screen] = $screen->update(new GridPosterLoadedMsg(15, $far->marker, 1, $far->imageId, $far->digest));
        self::assertArrayHasKey($near->imageId, $loader->imageLayer());
        self::assertArrayHasKey($far->imageId, $loader->imageLayer());

        // Three rows down: the window reaches rows 1..3 (indices 7..27 with
        // overscan) — index 0 falls out, index 15 stays inside.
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
     * [phlix-console-screens-025] A poster resolution tagged to a superseded
     * generation must not land on the fresh grid (its card is a new object from
     * another query). The tag is a required int on the carrier
     * [phlix-console-msg-008], so every producer stamps the dispatch-time
     * generation and correctly-tagged posters land on every generation.
     */
    public function testPosterTaggedToSupersededGenerationIsRefused(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 50, 50, 50, posters: true))
            ->json(200, $this->pageResponse(0, 50, 50, 50, posters: true));
        $screen = $this->screenWith($transport);

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);
        [$screen] = $screen->update($range);

        [$screen] = $screen->update(new GridPosterLoadedMsg(0, 'x', 0, 7, 'digest-stale'));
        self::assertFalse(
            $screen->grid()->item(0)?->hasPoster() ?? false,
            'generation 0 is superseded by the landed search (generation 1)',
        );

        [$screen] = $screen->update(new GridPosterLoadedMsg(0, 'x', 1, 7, 'digest-cur'));
        self::assertTrue($screen->grid()->item(0)?->hasPoster() ?? false, 'a current-generation tag lands');

        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'b'));
        [$screen, $refetch] = $screen->update(new SearchDebouncedMsg(2));
        $second = $this->runCmd($refetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $second);
        [$screen] = $screen->update($second);

        [$screen] = $screen->update(new GridPosterLoadedMsg(1, 'x', 1, 8, 'digest-old'));
        self::assertFalse($screen->grid()->item(1)?->hasPoster() ?? false, 'generation 1 is stale after the re-search');

        [$screen] = $screen->update(new GridPosterLoadedMsg(2, 'x', 2, 9, 'digest-any'));
        self::assertTrue($screen->grid()->item(2)?->hasPoster() ?? false, 'a tag matching the live generation lands');

        [$screen] = $screen->update(new GridPosterLoadedMsg(1, 'x', 2, 8, 'digest-now'));
        self::assertTrue($screen->grid()->item(1)?->hasPoster() ?? false, 'the new generation lands');
    }

    /**
     * An empty (or null) posterUrl is the ONLY case skipped by loadVisiblePosters:
     * after resolveUrl it stays empty, so no load Cmd is scheduled. (A crash-free
     * skip — no "URL scheme unknown" from the loader.)
     */
    public function testEmptyStringPosterUrlIsSkippedAndDoesNotCrash(): void
    {
        self::assertSame(0, $this->scheduledPosterLoads($this->posterCmdFor('')), 'an empty posterUrl schedules no poster load');
    }

    /**
     * A relative URL (no scheme, e.g. /cover.png) is resolved to an absolute URL
     * (baseUrl + path) and IS loaded — it is NOT dropped. The base IS the local
     * cover server, so the resolved URL genuinely loads and yields a poster msg,
     * proving the relative path was resolved against the base (an unresolved
     * "/cover.png" has no host and could not load).
     *
     * [phlix-console-screens-025 producer half, review S-screens-16-r1 M2] The
     * genuinely-produced message must also carry the dispatch-time generation:
     * every applySearch advances it (the first search dispatches at 1), and a
     * superseding search advances it again — otherwise dropping the producer
     * tag would reintroduce the stale-poster race with the suite still green.
     */
    public function testRelativeUrlPosterIsResolvedAndLoaded(): void
    {
        $port = $this->startCoverServer();
        $base = "http://127.0.0.1:{$port}";
        $loader = new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => $base);
        $page = [
            'items' => [['id' => '0', 'name' => 'Movie 0', 'type' => 'movie', 'poster_url' => '/cover.png']],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ];
        $transport = (new FakeTransport())->json(200, $page)->json(200, $page);
        $screen = $this->screenWith($transport, $loader, $base);
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);

        [$loaded, $posterCmd] = $screen->update($range);
        $posterMsgs = array_filter(
            $this->runBatch($posterCmd),
            static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg,
        );
        self::assertCount(1, $posterMsgs, 'the relative posterUrl is resolved against the base and loaded');
        self::assertSame(
            1,
            array_values($posterMsgs)[0]->generation,
            'the producer tags its resolution with the dispatch-time generation (first search: 1)',
        );

        // A superseding search bumps the generation; the next produced
        // resolution must carry the NEW value, not a dropped null.
        [$loaded] = $loaded->update(new KeyMsg(KeyType::Char, 'b'));
        [$loaded, $refetch] = $loaded->update(new SearchDebouncedMsg(2));
        $second = $this->runCmd($refetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $second);
        [$loaded, $secondPosterCmd] = $loaded->update($second);
        $secondMsgs = array_filter(
            $this->runBatch($secondPosterCmd),
            static fn (Msg $m): bool => $m instanceof GridPosterLoadedMsg,
        );
        self::assertNotEmpty($secondMsgs, 'the replacement query schedules its own poster loads');
        self::assertSame(
            2,
            array_values($secondMsgs)[0]->generation,
            'the producer captures the bumped generation',
        );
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

    /**
     * Drive a one-item search to the poster-load Cmd produced for that single
     * item's poster_url (or null if none was scheduled).
     */
    private function posterCmdFor(string $posterUrl, string $base = 'https://srv'): ?\Closure
    {
        $transport = (new FakeTransport())->json(200, [
            'items' => [['id' => '0', 'name' => 'Movie 0', 'type' => 'movie', 'poster_url' => $posterUrl]],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ]);
        $screen = $this->screenWith($transport, new PosterLoader(Mosaic::halfBlock(), serverBaseUrl: static fn (): string => $base), $base);
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1));
        $range = $this->runCmd($fetch);

        return $screen->update($range)[1];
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

    public function testPagingAndJumpKeysMoveTheGrid(): void
    {
        $screen = $this->runSearch('matrix', 200);

        [$end] = $screen->update(new KeyMsg(KeyType::End));
        self::assertSame(199, $end->grid()->cursorIndex());

        [$home] = $end->update(new KeyMsg(KeyType::Home));
        self::assertSame(0, $home->grid()->cursorIndex());

        [$down] = $screen->update(new KeyMsg(KeyType::PageDown));
        self::assertGreaterThan(0, $down->grid()->cursorIndex());
    }

    public function testScrollingBeyondTheLoadedWindowFetchesMore(): void
    {
        $screen = $this->runSearch('matrix', 200);

        // Jumping to the end is outside the first page → a new range is fetched.
        [, $cmd] = $screen->update(new KeyMsg(KeyType::End));

        self::assertInstanceOf(\Closure::class, $cmd, 'a window miss issues a fetch');
    }

    public function testSupersededRangeResultIsIgnored(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->pageResponse(0, 3, 3, 50)));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(1)); // generation 1
        $loaded = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $loaded);

        // The same payload tagged with an older generation is dropped.
        [$ignored] = $screen->update(new MediaRangeLoadedMsg($loaded->range, 0));

        self::assertSame(0, $ignored->grid()->total(), 'a stale generation does not populate the grid');
    }

    public function testBreadcrumbLabelAndTrail(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        self::assertSame('Search', $screen->crumbLabel());
        self::assertStringContainsString('Movies', $screen->withCrumbs(['Home', 'Movies'])->view());
    }

    public function testUnknownKeysAndMessagesAreNoOps(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        [$afterKey, $keyCmd] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertNull($keyCmd);
        self::assertSame('', $afterKey->searchText());

        // A message the screen does not handle falls through untouched.
        [$afterMsg, $msgCmd] = $screen->update(new NavigateBackMsg());
        self::assertNull($msgCmd);
        self::assertNull($afterMsg->error());
    }

    // ---- scroll-page failure: no permanent hole [review console__screens-019]

    public function testAFailedFetchNamesItsGenerationAndWindow(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('blip'));
        $screen = $this->screenWith($transport);

        foreach (mb_str_split('matrix') as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }
        [$applied, $fetch] = $screen->update(new SearchDebouncedMsg(6));

        $msg = $this->runCmd($fetch);
        self::assertInstanceOf(LibraryFailedMsg::class, $msg, 'the rejection surfaces as a failure msg');
        self::assertSame(1, $msg->generation, 'failures carry the query generation');
        self::assertSame($applied->requestedRange(), $msg->window, 'failures name the window they belong to');
    }

    public function testScrollPageFailureRewindsTheDedupWindowAndKeepsResults(): void
    {
        $screen = $this->runSearch('matrix', 200);
        $initial = $screen->requestedRange();

        [$moved, $endCmd] = $screen->update(new KeyMsg(KeyType::End));
        self::assertInstanceOf(\Closure::class, $endCmd, 'precondition: End jumps fetch a new window');
        $hole = $moved->requestedRange();
        self::assertNotSame($initial, $hole, 'precondition: the dedup window advanced');

        [$failed] = $moved->update(new LibraryFailedMsg('Could not run your search.', 1, $hole));

        self::assertSame(200, $failed->grid()->total(), 'results survive the failed page');
        self::assertSame('Could not run your search.', $failed->partialError());
        self::assertSame($hole, $failed->retryWindow());
        self::assertSame($initial, $failed->requestedRange(), 'the dedup window rewinds so the hole is refetchable');
        self::assertStringContainsString('press r to retry', $failed->view(), 'the gap is disclosed, not silent');
    }

    public function testTheRewoundWindowRefetchesOnScrollSoNoHoleRemains(): void
    {
        $screen = $this->runSearch('matrix', 200);
        [$moved, $endCmd] = $screen->update(new KeyMsg(KeyType::End));
        $hole = $moved->requestedRange();
        [$failed] = $moved->update(new LibraryFailedMsg('Could not run your search.', 1, $hole));

        // Home is inside the rewound (good) window; the End jump back must
        // re-dispatch the very window that failed. Before the rewind fix the
        // screen believed it already had it — the permanent hole.
        [$atTop] = $failed->update(new KeyMsg(KeyType::Home));
        [, $refetch] = $atTop->update(new KeyMsg(KeyType::End));

        self::assertInstanceOf(\Closure::class, $refetch, 'a failed window is never remembered as fetched');
    }

    public function testRRetriesTheFailedWindowAndSuccessClearsTheDisclosure(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, 50, 200, 50));
        $screen = $this->runSearchOn($transport, 'matrix');
        [$moved, $endCmd] = $screen->update(new KeyMsg(KeyType::End));
        $hole = $moved->requestedRange();
        [$failed] = $moved->update(new LibraryFailedMsg('Could not run your search.', 1, $hole));

        $transport->json(200, $this->pageResponse(0, 50, 200, 50));
        [$retried, $cmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($retried->partialError());
        self::assertNull($retried->retryWindow());
        self::assertInstanceOf(\Closure::class, $cmd, 'r re-issues the failed window');
        self::assertSame($hole, $retried->requestedRange(), 'the retry dedups the window it is refetching');

        $ok = $this->runCmd($cmd);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $ok);
        [$done] = $retried->update($ok);
        self::assertNull($done->partialError(), 'the disclosure clears when the page lands');
        self::assertStringNotContainsString('press r to retry', $done->view());
        self::assertSame(200, $done->grid()->total());
    }

    public function testWholeFrameErrorPublishesTheRetryKeyAndRRerunsTheQuery(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('blip'));
        $screen = $this->screenWith($transport);

        foreach (mb_str_split('matrix') as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }
        [$applied, $fetch] = $screen->update(new SearchDebouncedMsg(6));
        $msg = $this->runCmd($fetch);
        self::assertInstanceOf(LibraryFailedMsg::class, $msg);
        [$errored] = $applied->update($msg);

        self::assertSame('Could not run your search.', $errored->error());
        self::assertStringContainsString('Press r to retry.', $errored->view());

        $transport->json(200, $this->pageResponse(0, 3, 3, 50));
        [$retry, $cmd] = $errored->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($retry->error());
        self::assertSame('matrix', $retry->searchText(), 'the retry key is consumed, not typed into the query');
        self::assertInstanceOf(\Closure::class, $cmd);

        $range = $this->runCmd($cmd);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);
        [$loaded] = $retry->update($range);
        self::assertSame(3, $loaded->grid()->total());
        self::assertStringContainsString('3 results', $loaded->view());
    }

    public function testModifierRChordsNeverFireARetry(): void
    {
        $screen = $this->screenWith((new FakeTransport())->fail(new \RuntimeException('blip')));

        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [$applied, $fetch] = $typed->update(new SearchDebouncedMsg(1));
        self::assertInstanceOf(\Closure::class, $fetch);
        $msg = $this->runCmd($fetch);
        self::assertInstanceOf(LibraryFailedMsg::class, $msg);
        [$errored] = $applied->update($msg);

        [$withCtrl, $ctrlCmd] = $errored->update(new KeyMsg(KeyType::Char, 'r', ctrl: true));
        self::assertNull($ctrlCmd, 'ctrl+r is a command chord, not a retry');
        self::assertSame('Could not run your search.', $withCtrl->error(), 'the error frame survives the chord');

        [$withAlt, $altCmd] = $errored->update(new KeyMsg(KeyType::Char, 'r', alt: true));
        self::assertNull($altCmd, 'alt+r is a command chord, not a retry');
    }

    public function testAStaleGenerationFailureNeverPaintsOverANewerQuery(): void
    {
        $screen = $this->runSearch('matrix', 200);

        // Refine the query: generation advances, the fresh fetch is in flight.
        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'z'));
        [$applied, $inFlight] = $typed->update(new SearchDebouncedMsg(7));
        self::assertNotNull($inFlight);

        // The OLD query's failure answers late — tagged gen 1 against gen 2.
        [$kept] = $applied->update(new LibraryFailedMsg('Could not run your search.', 1, [0, 49]));

        self::assertNull($kept->error(), 'a superseded failure cannot show its frame');
        self::assertNull($kept->partialError());
        self::assertTrue($kept->isLoading(), 'the screen stays on the newer query');

        // An untagged failure (legacy producer) is always treated as current.
        [$painted] = $applied->update(new LibraryFailedMsg('Could not run your search.'));
        self::assertSame('Could not run your search.', $painted->error());
    }

    public function testAFailureOnTheLoadedGridWithoutAWindowDisclosesWithoutTheRetryHint(): void
    {
        $screen = $this->runSearch('matrix', 200);

        // Untagged producer (LibraryScreen-era 1-arg construction): the reason
        // is disclosed over the grid, but nothing is queued to retry — 'r'
        // must keep typing into the query.
        [$partial] = $screen->update(new LibraryFailedMsg('Could not run your search.'));

        self::assertSame('Could not run your search.', $partial->partialError());
        self::assertNull($partial->retryWindow());
        self::assertSame(
            $screen->requestedRange(),
            $partial->requestedRange(),
            'an untagged failure rewinds nothing',
        );
        self::assertStringContainsString('Could not run your search.', $partial->view());
        self::assertStringNotContainsString('press r to retry', $partial->view(), 'the hint only rides a real retry');

        [$typed] = $partial->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertSame('matrixr', $typed->searchText(), 'r still types when nothing is queued to retry');
    }

    public function testAFailureForAnotherWindowDisclosesWithoutRewinding(): void
    {
        $screen = $this->runSearch('matrix', 200);

        [$partial] = $screen->update(new LibraryFailedMsg('Could not run your search.', 1, [900, 999]));

        self::assertSame('Could not run your search.', $partial->partialError());
        self::assertNull($partial->retryWindow(), 'a window the screen never requested cannot be rewound');
        self::assertSame($screen->requestedRange(), $partial->requestedRange());
    }

    // ---- helpers -------------------------------------------------------

    private function screenWith(
        FakeTransport $transport,
        ?PosterLoader $posters = null,
        string $base = 'https://srv',
        ?FuzzyMatcher $matcher = null,
    ): SearchScreen {
        $this->lastTransport = $transport;
        $api = new ApiClient($base, $transport);

        return new SearchScreen(
            new MediaStore($api),
            $posters ?? new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: 120,
            rows: 40,
            matcher: $matcher,
        );
    }

    /** The URL of the most recent request the tracked screen's transport saw. */
    private function lastUrl(): string
    {
        self::assertNotNull($this->lastTransport, 'tests asserting URLs must build the screen via screenWith');

        return $this->lastTransport->lastRequest()['url'];
    }

    /**
     * A tiny local HTTP image server (mirrors the Photos screen tests). Returns a
     * valid PNG for any path except one containing "nope" (which 404s). Lets a
     * resolved poster URL be genuinely loaded so the test can prove resolution +
     * scheduling instead of counting loads against unreachable fake hosts.
     */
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

    /** Type a query, fire its debounce, and resolve the fetch into the grid. */
    private function runSearch(string $query, int $total): SearchScreen
    {
        $transport = (new FakeTransport())->json(200, $this->pageResponse(0, min($total, 50), $total, 50));

        return $this->runSearchOn($transport, $query);
    }

    /**
     * Same as runSearch on a caller-owned transport, so a test can script the
     * queue positions (initial page, a later rejection, a retry success).
     */
    private function runSearchOn(FakeTransport $transport, string $query): SearchScreen
    {
        $screen = $this->screenWith($transport);

        foreach (mb_str_split($query) as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$screen, $fetch] = $screen->update(new SearchDebouncedMsg(mb_strlen($query)));
        self::assertInstanceOf(\Closure::class, $fetch, 'a non-empty query fetches');
        $range = $this->runCmd($fetch);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $range);

        return $screen->update($range)[0];
    }

    /**
     * @return array{items: list<array<string,mixed>>, total: int, limit: int, offset: int}
     */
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
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
    }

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

    /**
     * [review console__copywriter, CU-011] the result count rides the catalog
     * _one/_many keys, so German inflects its own noun — no appended 's'.
     */
    public function testTheResultCountInflectsInTheActiveLocale(): void
    {
        \SugarCraft\Core\I18n\T::setLocale('de');

        $three = '';
        $one = '';

        try {
            // view() resolves the catalog at call time — render inside the locale window.
            $three = $this->runSearch('matrix', 3)->view();
            $one = $this->runSearch('matrix', 1)->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('3 Ergebnisse', $three, 'plural inflection from the catalog');
        self::assertStringNotContainsString('3 results', $three);
        self::assertStringContainsString('1 Ergebnis ', $one, 'singular drops the -en');
    }

    public function testTheEmptyStateSpeaksTheActiveLocale(): void
    {
        \SugarCraft\Core\I18n\T::setLocale('de');

        $view = '';

        try {
            // view() resolves the catalog at call time — render inside the locale window.
            $view = $this->runSearch('zzzz', 0)->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('Keine Ergebnisse für "zzzz"', $view, 'the quoted query rides the translated sentence');
    }

    /**
     * [S-console-once-22] A text-only search rides the richer fulltext endpoint
     * /api/v1/media/search (q + library-wide total), not the browse LIKE path.
     */
    public function testTextOnlySearchHitsTheRichSearchEndpoint(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'items' => [['id' => '7', 'name' => 'The Matrix', 'type' => 'movie']],
            'query' => 'matrix',
            'total' => 200,
        ]);

        $screen = $this->runSearchOn($transport, 'matrix');

        $url = $transport->lastRequest()['url'];
        self::assertStringContainsString('/api/v1/media/search', $url, 'free-text search uses the dedicated search route');
        self::assertStringContainsString('q=matrix', $url);
        self::assertStringContainsString('limit=50', $url);
        self::assertSame(200, $screen->grid()->total(), 'the library-wide fulltext count drives the grid total');
    }

    /**
     * [S-console-once-22] The FilterBar is composed into the screen: Tab enters
     * the filter fields, and a sort selection re-issues the request through the
     * browse endpoint carrying the facet params (the server ignores facets on
     * /media/search, so facet queries must ride GET /api/v1/media).
     */
    public function testComposedFilterBarDrivesTheBrowseLegWithFacetParams(): void
    {
        // Two browses: the initial query and the sort-change re-apply. The
        // second used to ride the silent-200 default [review console-admin-007].
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 3, 3, 50))
            ->json(200, $this->pageResponse(0, 3, 3, 50));
        $screen = $this->runSearchOn($transport, 'matrix');

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertNull($cmd, 'entering the filter fields must not fetch');
        self::assertTrue($screen->isFiltering());
        self::assertInstanceOf(\Phlix\Console\Ui\FilterBar::class, $screen->filterBar());

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertNull($cmd, 'Tab into SORT must not fetch by itself');

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertNotNull($cmd, 'a sort change re-applies the search');
        $loaded = $this->runCmd($cmd);
        self::assertInstanceOf(MediaRangeLoadedMsg::class, $loaded);

        $url = $this->lastUrl();
        self::assertStringContainsString('/api/v1/media?', $url, 'a facet query rides the browse endpoint');
        self::assertStringNotContainsString('/api/v1/media/search', $url);
        self::assertStringContainsString('search=matrix', $url);
        self::assertStringContainsString('sort=', $url, 'the chosen sort rides the wire');
    }

    /**
     * [S-console-once-22] Screen-level TYPE chip (FilterBar carries no type
     * control): cycling it serializes types[] into the browse request.
     */
    public function testTypeChipSerializesTypesParam(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 3, 3, 50))
            ->json(200, ['genres' => ['Action']]);

        $screen = $this->runSearchOn($transport, 'matrix');

        // Enter the fields, then Tab through SORT → ORDER → (wrap) → TYPE.
        foreach ([1, 2, 3, 4] as $step) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab));
            if ($step === 4) {
                self::assertNotNull($cmd, 'entering TYPE fetches the genre facets once');
                $msg = $this->runCmd($cmd);
                self::assertInstanceOf(\Phlix\Console\Msg\FacetsLoadedMsg::class, $msg);
                $screen = $screen->update($msg)[0];
            } else {
                self::assertNull($cmd, "field cycling (step {$step}) must not fetch");
            }
        }

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertNotNull($cmd);
        $this->runCmd($cmd);

        self::assertSame('movie', $screen->typeValue(), 'the first cycle lands on movie');
        $url = $this->lastUrl();
        self::assertStringContainsString('/api/v1/media?', $url);
        self::assertStringContainsString('types%5B0%5D=movie', $url, 'the type filter serializes as a list');
        self::assertStringContainsString('search=matrix', $url, 'the typed query rides along into the facet leg');
    }

    /**
     * [S-console-once-22] The MediaQuery::$match surface was dead (finding
     * console-once-059): the MATCH chip must serialize it the moment the UI
     * sets it.
     */
    public function testMatchChipSerializesMatchParam(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 3, 3, 50))
            ->json(200, ['genres' => ['Action']]);

        $screen = $this->runSearchOn($transport, 'matrix');

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab)); // enter fields
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab)); // SORT
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab)); // ORDER
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab)); // TYPE (+ facets cmd)
        $msg = $this->runCmd($cmd);
        $screen = $screen->update($msg)[0];
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Right)); // type = movie
        $this->runCmd($cmd);
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab)); // MATCH
        self::assertNull($cmd, 'Tab into MATCH must not fetch by itself');

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertNotNull($cmd, 'a match change re-applies the search');
        $this->runCmd($cmd);

        self::assertSame('matched', $screen->matchValue(), 'the first cycle lands on matched');
        $url = $this->lastUrl();
        self::assertStringContainsString('match=matched', $url, 'the match filter serializes the moment the UI sets it');
        self::assertStringContainsString('types%5B0%5D=movie', $url, 'the earlier type choice persists across fields');
    }

    /**
     * [S-console-once-22] Escape leaves the filter fields WITHOUT discarding
     * the applied filters or the loaded grid; it must not navigate back.
     */
    public function testEscapeExitsFilterModeKeepingResultsAndFilters(): void
    {
        // Two pages queued: the first search plus the facet re-apply — the
        // re-apply genuinely replaces the grid, and it comes back full.
        $transport = (new FakeTransport())
            ->json(200, $this->pageResponse(0, 3, 3, 50))
            ->json(200, $this->pageResponse(0, 3, 3, 50));
        $screen = $this->runSearchOn($transport, 'matrix');

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab));
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab));
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Right)); // sort set
        $msg = $this->runCmd($cmd);
        $screen = $screen->update($msg)[0];

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertNull($cmd, 'leaving filter mode must not send NavigateBackMsg');
        self::assertFalse($screen->isFiltering());
        self::assertSame(3, $screen->grid()->total(), 'the loaded grid survives the mode exit');
        self::assertNotNull($screen->query()->sort, 'applied facets persist after Escape');

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($cmd), 'the second Escape navigates back');
    }

    /**
     * [S-console-once-22] With every facet cleared the next fetch rides the
     * rich endpoint again.
     */
    public function testClearingFacetsReturnsToTheRichEndpoint(): void
    {
        $screen = $this->runSearch('matrix', 3);

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab)); // enter fields
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Tab)); // SORT
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Right)); // sort → name (browse leg)
        $this->runCmd($cmd);
        self::assertStringContainsString('sort=', $this->lastUrl());

        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c')); // clear facets
        self::assertNotNull($cmd, 'clearing re-applies the search');
        $this->runCmd($cmd);

        self::assertStringContainsString('/api/v1/media/search', $this->lastUrl(), 'a text-only re-query rides the fulltext route');
        self::assertNull($screen->query()->sort);
    }

    /**
     * Direct wire pin for the two dead-surface fields: match AND types must
     * both reach toParams when set (finding console-once-059 resolution leg).
     */
    public function testMatchAndTypesSerializeWhenSetByTheUi(): void
    {
        $query = new \Phlix\Console\Api\MediaQuery(topLevel: true, types: ['movie'], match: 'unmatched', search: 'matrix');

        $params = $query->toParams();
        self::assertSame(['movie'], $params['types']);
        self::assertSame('unmatched', $params['match']);
    }
    /**
     * [S-screens-23b / review r1 law] every SearchScreen string rides the catalog:
     * chrome title and crumb, prompt, hint rail (plain AND filter mode), the
     * in-flight label, the real producer's run-failure frame with its retry chord,
     * and the scroll-gap note. Rendered under German each leg must speak it;
     * reverting any leg to its raw English literal turns this pin red.
     */
    public function testEverySearchScreenStringSpeaksTheActiveLocale(): void
    {
        \SugarCraft\Core\I18n\T::setLocale('de');

        try {
            // Real failing producer: the fetch closure builds the LibraryFailedMsg
            // (run_failed text) while the German locale is active.
            $screen = $this->screenWith((new FakeTransport())->fail(new \RuntimeException('blip')));
            $initial = $screen->view();

            [$filtered] = $screen->update(new KeyMsg(KeyType::Tab)); // entering filter mode never fetches
            $filterView = $filtered->view();

            [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
            [$applied, $fetch] = $typed->update(new SearchDebouncedMsg(1));
            self::assertInstanceOf(\Closure::class, $fetch);
            $pending = $applied->view(); // in flight: the searching label renders
            $msg = $this->runCmd($fetch);
            self::assertInstanceOf(LibraryFailedMsg::class, $msg);
            [$errored] = $applied->update($msg);
            $errorView = $errored->view();
            $crumb = $errored->crumbLabel();

            // Partial gap over a loaded grid: the retry note joins the disclosure.
            $loaded = $this->runSearch('matrix', 200);
            [$moved, $endCmd] = $loaded->update(new KeyMsg(KeyType::End));
            self::assertInstanceOf(\Closure::class, $endCmd);
            $hole = $moved->requestedRange();
            [$gap] = $moved->update(new LibraryFailedMsg('Could not run your search.', 1, $hole));
            $gapView = $gap->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        // The chrome title lives on its own header line ('Phlix  ·  <title>');
        // assert that form so the translated hint word cannot mask a raw title.
        self::assertStringContainsString('Phlix  ·  Suchen', $initial, 'the chrome title resolves through the catalog');
        self::assertStringNotContainsString('Phlix  ·  Search', $initial);
        self::assertStringContainsString('Phlix  ·  Suchen', $filterView, 'the filter-mode frame carries the translated title');
        self::assertStringNotContainsString('Phlix  ·  Search', $filterView);
        self::assertStringContainsString('Phlix  ·  Suchen', $pending, 'the in-flight frame carries the translated title');
        self::assertStringNotContainsString('Phlix  ·  Search', $pending);
        self::assertStringContainsString('Phlix  ·  Suchen', $errorView, 'the error frame carries the translated title');
        self::assertStringNotContainsString('Phlix  ·  Search', $errorView);
        self::assertStringContainsString('Phlix  ·  Suchen', $gapView, 'the gap-disclosure frame carries the translated title');
        self::assertStringNotContainsString('Phlix  ·  Search', $gapView);
        self::assertStringContainsString('Tippen, um alle Medienbibliotheken zu durchsuchen.', $initial);
        self::assertStringNotContainsString('Type to search across', $initial, 'the English prompt must not leak');
        self::assertStringContainsString('tippen zum Suchen', $initial, 'the hint rail translates its own lead');
        self::assertStringNotContainsString('↵  open', $initial, 'the English hint leg must not leak');

        self::assertStringContainsString('Tab  Feld', $filterView, 'filter mode swaps in the translated filter grammar');
        self::assertStringNotContainsString('Tab  field', $filterView);

        self::assertStringContainsString('Wird gesucht', $pending, 'the in-flight label is a catalog string');
        self::assertStringNotContainsString('Searching', $pending);

        self::assertSame('Deine Suche konnte nicht ausgeführt werden.', $errored->error(), 'the producer stamps the localized failure text');
        self::assertStringContainsString('Drücke r für einen erneuten Versuch.', $errorView, 'the retry chord rides the catalog');
        self::assertStringNotContainsString('Press r to retry.', $errorView);
        self::assertSame('Suchen', $crumb, 'the breadcrumb label resolves through the catalog');

        self::assertStringContainsString(' — drücke r für erneuten Versuch', $gapView, 'the gap note translates beside its injected partial error');
        self::assertStringNotContainsString(' press r to retry', $gapView);
    }

    /**
     * [phlix-console-client__screens::S-screens-003] Same eviction law the
     * Library grid pins: after paging ten windows into a long result set the
     * search grid's item map is pruned to the overscan window (and its digest
     * keyset follows — pinned at the planner in GridSweepTest), instead of
     * carrying every page's cards forever.
     */
    public function testPagingEvictsTheItemMapToTheVisibleWindow(): void
    {
        $screen = $this->runSearch('matrix', 2000);

        for ($page = 0; $page < 10; $page++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::PageDown));
            [$start, $end] = $screen->grid()->visibleRange(\Phlix\Console\Screen\GridSweep::OVERSCAN);
            [$screen] = $screen->update(new MediaRangeLoadedMsg($this->rangeAt($start, $end, 2000), 1));
        }

        [$start, $end] = $screen->grid()->visibleRange(\Phlix\Console\Screen\GridSweep::OVERSCAN);
        $span = $end - $start + 1;

        self::assertGreaterThan($span, $end, 'the burst paged far from the start, so the bound is real');
        self::assertLessThanOrEqual($span, $screen->grid()->loadedCount(), 'after 10 pages the item map is pruned to the overscan window');
        self::assertNull($screen->grid()->item(0), 'the page-0 card is evicted, not carried forever');
    }

    /** A MediaRange whose items cover the absolute indices $start..$end. */
    private function rangeAt(int $start, int $end, int $total): \Phlix\Console\Store\MediaRange
    {
        $items = [];
        for ($i = $start; $i <= $end; $i++) {
            $items[$i] = \Phlix\Console\Api\Dto\MediaItem::fromArray(['id' => (string) $i, 'name' => "Item {$i}", 'type' => 'movie']);
        }

        return new \Phlix\Console\Store\MediaRange($items, $total);
    }
}
