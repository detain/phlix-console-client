<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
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
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShufflePlayDoneMsg;
use Phlix\Console\Msg\ShufflePlayFailedMsg;
use Phlix\Console\Msg\ShufflePlayMode;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\FilterBar;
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
final class LibraryScreen implements Breadcrumbed, CapturesSlash, Loadable, Shimmering, Themed, TakesModifierChords
{
    use PosterAccept;
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use PosterFetchPolicy;
    use ResolvesUrls;

    private const CARD_WIDTH = 14;
    private const POSTER_HEIGHT = 9;
    private const H_SPACING = 2;
    private const V_SPACING = 1;
    private const PAGE_LIMIT = 50;
    private const OVERSCAN = 1;
    private const SEARCH_DEBOUNCE = 0.3;
    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_MORE_FAILED = "Could not load more items.";
    private const LETTER_JUMP_NEEDS_ASCENDING_KEY = 'library.letter_needs_name_ascending';
    private const HINT = '↑↓←→  move      A–Z  jump      /  filter      c  clear      s  shuffle      R  refresh      Esc  back';
    private const FILTER_HINT = 'type to search      Tab  field      ←→  change      c  clear      Esc  done';

    private MediaQuery $query;
    private PosterGrid $grid;
    private bool $loaded = false;
    private int $generation = 0;
    /** @var array{0:int,1:int} the last absolute window requested (dedups fetches) */
    private array $requestedRange;
    private ?LetterIndex $letterIndex = null;
    private ?string $error = null;
    private FilterBar $filterBar;
    private bool $filtering = false;
    private int $searchSeq = 0;
    /** @var list<string> */
    private array $crumbs = [];
    /** @var array<int, string> digest by item index, for releaseAllExcept */
    private array $digestByIndex = [];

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
        $this->grid = PosterGrid::new(self::CARD_WIDTH, self::POSTER_HEIGHT, self::H_SPACING, self::V_SPACING)
            ->withViewport(self::viewportCols($cols), self::viewportRows($rows));
        // Seed the requested window to what init() fetches, so the first cursor
        // move inside it doesn't redundantly re-request the opening page.
        $this->requestedRange = [0, $this->initialWindowEnd()];
        $this->filterBar = FilterBar::new();
    }

    public function init(): \Closure
    {
        // Before the total is known, fetch a viewport-sized window from offset 0,
        // plus the A–Z index (only valid for the default name-ascending sort).
        $cmds = [$this->fetchRange(0, $this->initialWindowEnd())];
        if ($this->isNameAscending()) {
            $cmds[] = $this->fetchLetterIndex();
        }

        return Cmd::batch(...$cmds);
    }

    private function initialWindowEnd(): int
    {
        return max(0, $this->grid->columns() * ($this->grid->visibleRows() + self::OVERSCAN) - 1);
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return $this->onResize($msg->cols, $msg->rows);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof SearchDebouncedMsg) {
            return $msg->seq === $this->searchSeq ? $this->applyFilters($this->filterBar) : [$this, null];
        }
        if ($msg instanceof MediaRangeLoadedMsg) {
            return $this->onRange($msg->range, $msg->generation);
        }
        if ($msg instanceof LetterIndexLoadedMsg) {
            return [$msg->generation === $this->generation ? $this->withLetterIndex($msg->index) : $this, null];
        }
        if ($msg instanceof GridPosterLoadedMsg) {
            // A poster tagged to a superseded query must never paint onto the
            // new query's cards — wrong art, and its digest would poison the
            // keep-set released below. Untagged producers (null generation)
            // are always treated as current [phlix-console-screens-025].
            if ($msg->generation !== null && $msg->generation !== $this->generation) {
                return [$this, null];
            }

            return [$this->onPoster($msg->index, $msg->ansi, $msg->imageId, $msg->digest), null];
        }
        if ($msg instanceof LibraryFailedMsg) {
            // A failure that blocked the first load replaces the screen body; a
            // transient scroll-time error keeps the populated grid and surfaces a
            // toast (it was previously swallowed in silence).
            return $this->loaded
                ? [$this, Cmd::send(ShowToastMsg::error(self::LOAD_MORE_FAILED))]
                : [$this->withError($msg->reason), null];
        }
        if ($msg instanceof FacetsLoadedMsg) {
            return $msg->generation === $this->generation
                ? [$this->withFacets($msg->facets), null]
                : [$this, null];
        }
        // [S-screens-09] The 's' key dispatched these two messages but neither
        // had an arm here — both the success and the failure fell through
        // update() into silence. Toast them with the same idiom BrowseScreen
        // and DetailScreen already use for shuffle outcomes.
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
            $body = Lang::t('detail.loading') . "\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 2), $this->shimmerPhase(), $this->theme());

            return Chrome::frame($this->name, $body, $this->filtering ? self::FILTER_HINT : self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $total = $this->grid->total();
        if ($total === 0) {
            $header = Lang::t('library.no_items');
        } else {
            // Catalog _one/_many keys [review console__copywriter, CU-011] — each
            // locale inflects its own noun (the house DetailScreen doctrine).
            $header = Lang::t($total === 1 ? 'library.items_one' : 'library.items_many', ['count' => $total])
                . '   ·   ' . ($this->grid->cursorIndex() + 1) . '/' . $total;
        }
        if ($this->hasActiveFilters()) {
            $header .= '   (filtered)';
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
        } elseif ($this->letterIndex !== null && $this->isNameAscending()) {
            $secondLine = (new LetterRail($this->letterIndex, $this->letterIndex->letterAt($this->grid->cursorIndex())))->render();
        }

        $body = $secondLine !== ''
            ? $header . "\n" . $secondLine . "\n" . $this->grid->render(true)
            : $header . "\n\n" . $this->grid->render(true);

        return Chrome::frame($this->name, $body, $this->filtering ? self::FILTER_HINT : self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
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
                static fn (\Throwable $e): Msg => $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new ShufflePlayFailedMsg($mediaId, ExceptionSentences::sentence($e, 'library-screen')),
            ))];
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

        $letter = ctype_alpha($rune)
            ? strtoupper($rune)
            : ((ctype_digit($rune) || $rune === '#') ? '#' : null);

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
            $seq = $next->searchSeq;

            return [$next, Cmd::tick(self::SEARCH_DEBOUNCE, static fn (): Msg => new SearchDebouncedMsg($seq))];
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
        $next->generation = $this->generation + 1;
        $next->grid = $this->grid->reset(0);
        $next->loaded = false;
        $next->letterIndex = null;
        // The reset grid holds none of the old cards' art, so the digest map
        // goes with it — a surviving entry pins superseded placements into
        // the keep-set and starves the release [phlix-console-screens-026].
        $next->digestByIndex = [];
        $next->requestedRange = [0, $next->initialWindowEnd()];

        $cmds = [$next->fetchRange(0, $next->initialWindowEnd())];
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
        $next->generation = $this->generation + 1;
        $next->grid = $this->grid->reset(0);
        $next->loaded = false;
        // [review console__enduser CONSOLIDATED M18] a retry must be able to
        // escape the error frame: view() short-circuits on a non-null error,
        // so an un-cleared one strands the screen on stale prose forever —
        // the fetch below runs, succeeds, and the user still never sees it.
        $next->error = null;
        $next->letterIndex = null;
        // Refresh rebuilds every card; the old window's digests are stale the
        // moment the reset lands (see the applyFilters trim) [phlix-console-screens-026].
        $next->digestByIndex = [];
        $next->requestedRange = [0, $next->initialWindowEnd()];

        $cmds = [$next->fetchRange(0, $next->initialWindowEnd())];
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
        $grid = $this->grid->withViewport(self::viewportCols($cols), self::viewportRows($rows));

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
        [$start, $overScanEnd] = $grid->visibleRange(self::OVERSCAN);

        // Release image layer entries that are no longer in the visible window.
        // The keep-set is the loaded cards inside the overscan window (the seam's
        // visibleCards — skeleton cells hold no art and pin nothing); their
        // digests come from digestByIndex, populated by onPoster as loads land.
        $digestsToKeep = [];
        foreach (array_keys($grid->visibleCards(self::OVERSCAN)) as $index) {
            if (isset($this->digestByIndex[$index])) {
                $digestsToKeep[] = $this->digestByIndex[$index];
            }
        }
        $this->posters->releaseAllExcept($digestsToKeep);

        $cmds = [];
        $requested = $this->requestedRange;
        if ($grid->needsFetch($requested, self::OVERSCAN)) {
            $cmds[] = $this->fetchRange($start, $overScanEnd);
            $requested = [$start, $overScanEnd];
        }
        $posterCmd = $this->loadVisiblePosters($grid);
        if ($posterCmd !== null) {
            $cmds[] = $posterCmd;
        }

        $next = clone $this;
        $next->grid = $grid;
        $next->requestedRange = $requested;

        return [$next, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    /** @return array{self, ?\Closure} */
    private function onRange(MediaRange $range, int $generation): array
    {
        if ($generation !== $this->generation) {
            return [$this, null]; // a superseded query's result
        }

        $cards = $this->cards($range->items);
        $grid = $this->loaded ? $this->grid->withTotal($range->total) : $this->grid->reset($range->total);
        $grid = $grid->withItems($cards);

        $next = clone $this;
        // A spliced index carries a fresh poster-less skeleton; the digest it
        // wore before the splice is stale the moment the replacement lands —
        // drop it so it cannot join the keep-set ahead of the new load
        // [phlix-console-screens-026].
        foreach (array_keys($cards) as $spliced) {
            unset($next->digestByIndex[$spliced]);
        }
        $next->grid = $grid;
        $next->loaded = true;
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
        if ($digest !== null) {
            // Keyed write, never a spread rebuild: the spread renumbered the
            // integer keys, so a sparse card index (e.g. 20) landed at the
            // wrong position and its live art was dropped from the keep-set
            // on the next scroll [phlix-console-screens-027].
            $next->digestByIndex[$index] = $digest;
        }

        return $next->withGrid($this->grid->withItem($index, $newCard));
    }

    private function fetchRange(int $start, int $end): \Closure
    {
        $generation = $this->generation;

        return Cmd::promise(fn () => $this->media->ensureRange($this->query, $start, $end)->then(
            static fn (MediaRange $range): Msg => new MediaRangeLoadedMsg($range, $generation),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new LibraryFailedMsg('Could not load this library.'),
        ));
    }

    private function fetchLetterIndex(): \Closure
    {
        $generation = $this->generation;

        return Cmd::promise(fn () => $this->media->letterIndex($this->query)->then(
            static fn (LetterIndex $index): Msg => new LetterIndexLoadedMsg($index, $generation),
            static fn (\Throwable $e): ?Msg => null, // the A–Z rail is optional; fail quietly
        ));
    }

    private function fetchFacets(): \Closure
    {
        $generation = $this->generation;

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
        $cmds = [];
        // Tag every dispatch with the generation this screen holds at send
        // time, so the consumer can refuse posters that raced a superseded
        // query [phlix-console-screens-025].
        $generation = $this->generation;
        foreach ($grid->indicesNeedingPoster(self::OVERSCAN, $this->isFillablePoster(...)) as $index) {
            $card = $grid->item($index);
            $url = $card !== null ? $this->fetchablePosterUrl($card) : null;
            if ($url === null) {
                continue; // unreachable: the seam already applied the predicate
            }
            $cmds[] = Cmd::promise(fn () => $this->posters->load($url, self::CARD_WIDTH, self::POSTER_HEIGHT)->then(
                static fn (PosterLoadResult $result): Msg => new GridPosterLoadedMsg(
                    $index,
                    $result->marker,
                    $result->imageId,
                    $result->digest,
                    $generation,
                ),
                static fn (\Throwable $e): ?Msg => null, // a broken poster keeps its skeleton
            ));
        }

        return $cmds === [] ? null : Cmd::batch(...$cmds);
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

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;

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

    private static function viewportCols(int $cols): int
    {
        return max(self::CARD_WIDTH, $cols - 4);
    }

    private static function viewportRows(int $rows): int
    {
        // The content panel now fills the frame; window the grid to that body
        // height less the two in-content lines above it (the count line + the
        // A–Z rail, or a blank spacer when the rail is hidden).
        return max(self::POSTER_HEIGHT + 2, Chrome::bodyHeight($rows) - 2);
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

    /**
     * True exactly while the screen shows its shimmer body — the first load AND
     * a re-fetch after a filter/sort change (which resets `loaded` to false).
     */
    public function isLoading(): bool
    {
        return !$this->loaded && $this->error === null;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function letterIndex(): ?LetterIndex
    {
        return $this->letterIndex;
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
