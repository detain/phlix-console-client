<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\LetterIndex;
use Phlix\Console\Api\Dto\ShuffleResult;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterCardFactory;
use Phlix\Console\Media\PosterLoadResult;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\FacetsLoadedMsg;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\LetterIndexLoadedMsg;
use Phlix\Console\Msg\LibraryFailedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\SearchDebouncedMsg;
use Phlix\Console\Msg\ShufflePlayDoneMsg;
use Phlix\Console\Msg\ShufflePlayFailedMsg;
use Phlix\Console\Msg\ShufflePlayMode;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\FilterBar;
use Phlix\Console\Ui\KeyRune;
use Phlix\Console\Ui\LetterRail;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;
use SugarCraft\Gallery\PosterGrid;

/**
 * A single library's full grid: a 2-D virtualized {@see PosterGrid} over the
 * whole result set. It fetches only the visible window (plus a row of overscan)
 * via {@see MediaStore::ensureRange()} and splices items in at their absolute
 * index, so even a 5,000-item library scrolls smoothly. ↑↓←→ move, PgUp/PgDn
 * page, Home/End jump, a letter jumps A–Z, Esc returns to the previous screen.
 *
 * Stable collaborators (library id/name + stores) are readonly constructor
 * properties; the mutable view state is private and copied via clone-mutate
 * (the sugar-core / sugar-gallery pattern) so the screen stays immutable without
 * a giant positional constructor.
 */
final class LibraryScreen implements Teardownable, Breadcrumbed, CapturesSlash, Loadable, Shimmering, Themed, TakesModifierChords
{
    use PosterAccept;
    use ReleasesSweepArt;
    use SubscriptionCapable;
    use ThemedScreen;
    use LoadState;
    use ShimmeringScreen;
    use PosterFetchPolicy;
    use ResolvesUrls;
    use TranslatesAuthErrors;
    use GridRowActions;

    private const PAGE_LIMIT = 50;
    private const SEARCH_DEBOUNCE = 0.3;
    private const LETTER_JUMP_NEEDS_ASCENDING_KEY = 'library.letter_needs_name_ascending';
    private const HINT = '↑↓←→  move      A–Z  jump      /  filter      c  clear      p  play      w  watched      s  shuffle      R  refresh      Esc  back';

    private MediaQuery $query;
    private PosterGrid $grid;
    private bool $loaded = false;
    /** The sweep/ownership protocol state: window dedup, digests [phlix-console-screens-012]. */
    private GridSweep $sweep;
    private ?LetterIndex $letterIndex = null;
    /** The A–Z rail: glyph model built once when the index arrives, the frame
     *  only mutates the selection [review console-screens-054]. */
    private ?LetterRail $letterRail = null;
    private FilterBar $filterBar;
    private bool $filtering = false;
    private int $searchSeq = 0;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly string $libraryId,
        private readonly string $name,
        private readonly MediaStore $media,
        private readonly FacetsStore $facets,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        // topLevel: a library grid shows movies + series, not seasons/episodes.
        $this->query = new MediaQuery(libraryId: $libraryId, topLevel: true, limit: self::PAGE_LIMIT);
        $this->grid = GridSweep::newGrid()
            ->withViewport(GridSweep::fitCols($cols), GridSweep::fitRows($rows));
        // Seed the requested window to what init() fetches, so the first cursor
        // move inside it doesn't redundantly re-request the opening page.
        $this->sweep = GridSweep::start()->withFreshWindow($this->grid);
        $this->filterBar = FilterBar::new();
    }

    public function init(): \Closure
    {
        // Before the total is known, fetch a viewport-sized window from offset 0,
        // plus the A–Z index (only valid for the default name-ascending sort).
        $cmds = [$this->fetchRange(0, GridSweep::windowEnd($this->grid))];
        if ($this->isNameAscending()) {
            $cmds[] = $this->fetchLetterIndex();
        }

        return Cmd::batch(...$cmds);
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        // [phlix-console-client__screens::S-screens-041] A torn-down frame
        // drops every late message: a window fetch in flight when teardown()
        // ran would re-splice its posters into the digest map the teardown
        // just cleared (the PlayerScreen console-playback-029 idiom).
        if ($this->artTornDown()) {
            return [$this, null];
        }
        if ($msg instanceof WindowSizeMsg) {
            return $this->onResize($msg->cols, $msg->rows);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof SearchDebouncedMsg) {
            return $msg->generation === $this->searchSeq ? $this->applyFilters($this->filterBar) : [$this, null];
        }
        if ($msg instanceof MediaRangeLoadedMsg) {
            return $this->onRange($msg->range, $msg->generation);
        }
        if ($msg instanceof LetterIndexLoadedMsg) {
            return [$this->sweep->isCurrent($msg->generation) ? $this->withLetterIndex($msg->index) : $this, null];
        }
        if ($msg instanceof GridPosterLoadedMsg) {
            // A poster tagged to a superseded query must never paint onto the
            // new query's cards — wrong art, and its digest would poison the
            // keep-set released below. The carrier's $generation is required
            // and every producer stamps the dispatch-time sweep generation, so
            // the tag is always live here [phlix-console-msg-008]; the law
            // lives in the planner [phlix-console-screens-025].
            if (!$this->sweep->isCurrent($msg->generation)) {
                return [$this, null];
            }

            return [$this->onPoster($msg->index, $msg->marker, $msg->imageId, $msg->digest), null];
        }
        if ($msg instanceof LibraryFailedMsg) {
            // A failure tagged to a superseded query must never paint over the
            // current one; untagged producers (null generation) are always
            // treated as current [phlix-console-screens-025].
            if (!$this->sweep->isCurrent($msg->generation)) {
                return [$this, null];
            }
            // And only a failure naming the window this screen is actually
            // waiting on may end the first-load wait: a late arrival from a
            // window the user has paged past would otherwise blank the current
            // page or drop its spinner [review console__screens-042]. An
            // untagged producer (null window) keeps its old trust.
            if (!$this->loaded && $msg->window !== null && $msg->window !== $this->sweep->requestedRange()) {
                return [$this, null];
            }

            // A failure that blocked the first load replaces the screen body; a
            // transient scroll-time error keeps the populated grid and surfaces a
            // toast (it was previously swallowed in silence).
            return $this->loaded
                ? [$this, Cmd::send(ShowToastMsg::error(Lang::t('library.load_more_failed')))]
                : [$this->withError($msg->reason), null];
        }
        if ($msg instanceof FacetsLoadedMsg) {
            return $this->sweep->isCurrent($msg->generation)
                ? [$this->withFacets($msg->facets), null]
                : [$this, null];
        }
        // [S-screens-09] The 's' key dispatched these two messages but neither
        // had an arm here — both the success and the failure fell through
        // update() into silence. Toast them with the same idiom BrowseScreen
        // and DetailScreen already use for shuffle outcomes.
        if ($msg instanceof ShufflePlayDoneMsg) {
            $count = count($msg->result->shuffledIds);

            return [$this, Cmd::send(ShowToastMsg::success(Lang::t('library.shuffled', ['count' => $count])))];
        }
        if ($msg instanceof ShufflePlayFailedMsg) {
            return [$this, Cmd::send(ShowToastMsg::error($msg->reason))];
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->error !== null) {
            // Wire-reason text is server data [review console__uxdesign,
            // M-CONSOLE-70]: budget it to the content panel (2-space indent,
            // cols - 6) or it wraps and steals a body row.
            return Chrome::frame($this->name, "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        if (!$this->loaded) {
            // First-load: a full-body shimmer skeleton (animated by the App's
            // gated shimmer tick via $this->shimmerPhase) under a "Loading…" line,
            // until the first window (and the A–Z index) arrives.
            $body = Lang::t('detail.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows, Chrome::SKELETON_LEAD_CAPTION), $this->shimmerPhase(), $this->theme());

            return Chrome::frame($this->name, $body, $this->filtering ? Lang::t('search.filter_hint') : self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $total = $this->grid->total();
        $emptyHint = '';
        if ($total === 0) {
            $header = Lang::t('library.no_items');
            // [phlix-console-client__screens::S-screens-064] 'No items' alone
            // was a dead end: the Favorites/Recommendations empty states name
            // the next action, so an empty grid says what to do here. The keys
            // it names are armed on this screen — 'R' re-fetches and Esc
            // pops back to the library list — the RecoveryAffordances law
            // against publishing a key no handler answers.
            //
            // The sentence is the translation unit, so it WRAPS rather than
            // rides Chrome::clampLine's ellipsis: clipping would delete the
            // second named action, which is the finding. Two-space indent on
            // every leg, budgeted to the panel interior (cols - 4) less that
            // indent — the Capabilities::closingLine idiom. The grid renders
            // nothing here, so the wrap costs no viewport row [M-CONSOLE-70].
            $guide = Width::wrap(Lang::t('library.no_items_hint'), max(1, $this->cols - 6));
            $emptyHint = '  ' . str_replace("\n", "\n  ", $guide);
        } else {
            // Catalog _one/_many keys [review console__copywriter, CU-011] — each
            // locale inflects its own noun (the house DetailScreen doctrine).
            $header = Lang::t($total === 1 ? 'library.items_one' : 'library.items_many', ['count' => $total])
                . '   ·   ' . ($this->grid->cursorIndex() + 1) . '/' . $total;
        }
        if ($this->hasActiveFilters()) {
            $header .= Lang::t('library.filtered_suffix');
        }

        // Second line: the filter bar when filtering, else the A–Z rail.
        $secondLine = '';
        if ($this->filtering) {
            // [phlix-console-shell-013] Pass the width: this line composes into
            // Chrome::frame's content panel, whose body is cols - 4, and
            // FilterBar::render(C) keeps the drawn line at or under C - 2.
            // cols - 2 is therefore the widest argument whose chip strip lands
            // fully inside the panel — unbounded, Chrome silently clips the
            // tail and the genre cursor walks out of sight.
            $secondLine = $this->filterBar->render($this->cols - 2);
        } elseif ($this->letterRail !== null && $this->isNameAscending()) {
            // Selection-only change: the rail's glyph model was built when the
            // index arrived, so the frame moves the highlight in place and
            // renders the pre-computed line — no allocation per view().
            $this->letterRail->setCurrent($this->letterRail->index->letterAt($this->grid->cursorIndex()));
            $secondLine = $this->letterRail->render();
        }

        $body = $secondLine !== ''
            ? $header . "\n" . $secondLine . "\n" . $emptyHint . $this->grid->render(true)
            : $header . "\n\n" . $emptyHint . $this->grid->render(true);

        return Chrome::frame($this->name, $body, $this->filtering ? Lang::t('search.filter_hint') : self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($this->filtering) {
            return $this->handleFilterKey($msg);
        }
        if ($msg->type === KeyType::Escape) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Enter) {
            // Open the focused cell's detail (a no-op on a not-yet-loaded cell).
            $card = $this->grid->cursorCard();

            return $card !== null
                ? [$this, Cmd::send(new OpenDetailMsg($card->id, $card->title))]
                : [$this, null];
        }
        // 'R' → manual refresh: invalidate media cache and re-fetch the current range
        if ($msg->type === KeyType::Char && ($msg->rune === 'r' || $msg->rune === 'R')) {
            return $this->refresh();
        }
        // 's' → shuffle-play the currently focused item.
        if ($msg->type === KeyType::Char && ($msg->rune === 's' || $msg->rune === 'S')) {
            $card = $this->grid->cursorCard();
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
                    new ShufflePlayFailedMsg($mediaId, ExceptionSentences::sentence($e, 'library-screen'))
                ),
            ))];
        }
        // Row: p / w act on the card under the cursor [review console-once-025].
        // Both belonged to the detail leaf alone, so playing a title or
        // marking it watched meant Enter into it, the key, then Back. Like the
        // `s` shuffle and `R` refresh above, the two letters spend their A–Z
        // buckets for the action — the rail keeps every other letter.
        if ($msg->type === KeyType::Char && ($msg->rune === 'p' || $msg->rune === 'P')) {
            $card = $this->grid->cursorCard();

            return $card !== null
                ? [$this, $this->playCursorRowCmd($card->id)]
                : [$this, null];
        }
        if ($msg->type === KeyType::Char && ($msg->rune === 'w' || $msg->rune === 'W')) {
            $card = $this->grid->cursorCard();

            return $card !== null
                ? [$this, $this->toggleCursorRowWatchedCmd($card->id)]
                : [$this, null];
        }
        // '/' opens the filter/sort bar; other letters (and # / digit) jump A–Z.
        // (Quit is Ctrl-C globally, or Esc back to Browse — so letters are free.)
        if ($msg->type === KeyType::Char && $msg->rune === '/') {
            $next = $this->enterFilter();
            $cmd = $this->fetchFacets();

            return [$next, $cmd];
        }
        // 'c' clears all filters if any are active; otherwise jumps to the C bucket.
        if ($msg->type === KeyType::Char && ($msg->rune === 'c' || $msg->rune === 'C')) {
            if ($this->hasActiveFilters()) {
                return $this->applyFilters(FilterBar::new());
            }
            // No active filters — fall through to letter jump for 'C'.
        }
        if ($msg->type === KeyType::Char) {
            return $this->jumpToLetter($msg->rune);
        }

        $grid = match ($msg->type) {
            KeyType::Left => $this->grid->left(),
            KeyType::Right => $this->grid->right(),
            KeyType::Up => $this->grid->up(),
            KeyType::Down => $this->grid->down(),
            KeyType::PageUp => $this->grid->pageUp(),
            KeyType::PageDown => $this->grid->pageDown(),
            KeyType::Home => $this->grid->home(),
            KeyType::End => $this->grid->end(),
            default => $this->grid,
        };

        if ($grid === $this->grid) {
            return [$this, null];
        }

        return $this->afterGridChange($grid);
    }

    /**
     * The row-`w` seam [review console-once-025]: patch the flipped flag into
     * the media store's cached pages so the grid's next read of this library
     * agrees with the server without a whole-store invalidate (the
     * targeted-patch law of the detail screen's WatchedToggleDoneMsg arm
     * [review console__screens-063]). A library grid has no favorites rail to
     * keep in step, so this store is the only cache it feeds.
     */
    private function patchRowWatched(string $mediaId, bool $watched): void
    {
        $this->media->patchWatched($mediaId, $watched);
    }

    /**
     * Jump the grid to the bucket for a typed letter (`#`/digits → non-alpha).
     *
     * [review console__enduser m4] When the guard below trips the letter is
     * otherwise a silently-dead input: the A–Z rail only exists while the grid
     * is sorted by name in ascending order — {@see isNameAscending()} requires
     * both — (and once its index is loaded), so the press answers with a
     * notice naming the full condition instead of vanishing.
     *
     * @return array{self, ?\Closure}
     */
    private function jumpToLetter(string $rune): array
    {
        if ($this->letterIndex === null || !$this->isNameAscending()) {
            return [$this, Cmd::send(ShowToastMsg::info(Lang::t(self::LETTER_JUMP_NEEDS_ASCENDING_KEY)))];
        }

        // [review CONSOLE-SCREENS-PHP-007] one codepoint only: this is a
        // keyed shortcut, and a pasted rune ("77", a letter trailed by a
        // variation selector) must not classify on its leading character —
        // ctype_digit("77") is true and used to jump the rail as if `77`
        // were the key `7`.
        $letter = KeyRune::codepoint($rune) === null
            ? null
            : (ctype_alpha($rune)
                ? strtoupper($rune)
                : ((ctype_digit($rune) || $rune === '#') ? '#' : null));

        if ($letter === null || !in_array($letter, $this->letterIndex->enabledLetters(), true)) {
            return [$this, null];
        }

        $offset = $this->letterIndex->offsetFor($letter);
        $grid = $offset !== null ? $this->grid->moveTo($offset) : $this->grid;
        if ($grid === $this->grid) {
            return [$this, null];
        }

        return $this->afterGridChange($grid);
    }

    private function isNameAscending(): bool
    {
        return in_array($this->query->sort, [null, 'name'], true)
            && in_array($this->query->order, [null, 'asc'], true);
    }

    private function hasActiveFilters(): bool
    {
        return $this->filterBar->isActive();
    }

    // ---- filter mode ---------------------------------------------------

    private function enterFilter(): self
    {
        $next = clone $this;
        $next->filtering = true;
        $next->filterBar = $this->filterBar->focusSearch();

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function handleFilterKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            $next = clone $this;
            $next->filtering = false;

            return [$next, null];
        }
        if ($msg->type === KeyType::Tab) {
            $next = clone $this;
            $next->filterBar = $msg->shift ? $this->filterBar->prev() : $this->filterBar->next();

            return [$next, null];
        }
        // 'c' clears all filters and restores defaults
        if ($msg->type === KeyType::Char && ($msg->rune === 'c' || $msg->rune === 'C')) {
            return $this->applyFilters(FilterBar::new());
        }

        $bar = $this->filterBar->handleKey($msg);
        if ($bar === $this->filterBar) {
            return [$this, null];
        }

        // A search edit debounces; a sort/order change applies at once.
        if ($bar->search !== $this->filterBar->search) {
            $next = clone $this;
            $next->filterBar = $bar;
            $next->searchSeq = $this->searchSeq + 1;
            $generation = $next->searchSeq;

            return [$next, Cmd::tick(self::SEARCH_DEBOUNCE, static fn (): Msg => new SearchDebouncedMsg($generation))];
        }

        return $this->applyFilters($bar);
    }

    /**
     * Rebuild the query from the filter bar, reset the grid, bump the generation
     * (so in-flight results from the old query are dropped), and refetch.
     *
     * @return array{self, ?\Closure}
     */
    private function applyFilters(FilterBar $bar): array
    {
        $next = clone $this;
        $next->filterBar = $bar;
        $next->query = $this->buildQuery($bar);

        // [phlix-console-screens-051] The debounce already coalesces a keystroke
        // burst into one settle; this guards the settle that lands on the query
        // that is ALREADY applied (type 'x', backspace). The wipe below is pure
        // churn for it — generation bump, digest drop, a reset grid and a
        // refetch of identical data — which is the flicker cadence and
        // loader-semaphore turnover finding -053 measured. The bar still rides
        // $next (a genre-cursor move changes no query field but must paint), and
        // a failed load still refetches so a keystroke keeps its power to escape
        // the error frame [review console__enduser, M18].
        if ($this->error === null && $next->query->cacheKey() === $this->query->cacheKey()) {
            return [$next, null];
        }

        $next->grid = $this->grid->withReset(0);
        $next->loaded = false;
        $next->loading = true;
        $next->letterIndex = null;
        $next->letterRail = null;
        // New query generation: in-flight results from the old one are dropped
        // by the isCurrent gates. The reset grid holds none of the old cards'
        // art, so the digests go with it — surviving entries would pin
        // superseded placements into the keep-set and starve the release
        // [phlix-console-screens-026]. The window seeds to what is fetched now.
        $next->sweep = $this->sweep->nextGeneration()->withoutAllDigests()->withFreshWindow($next->grid);

        $cmds = [$next->fetchRange(0, GridSweep::windowEnd($next->grid))];
        if ($next->isNameAscending()) {
            $cmds[] = $next->fetchLetterIndex();
        }

        return [$next, Cmd::batch(...$cmds)];
    }

    /**
     * Manual refresh: invalidate the media cache, reset the grid, bump the
     * generation (so in-flight results are dropped), and refetch.
     *
     * @return array{self, ?\Closure}
     */
    private function refresh(): array
    {
        $this->media->invalidate();
        $next = clone $this;
        $next->grid = $this->grid->withReset(0);
        $next->loaded = false;
        $next->loading = true;
        // [review console__enduser CONSOLIDATED M18] a retry must be able to
        // escape the error frame: view() short-circuits on a non-null error,
        // so an un-cleared one strands the screen on stale prose forever —
        // the fetch below runs, succeeds, and the user still never sees it.
        $next->error = null;
        $next->letterIndex = null;
        $next->letterRail = null;
        // Refresh rebuilds every card under a new generation: in-flight results
        // are dropped and the old window's digests are stale the moment the
        // reset lands (see the applyFilters trim) [phlix-console-screens-026].
        $next->sweep = $this->sweep->nextGeneration()->withoutAllDigests()->withFreshWindow($next->grid);

        $cmds = [$next->fetchRange(0, GridSweep::windowEnd($next->grid))];
        if ($next->isNameAscending()) {
            $cmds[] = $next->fetchLetterIndex();
        }

        return [$next, Cmd::batch(...$cmds)];
    }

    private function buildQuery(FilterBar $bar): MediaQuery
    {
        return new MediaQuery(
            libraryId: $this->libraryId,
            search: $bar->search !== '' ? $bar->search : null,
            topLevel: true,
            sort: $bar->sort,
            order: $bar->order,
            genres: $bar->genres,
            limit: self::PAGE_LIMIT,
        );
    }

    /** @return array{self, ?\Closure} */
    private function onResize(int $cols, int $rows): array
    {
        $grid = $this->grid->withViewport(GridSweep::fitCols($cols), GridSweep::fitRows($rows));

        $next = clone $this;
        $next->cols = $cols;
        $next->rows = $rows;
        $next->grid = $grid;

        return $next->afterGridChange($grid);
    }

    // ---- data ----------------------------------------------------------

    /**
     * After the grid's cursor/viewport moved: fetch the new visible window (if
     * not already covered) and load posters for the cells now on screen.
     * Also releases image layer entries that are no longer in the visible window.
     *
     * @return array{self, ?\Closure}
     */
    private function afterGridChange(PosterGrid $grid): array
    {
        // Release image layer entries that are no longer in the visible window.
        // The keep-set is the loaded cards inside the overscan window (the seam's
        // visibleCards — skeleton cells hold no art and pin nothing); their
        // digests come from the sweep, populated by onPoster as loads land.
        $this->posters->releaseAllExcept($this->sweep->keepSet($grid));

        // Paged-grid eviction [phlix-console-client__screens::S-screens-003]:
        // the item map otherwise accumulates every page forever and a paged-past
        // digest pins superseded art into the keep-set — prune both to the
        // overscan window before the sweep records the new dispatch.
        [$sweep, $grid] = $this->sweep->evictOutsideWindow($grid);

        [$sweep, $cmd] = $sweep->sweepVisible(
            $grid,
            fn (int $start, int $end): \Closure => $this->fetchRange($start, $end),
            fn (): ?\Closure => $this->loadVisiblePosters($grid),
        );

        $next = clone $this;
        $next->grid = $grid;
        $next->sweep = $sweep;

        return [$next, $cmd];
    }

    /** @return array{self, ?\Closure} */
    private function onRange(MediaRange $range, int $generation): array
    {
        if (!$this->sweep->isCurrent($generation)) {
            return [$this, null]; // a superseded query's result
        }

        $cards = $this->cards($range->items);
        $grid = $this->loaded ? $this->grid->withTotal($range->total) : $this->grid->withReset($range->total);
        $grid = $grid->withItems($cards);

        $next = clone $this;
        // A spliced index carries a fresh poster-less skeleton; the digest it
        // wore before the splice is stale the moment the replacement lands —
        // drop it so it cannot join the keep-set ahead of the new load
        // [phlix-console-screens-026].
        $next->sweep = $this->sweep->withoutDigests(array_keys($cards));
        $next->grid = $grid;
        $next->loaded = true;
        $next->loading = false;
        // [CONSOLIDATED M18] data arriving is the definition of "the error is
        // no longer current" — search/filter refetches escape the frame too.
        $next->error = null;

        return [$next, $next->loadVisiblePosters($grid)];
    }

    private function onPoster(int $index, string $ansi, ?int $imageId = null, ?string $digest = null): self
    {
        $card = $this->grid->item($index);
        if ($card === null) {
            return $this;
        }

        $newCard = $this->acceptPoster($card, $ansi, $imageId);

        $next = clone $this;
        // Keyed write through the planner: null digests are no-ops, surviving
        // entries keep their card's index [phlix-console-screens-027].
        $next->sweep = $this->sweep->recordDigest($index, $digest);

        return $next->withGrid($this->grid->withItem($index, $newCard));
    }

    private function fetchRange(int $start, int $end): \Closure
    {
        $generation = $this->sweep->generation();

        return Cmd::promise(fn () => $this->media->ensureRange($this->query, $start, $end)->then(
            static fn (MediaRange $range): Msg => new MediaRangeLoadedMsg($range, $generation),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new LibraryFailedMsg(
                Lang::t('errors.load_failed_library'),
                $generation,
                [$start, $end],
            )),
        ));
    }

    private function fetchLetterIndex(): \Closure
    {
        $generation = $this->sweep->generation();

        return Cmd::promise(fn () => $this->media->letterIndex($this->query)->then(
            static fn (LetterIndex $index): Msg => new LetterIndexLoadedMsg($index, $generation),
            static fn (\Throwable $e): ?Msg => null, // the A–Z rail is optional; fail quietly
        ));
    }

    private function fetchFacets(): \Closure
    {
        $generation = $this->sweep->generation();

        return Cmd::promise(fn () => $this->facets->facets($this->libraryId)->then(
            static fn (array $facets): Msg => new FacetsLoadedMsg($facets, $generation),
            static fn (\Throwable $e): ?Msg => null, // facets are optional; fail quietly
        ));
    }

    /**
     * Batch poster loads for the loaded, poster-less cells of the visible window
     * (widened by overscan) via the sugar-gallery seam. Transport policy stays
     * local in the fillability predicate ({@see PosterFetchPolicy}): a cell whose
     * poster URL does not resolve to an absolute http(s) target keeps its
     * skeleton and is never queued.
     */
    private function loadVisiblePosters(PosterGrid $grid): ?\Closure
    {
        // Tag every dispatch with the generation this screen holds at send
        // time, so the consumer can refuse posters that raced a superseded
        // query [phlix-console-screens-025].
        $generation = $this->sweep->generation();

        return GridSweep::fillBatch(
            $grid,
            $this->isFillablePoster(...),
            function (int $index) use ($grid, $generation): ?\Closure {
                $card = $grid->item($index);
                $url = $card !== null ? $this->fetchablePosterUrl($card) : null;
                if ($url === null) {
                    return null; // unreachable: the seam already applied the predicate
                }

                return Cmd::promise(fn () => $this->posters->load($url, GridSweep::CARD_WIDTH, GridSweep::POSTER_HEIGHT)->then(
                    static fn (PosterLoadResult $result): Msg => new GridPosterLoadedMsg(
                        $index,
                        $result->marker,
                        $generation,
                        $result->imageId,
                        $result->digest,
                    ),
                    static fn (\Throwable $e): ?Msg => null, // a broken poster keeps its skeleton
                ));
            },
        );
    }

    /** Resolve a (possibly relative) URL against the server base; absolute/empty pass through. */
    /**
     * @param array<int, \Phlix\Console\Api\Dto\MediaItem> $items
     * @return array<int, \SugarCraft\Gallery\PosterCard>
     */
    private function cards(array $items): array
    {
        $cards = [];
        foreach ($items as $index => $item) {
            $cards[$index] = PosterCardFactory::fromMediaItem($item);
        }

        return $cards;
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    private function withGrid(PosterGrid $grid): self
    {
        $next = clone $this;
        $next->grid = $grid;

        return $next;
    }

    private function withLetterIndex(LetterIndex $index): self
    {
        $next = clone $this;
        $next->letterIndex = $index;
        // Build the rail's glyph model once, here; view() only mutates the
        // selection [review console-screens-054].
        $next->letterRail = new LetterRail($index);

        return $next;
    }


    /**
     * Apply the loaded facets to the filter bar.
     *
     * @param array<string, list<string>> $facets e.g. ['genres' => ['Action', 'Comedy']]
     */
    private function withFacets(array $facets): self
    {
        $next = clone $this;
        $next->filterBar = $this->filterBar->withGenres($facets['genres'] ?? []);

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return $this->name;
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function name(): string
    {
        return $this->name;
    }

    public function grid(): PosterGrid
    {
        return $this->grid;
    }

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    public function letterIndex(): ?LetterIndex
    {
        return $this->letterIndex;
    }

    public function letterRail(): ?LetterRail
    {
        return $this->letterRail;
    }

    public function isFiltering(): bool
    {
        return $this->filtering;
    }

    public function filterBar(): FilterBar
    {
        return $this->filterBar;
    }

    public function query(): MediaQuery
    {
        return $this->query;
    }
}
