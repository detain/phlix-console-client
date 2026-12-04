<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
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
use Phlix\Console\Msg\ContinueWatchingLoadedMsg;
use Phlix\Console\Msg\FavoritesFailedMsg;
use Phlix\Console\Msg\NextUpFailedMsg;
use Phlix\Console\Msg\NextUpLoadedMsg;
use Phlix\Console\Msg\LibrariesFailedMsg;
use Phlix\Console\Msg\LibrariesLoadedMsg;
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
use Phlix\Console\Ui\Sidebar;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Focus\FocusRing;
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
final class BrowseScreen implements Breadcrumbed, Themed
{
    use PosterAccept;
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use ResolvesUrls;

    private const CONTINUE_ID = 'continue';
    private const MOST_WATCHED_ID = 'most-watched';
    private const NEXT_UP_ID = 'up-next';
    private const SIDEBAR = 'sidebar';
    private const RAILS = 'rails';
    private const SIDEBAR_WIDTH = 22;
    private const SIDEBAR_GAP = 2;
    private const RAIL_HEIGHT = 12;        // estimate for vertical windowing
    private const PER_LIBRARY_LIMIT = 18;
    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const FILTER_ALL = 0;
    private const FILTER_WATCHED = 1;
    private const FILTER_UNWATCHED = 2;
    private const FILTER_FAVORITES = 3;

    private const FILTER_LABELS = [
        self::FILTER_ALL => 'All',
        self::FILTER_WATCHED => 'Watched',
        self::FILTER_UNWATCHED => 'Unwatched',
        self::FILTER_FAVORITES => '♥ Favorites',
    ];

    private const SIDEBAR_HINT = '↑↓  library      ⏎  open      H  history      P  playlists      Tab  rails      q  quit';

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
    private int $railCursor = 0;
    private int $railScroll = 0;
    private ?string $error = null;
    /** CU-049: the libraries request has been ANSWERED (even with nothing). */
    private bool $librariesLoaded = false;
    private FocusRing $focus;
    private Sidebar $sidebar;
    /** @var list<string> */
    private array $crumbs = [];
    /** The digest keep-set for rail art, keyed 'railId:cardId' [phlix-console-screens-012]. */
    private GridSweep $digests;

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
        $this->sidebar = Sidebar::new(self::SIDEBAR_WIDTH);
        $this->digests = GridSweep::start();
    }

    public function init(): \Closure
    {
        return Cmd::batch($this->fetchContinueWatching(), $this->fetchMostWatched(), $this->fetchNextUp(), $this->fetchLibraries());
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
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
            return [$this->onPoster($msg->railId, $msg->cardId, $msg->marker, $msg->imageId, $msg->digest), null];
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
            return $this->onMostWatched($msg->items);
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

            return [$this, Cmd::send(ShowToastMsg::success("Shuffled {$count} items"))];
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
                $body = "\n  " . Truncate::withEllipsis("Welcome, {$name}.", $this->cols - 6)
                    . "\n\n  " . Lang::t('browse.loading');
                $hint = 'q  quit';
            } else {
                // CU-049: the request was ANSWERED and the answer is "nothing" —
                // that is a state, not a spinner. Name it, give the way forward
                // (admins the palette path, members the admin ask), and keep the
                // escape + refresh keys published on the hint row.
                $body = "\n  " . Truncate::withEllipsis("Welcome, {$name}.", $this->cols - 6)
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

            return Chrome::frame('Browse', $body, $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        // Collapse law (M-CONSOLE-71): below the threshold the join cannot pay
        // for sidebar + one rail column, so the rails hide and the library list
        // (the sidebar) shows alone instead of overflowing the panel.
        $railsVisible = $this->railsFit();
        $railsFocused = $railsVisible && $this->focus->isFocused(self::RAILS);

        if (!$railsVisible) {
            $body = $this->sidebar->render($this->contentHeight());
            // Same hint minus every key that state no longer reaches.
            $hint = $this->sidebarHint();

            return Chrome::frame('Browse', $body, $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $railWidth = $this->railWidth();
        $visible = array_slice($ids, $this->railScroll, $this->visibleRailCount());

        $blocks = [];
        foreach ($visible as $offset => $railId) {
            $absolute = $this->railScroll + $offset;
            $rail = $this->railById($railId);
            if ($rail !== null) {
                $blocks[] = $rail->render($railWidth, $railsFocused && $absolute === $this->railCursor, GridSweep::CARD_WIDTH, GridSweep::POSTER_HEIGHT);
            }
        }

        $railsBody = $blocks === [] ? '' : Layout::joinVerticalWithSpacing(0.0, 1, ...$blocks);
        $body = Layout::joinHorizontalWithSpacing(0.0, self::SIDEBAR_GAP, $this->sidebar->render($this->contentHeight()), $railsBody);

        return Chrome::frame('Browse', $body, $railsFocused ? $this->railsHint() : $this->sidebarHint(), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- data loading --------------------------------------------------

    private function fetchLibraries(): \Closure
    {
        return Cmd::promise(fn () => $this->libraries->all()->then(
            static fn (array $libs): Msg => new LibrariesLoadedMsg($libs),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new LibrariesFailedMsg('Could not load the libraries.'),
        ));
    }

    private function fetchContinueWatching(): \Closure
    {
        return Cmd::promise(fn () => $this->media->continueWatching()->then(
            static fn (array $items): Msg => new ContinueWatchingLoadedMsg($items),
            // [S-screens-09] non-auth rejections used to resolve to null —
            // silence. The App-level ShowToastMsg consumer now surfaces them,
            // matching the sibling failure sentences in this file.
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : ShowToastMsg::error('Could not load the continue watching.'),
        ));
    }

    private function fetchFavorites(): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->favorites->page()->then(
            static fn (\Phlix\Console\Api\Dto\MediaPage $page): BrowseFavoritesLoadedMsg => new BrowseFavoritesLoadedMsg($page->items),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new FavoritesFailedMsg('Could not load the favorites.'),
        ));
    }

    private function fetchMostWatched(int $offset = 0): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->media->api()->mostWatched(offset: $offset)->then(
            static fn (array $items): BrowseMostWatchedLoadedMsg => new BrowseMostWatchedLoadedMsg($items),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new BrowseMostWatchedFailedMsg('Could not load the most watched.'),
        ));
    }

    private function fetchNextUp(): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->media->api()->nextUp()->then(
            static fn (array $items): NextUpLoadedMsg => new NextUpLoadedMsg($items),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new NextUpFailedMsg('Could not load the up next.'),
        ));
    }

    private function fetchLibraryMedia(string $libraryId): \Closure
    {
        $query = MediaQuery::forLibrary($libraryId, limit: self::PER_LIBRARY_LIMIT);

        return Cmd::promise(fn () => $this->media->page($query)->then(
            static fn (MediaPage $page): Msg => new LibraryMediaLoadedMsg($libraryId, $page),
            // [S-screens-09] same silent-null class as the continue-watching
            // leg: a non-auth rejection now toasts through the App consumer.
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : ShowToastMsg::error('Could not load the library contents.'),
        ));
    }

    /** Batch the poster loads for a freshly-populated rail. */
    private function loadPostersFor(string $railId, Rail $rail): ?\Closure
    {
        $cmds = [];
        foreach ($rail->cards as $card) {
            if ($card->posterUrl === null || $card->posterUrl === '' || $card->hasPoster()) {
                continue;
            }
            // Resolve relative URLs against the server base URL; absolute/empty pass through.
            $url = $this->resolveUrl($card->posterUrl);
            if ($url === '') {
                continue;
            }
            // Defensive: validate URL has a valid http/https scheme before attempting load.
            // parse_url returns false for malformed URLs and null for URLs with no scheme.
            $scheme = parse_url($url, PHP_URL_SCHEME);
            if ($scheme === null || $scheme === false || !in_array($scheme, ['http', 'https'], true)) {
                // Skip malformed URLs or non-http(s) schemes silently - treat them the same as a missing poster.
                continue;
            }
            $cardId = $card->id;
            $cmds[] = Cmd::promise(fn () => $this->posters->load($url, GridSweep::CARD_WIDTH, GridSweep::POSTER_HEIGHT)->then(
                static fn (\Phlix\Console\Media\PosterLoadResult $result): Msg => new PosterLoadedMsg($railId, $cardId, $result->marker, $result->imageId, $result->digest),
                static fn (\Throwable $e): ?Msg => null, // a broken poster keeps its placeholder
            ));
        }

        return $cmds === [] ? null : Cmd::batch(...$cmds);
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
        $next = $next->withSidebar($next->sidebar->withEntries($next->sidebarEntries()));

        // Clamp the cursor in case a reload returned fewer rails than before
        // (round 6 single-sources the law into clampedToRails()).
        $next = $next->clampedToRails();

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

        $rail = new Rail('Continue Watching', $cards);

        // Prepending the continue rail shifts every library +1; if the cursor
        // was already off rail 0, bump it so the user's focus stays put.
        $newlyAdded = $this->continueRail === null;
        $next = $this->withContinueRail($rail);
        if ($newlyAdded && $this->railCursor > 0) {
            $next = $next->withCursor($this->railCursor + 1, $this->railScroll > 0 ? $this->railScroll + 1 : 0);
        }

        return [$next, $next->loadPostersFor(self::CONTINUE_ID, $rail)];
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

            // The rail set collapses to ['favorites'] while the cursor and
            // scroll may still sit deep in the cleared shelves; clamp so the
            // box always lands inside the window.
            $next = $this->withFavoritesRail(new Rail('♥ Favorites', []));

            return [$next->clampedToRails(), null];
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
        $rail = new Rail('♥ Favorites', $cards);
        $next = $this->withFavoritesRail($rail)->clampedToRails();

        return [$next, $next->loadPostersFor('favorites', $rail)];
    }

    /**
     * @param list<\Phlix\Console\Api\Dto\MediaItem> $items
     *
     * @return array{self, ?\Closure}
     */
    private function onMostWatched(array $items): array
    {
        if ($items === []) {
            // Empty: render nothing (not an empty box).
            return [$this, null];
        }

        $cards = [];
        foreach ($items as $item) {
            $cards[] = PosterCardFactory::fromMediaItem($item);
        }
        $rail = new Rail('Most Watched', $cards);
        $next = $this->withMostWatchedRail($rail);

        return [$next, $next->loadPostersFor(self::MOST_WATCHED_ID, $rail)];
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
        $rail = new Rail('Up Next', $cards);
        $next = $this->withNextUpRail($rail);

        return [$next, $next->loadPostersFor(self::NEXT_UP_ID, $rail)];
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
        $next = $this->replaceRail($libraryId, $rail);

        return [$next, $next->loadPostersFor($libraryId, $rail)];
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
            if (!$this->railsFit()) {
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
            // The rails just went away, and with them every card whose digest
            // the map was holding for the keep-set — clear it too, or the
            // entries outlive their cards forever and a reappearing
            // railId:cardId keeps pinning its superseded placement until a
            // fresh load happens to overwrite the same key
            // [phlix-console-screens-026].
            $next->digests = $this->digests->withoutAllDigests();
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

        return $this->focus->isFocused(self::SIDEBAR) || !$this->railsFit()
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
            $rail = $this->railById($ids[$this->railCursor] ?? '');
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
            return [$this->moveRail(-1, $count), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveRail(1, $count), null];
        }
        if ($msg->type === KeyType::Left || $msg->type === KeyType::Right) {
            $railId = $ids[$this->railCursor] ?? null;
            $rail = $railId !== null ? $this->railById($railId) : null;
            if ($railId === null || $rail === null) {
                return [$this, null];
            }
            $perRow = Rail::perRow($this->railWidth(), GridSweep::CARD_WIDTH);
            $delta = $msg->type === KeyType::Right ? 1 : -1;

            return [$this->replaceRail($railId, $rail->moveCursor($delta, $perRow)), null];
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
                return [$this->moveRail($nextUpIndex - $this->railCursor, $count), null];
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
            $railId = $ids[$this->railCursor] ?? null;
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
            $railId = $ids[$this->railCursor] ?? null;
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
                static fn (\Throwable $e): Msg => $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new ShufflePlayFailedMsg($mediaId, ExceptionSentences::sentence($e, 'browse-screen')),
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

        return [$this, Cmd::send(new OpenLibraryMsg($libraryId, $rail->title, $this->libraryTypes[$libraryId] ?? '', $this->libraryCounts[$libraryId] ?? 0))];
    }

    private function moveRail(int $delta, int $count): self
    {
        $cursor = max(0, min($count - 1, $this->railCursor + $delta));
        $perScreen = $this->visibleRailCount();

        $scroll = $this->railScroll;
        if ($cursor < $scroll) {
            $scroll = $cursor;
        } elseif ($cursor >= $scroll + $perScreen) {
            $scroll = $cursor - $perScreen + 1;
        }

        $next = $this->withCursor($cursor, $scroll);

        return $this->afterRailScrollChange($next);
    }

    /**
     * After the rail cursor/viewport moved: release image layer entries that
     * are no longer in the visible window (visible rails + one screen overscan).
     */
    private function afterRailScrollChange(self $next): self
    {
        $ids = $next->orderedRailIds();
        $visibleCount = $next->visibleRailCount();
        $scroll = $next->railScroll;

        // Compute the visible range with overscan (one screen above and below).
        $start = max(0, $scroll - $visibleCount);
        $end = min(count($ids) - 1, $scroll + $visibleCount + ($visibleCount - 1));

        if ($start > $end) {
            return $next;
        }

        // Collect the keys of cards in the visible rail window; the sweep holds
        // their digests.
        $keys = [];
        for ($i = $start; $i <= $end; $i++) {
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
            return ['favorites'];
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
     * reload.
     */
    private function clampedToRails(): self
    {
        $count = count($this->orderedRailIds());
        if ($count > 0 && ($this->railCursor >= $count || $this->railScroll >= $count)) {
            return $this->withCursor(
                min($this->railCursor, $count - 1),
                min($this->railScroll, $count - 1),
            );
        }

        return $this;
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
     * Whether the sidebar's ⏎ genuinely opens: the list holds at least one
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
        if ($railId === 'favorites') {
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

        if ($railId === 'favorites') {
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

    private function railWidth(): int
    {
        // The sidebar takes a fixed left column; the rails get the rest.
        return GridSweep::fitCols($this->cols - self::SIDEBAR_WIDTH - self::SIDEBAR_GAP);
    }

    /**
     * The narrowest terminal whose content panel can pay for the fixed sidebar,
     * the join gap, and ONE rail column ({@see railWidth()}'s floor) plus the
     * 4-cell Chrome border: 22 + 2 + 14 + 4 = 42 columns.
     */
    private const RAILS_MIN_COLS = self::SIDEBAR_WIDTH + self::SIDEBAR_GAP + GridSweep::CARD_WIDTH + 4;

    /**
     * Do the rails fit beside the sidebar [review console__uxdesign, M-CONSOLE-71]?
     * Below the threshold the floor in railWidth() let the horizontal join
     * overflow the content panel instead of collapsing; Browse then shows the
     * library list (the sidebar) alone.
     */
    private function railsFit(): bool
    {
        return $this->cols >= self::RAILS_MIN_COLS;
    }

    private function visibleRailCount(): int
    {
        return max(1, intdiv(max(1, Chrome::bodyHeight($this->rows)), self::RAIL_HEIGHT));
    }

    /** The vertical room for the content region (the sidebar fills this). */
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
     * form of the empty-sidebar pair the str_replace era trimmed. '⏎ open'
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
            ['⏎  open', $this->sidebarEntriesOpenable()],
            ['H  history', true],
            ['P  playlists', true],
            ['Tab  rails', $this->railsFit()],
            ['q  quit', true],
        ];

        [$allLive, $live] = self::hintSegments($segments);
        if ($allLive) {
            return self::SIDEBAR_HINT;
        }

        return $live;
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
        $filter = self::FILTER_LABELS[$this->watchFilter] ?? 'All';

        $ids = $this->orderedRailIds();
        $focusedId = $ids[$this->railCursor] ?? null;
        $focusedRail = $focusedId !== null ? $this->railById($focusedId) : null;
        $focusedCards = $focusedRail !== null ? count($focusedRail->cards) : 0;
        $upNextIndex = array_search(self::NEXT_UP_ID, $ids, true);

        $segments = [
            ['↑↓  rails', count($ids) >= 2],
            ['←→  items', $focusedCards >= 2],
            ['⏎  open', $focusedCards >= 1],
            ['Tab  menu', true],
            ["a  filter({$filter})", true],
            ['R  refresh', true],
            ['s  shuffle', $focusedCards >= 1],
            ['u  up-next', $upNextIndex !== false && $upNextIndex !== $this->railCursor],
            ['[ ]  page', $focusedId === self::MOST_WATCHED_ID],
            ['q  quit', true],
        ];

        [$allLive, $live] = self::hintSegments($segments);

        // The FULL row is the first literal return of this body BY PIN: the
        // docs census (GridKeysDocsTest / WatchStateLoopDocsTest) parses it
        // by anchor and non-greedy regex — nothing may reorder past it. The
        // composition is byte-identical to it when every segment is live.
        if ($allLive) {
            return "↑↓  rails      ←→  items      ⏎  open      Tab  menu      a  filter({$filter})      R  refresh      s  shuffle      u  up-next      [ ]  page      q  quit";
        }

        return $live;
    }

    /**
     * Shared hint-composition footer [w13L8-R6]: whether every segment is
     * live, and the live segments joined with the house six-space gap.
     *
     * @param list<array{0: string, 1: bool}> $segments
     *
     * @return array{0: bool, 1: string}
     */
    private static function hintSegments(array $segments): array
    {
        $allLive = true;
        $live = [];
        foreach ($segments as [$label, $isLive]) {
            if ($isLive) {
                $live[] = $label;
            } else {
                $allLive = false;
            }
        }

        return [$allLive, implode('      ', $live)];
    }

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

    private function withCursor(int $cursor, int $scroll): self
    {
        $next = clone $this;
        $next->railCursor = $cursor;
        $next->railScroll = $scroll;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;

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
        return 'Home';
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
        return $this->railCursor;
    }

    /** The focused region id ('rails' or 'sidebar'). */
    public function focusedRegion(): ?string
    {
        return $this->focus->current();
    }

    public function sidebar(): Sidebar
    {
        return $this->sidebar;
    }
}
