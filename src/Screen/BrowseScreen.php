<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Dto\ContinueWatchingItem;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\Dto\ShuffleResult;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterCardFactory;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\BrowseFavoritesLoadedMsg;
use Phlix\Console\Msg\BrowseMostWatchedFailedMsg;
use Phlix\Console\Msg\BrowseMostWatchedLoadedMsg;
use Phlix\Console\Msg\BrowsePosterFlushMsg;
use Phlix\Console\Msg\ContinueWatchingLoadedMsg;
use Phlix\Console\Msg\FavoritesFailedMsg;
use Phlix\Console\Msg\NextUpFailedMsg;
use Phlix\Console\Msg\NextUpLoadedMsg;
use Phlix\Console\Msg\LibrariesFailedMsg;
use Phlix\Console\Msg\LibrariesLoadedMsg;
use Phlix\Console\Msg\LibraryKind;
use Phlix\Console\Msg\LibraryMediaLoadedMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\OpenLibraryMsg;
use Phlix\Console\Msg\OpenPlaylistsMsg;
use Phlix\Console\Msg\OpenWatchHistoryMsg;
use Phlix\Console\Msg\PosterLoadedMsg;
use Phlix\Console\Msg\RequestQuitMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\ShufflePlayDoneMsg;
use Phlix\Console\Msg\ShufflePlayFailedMsg;
use Phlix\Console\Msg\ShufflePlayMode;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Help;
use Phlix\Console\Ui\Sidebar;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Focus\FocusRing;
use SugarCraft\Gallery\PosterGrid;
use SugarCraft\Gallery\Rail;
use SugarCraft\Style\Layout;

/**
 * Browse home. Loads Continue Watching plus one rail per library and renders
 * them as scrolling poster rails beside a {@see Sidebar} libraries left-nav,
 * loading each poster asynchronously (placeholder until ready).
 *
 * Two focusable regions are held in an immutable {@see FocusRing}: the rails
 * (default) and the sidebar. Tab / Shift-Tab move focus between them; the
 * focused region takes the arrow keys and shows the accent. With the rails
 * focused, ↑/↓ move between rails and ←/→ within one; with the sidebar focused,
 * ↑/↓ move the library selection. Enter (either region) drills into the
 * selected library; a Browse-time auth failure emits {@see SessionExpiredMsg}.
 *
 * @phpstan-type RailMap array<string, Rail>
 */
final class BrowseScreen implements Teardownable, Breadcrumbed, Themed, Loadable, Shimmering
{
    use PosterAccept;
    use PosterFetchPolicy;
    use ReleasesGridArt;
    use ShimmeringScreen;
    use SubscriptionCapable;
    use ThemedScreen;
    use LoadState;
    use ResizesTo;
    use ResolvesUrls;
    use TranslatesAuthErrors;

    private const CONTINUE_ID = 'continue';
    private const MOST_WATCHED_ID = 'most-watched';
    private const NEXT_UP_ID = 'up-next';
    private const FAVORITES_ID = 'favorites';
    private const SIDEBAR = 'sidebar';
    private const RAILS = 'rails';
    private const PER_LIBRARY_LIMIT = 18;
    private const FILTER_ALL = 0;
    private const FILTER_WATCHED = 1;
    private const FILTER_UNWATCHED = 2;
    private const FILTER_FAVORITES = 3;

    /**
     * The poster coalescing window [phlix-console-client__screens::S-screens-016]:
     * one frame at the runtime's default 60 fps render cap. Arrivals inside it
     * apply in a single pass on the flush tick, so a burst costs one rebuild.
     */
    private const POSTER_FLUSH_SECONDS = 1.0 / 60.0;

    private const SIDEBAR_HINT = '↑↓  library      ↵  open      H  history      P  playlists      Tab  rails      q  quit';

    private int $watchFilter = self::FILTER_ALL;
    private ?Rail $continueRail = null;
    /** @var array<string, Rail> keyed by library id, in display order */
    private array $libraryRails = [];
    /** @var array<string, string> library id → type (drives type-aware opening) */
    private array $libraryTypes = [];
    /** @var array<string, int> library id → item count (the grid total) */
    private array $libraryCounts = [];
    private ?Rail $favoritesRail = null;
    private ?Rail $mostWatchedRail = null;
    private ?Rail $nextUpRail = null;
    /** Current offset for Most Watched paging. */
    private int $mostWatchedOffset = 0;
    /**
     * The Most Watched fetch generation [phlix-console-screens-013]: bumped at
     * every issue (the 'R' refresh, each '['/']' page), so an arrival of a
     * superseded fetch is refused whole instead of winning by arrival order.
     */
    private int $mostWatchedGeneration = 0;
    /** Rail cursor/scroll viewport — the extracted RailStack value object (S-screens-18). */
    private RailStack $railStack;
    /** CU-049: the libraries request has been ANSWERED (even with nothing). */
    private bool $librariesLoaded = false;
    private FocusRing $focus;
    private Sidebar $sidebar;
    /** @var list<string> */
    private array $crumbs = [];
    /** The digest keep-set for rail art, keyed 'railId:cardId' [phlix-console-screens-012]. */
    private GridSweep $digests;
    /**
     * Poster arrivals buffered for one batched apply [phlix-console-client__screens::S-screens-016,
     * review console-screens-018]: the arrival arm queues instead of rebuilding
     * the rail per message, and the first flush tick to fire applies the whole
     * burst in a single pass.
     *
     * @var list<PosterLoadedMsg>
     */
    private array $posterQueue = [];
    /** Flushes that actually applied at least one buffered arrival — the paint-counter pin [S-screens-016]. */
    private int $posterFlushes = 0;
    /**
     * Rails whose cards landed OUTSIDE the visible window, so their poster fill
     * is deferred until first shown [phlix-console-client__screens::S-screens-016,
     * review console-screens-017]. Keyed by rail id; drained by
     * {@see self::withDrainedDeferred()}.
     *
     * @var array<string, true>
     */
    private array $railsDeferred = [];
    /**
     * The last window each rail actually fetched, so a cursor move that stays
     * inside it queues nothing [phlix-console-client__screens::S-screens-016]:
     * the grids dedup through {@see GridSweep::needsFetch()}; rails ride the
     * same law keyed per rail. Cleared when a rail's cards are replaced.
     *
     * @var array<string, array{0:int, 1:int}>
     */
    private array $railWindows = [];

    public function __construct(
        private readonly AuthUser $user,
        private readonly LibrariesStore $libraries,
        private readonly MediaStore $media,
        private readonly FavoritesStore $favorites,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        // Rails are focused first so the existing rail navigation works on load;
        // Tab moves focus to the sidebar.
        $this->focus = FocusRing::of(self::RAILS, self::SIDEBAR);
        $this->sidebar = Sidebar::new(RailStack::SIDEBAR_WIDTH);
        $this->digests = GridSweep::start();
        $this->railStack = RailStack::start();
    }

    public function init(): \Closure
    {
        return Cmd::batch($this->fetchContinueWatching(), $this->fetchMostWatched(), $this->fetchNextUp(), $this->fetchLibraries());
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        // [phlix-console-client__screens::S-screens-041] A torn-down frame
        // drops every late message: a rail or poster fetch in flight when
        // teardown() ran would re-record digests the teardown just released
        // (the PlayerScreen console-playback-029 idiom).
        if ($this->artTornDown()) {
            return [$this, null];
        }
        if ($msg instanceof WindowSizeMsg) {
            // [S-screens-016] The resize can slide the rail window over a
            // deferred rail, so the re-anchor answers with a Cmd: the drain of
            // whatever the new window just revealed.
            return $this->reanchoredRails($this->resizedTo($msg->cols, $msg->rows));
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof LibrariesLoadedMsg) {
            return $this->onLibraries($msg->libraries);
        }
        if ($msg instanceof ContinueWatchingLoadedMsg) {
            return $this->onContinueWatching($msg->items);
        }
        if ($msg instanceof LibraryMediaLoadedMsg) {
            return $this->onLibraryMedia($msg->libraryId, $msg->page);
        }
        if ($msg instanceof PosterLoadedMsg) {
            // [phlix-console-client__screens::S-screens-016, review
            // console-screens-018] The arrival is BUFFERED, not applied: the
            // old arm rebuilt (clone + rail-withCard) the whole screen for
            // every single poster, so a rail landing of ~20 cards paid ~20
            // full state passes. The buffer rides one flush tick per burst.
            return $this->queuePoster($msg);
        }
        if ($msg instanceof BrowsePosterFlushMsg) {
            return $this->flushPosters();
        }
        if ($msg instanceof LibrariesFailedMsg) {
            return [$this->withError($msg->reason), null];
        }
        // [S-screens-09] fetchFavorites() raised this message but no arm here
        // consumed it (only FavoritesScreen did), so a failed favorites leg
        // vanished and the 'a' cycle painted "No libraries yet." over it.
        // Consume it with the same error-state idiom as the libraries leg;
        // 'R' and the rest of the 'a' cycle stay reachable to recover.
        if ($msg instanceof FavoritesFailedMsg) {
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof BrowseFavoritesLoadedMsg) {
            return $this->onFavorites($msg->items);
        }
        if ($msg instanceof BrowseMostWatchedLoadedMsg) {
            return $this->onMostWatched($msg->items, $msg->generation);
        }
        if ($msg instanceof BrowseMostWatchedFailedMsg) {
            return [$this->withMostWatchedRail(null), null];
        }
        if ($msg instanceof NextUpLoadedMsg) {
            return $this->onNextUp($msg->items);
        }
        if ($msg instanceof NextUpFailedMsg) {
            return [$this->withNextUpRail(null), null];
        }
        if ($msg instanceof ShufflePlayDoneMsg) {
            $count = count($msg->result->shuffledIds);

            return [$this, Cmd::send(ShowToastMsg::success(Lang::t('browse.shuffled', ['count' => $count])))];
        }
        if ($msg instanceof ShufflePlayFailedMsg) {
            return [$this, Cmd::send(ShowToastMsg::error($msg->reason))];
        }

        return [$this, null];
    }

    public function view(): string
    {
        $ids = $this->orderedRailIds();

        if ($ids === []) {
            $name = $this->displayName();
            // Server-supplied display names and wire reasons are unbounded user
            // data [review console__uxdesign, M-CONSOLE-70]: both lines ride the
            // content panel at a 2-space indent, so each gets the cols - 6 budget.
            if ($this->error !== null) {
                $body = "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
                $hint = Lang::t('browse.hint_refresh_quit');
            } elseif (!$this->librariesLoaded) {
                // [phlix-console-client__screens::S-screens-063] The bare
                // 'Loading …' line is gone: the cold-boot/refresh window now
                // rides the one loading idiom the rest of the surface settled
                // on (S-screens-035's flagship shape) — caption over animated
                // skeleton bars. The greeting line above keeps its cols - 6
                // user-data budget; the bars draw the group norm cols - 4.
                $body = "\n  " . Truncate::withEllipsis(Lang::t('browse.welcome', ['name' => $name]), $this->cols - 6)
                    . "\n\n  " . Lang::t('browse.loading')
                    . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows, Chrome::SKELETON_LEAD_GREETING), $this->shimmerPhase(), $this->theme());
                $hint = Lang::t('browse.hint_quit');
            } else {
                // CU-049: the request was ANSWERED and the answer is "nothing" —
                // that is a state, not a spinner. Name it, give the way forward
                // (admins the palette path, members the admin ask), and keep the
                // escape + refresh keys published on the hint row.
                $body = "\n  " . Truncate::withEllipsis(Lang::t('browse.welcome', ['name' => $name]), $this->cols - 6)
                    . "\n\n  " . Truncate::withEllipsis(Lang::t('browse.no_libraries'), $this->cols - 6)
                    . "\n  " . Truncate::withEllipsis(
                        $this->user->isAdmin ? Lang::t('browse.no_libraries_admin', [
                            'admin' => Lang::t('palette.admin'),
                            'libraries' => Lang::t('adminmenu.libraries'),
                        ]) : Lang::t('browse.no_libraries_member'),
                        $this->cols - 6,
                    );
                $hint = Lang::t('browse.hint_refresh_quit');
            }

            return Chrome::frame(Lang::t('browse.title'), $body, $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        // Collapse law (M-CONSOLE-71): below the threshold the join cannot pay
        // for sidebar + one rail column, so the rails hide and the library list
        // (the sidebar) shows alone instead of overflowing the panel.
        $railsVisible = RailStack::railsFit($this->cols);
        $railsFocused = $railsVisible && $this->focus->isFocused(self::RAILS);

        if (!$railsVisible) {
            $body = $this->sidebar->render($this->contentHeight());
            // Same hint minus every key that state no longer reaches.
            $hint = $this->sidebarHint();

            return Chrome::frame(Lang::t('browse.title'), $body, $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $railWidth = RailStack::railWidth($this->cols);
        $visible = array_slice($ids, $this->railStack->scroll(), RailStack::visibleRailCount($this->rows));

        $blocks = [];
        foreach ($visible as $offset => $railId) {
            $absolute = $this->railStack->scroll() + $offset;
            $rail = $this->railById($railId);
            if ($rail !== null) {
                $blocks[] = $rail->render($railWidth, $railsFocused && $absolute === $this->railStack->cursor(), GridSweep::CARD_WIDTH, GridSweep::POSTER_HEIGHT);
            }
        }

        $railsBody = $blocks === [] ? '' : Layout::joinVerticalWithSpacing(0.0, 1, ...$blocks);
        $body = Layout::joinHorizontalWithSpacing(0.0, RailStack::SIDEBAR_GAP, $this->sidebar->render($this->contentHeight()), $railsBody);

        return Chrome::frame(Lang::t('browse.title'), $body, $railsFocused ? $this->railsHint() : $this->sidebarHint(), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- data loading --------------------------------------------------

    private function fetchLibraries(): \Closure
    {
        return Cmd::promise(fn () => $this->libraries->all()->then(
            static fn (array $libs): Msg => new LibrariesLoadedMsg($libs),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new LibrariesFailedMsg(Lang::t('browse.load_failed_libraries'))),
        ));
    }

    private function fetchContinueWatching(): \Closure
    {
        return Cmd::promise(fn () => $this->media->continueWatching()->then(
            static fn (array $items): Msg => new ContinueWatchingLoadedMsg($items),
            // [S-screens-09] non-auth rejections used to resolve to null —
            // silence. The App-level ShowToastMsg consumer now surfaces them,
            // matching the sibling failure sentences in this file.
            // [S-screens-010] the sentence is one article-free template fed the
            // displayed rail title, so no locale strands an article on it.
            static fn (\Throwable $e): Msg => self::expiredOr($e, ShowToastMsg::error(
                Lang::t('browse.load_failed', ['section' => Lang::t('browse.rail_continue_watching')]),
            )),
        ));
    }

    private function fetchFavorites(): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->favorites->page()->then(
            static fn (\Phlix\Console\Api\Dto\MediaPage $page): BrowseFavoritesLoadedMsg => new BrowseFavoritesLoadedMsg($page->items),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new FavoritesFailedMsg(Lang::t('errors.load_failed_favorites'))),
        ));
    }

    /**
     * Issue a Most Watched fetch under a FRESH generation
     * [phlix-console-screens-013]: the counter is bumped HERE, at issue time,
     * so two rapid 'R' presses (or a page issued just before a refresh) leave
     * exactly one answerable epoch — every earlier arrival is a straggler the
     * handler refuses. The captured value is what the resolution stamps on the
     * carrier; the tag is a required int there per the [phlix-console-msg-008]
     * fail-open law, so it cannot drift back to being left out.
     */
    private function fetchMostWatched(int $offset = 0): \Closure
    {
        $generation = ++$this->mostWatchedGeneration;

        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->media->api()->mostWatched(offset: $offset)->then(
            static fn (array $items): BrowseMostWatchedLoadedMsg => new BrowseMostWatchedLoadedMsg($items, $generation),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new BrowseMostWatchedFailedMsg(
                Lang::t('browse.load_failed', ['section' => Lang::t('browse.rail_most_watched')]),
            )),
        ));
    }

    private function fetchNextUp(): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->media->api()->nextUp()->then(
            static fn (array $items): NextUpLoadedMsg => new NextUpLoadedMsg($items),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new NextUpFailedMsg(
                Lang::t('browse.load_failed', ['section' => Lang::t('browse.rail_up_next')]),
            )),
        ));
    }

    private function fetchLibraryMedia(string $libraryId): \Closure
    {
        $query = MediaQuery::forLibrary($libraryId, limit: self::PER_LIBRARY_LIMIT);

        return Cmd::promise(fn () => $this->media->page($query)->then(
            static fn (MediaPage $page): Msg => new LibraryMediaLoadedMsg($libraryId, $page),
            // [S-screens-09] same silent-null class as the continue-watching
            // leg: a non-auth rejection now toasts through the App consumer.
            static fn (\Throwable $e): Msg => self::expiredOr($e, ShowToastMsg::error(Lang::t('browse.load_failed_library_contents'))),
        ));
    }

    /** Batch the poster loads for the VISIBLE window (+ overscan) of a freshly populated rail. */
    private function loadPostersFor(string $railId, Rail $rail): ?\Closure
    {
        // [phlix-console-client__screens::S-screens-016, review
        // console-screens-017] The rail's cards are measured through a
        // transient PosterGrid laid out with the rail's own geometry, so the
        // fill rides the shared GridSweep::fillBatch seam — the same
        // window+overscan law every grid screen honors. The old walk queued a
        // fetch for EVERY card of EVERY rail on landing: the app's largest
        // single fan-out, painting skeletons the user never sees.
        $grid = $this->railFillGrid($rail);
        [$start, $end] = $grid->visibleRange(GridSweep::OVERSCAN);
        if (($this->railWindows[$railId] ?? null) === [$start, $end]) {
            return null; // the dedup law: a move inside the fetched window queues nothing
        }
        // Written on the receiver — every call site runs this on its successor
        // clone, exactly as the clone-mutate idiom threads the other fields.
        $this->railWindows[$railId] = [$start, $end];

        return GridSweep::fillBatch(
            $grid,
            $this->isFillablePoster(...),
            function (int $index) use ($railId, $rail): ?\Closure {
                $card = $rail->cards[$index] ?? null;
                if ($card === null) {
                    return null; // unreachable: the seam only yields loaded indices
                }
                $url = $this->fetchablePosterUrl($card);
                if ($url === null) {
                    return null; // unreachable: the seam already applied the predicate
                }

                return $this->posterLoadCmd($railId, $card->id, $url);
            },
        );
    }

    /**
     * The rail's cards as a one-row {@see PosterGrid} at the rail's render
     * geometry — the seam {@see loadPostersFor()} measures its window with.
     * The grid's cursor tracks the RAIL's cursor, so the fetched window is the
     * window the rail will paint (Rail::render() window-clamps the same pair).
     */
    private function railFillGrid(Rail $rail): PosterGrid
    {
        $grid = GridSweep::newGrid()
            ->withViewport(RailStack::railWidth($this->cols), GridSweep::POSTER_HEIGHT + 2)
            ->withReset(count($rail->cards))
            ->withItems($rail->cards);

        return $grid->moveTo($rail->cursorIndex());
    }

    /** The transport half of one card's poster load: promise -> PosterLoadedMsg, skeleton on failure. */
    private function posterLoadCmd(string $railId, string $cardId, string $url): \Closure
    {
        return Cmd::promise(fn () => $this->posters->load($url, GridSweep::CARD_WIDTH, GridSweep::POSTER_HEIGHT)->then(
            static fn (\Phlix\Console\Media\PosterLoadResult $result): Msg => new PosterLoadedMsg($railId, $cardId, $result->marker, $result->imageId, $result->digest),
            static fn (\Throwable $e): ?Msg => null, // a broken poster keeps its placeholder
        ));
    }

    /**
     * Buffer one poster arrival and arm its flush [S-screens-016]. Every
     * arrival re-arms the tick (a lost flush — the tick landing while another
     * screen is top — is healed by the next arrival rather than stalling the
     * buffer); the no-op flushes that follow the one that drains the queue
     * apply nothing and cost nothing. The repaint itself is the runtime's
     * frame cap; what this removes is the per-arrival model rebuild.
     *
     * @return array{self, ?\Closure}
     */
    private function queuePoster(PosterLoadedMsg $msg): array
    {
        $next = clone $this;
        $next->posterQueue[] = $msg;

        return [$next, Cmd::tick(self::POSTER_FLUSH_SECONDS, static fn (): Msg => new BrowsePosterFlushMsg())];
    }

    /**
     * Apply the whole buffered burst in ONE pass [S-screens-016]: N arrivals
     * collapse to one state rebuild, and the flush counter — the acceptance's
     * paint pin — moves by at most 1 per tick however long the burst was.
     *
     * @return array{self, ?\Closure}
     */
    private function flushPosters(): array
    {
        if ($this->posterQueue === []) {
            return [$this, null];
        }

        $next = clone $this;
        $next->posterQueue = [];
        $applied = 0;
        foreach ($this->posterQueue as $msg) {
            $staged = $next->onPoster($msg->railId, $msg->cardId, $msg->marker, $msg->imageId, $msg->digest);
            if ($staged !== $next) {
                $applied++;
            }
            $next = $staged;
        }

        if ($applied > 0) {
            $next->posterFlushes++;
        }

        return [$next, null];
    }

    /**
     * Landing law [S-screens-016, review console-screens-017]: the rail whose
     * cards just landed fetches its posters only when it is ON SCREEN — a rail
     * below the fold is marked deferred and idles until first shown. Because a
     * prepend or a clamp can slide the rail window under every rail at once,
     * the drain of the deferred set runs here too.
     *
     * @return array{self, ?\Closure}
     */
    private function landedRail(string $railId, Rail $rail): array
    {
        $next = clone $this;
        $cmds = [];

        if ($this->isRailShown($railId)) {
            unset($next->railsDeferred[$railId]);
            // Fresh cards: the superseded window pins nothing.
            unset($next->railWindows[$railId]);
            $cmd = $next->loadPostersFor($railId, $rail);
            if ($cmd !== null) {
                $cmds[] = $cmd;
            }
        } else {
            $next->railsDeferred[$railId] = true;
        }

        return $this->withDrainedDeferred($next, $cmds);
    }

    /**
     * Whether the rail sits inside the window {@see view()} paints (the
     * visible slice, not the wider keep-window). Below the rails-fit collapse
     * the rails paint nowhere at all, so nothing is "shown" and every fill
     * stays deferred until a resize brings them back [M-CONSOLE-71].
     */
    private function isRailShown(string $railId): bool
    {
        if (!RailStack::railsFit($this->cols)) {
            return false;
        }
        $index = array_search($railId, $this->orderedRailIds(), true);
        if ($index === false) {
            return false;
        }

        return $index >= $this->railStack->scroll()
            && $index < $this->railStack->scroll() + RailStack::visibleRailCount($this->rows);
    }

    /**
     * Fill every deferred rail the current window now shows and drop it from
     * the set; a rail that vanished with its cards goes silently. Joins its
     * fetches onto $cmds for the caller's batch.
     *
     * @param list<\Closure> $cmds
     *
     * @return array{self, ?\Closure}
     */
    private function withDrainedDeferred(self $next, array $cmds): array
    {
        foreach (array_keys($next->railsDeferred) as $railId) {
            $rail = $next->railById($railId);
            if ($rail === null) {
                unset($next->railsDeferred[$railId]);
                continue;
            }
            if (!$next->isRailShown($railId)) {
                continue;
            }
            unset($next->railsDeferred[$railId]);
            unset($next->railWindows[$railId]); // first shown: nothing fetched yet
            $cmd = $next->loadPostersFor($railId, $rail);
            if ($cmd !== null) {
                $cmds[] = $cmd;
            }
        }

        // One command needs no wrapper: a lone rail landing keeps the plain
        // fill batch, and only a multi-rail drain joins.
        return [$next, match (count($cmds)) {
            0 => null,
            1 => $cmds[0],
            default => Cmd::batch(...$cmds),
        }];
    }

    /** Resolve a (possibly relative) URL against the server base; absolute/empty pass through. */
    // ---- message handlers ----------------------------------------------

    /**
     * @param list<mixed> $libraries each element is validated as a {@see Library} below
     *
     * @return array{self, ?\Closure}
     */
    private function onLibraries(array $libraries): array
    {
        $rails = [];
        $types = [];
        $counts = [];
        $cmds = [];
        foreach ($libraries as $library) {
            // Skip the (production-impossible) id that collides with the
            // reserved continue-watching rail key.
            if (!$library instanceof Library || $library->id === self::CONTINUE_ID) {
                continue;
            }
            $rails[$library->id] = new Rail($library->name);
            $types[$library->id] = $library->type;
            $counts[$library->id] = $library->itemCount;
            $cmds[] = $this->fetchLibraryMedia($library->id);
        }

        $next = $this->withLibraryRails($rails);
        $next->libraryTypes = $types;
        $next->libraryCounts = $counts;
        $next->librariesLoaded = true;
        // [S-screens-063] Mirror the one loading state the App ticks shimmer
        // off: the LoadState wait ends exactly when the rails arrive.
        $next->loading = false;
        // [S-screens-016] A reload replaces every rail: the deferred set and
        // the fetched-window pins of the superseded cards are stale from the
        // first rebuilt rail on — the fresh onLibraryMedia landings re-decide
        // fill-vs-defer per shelf.
        $next->railsDeferred = [];
        $next->railWindows = [];
        $next = $next->withSidebar($next->sidebar->withEntries($next->sidebarEntries()));

        // Clamp the cursor in case a reload returned fewer rails than before
        // (round 6 single-sources the law into clampedRails()).
        $next = $next->clampedRails();

        return [$next, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    /**
     * @param list<mixed> $items each element is validated as a {@see ContinueWatchingItem} below
     *
     * @return array{self, ?\Closure}
     */
    private function onContinueWatching(array $items): array
    {
        if ($items === []) {
            return [$this, null];
        }

        // Dedupe by media item: a title watched across several sessions/devices
        // can arrive more than once. Duplicate cards would share an id, and a
        // rail only updates the FIRST card with a given id when its poster loads
        // (the rest keep the placeholder), so collapse to one card per item —
        // keeping the first (most-recent) occurrence the server returned.
        $cards = [];
        $seen = [];
        foreach ($items as $entry) {
            if (!$entry instanceof ContinueWatchingItem) {
                continue;
            }
            $id = $entry->item->id;
            if ($id !== '' && isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            // Apply watch filter — skip items that don't match the current filter.
            if (!$this->matchesWatchFilter($entry->item)) {
                continue;
            }
            $cards[] = PosterCardFactory::fromMediaItem($entry->item, $entry->progress());
        }
        if ($cards === []) {
            return [$this, null];
        }

        $rail = new Rail(Lang::t('browse.rail_continue_watching'), $cards);

        // Prepending the continue rail shifts every library +1; if the cursor
        // was already off rail 0, bump it so the user's focus stays put.
        $newlyAdded = $this->continueRail === null;
        $next = $this->withContinueRail($rail);
        if ($newlyAdded) {
            $next = $next->withRailStack($this->railStack->afterPrepend());
        }

        return $next->landedRail(self::CONTINUE_ID, $rail);
    }

    /**
     * @param list<\Phlix\Console\Api\Dto\MediaItem> $items
     *
     * @return array{self, ?\Closure}
     */
    private function onFavorites(array $items): array
    {
        if ($items === []) {
            // Two honest landings, one per emptiness cause [review w13L8
            // round-4, MAJOR-R4-1]. (1) A ZERO-LIBRARIES account keeps the
            // sibling doctrine (onContinueWatching / onMostWatched /
            // onNextUp): render nothing, and CU-049's empty arm names that
            // state truthfully [chain ed4423b MAJOR-1 cure, KEPT — w13L8-R4
            // conviction tests]. The old card-less rail there made
            // railIds()===["favorites"] bypass the arm and railsHint()
            // advertise six keys over cards that never existed. (2) An
            // account WITH libraries must NOT land in that arm: the 'a'
            // Favorites step clears the library rails BEFORE fetching, so
            // the arm's "No libraries yet." would misdescribe the user's
            // own shelves (the review's executed tip-vs-parent contrast — a
            // NEW R4 regression) and hide the sidebar the box carried
            // visibly. The card-less favorites rail returns FOR THIS STATE
            // ONLY — and railsHint()'s per-segment honesty keeps its hint
            // advertising only what the state serves: both laws, at once.
            if (!$this->accountHasLibraries()) {
                return [$this, null];
            }

            // The rail set collapses to [self::FAVORITES_ID] while the cursor and
            // scroll may still sit deep in the cleared shelves; clamp so the
            // box always lands inside the window.
            $next = $this->withFavoritesRail(new Rail(Lang::t('browse.rail_favorites'), []));

            return [$next->clampedRails(), null];
        }

        // The populated raise collapses the rail set the SAME way — the
        // round-5 register claimed this leg "self-clamps on read" and the
        // round-5 review EXECUTED the opposite: six shelves, Down x3, 'a' x3,
        // an answer WITH cards rendered NO box (view() sliced past the single
        // rail at the stale cursor) while the FULL hint published five keys
        // the stale focus could not serve [review w13L8 round-5, R5-1]. The
        // cure is the same single-source clamp the empty branch and
        // onLibraries() use.
        $cards = [];
        foreach ($items as $item) {
            $cards[] = PosterCardFactory::fromMediaItem($item);
        }
        $rail = new Rail(Lang::t('browse.rail_favorites'), $cards);
        $next = $this->withFavoritesRail($rail)->clampedRails();

        return $next->landedRail(self::FAVORITES_ID, $rail);
    }

    /**
     * Land a Most Watched answer.
     *
     * Two guards, one per half of [phlix-console-screens-013]:
     *
     *  • Generation. The arrival carries the epoch {@see fetchMostWatched()}
     *    bumped it to; anything older is a straggler of a superseded fetch (two
     *    rapid 'R' presses, or a page issued just before a refresh) and is
     *    refused WHOLE — no rail rebuild, no poster dispatch, no touch of the
     *    LoadState pair. Last-writer-wins by arrival order is what let the
     *    slower of two fetches paint the fresher one's answer away.
     *  • The viewport. A rail the user had already moved inside keeps its
     *    cursor/scroll: rebuilding it at 0 was the cursor jump the finding
     *    names. Only the FIRST load (no rail yet) starts the window at the top.
     *
     * @param list<\Phlix\Console\Api\Dto\MediaItem> $items
     *
     * @return array{self, ?\Closure}
     */
    private function onMostWatched(array $items, int $generation): array
    {
        if ($generation !== $this->mostWatchedGeneration) {
            return [$this, null];
        }

        if ($items === []) {
            // Empty: render nothing (not an empty box).
            return [$this, null];
        }

        $cards = [];
        foreach ($items as $item) {
            $cards[] = PosterCardFactory::fromMediaItem($item);
        }
        // A reload restores the live rail's viewport; the first load starts at 0.
        $cursor = $this->mostWatchedRail?->cursorIndex() ?? 0;
        $scroll = $this->mostWatchedRail?->scrollIndex() ?? 0;
        $rail = new Rail(Lang::t('browse.rail_most_watched'), $cards, $cursor, $scroll);

        return $this->withMostWatchedRail($rail)->landedRail(self::MOST_WATCHED_ID, $rail);
    }

    /**
     * @param list<\Phlix\Console\Api\Dto\MediaItem> $items
     *
     * @return array{self, ?\Closure}
     */
    private function onNextUp(array $items): array
    {
        if ($items === []) {
            // Empty: render nothing (not an empty box).
            return [$this, null];
        }

        $cards = [];
        foreach ($items as $item) {
            $cards[] = PosterCardFactory::fromMediaItem($item);
        }
        $rail = new Rail(Lang::t('browse.rail_up_next'), $cards);

        return $this->withNextUpRail($rail)->landedRail(self::NEXT_UP_ID, $rail);
    }

    /** @return array{self, ?\Closure} */
    private function onLibraryMedia(string $libraryId, MediaPage $page): array
    {
        if (!isset($this->libraryRails[$libraryId])) {
            return [$this, null];
        }

        $cards = [];
        foreach ($page->items as $item) {
            if (!$this->matchesWatchFilter($item)) {
                continue;
            }
            $cards[] = PosterCardFactory::fromMediaItem($item);
        }

        $rail = $this->libraryRails[$libraryId]->withCards($cards);

        return $this->replaceRail($libraryId, $rail)->landedRail($libraryId, $rail);
    }

    private function onPoster(string $railId, string $cardId, string $marker, ?int $imageId, ?string $digest = null): self
    {
        $rail = $this->railById($railId);
        if ($rail === null) {
            return $this;
        }

        $next = clone $this;
        $next->digests = $this->digests->recordDigest($railId . ':' . $cardId, $digest);

        foreach ($rail->cards as $card) {
            if ($card->id === $cardId) {
                $newCard = $this->acceptPoster($card, $marker, $imageId);

                return $next->replaceRail($railId, $rail->withCard($newCard));
            }
        }

        return $next;
    }

    // ---- navigation ----------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // Esc / q → quit, routed through the App's RequestQuitMsg chokepoint
        // [review console__qa C1]: a bare Cmd::quit() here would close the
        // Program WITHOUT teardownForExit(), orphaning any App-owned audio
        // subprocess — the ghost-audio leak this arm used to be.
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new RequestQuitMsg())];
        }
        if ($msg->type === KeyType::Tab) {
            // The rails are collapsed — there is nothing to tab to, and a
            // screen that lost its rails to a resize must not drive invisible
            // ones (M-CONSOLE-71).
            if (!RailStack::railsFit($this->cols)) {
                return [$this, null];
            }

            return [$this->withFocus($msg->shift ? $this->focus->previous() : $this->focus->next()), null];
        }

        // 'R' → manual refresh: invalidate browse caches and re-fetch.
        // Focus-independent BY LAW [CU-049 round-2, review w13 L8 DD major]:
        // the empty-state hint row publishes "R  refresh" wherever the focus
        // ring sits, so the arm runs HERE, pre-routing — exactly like the
        // q/Esc escape above it. Behind handleRailsKey's empty-rails guard it
        // was a dead key advertised in the one state that guard made
        // reachable (rails focus + zero libraries), and Tab-to-sidebar stranded
        // it a second way; the estate's no-dead-keys law says a hint that
        // lies about a key is worse than no hint at all.
        if ($msg->type === KeyType::Char && $msg->rune === 'R') {
            $this->libraries->invalidate();
            $this->media->invalidate();
            $next = $this->withLibraryRails([]);
            $next = $next->withContinueRail(null);
            $next = $next->withFavoritesRail(null);
            $next = $next->withMostWatchedRail(null);
            $next = $next->withNextUpRail(null);
            // [review console-screens-004] The arm cleared the rails but left
            // librariesLoaded true, so view()'s terminal "No libraries yet."
            // branch (ids empty + error null + librariesLoaded) painted over
            // the WHOLE refetch window — a confident lie about an account that
            // has shelves until the libraries leg lands. Lower the flag: the
            // refresh window rides the same honest spinner a cold boot shows,
            // and the terminal arm re-arms truthfully when onLibraries()
            // answers empty again [review console-screens-004].
            $next->librariesLoaded = false;
            // [S-screens-063] …and re-arms with the refetch (mirrored pair).
            $next->loading = true;
            // The rails just went away, and with them every card whose digest
            // the map was holding for the keep-set — clear it too, or the
            // entries outlive their cards forever and a reappearing
            // railId:cardId keeps pinning its superseded placement until a
            // fresh load happens to overwrite the same key
            // [phlix-console-screens-026].
            $next->digests = $this->digests->withoutAllDigests();
            // [S-screens-016] The rails are gone; the deferred fills and the
            // fetched-window pins that keyed them go with them (the fresh
            // landings re-decide).
            $next->railsDeferred = [];
            $next->railWindows = [];
            // [review console-screens-018] The filter badge and the paging
            // offset are per-fetch state: kept across 'R' they advertise
            // "♥ Favorites" over freshly-fetched UNFILTERED rails (the batch
            // below re-queries continue/most-watched/next-up/libraries with
            // no favorites parameter) and park the next ']' two pages deep in
            // a list the user just re-zeroed. A refresh resets both.
            $next = $next->withWatchFilter(self::FILTER_ALL);
            $next = $next->withMostWatchedOffset(0);

            return [$next, Cmd::batch($next->fetchContinueWatching(), $next->fetchMostWatched(), $next->fetchNextUp(), $next->fetchLibraries())];
        }

        // 'H'/'P' → watch history / playlists. Like 'R' above, these ride the
        // USER and not the library shelves, so they are focus- and state-
        // independent BY LAW [CU-049 round-3, review w13 L8 DD major]: the
        // sidebar hint row publishes "H history  P playlists" wherever it
        // renders — and once the hoisted 'a' cycle lifts a favorites rail over
        // zero libraries, that hint row renders above the empty-sidebar guard
        // that used to silence both keys. A hint that lies about a key is
        // worse than no hint at all; the arms move out front, the guard keeps
        // only what genuinely needs library entries.
        if ($msg->type === KeyType::Char && ($msg->rune === 'h' || $msg->rune === 'H')) {
            return [$this, Cmd::send(new OpenWatchHistoryMsg())];
        }
        if ($msg->type === KeyType::Char && ($msg->rune === 'p' || $msg->rune === 'P')) {
            return [$this, Cmd::send(new OpenPlaylistsMsg())];
        }

        return $this->focus->isFocused(self::SIDEBAR) || !RailStack::railsFit($this->cols)
            ? $this->handleSidebarKey($msg)
            : $this->handleRailsKey($msg);
    }

    /** @return array{self, ?\Closure} */
    private function handleSidebarKey(KeyMsg $msg): array
    {
        // The guard silences the LIBRARY-SPECIFIC arms only. H/P live pre-
        // routing in handleKey now [CU-049 round-3], and the view never
        // advertises what stays behind this guard (see sidebarHint()).
        if ($this->sidebar->isEmpty()) {
            return [$this, null];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->withSidebar($this->sidebar->up()), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->withSidebar($this->sidebar->down()), null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->openLibrary($this->sidebar->selectedId());
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleRailsKey(KeyMsg $msg): array
    {
        $filter = $this->handleWatchFilterKey($msg);
        if ($filter !== null) {
            return $filter;
        }

        $ids = $this->orderedRailIds();
        $count = count($ids);
        if ($count === 0) {
            return [$this, null];
        }

        // Per-family rail handlers [step S-screens-05]: key shapes are
        // disjoint; the chain order mirrors the former single body.
        return $this->handleRailSelectKey($msg, $ids)
            ?? $this->handleRailMoveKey($msg, $ids, $count)
            ?? $this->handleRailJumpKey($msg)
            ?? $this->handleRailPageKey($msg)
            ?? $this->handleRailShuffleKey($msg)
            ?? [$this, null];
    }

    /**
     * 'a' watch-filter cycle family (hoisted above the empty-rails guard
     * — the rationale stays with the body). Extracted from
     * handleRailsKey() [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleWatchFilterKey(KeyMsg $msg): ?array
    {
        // 'a' → cycle watch filter: All → Watched → Unwatched → Favorites → All.
        // Hoisted above the empty-rails guard [CU-049 round-2, review w13 L8
        // DD info fold]: the zero-library state used to freeze the cycle
        // mid-streak — the same unreachability class the 'R' fold cured at the
        // routing level. The Favorites step is a live recovery path even with
        // no libraries (favorites ride the user, not the shelves), so the
        // cycle stays alive wherever its hint renders. The movement arms
        // below keep the guard: with nothing on screen there is nothing to
        // move. ('R' no longer lives here — see the pre-routing fold in
        // handleKey.)
        if ($msg->type === KeyType::Char && $msg->rune === 'a') {
            $nextFilter = ($this->watchFilter + 1) % 4;

            if ($nextFilter === self::FILTER_FAVORITES) {
                // Switching to Favorites: clear library rails and continue rail, then fetch favorites
                $next = $this->withWatchFilter($nextFilter);
                $next = $next->withLibraryRails([]);
                $next = $next->withContinueRail(null);
                $next = $next->withFavoritesRail(null);
                // [S-screens-016] Same law as the 'R' teardown: the shelves
                // these deferred fills and window pins named are cleared.
                $next->railsDeferred = [];
                $next->railWindows = [];

                return [$next, $next->fetchFavorites()];
            }

            // Switching away from Favorites: clear favorites rail — and for
            // an account WITH shelves, re-raise the rails the Favorites step
            // hid [review w13L8 round-5, R5-2, Law B's surviving leg]. Left
            // cleared, ids fall to [] while librariesLoaded stays true and
            // the empty arm prints "No libraries yet." over shelves the user
            // does have — the MAJOR-R4-1 lie re-arriving one keypress later.
            // The re-query covers exactly the two legs the Favorites step
            // cleared (continue + libraries; most-watched and up-next never
            // left); onLibraries() rebuilds rails, sidebar and cursor. The
            // zero-libraries half keeps the null command — there its
            // emptiness IS the arm's honest state [CU-049, KEPT].
            if ($this->watchFilter === self::FILTER_FAVORITES) {
                $next = $this->withWatchFilter($nextFilter)->withFavoritesRail(null);

                if (!$this->accountHasLibraries()) {
                    return [$next, null];
                }

                return [$next, Cmd::batch($next->fetchContinueWatching(), $next->fetchLibraries())];
            }

            return [$this->withWatchFilter($nextFilter), null];
        }
        return null;
    }

    /**
     * Enter: open the focused card. Extracted from handleRailsKey()
     * [step S-screens-05].
     *
     * @param list<string> $ids rail ids in display order (orderedRailIds())
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleRailSelectKey(KeyMsg $msg, array $ids): ?array
    {
        if ($msg->type === KeyType::Enter) {
            // A poster opens the focused card's detail (the sidebar opens the
            // whole library). A rail whose cards haven't loaded yet is a no-op.
            $rail = $this->railById($ids[$this->railStack->cursor()] ?? '');
            $card = $rail?->focusedCard();

            return $card !== null
                ? [$this, Cmd::send(new OpenDetailMsg($card->id, $card->title))]
                : [$this, null];
        }
        return null;
    }

    /**
     * Rail cursor family: up/down between rails, left/right within a rail.
     * Extracted from handleRailsKey() [step S-screens-05].
     *
     * @param list<string> $ids rail ids in display order (orderedRailIds())
     * @param int          $count number of rails
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleRailMoveKey(KeyMsg $msg, array $ids, int $count): ?array
    {
        if ($msg->type === KeyType::Up) {
            return $this->stepRail(-1, $count);
        }
        if ($msg->type === KeyType::Down) {
            return $this->stepRail(1, $count);
        }
        if ($msg->type === KeyType::Left || $msg->type === KeyType::Right) {
            $railId = $ids[$this->railStack->cursor()] ?? null;
            $rail = $railId !== null ? $this->railById($railId) : null;
            if ($railId === null || $rail === null) {
                return [$this, null];
            }
            $perRow = Rail::perRow(RailStack::railWidth($this->cols), GridSweep::CARD_WIDTH);
            $delta = $msg->type === KeyType::Right ? 1 : -1;

            // [S-screens-016] The rail's fetch window tracks its paint window:
            // walking the card cursor past the fetched edge queues the new
            // window's skeletons (fillBatch skips cards already loaded), so
            // horizontal travel never outruns the art.
            $moved = $rail->moveCursor($delta, $perRow);
            $next = $this->replaceRail($railId, $moved);

            return [$next, $next->loadPostersFor($railId, $moved)];
        }
        return null;
    }

    /**
     * 'U'/'N' next-up jump family (re-reads orderedRailIds() exactly as
     * the former inline arm did). Extracted from handleRailsKey()
     * [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleRailJumpKey(KeyMsg $msg): ?array
    {
        // 'U' or 'N' → scroll to up-next rail
        if ($msg->type === KeyType::Char && ($msg->rune === 'u' || $msg->rune === 'U' || $msg->rune === 'n' || $msg->rune === 'N')) {
            $ids = $this->orderedRailIds();
            $count = count($ids);
            $nextUpIndex = array_search(self::NEXT_UP_ID, $ids, true);
            if ($nextUpIndex !== false) {
                return $this->stepRail($nextUpIndex - $this->railStack->cursor(), $count);
            }

            return [$this, null];
        }
        return null;
    }

    /**
     * '['/']' Most-Watched paging family. Extracted from handleRailsKey() [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleRailPageKey(KeyMsg $msg): ?array
    {
        // '[' / ']' → page through Most Watched rail (when focused).
        if ($msg->type === KeyType::Char && ($msg->rune === '[' || $msg->rune === ']')) {
            $ids = $this->orderedRailIds();
            $railId = $ids[$this->railStack->cursor()] ?? null;
            if ($railId !== self::MOST_WATCHED_ID) {
                return [$this, null];
            }

            $newOffset = $msg->rune === '['
                ? max(0, $this->mostWatchedOffset - 20)
                : $this->mostWatchedOffset + 20;

            if ($newOffset === $this->mostWatchedOffset) {
                return [$this, null];
            }

            $next = $this->withMostWatchedOffset($newOffset);

            return [$next, $next->fetchMostWatched($newOffset)];
        }
        return null;
    }

    /**
     * 's' focused-card shuffle family. Extracted from handleRailsKey() [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleRailShuffleKey(KeyMsg $msg): ?array
    {
        // 's' → shuffle-play the focused card in the current rail.
        if ($msg->type === KeyType::Char && ($msg->rune === 's' || $msg->rune === 'S')) {
            $ids = $this->orderedRailIds();
            $railId = $ids[$this->railStack->cursor()] ?? null;
            $rail = $railId !== null ? $this->railById($railId) : null;
            $card = $rail?->focusedCard();

            if ($card === null) {
                return [$this, null];
            }

            $mediaId = $card->id;

            return [$this, Cmd::promise(fn () => $this->media->api()->shufflePlay($mediaId)->then(
                static fn (ShuffleResult $result): Msg => new ShufflePlayDoneMsg(
                    $mediaId,
                    $result,
                    ShufflePlayMode::fromWire($result->mode)
                ),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new ShufflePlayFailedMsg($mediaId, ExceptionSentences::sentence($e, 'browse-screen'))
                ),
            ))];
        }
        return null;
    }

    /**
     * Open the given library id's grid (a no-op for an unknown/null id).
     *
     * @return array{self, ?\Closure}
     */
    private function openLibrary(?string $libraryId): array
    {
        $rail = $libraryId !== null ? $this->railById($libraryId) : null;
        if ($libraryId === null || $libraryId === self::CONTINUE_ID || $rail === null) {
            return [$this, null];
        }

        return [$this, Cmd::send(new OpenLibraryMsg($libraryId, $rail->title, LibraryKind::fromWire($this->libraryTypes[$libraryId] ?? ''), $this->libraryCounts[$libraryId] ?? 0))];
    }

    /**
     * Move the rail focus by $delta rails and release image layer entries that
     * are no longer in the visible window. The cursor/scroll arithmetic lives in
     * RailStack::move() [step S-screens-18]; the sweep keeps its poster side
     * effect here on the screen. [S-screens-016] The move can also walk the
     * window onto a deferred rail, so it answers with the drain's Cmd.
     *
     * @return array{self, ?\Closure}
     */
    private function stepRail(int $delta, int $count): array
    {
        $next = $this->withRailStack(
            $this->railStack->move($delta, $count, RailStack::visibleRailCount($this->rows)),
        );

        return $this->withDrainedDeferred($this->releaseOutsideWindow($next), []);
    }

    /**
     * After the rail viewport moved: release image layer entries that are no
     * longer in the visible window (visible rails + one screen overscan). The
     * window arithmetic lives in RailStack::keepWindow(); collecting the card
     * keys and releasing the posters is the screen's side effect [step
     * S-screens-18].
     */
    private function releaseOutsideWindow(self $next): self
    {
        $ids = $next->orderedRailIds();
        $keep = RailStack::keepWindow(
            count($ids),
            $next->railStack->scroll(),
            RailStack::visibleRailCount($next->rows),
        );

        if ($keep === null) {
            return $next;
        }

        // Collect the keys of cards in the visible rail window; the sweep holds
        // their digests.
        $keys = [];
        for ($i = $keep[0]; $i <= $keep[1]; $i++) {
            $railId = $ids[$i] ?? null;
            if ($railId === null) {
                continue;
            }
            $rail = $next->railById($railId);
            if ($rail === null) {
                continue;
            }
            foreach ($rail->cards as $card) {
                $keys[] = $railId . ':' . $card->id;
            }
        }

        $this->posters->releaseAllExcept($next->digests->keepSetFor($keys));

        return $next;
    }

    // ---- rail bookkeeping ----------------------------------------------

    /** @return list<string> rail ids in display order */
    private function orderedRailIds(): array
    {
        if ($this->favoritesRail !== null) {
            return [self::FAVORITES_ID];
        }

        $ids = [];
        if ($this->continueRail !== null) {
            $ids[] = self::CONTINUE_ID;
        }
        if ($this->nextUpRail !== null) {
            $ids[] = self::NEXT_UP_ID;
        }
        if ($this->mostWatchedRail !== null) {
            $ids[] = self::MOST_WATCHED_ID;
        }
        foreach (array_keys($this->libraryRails) as $libraryId) {
            $ids[] = $libraryId;
        }

        return $ids;
    }

    /**
     * Cursor and scroll clamped into the CURRENT ordered rail set — the
     * single-source form of "a transition that shrinks the set moves the
     * focus home". A collapsed set with a stale cursor renders NO box at
     * all (view() slices past the end) while every cursor-relative key
     * presses into the clamp [review w13L8 round-5, R5-1, executed: the
     * populated favorites raise over a six-shelf cursor]. Three raise sites
     * share this law: the two onFavorites branches and the onLibraries
     * reload. The clamp arithmetic itself lives in RailStack::clampTo()
     * [step S-screens-18].
     */
    private function clampedRails(): self
    {
        return $this->withRailStack($this->railStack->clampTo(count($this->orderedRailIds())));
    }

    /**
     * After a resize: re-anchor the rail window to the cursor so the ▶ row
     * stays inside the viewport [review console-screens-036]. A height shrink
     * shortens the window under a cursor the last move() had parked at its
     * bottom edge, and the old resize copy took only the new cols/rows — the
     * stale scroll then sliced the focused rail OUT of the visible set, so the
     * selection painted nowhere until the next arrow press. The re-anchor
     * arithmetic lives in RailStack::reanchorTo() (the same slide law move()
     * runs); releasing the poster art the new window no longer keeps is the
     * screen's side effect, exactly as stepRail() does after a move. A resize
     * that reveals a deferred rail pays its fill too [S-screens-016].
     *
     * @return array{self, ?\Closure}
     */
    private function reanchoredRails(self $next): array
    {
        $reanchored = $next->withRailStack(
            $next->railStack->reanchorTo(
                count($next->orderedRailIds()),
                RailStack::visibleRailCount($next->rows),
            ),
        );

        return $this->withDrainedDeferred($this->releaseOutsideWindow($reanchored), []);
    }

    /**
     * Whether the last ANSWERED libraries request carried entries. The 'a'
     * Favorites step and the 'R' refresh clear libraryRails; this signal —
     * written only by onLibraries() from the server's answer — tells "the
     * account has nothing" (CU-049's honestly-named state) apart from "the
     * account HAS shelves and the current filter is not showing them"
     * [review w13L8 round-4, MAJOR-R4-1].
     */
    private function accountHasLibraries(): bool
    {
        return $this->libraryTypes !== [];
    }

    /**
     * Whether the sidebar's ↵ genuinely opens: the list holds at least one
     * entry and EVERY entry resolves to a live rail — the exact arms
     * openLibrary() acts on (unknown id, the reserved continue key and a
     * cleared libraryRails entry all null-cmd) [review w13L8 round-5, R5-3:
     * the Favorites step and the 'R' refresh hide the rails the sidebar
     * entries still name]. Under-advertising is the safe direction — a
     * partially-stale sidebar trims the token until the shelves return.
     */
    private function sidebarEntriesOpenable(): bool
    {
        if ($this->sidebar->isEmpty()) {
            return false;
        }
        foreach ($this->sidebar->entries as $entry) {
            $id = $entry['id'];
            if ($id === self::CONTINUE_ID || $this->railById($id) === null) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array{id: string, label: string}> library rails as sidebar entries */
    private function sidebarEntries(): array
    {
        $entries = [];
        foreach ($this->libraryRails as $id => $rail) {
            $entries[] = ['id' => $id, 'label' => $rail->title];
        }

        return $entries;
    }

    private function railById(string $railId): ?Rail
    {
        if ($railId === self::FAVORITES_ID) {
            return $this->favoritesRail;
        }
        if ($railId === self::MOST_WATCHED_ID) {
            return $this->mostWatchedRail;
        }
        if ($railId === self::NEXT_UP_ID) {
            return $this->nextUpRail;
        }

        return $railId === self::CONTINUE_ID
            ? $this->continueRail
            : ($this->libraryRails[$railId] ?? null);
    }

    private function replaceRail(string $railId, Rail $rail): self
    {
        if ($railId === self::CONTINUE_ID) {
            return $this->withContinueRail($rail);
        }

        if ($railId === self::FAVORITES_ID) {
            return $this->withFavoritesRail($rail);
        }

        if ($railId === self::MOST_WATCHED_ID) {
            return $this->withMostWatchedRail($rail);
        }

        if ($railId === self::NEXT_UP_ID) {
            return $this->withNextUpRail($rail);
        }

        $rails = $this->libraryRails;
        if (isset($rails[$railId])) {
            $rails[$railId] = $rail;
        }

        return $this->withLibraryRails($rails);
    }

    /**
     * The vertical room for the content region (the sidebar fills this).
     * Rail width, the rails-fit collapse threshold, and the visible-rail
     * window count moved to RailStack [step S-screens-18].
     */
    private function contentHeight(): int
    {
        return max(GridSweep::POSTER_HEIGHT, Chrome::bodyHeight($this->rows));
    }

    private function displayName(): string
    {
        return $this->user->displayName !== '' ? $this->user->displayName : $this->user->username;
    }

    /**
     * The sidebar-focus hint row, COMPOSED from the segments the current
     * state actually serves [review w13 L8 round-3, the no-dead-keys law;
     * per-segment form per round-5, R5-3]. '↑↓ library' needs at least TWO
     * entries — Sidebar::up()/down() clamp at a one-entry list, the general
     * form of the empty-sidebar pair the str_replace era trimmed. '↵ open'
     * needs every entry to resolve to a live rail — the Favorites step and
     * the 'R' refresh hide the shelves the stale entries still name.
     * 'H'/'P' stay advertised because their arms live pre-routing; 'Tab
     * rails' keeps the M-CONSOLE-71 collapse trim; 'q' is the escape. With
     * every segment live the join is byte-identical to self::SIDEBAR_HINT;
     * 'a'/'R' likewise never appear in THIS hint.
     */
    private function sidebarHint(): string
    {
        $segments = [
            ['↑↓  library', count($this->sidebar->entries) >= 2],
            ['↵  open', $this->sidebarEntriesOpenable()],
            ['H  history', true],
            ['P  playlists', true],
            ['Tab  rails', RailStack::railsFit($this->cols)],
            ['q  quit', true],
        ];

        [$allLive, $live] = Help::segments($segments);
        if ($allLive) {
            return self::SIDEBAR_HINT;
        }

        return $live;
    }

    /**
     * Human label for the active watch-filter. Spell the keys literally here so
     * the i18n coverage guard sees them at the call site.
     */
    private function watchFilterLabel(): string
    {
        return match ($this->watchFilter) {
            self::FILTER_WATCHED => Lang::t('browse.filter_watched'),
            self::FILTER_UNWATCHED => Lang::t('browse.filter_unwatched'),
            self::FILTER_FAVORITES => Lang::t('browse.filter_favorites'),
            default => Lang::t('browse.filter_all'),
        };
    }

    /**
     * Build the rails-region hint, including the current watch-filter label.
     * Round 5 [R5-4 — the root card] took the trim from binary to
     * per-segment: ANY-cards published EVERY key, so a populated single-rail
     * favorites box advertised ↑↓ (a one-rail set clamps the cursor), ←→ (a
     * one-card rail clamps the focus), u (no up-next rail in the set) and
     * [ ] (paging belongs to the Most Watched rail alone) — four keys the
     * reviewer's audit pressed into null-cmds. Each token now states the
     * condition its own arm in handleRailsKey() needs; the always-live arms
     * (Tab focus toggle, hoisted 'a' cycle, pre-routing R, the q escape)
     * carry every state. The '[ ]' pair follows the house pair-token
     * convention — published while the focused rail IS the paging rail: '['
     * clamps at page zero, ']' always pages — the zero-card audits press one
     * direction per pair. With no card-dependent segment live the join
     * reproduces the round-4/5 trim row byte-identically.
     */
    private function railsHint(): string
    {
        $filter = $this->watchFilterLabel();

        $ids = $this->orderedRailIds();
        $focusedId = $ids[$this->railStack->cursor()] ?? null;
        $focusedRail = $focusedId !== null ? $this->railById($focusedId) : null;
        $focusedCards = $focusedRail !== null ? count($focusedRail->cards) : 0;
        $upNextIndex = array_search(self::NEXT_UP_ID, $ids, true);

        $segments = [
            ['↑↓  rails', count($ids) >= 2],
            ['←→  items', $focusedCards >= 2],
            ['↵  open', $focusedCards >= 1],
            ['Tab  menu', true],
            ["a  filter({$filter})", true],
            ['R  refresh', true],
            ['s  shuffle', $focusedCards >= 1],
            ['u  up-next', $upNextIndex !== false && $upNextIndex !== $this->railStack->cursor()],
            ['[ ]  page', $focusedId === self::MOST_WATCHED_ID],
            ['q  quit', true],
        ];

        [$allLive, $live] = Help::segments($segments);

        // The FULL row is the first literal return of this body BY PIN: the
        // docs census (GridKeysDocsTest / WatchStateLoopDocsTest) parses it
        // by anchor and non-greedy regex — nothing may reorder past it. The
        // composition is byte-identical to it when every segment is live.
        if ($allLive) {
            return "↑↓  rails      ←→  items      ↵  open      Tab  menu      a  filter({$filter})      R  refresh      s  shuffle      u  up-next      [ ]  page      q  quit";
        }

        return $live;
    }

    /**
     * Hint-segment composition now lives in the shared composer
     * {@see \Phlix\Console\Ui\Help::segments()} [S-screens-21] — the
     * all-live literal returns above are byte-identical to its join.
     */

    /**
     * Whether the given media item matches the current watch-filter setting.
     * FILTER_ALL: all items match.
     * FILTER_WATCHED: only items with watched=true match.
     * FILTER_UNWATCHED: only items with watched=false match.
     * FILTER_FAVORITES: only items with isFavorite=true match — the arm was
     * missing [review console-screens-018], so a straggler continue-watching
     * or shelf leg landing while the Favorites step of the 'a' cycle was
     * active fell into the unwatched default and rendered NOT-favorites
     * cards under the "♥ Favorites" badge.
     */
    private function matchesWatchFilter(\Phlix\Console\Api\Dto\MediaItem $item): bool
    {
        return match ($this->watchFilter) {
            self::FILTER_WATCHED => $item->watched,
            self::FILTER_UNWATCHED => !$item->watched,
            self::FILTER_FAVORITES => $item->isFavorite,
            default => true,
        };
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    private function withContinueRail(?Rail $rail): self
    {
        $next = clone $this;
        $next->continueRail = $rail;

        return $next;
    }

    /** @param array<string, Rail> $rails */
    private function withLibraryRails(array $rails): self
    {
        $next = clone $this;
        $next->libraryRails = $rails;

        return $next;
    }

    private function withFavoritesRail(?Rail $rail): self
    {
        $next = clone $this;
        $next->favoritesRail = $rail;

        return $next;
    }

    private function withMostWatchedRail(?Rail $rail): self
    {
        $next = clone $this;
        $next->mostWatchedRail = $rail;

        return $next;
    }

    private function withMostWatchedOffset(int $offset): self
    {
        $next = clone $this;
        $next->mostWatchedOffset = $offset;

        return $next;
    }

    private function withNextUpRail(?Rail $rail): self
    {
        $next = clone $this;
        $next->nextUpRail = $rail;

        return $next;
    }

    private function withRailStack(RailStack $stack): self
    {
        $next = clone $this;
        $next->railStack = $stack;

        return $next;
    }


    private function withWatchFilter(int $filter): self
    {
        $next = clone $this;
        $next->watchFilter = $filter;

        return $next;
    }

    /** Move focus, keeping the sidebar's accent in sync with the ring. */
    private function withFocus(FocusRing $focus): self
    {
        $next = clone $this;
        $next->focus = $focus;
        $next->sidebar = $this->sidebar->withFocus($focus->isFocused(self::SIDEBAR));

        return $next;
    }

    private function withSidebar(Sidebar $sidebar): self
    {
        $next = clone $this;
        $next->sidebar = $sidebar;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('palette.home');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    /** @return list<string> */
    public function railIds(): array
    {
        return $this->orderedRailIds();
    }

    public function rail(string $railId): ?Rail
    {
        return $this->railById($railId);
    }

    public function railCursor(): int
    {
        return $this->railStack->cursor();
    }

    /** Index of the first visible rail (the viewport window's scroll offset). */
    public function railScroll(): int
    {
        return $this->railStack->scroll();
    }

    /** The focused region id ('rails' or 'sidebar'). */
    public function focusedRegion(): ?string
    {
        return $this->focus->current();
    }

    /**
     * @internal Test seam: the live Most Watched fetch generation (an arrival
     *     carries the value its producer bumped it to at dispatch time)
     *     [phlix-console-screens-013].
     */
    public function mostWatchedGeneration(): int
    {
        return $this->mostWatchedGeneration;
    }

    /**
     * @internal Test seam: flushes that applied at least one buffered poster
     *     arrival [phlix-console-client__screens::S-screens-016]. A burst of N
     *     arrivals moves it by exactly 1, not by N.
     */
    public function posterFlushCount(): int
    {
        return $this->posterFlushes;
    }

    /**
     * @internal Test seam: rail ids whose poster fill is deferred until the
     *     rail is first shown [phlix-console-client__screens::S-screens-016].
     *
     * @return list<string>
     */
    public function deferredRailIds(): array
    {
        return array_keys($this->railsDeferred);
    }

    /**
     * [phlix-console-client__screens::S-screens-041] The rails' art, released:
     * the digest map is the rail family ('railId:cardId' keys in $digests, not
     * a grid $sweep), so this screen overrides the concern's default body. The
     * buffered poster arrivals and the deferred-fill/fetched-window pins keyed
     * by rail die with the map — a late flush after teardown has nothing to
     * apply to, and update() refuses it anyway.
     */
    protected function releaseGridArt(): void
    {
        foreach ($this->digests->allDigests() as $digest) {
            $this->posters->release($digest);
        }

        $this->digests = $this->digests->withoutAllDigests();
        $this->posterQueue = [];
    }

    public function sidebar(): Sidebar
    {
        return $this->sidebar;
    }
}
