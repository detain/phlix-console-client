<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterCardFactory;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\FacetsLoadedMsg;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\LibraryFailedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\SearchDebouncedMsg;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\FilterBar;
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
use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\Highlighter;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;
use SugarCraft\Style\Style;

/**
 * Global search: a persistent debounced query box over a 2-D virtualized
 * {@see PosterGrid} of `/media?search=` results. Typing debounces into a single
 * query (stale keystrokes are dropped via a sequence guard), results stream into
 * the grid window like the {@see LibraryScreen}, ↑↓←→ move, Enter opens a result,
 * Esc returns. Reachable from the global `/` key and the command palette.
 *
 * Implements {@see CapturesSlash} so `/` types into the box instead of
 * re-opening search.
 */
final class SearchScreen implements Teardownable, Breadcrumbed, CapturesSlash, Loadable, Shimmering, Themed, TakesModifierChords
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

    // The card geometry (CARD_WIDTH & friends) is the planner's alone
    // [phlix-console-screens-012] — see GridSweep.
    private const PAGE_LIMIT = 50;
    private const SEARCH_DEBOUNCE = 0.3;
    /** @var list<string> the TYPE chip's cycle: the empty string means "no type filter" */
    private const TYPE_CYCLE = ['', 'movie', 'series'];
    /** @var list<string|null> the MATCH chip's cycle: null means "no metadata filter" */
    private const MATCH_CYCLE = [null, 'matched', 'unmatched'];
    // The Tab cycle inside filter mode: the FilterBar's own controls
    // (search/sort/order/genre) first, then the two screen-level chips.
    private const CHIP_NONE = 0;
    private const CHIP_TYPE = 1;
    private const CHIP_MATCH = 2;

    private string $searchText = '';
    private MediaQuery $query;
    private PosterGrid $grid;
    private bool $loaded = false;
    private bool $hasSearched = false;
    /**
     * The shared filter instrument [phlix-console-once-029] — search text,
     * sort, order and the genre chips; the screen mirrors its typed text in
     * (grapheme-safe editing stays screen-side) and renders the bar while
     * filtering. Rebuilt, never mutated, exactly like the screen itself.
     */
    private FilterBar $bar;
    private bool $filtering = false;
    private int $chipField = self::CHIP_NONE;
    private string $type = '';
    /** @var ?string the metadata-filter value the server understands: matched|unmatched */
    private ?string $match = null;
    private bool $facetsFetched = false;
    /**
     * The whole poster-grid ownership protocol — query generation, the dedup
     * window, its rewind target, the failed-window retry park, and the poster
     * digest keep-set — lives in one planner value per screen state
     * [phlix-console-screens-012]; {@see GridSweep}.
     */
    private GridSweep $sweep;
    private int $searchSeq = 0;
    /** @var ?string reason of a scroll-page failure shown over the loaded grid (the partial-error state) */
    private ?string $partialError = null;
    /** @var list<string> */
    private array $crumbs = [];
    /**
     * The fuzzy matcher and highlighter are stateless, so the screen builds each
     * ONCE and reuses it across every range and poster landing — the batch path
     * used to `new SmithWatermanMatcher()` inside {@see self::cards()} on every
     * fetch [review console__screens-020]. The matcher is injectable so a test
     * can count scorings; the highlighter never needs a seam.
     */
    private readonly FuzzyMatcher $matcher;
    private readonly Highlighter $highlighter;
    /**
     * Memoised styled titles keyed by (query, item id): one result set scores
     * each title at most once, so a re-landed window (an 'r' retry of the exact
     * window that failed) and a poster burst trigger zero re-scores
     * [review console__screens-020]. A `false` value is the cached "no
     * highlight" answer; an absent key means "not scored yet". Cleared whenever
     * the query is rebuilt, which bounds it to one result set.
     *
     * @var array<string, string|false>
     */
    private array $titleStyles = [];

    public function __construct(
        private readonly MediaStore $media,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private int $cols = 80,
        private int $rows = 24,
        ?FuzzyMatcher $matcher = null,
    ) {
        $this->bar = FilterBar::new();
        $this->query = $this->buildQuery();
        $this->grid = GridSweep::newGrid()->withViewport(GridSweep::fitCols($cols), GridSweep::fitRows($rows));
        $this->sweep = GridSweep::start();
        // Built once for the life of the screen — the batch path used to
        // re-instantiate the matcher per range [review console__screens-020].
        $this->matcher = $matcher ?? new SmithWatermanMatcher();
        $this->highlighter = new Highlighter();
    }

    public function init(): ?\Closure
    {
        return null; // nothing to fetch until the user types
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        // [phlix-console-client__screens::S-screens-041] A torn-down frame
        // drops every late message: a search in flight when teardown() ran
        // would re-splice its posters into the digest map the teardown just
        // cleared (the PlayerScreen console-playback-029 idiom).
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
            return $msg->generation === $this->searchSeq ? $this->applySearch() : [$this, null];
        }
        if ($msg instanceof MediaRangeLoadedMsg) {
            return $this->onRange($msg->range, $msg->generation);
        }
        if ($msg instanceof GridPosterLoadedMsg) {
            // A poster tagged to a superseded query must never paint onto the
            // new query's cards — wrong art, and its digest would poison the
            // keep-set released below. The carrier's $generation is required
            // and every producer stamps the dispatch-time sweep generation, so
            // the tag is always live here [phlix-console-msg-008].
            if (!$this->sweep->isCurrent($msg->generation)) {
                return [$this, null];
            }

            return [$this->onPoster($msg->index, $msg->marker, $msg->imageId, $msg->digest), null];
        }
        if ($msg instanceof LibraryFailedMsg) {
            // A failure tagged to a superseded query must never paint over the
            // current one [review console__screens-019]; untagged producers
            // (null generation) are always treated as current.
            if (!$this->sweep->isCurrent($msg->generation)) {
                return [$this, null];
            }

            return $this->onFailed($msg);
        }
        if ($msg instanceof FacetsLoadedMsg) {
            // Genres arrived for the filter bar; a superseded generation's
            // facets are stale only in the sense that nobody asked any more.
            if (!$this->sweep->isCurrent($msg->generation)) {
                return [$this, null];
            }

            return [$this->withFacets($msg->facets), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        // The typed query is arbitrary user text [review console__uxdesign,
        // M-CONSOLE-70]: unbounded, it wraps inside the content panel and
        // silently steals a row from the results viewport below. The panel is
        // cols - 4 cells; the label costs its own display width (the catalog's
        // filter.search_label — 'Search: ' is 8 cells in en, [review
        // console__screens-033 / S-screens-22]), the ▏ cursor costs 1.
        $label = Lang::t('filter.search_label');
        $query = Truncate::withEllipsis($this->searchText, $this->cols - 4 - Width::string($label) - 1);
        $inputLine = $label . $query . '▏';
        // While filtering, the composed bar (plus the two screen-level chips)
        // rides its own line under the input [phlix-console-once-029]; the
        // width law says render(cols-2) keeps it inside the cols-4 panel.
        $filter = $this->filtering ? "\n" . $this->filterLine() : '';
        $hint = $this->filtering ? Lang::t('search.filter_hint') : Lang::t('search.hint');

        if ($this->error !== null) {
            // Same law for the wire reason (capped at 160 cells upstream, still
            // wider than a 40-col panel): 2-space indent, budget cols - 6.
            // The retry arm is published right under it [review console__screens-019].
            $body = $inputLine . $filter . "\n\n  " . Truncate::withEllipsis($this->error, $this->cols - 6)
                . "\n  " . Lang::t('search.press_r_retry');

            return Chrome::frame(Lang::t('search.title'), $body, $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        if (!$this->hasSearched) {
            $body = $inputLine . $filter . "\n\n  " . Lang::t('search.prompt');

            return Chrome::frame(Lang::t('search.title'), $body, $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        if (!$this->loaded) {
            // A query is in flight: keep the live input + "Searching…" lines, but
            // show a shimmer skeleton (animated by the App's gated shimmer tick via
            // $this->shimmerPhase) where the results grid will land.
            $body = $inputLine . $filter . "\n" . Lang::t('search.searching') . "\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows, Chrome::SKELETON_LEAD_CAPTION), $this->shimmerPhase(), $this->theme());

            return Chrome::frame(Lang::t('search.title'), $body, $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $total = $this->grid->total();
        if ($total === 0) {
            // The quoted query rides this line too — whole-line budget cols - 4.
            $count = Truncate::withEllipsis(Lang::t('search.no_results_for', ['query' => $this->searchText]), $this->cols - 4);
        } else {
            // Catalog _one/_many keys [review console__copywriter, CU-011] so each
            // locale inflects its own noun — the house DetailScreen doctrine, not
            // an appended 's'.
            $count = Lang::t($total === 1 ? 'search.results_one' : 'search.results_many', ['count' => $total])
                . '   ·   ' . ($this->grid->cursorIndex() + 1) . '/' . $total;
        }

        // Partial-error state [review console__screens-019]: a failed scroll page
        // must be distinguishable from "no more results". The disclosure rides
        // the existing count line (replacing it, budget cols - 4) so it never
        // steals a viewport row from the grid; the 'r' hint only rides along when
        // a retry window is actually queued.
        if ($this->partialError !== null) {
            $note = $this->partialError . ($this->sweep->retryWindow() !== null ? Lang::t('search.retry_note') : '');
            $count = Truncate::withEllipsis($count . '   ·   ' . $note, $this->cols - 4);
        }

        $body = $inputLine . $filter . "\n" . $count . "\n" . $this->grid->render(true);

        return Chrome::frame(Lang::t('search.title'), $body, $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // Filter mode owns the keyboard [phlix-console-once-029]: the composed
        // bar and the two screen chips get first claim; with search focus the
        // standard editing/movement protocol still runs verbatim.
        if ($this->filtering) {
            return $this->handleFilterKey($msg);
        }
        if ($msg->type === KeyType::Tab && !$msg->ctrl && !$msg->alt) {
            $next = clone $this;
            $next->filtering = true;

            return [$next, null]; // entering filter mode never fetches
        }

        return $this->handleStandardKey($msg);
    }

    /**
     * The pre-existing input protocol: Escape leaves the screen, 'r' retries,
     * Enter opens, text edits with grapheme-safe backspace, arrows move the
     * grid.
     *
     * @return array{self, ?\Closure}
     */
    private function handleStandardKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        // 'r' retries a failed page [review console__screens-019]: both the
        // whole-frame error and the partial-error disclosure publish the key, so
        // the arm must exist. Modifier-free only [review console__tuispec,
        // M-CONSOLE-65] — a chord must not fire a reload. In the partial state
        // the first 'r' after a failure is consumed by the retry; typing any
        // other rune (or the next 'r') continues to edit the query as normal.
        if ($this->isRetryKey($msg)) {
            return $this->error !== null ? $this->retrySearch() : $this->retryHole();
        }
        if ($msg->type === KeyType::Enter) {
            $card = $this->grid->cursorCard();

            return $card !== null
                ? [$this, Cmd::send(new OpenDetailMsg($card->id, $card->title))]
                : [$this, null];
        }
        if ($msg->type === KeyType::Backspace) {
            // Grapheme delete [review console__screens-031]: mb_substr drops a
            // CODEPOINT, so one press on 👨‍💻 left 👨‍ (a man, a dangling ZWJ) and
            // on e\u{0301} left a bare combining mark. DisplayCells::backspace
            // removes one visible cluster HERE only — the shell group's FilterBar
            // and SyncPlayModal boxes keep the codepoint mb_substr rule with an
            // explicit 'UTF-8' [review console__shell-035]; this search box is
            // the one surface that clusters, because it is where ZWJ emoji are
            // typed.
            return $this->searchText === ''
                ? [$this, null]
                : $this->editSearch(DisplayCells::backspace($this->searchText));
        }
        // Modifier-free typing only [review console__tuispec, M-CONSOLE-65]:
        // ctrl/alt combos carry commands, not text.
        if ($msg->type === KeyType::Space && !$msg->ctrl && !$msg->alt) {
            return $this->editSearch($this->searchText . ' ');
        }
        if ($msg->type === KeyType::Char && $msg->rune !== '' && !$msg->ctrl && !$msg->alt) {
            return $this->editSearch($this->searchText . $msg->rune);
        }

        // Arrow / paging keys move the result grid.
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
     * Keys while filtering: Tab/Shift+Tab cycle SEARCH → SORT → ORDER →
     * [GENRE] → TYPE → MATCH → exit; ←→/Space/Enter change the focused control
     * (FilterBar's own handleKey for its fields, the screen's chip cycle for
     * TYPE/MATCH — the chip path is what finally gives MediaQuery::$match a
     * live producer [phlix-console-once-059]); 'c' clears every facet keeping
     * the text; Escape leaves filter mode with results and filters intact.
     *
     * @return array{self, ?\Closure}
     */
    private function handleFilterKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            $next = clone $this;
            $next->filtering = false;
            $next->chipField = self::CHIP_NONE;
            $next->bar = $next->bar->focusSearch();

            return [$next, null];
        }
        if ($msg->type === KeyType::Tab && !$msg->ctrl && !$msg->alt) {
            return $msg->shift ? $this->cyclePrev() : $this->cycleNext();
        }
        if ($this->chipField === self::CHIP_TYPE) {
            return $this->handleChipKey($msg, self::TYPE_CYCLE, 'type');
        }
        if ($this->chipField === self::CHIP_MATCH) {
            return $this->handleChipKey($msg, self::MATCH_CYCLE, 'match');
        }
        if ($this->bar->active !== 0) {
            // A FilterBar facet field has focus. 'c' clears everything (the
            // LibraryScreen idiom); the bar handles its own keys; a refetch
            // fires only when something actually changed.
            if ($msg->type === KeyType::Char && $msg->rune === 'c' && !$msg->ctrl && !$msg->alt) {
                return $this->clearFacets();
            }

            $bar = $this->bar->handleKey($msg);
            if ($bar === $this->bar) {
                return [$this, null];
            }
            $next = clone $this;
            $next->bar = $bar;

            return $next->applySearch();
        }

        return $this->handleStandardKey($msg);
    }

    /**
     * ←→ (and Space/Enter) cycle a chip through its value list. Applying a
     * chip change refetches immediately — facets do not debounce.
     *
     * @param non-empty-list<string|null> $cycle
     *
     * @return array{self, ?\Closure}
     */
    private function handleChipKey(KeyMsg $msg, array $cycle, string $field): array
    {
        $delta = match ($msg->type) {
            KeyType::Right, KeyType::Space, KeyType::Enter => 1,
            KeyType::Left => -1,
            default => 0,
        };

        if ($delta === 0) {
            return [$this, null];
        }

        $current = $field === 'type' ? $this->type : $this->match;
        $index = array_search($current, $cycle, true);
        $value = $cycle[($index + $delta + count($cycle)) % count($cycle)];

        $next = clone $this;
        if ($field === 'type') {
            $next->type = (string) $value;
        } else {
            $next->match = $value;
        }

        return $next->applySearch();
    }

    /** @return array{self, ?\Closure} */
    private function cycleNext(): array
    {
        $next = clone $this;

        if ($next->chipField === self::CHIP_NONE) {
            $bar = $next->bar->next();
            if ($bar->active === 0 && $next->bar->active !== 0) {
                // Wrapped past the bar's tail → the TYPE chip. Facets arrive
                // lazily here — the only Tab that ever fetches.
                $next->bar = $bar;
                $next->chipField = self::CHIP_TYPE;

                if (!$this->facetsFetched) {
                    $next->facetsFetched = true;

                    return [$next, $next->fetchFacets()];
                }

                return [$next, null];
            }
            $next->bar = $bar;

            return [$next, null];
        }

        if ($next->chipField === self::CHIP_TYPE) {
            $next->chipField = self::CHIP_MATCH;

            return [$next, null];
        }

        // MATCH → back to search focus, leaving filter mode.
        $next->chipField = self::CHIP_NONE;
        $next->filtering = false;
        $next->bar = $next->bar->focusSearch();

        return [$next, null];
    }

    /** @return array{self, ?\Closure} */
    private function cyclePrev(): array
    {
        $next = clone $this;

        if ($next->chipField === self::CHIP_MATCH) {
            $next->chipField = self::CHIP_TYPE;

            return [$next, null];
        }
        if ($next->chipField === self::CHIP_TYPE) {
            // Step back off the chips onto the bar's last real field.
            $next->chipField = self::CHIP_NONE;
            $next->bar = $next->bar->focusSearch()->prev();

            return [$next, null];
        }

        $next->bar = $next->bar->prev();

        return [$next, null];
    }

    /** @return array{self, ?\Closure} */
    private function clearFacets(): array
    {
        $next = clone $this;
        $next->bar = new FilterBar(
            search: $this->searchText,
            sort: null,
            order: null,
            active: $this->bar->active,
            genres: [],
            availableGenres: $this->bar->availableGenres,
            genreCursor: 0,
        );
        $next->type = '';
        $next->match = null;

        return $next->applySearch();
    }

    /**
     * Edit the query text and (re)arm the debounce timer.
     *
     * @return array{self, ?\Closure}
     */
    private function editSearch(string $text): array
    {
        $next = clone $this;
        $next->searchText = $text;
        $next->searchSeq = $this->searchSeq + 1;
        // The bar mirrors the text (its own edit path stays unused — the
        // screen owns grapheme-safe deletion [review console__screens-031]).
        $next->bar = new FilterBar(
            search: $text,
            sort: $this->bar->sort,
            order: $this->bar->order,
            active: $this->bar->active,
            genres: $this->bar->genres,
            availableGenres: $this->bar->availableGenres,
            genreCursor: $this->bar->genreCursor,
        );
        $generation = $next->searchSeq;

        return [$next, Cmd::tick(self::SEARCH_DEBOUNCE, static fn (): Msg => new SearchDebouncedMsg($generation))];
    }

    /**
     * Apply the debounced query: rebuild it, reset the grid, refetch.
     *
     * @return array{self, ?\Closure}
     */
    private function applySearch(): array
    {
        $next = clone $this;
        // One builder for both legs [phlix-console-once-029]: text plus the
        // composed bar's sort/order/genres and the two chips' types/match.
        $next->query = $next->buildQuery();

        // [phlix-console-screens-051] A keystroke burst that ends where it began
        // (type 'x', backspace) settles on the query that is ALREADY applied, and
        // the wipe below is pure churn for it: the generation bump plus the digest
        // drop leave the next keep-set empty, so releaseAllExcept() unregisters
        // every live poster and the identical refetch repaints them a round-trip
        // later — the flicker cadence and loader turnover finding -053 measured.
        // Release only when the settled query changed. `hasSearched` pins that a
        // result set for this query is actually on screen (the empty-box leg never
        // sets it, so clearing still runs), and a failed search still re-runs so a
        // keystroke keeps its power to escape the error frame [review
        // console__enduser, M18].
        if ($this->hasSearched && $this->error === null && $next->query->cacheKey() === $this->query->cacheKey()) {
            // $next (not $this) rides out: the chip/facet callers reached here
            // through a clone whose bar/type/match changed without changing the
            // query (a genre-cursor nudge) — that paint must survive the skip.
            return [$next, null];
        }

        // A fresh query is a fresh result set: drop the previous set's scored
        // titles so the memo can never grow across searches (keyed by query,
        // the stale entries would only ever be dead weight)
        // [review console__screens-020].
        $next->titleStyles = [];
        $next->grid = $this->grid->withReset(0);
        $next->loaded = false;
        $next->loading = true;
        $next->error = null;
        // Bump the generation so in-flight replies to the old query are refused
        // [review console__screens-019], and drop the digest map with the grid
        // it described — a surviving entry pins superseded placements into the
        // keep-set and starves the release [phlix-console-screens-026].
        $next->sweep = $this->sweep->nextGeneration()->withoutAllDigests()->withRetryDispatched();

        if ($this->searchText === '') {
            // Cleared the box → back to the prompt, no fetch. The dedup window
            // rides superseded with the query it belonged to: the empty grid
            // cannot move and the next search reseeds it through the planner's
            // fresh-window law before anything reads it again.
            $next->hasSearched = false;
            $next->partialError = null;

            return [$next, null];
        }

        $next->hasSearched = true;
        // The planner seeds [0, first-window], its rewind target, and clears
        // any parked retry exactly as the hand-rolled protocol did.
        $next->sweep = $next->sweep->withFreshWindow($next->grid);
        $next->partialError = null;

        // IMPORTANT: fetchRange must be called on $next (not $this) so the
        // closure captures $next's generation (the incremented value), not
        // $this->sweep's which is still the old one. When the fetch completes
        // and onRange runs, it receives the correct generation to match $next.
        return [$next, $next->fetchRange(0, GridSweep::windowEnd($next->grid))];
    }

    // ---- data ----------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function afterGridChange(PosterGrid $grid): array
    {
        // Release image layer entries that are no longer in the visible window.
        // The keep-set is the loaded cards inside the overscan window (the
        // planner's keepSet — skeleton cells hold no art and pin nothing).
        $this->posters->releaseAllExcept($this->sweep->keepSet($grid));

        // Paged-grid eviction [phlix-console-client__screens::S-screens-003]:
        // prune the item map and its digest twin to the overscan window before
        // the sweep records the new dispatch, so paging a long result set keeps
        // both maps bounded to the live region.
        [$sweep, $grid] = $this->sweep->evictOutsideWindow($grid);

        // The dedup fetch, the poster fill, and the batch live in the planner.
        // Its window law remembers where to rewind if THIS dispatch fails: the
        // window requested immediately before the advance [review
        // console__screens-019].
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
        // the planner drops it so it cannot join the keep-set ahead of the new
        // load [phlix-console-screens-026]. And data that lands cancels the
        // retry park: the window is on screen, nothing awaits 'r'
        // [review console__screens-019].
        $next->sweep = $this->sweep->withoutDigests(array_keys($cards))->withRetryDispatched();
        $next->grid = $grid;
        $next->loaded = true;
        $next->loading = false;
        // [CONSOLIDATED M18] data arriving is the definition of "the error is
        // no longer current" — search/filter refetches escape the frame too.
        $next->error = null;
        $next->partialError = null;

        return [$next, $next->loadVisiblePosters($grid)];
    }

    /**
     * A fetch failed. Before the first page lands the whole frame is the error;
     * afterwards the grid stays live and the failure surfaces as the
     * partial-error state — with the dedup window REWOUND so the hole is
     * refetchable by scrolling, and its exact window remembered for 'r'
     * [review console__screens-019].
     *
     * @return array{self, ?\Closure}
     */
    private function onFailed(LibraryFailedMsg $msg): array
    {
        if (!$this->loaded) {
            return [$this->withError($msg->reason), null];
        }

        $next = clone $this;
        $next->partialError = $msg->reason;

        // Only a failure that names the window this screen actually requested
        // may park it: the planner's rewind law falls the dedup window back to
        // what was on screen and remembers the hole for 'r' — a stale or
        // foreign window must leave the dedup state untouched [review
        // console__screens-019].
        if ($msg->window !== null && $msg->window === $this->sweep->requestedRange()) {
            $next->sweep = $this->sweep->rewoundAfterFailure();
        }

        return [$next, null];
    }

    /**
     * True when a key press is the bare retry rune ('r'/'R', no modifiers) AND
     * a failure is currently actionable: the whole-frame error, or the partial
     * state with a queued window [review console__screens-019].
     */
    private function isRetryKey(KeyMsg $msg): bool
    {
        return $msg->type === KeyType::Char
            && !$msg->ctrl
            && !$msg->alt
            && ($msg->rune === 'r' || $msg->rune === 'R')
            && ($this->error !== null || ($this->partialError !== null && $this->sweep->retryWindow() !== null));
    }

    /**
     * 'r' on the whole-frame error: re-issue the current query's first window
     * (the typed text is untouched, so the user can also just edit and retype).
     *
     * @return array{self, ?\Closure}
     */
    private function retrySearch(): array
    {
        $next = clone $this;
        $next->error = null;
        $next->loading = true;

        if (!$next->hasSearched || $next->searchText === '') {
            return [$next, null];
        }

        // Re-seed the first window through the planner — in the whole-frame
        // error state the rewind target already names this same window, so the
        // fresh-window law parks nothing new; the retry rides the plain dedup.
        $next->sweep = $this->sweep->withFreshWindow($next->grid);

        return [$next, $next->fetchRange(0, GridSweep::windowEnd($next->grid))];
    }

    /**
     * 'r' in the partial-error state: refetch exactly the window that failed,
     * re-advancing the dedup range over it while the retry is in flight. The
     * disclosure clears at dispatch; a repeat failure re-paints it.
     *
     * @return array{self, ?\Closure}
     */
    private function retryHole(): array
    {
        $retry = $this->sweep->retryWindow();
        if ($retry === null) {
            return [$this, null];
        }

        [$start, $end] = $retry;
        $next = clone $this;
        $next->partialError = null;
        // Re-dispatching the parked window advances the dedup range back over
        // it and retires the park while the retry is in flight [review
        // console__screens-019].
        $next->sweep = $this->sweep->withWindow($start, $end)->withRetryDispatched();

        return [$next, $next->fetchRange($start, $end)];
    }

    private function onPoster(int $index, string $ansi, ?int $imageId = null, ?string $digest = null): self
    {
        $card = $this->grid->item($index);
        if ($card === null) {
            return $this;
        }

        $newCard = $this->acceptPoster($card, $ansi, $imageId);

        $next = clone $this;
        // Keyed write through the planner, never a spread rebuild: the spread
        // renumbered the integer keys, so a sparse card index (e.g. 20) landed
        // at the wrong position and its live art was dropped from the keep-set
        // on the next scroll [phlix-console-screens-027]. A null digest is
        // the planner's skip.
        $next->sweep = $this->sweep->recordDigest($index, $digest);
        $next->grid = $this->grid->withItem($index, $newCard);

        return $next;
    }

    private function fetchRange(int $start, int $end): \Closure
    {
        $generation = $this->sweep->generation();

        // The rich leg [phlix-console-once-029]: a first-page fetch with facets
        // clear runs the server's fulltext /media/search — relevance-ranked and
        // library-wide in its own right. With any facet applied, or deeper into
        // the grid, the browse endpoint carries the full MediaQuery instead
        // (its /media/search wire reads only q and limit).
        if ($start === 0 && $this->searchText !== '' && !$this->facetsActive()) {
            return Cmd::promise(fn () => $this->media->api()->mediaSearch($this->searchText, self::PAGE_LIMIT)->then(
                static fn (MediaPage $page): Msg => new MediaRangeLoadedMsg(new MediaRange($page->items, $page->total), $generation),
                static fn (\Throwable $e): Msg => self::expiredOr($e, new LibraryFailedMsg(Lang::t('search.run_failed'), $generation, [$start, $end])),
            ));
        }

        return Cmd::promise(fn () => $this->media->ensureRange($this->query, $start, $end)->then(
            static fn (MediaRange $range): Msg => new MediaRangeLoadedMsg($range, $generation),
            // The failure carries its generation and window so the screen can
            // refuse a superseded one and rewind the right hole
            // [review console__screens-019].
            static fn (\Throwable $e): Msg => self::expiredOr($e, new LibraryFailedMsg(Lang::t('search.run_failed'), $generation, [$start, $end])),
        ));
    }

    /**
     * The one query builder for the search screen: free text, the shared
     * browse defaults, and every facet the composed bar and the chips carry
     * [phlix-console-once-029]. MediaQuery::$match finally has a producer
     * [phlix-console-once-059].
     */
    private function buildQuery(): MediaQuery
    {
        return new MediaQuery(
            search: $this->searchText !== '' ? $this->searchText : null,
            topLevel: true,
            sort: $this->bar->sort,
            order: $this->bar->order,
            genres: $this->bar->genres,
            types: $this->type !== '' ? [$this->type] : [],
            match: $this->match,
            limit: self::PAGE_LIMIT,
        );
    }

    /** Is any facet (bar field or chip) currently applied? */
    private function facetsActive(): bool
    {
        return $this->bar->sort !== null
            || $this->bar->order !== null
            || $this->bar->genres !== []
            || $this->type !== ''
            || $this->match !== null;
    }

    /**
     * Lazily fetch the genre facets for the bar — the LibraryScreen protocol,
     * tagged to the current generation, failing quietly (an empty genre field
     * is the honest degraded state, not a crash).
     */
    private function fetchFacets(): \Closure
    {
        $generation = $this->sweep->generation();

        return Cmd::promise(fn () => $this->media->api()->facets('')->then(
            static fn (array $facets): Msg => new FacetsLoadedMsg($facets, $generation),
            static fn (\Throwable $e): ?Msg => null,
        ));
    }

    /** @param array{genres?: list<string>} $facets */
    private function withFacets(array $facets): self
    {
        $next = clone $this;
        $next->bar = $this->bar->withGenres($facets['genres'] ?? []);

        return $next;
    }

    /**
     * The filter line: the shared bar (its own rendering law: budget cols-2
     * inside the cols-4 panel) plus the two screen-level chips, the focused
     * one reverse-video exactly as FilterBar marks its own active segment.
     */
    private function filterLine(): string
    {
        $typeChip = Lang::t('filter.type_label')
            . Lang::t($this->type === '' ? 'filter.type_all' : 'filter.type_' . $this->type);
        $matchChip = Lang::t('filter.match_label')
            . Lang::t($this->match === null ? 'filter.match_all' : 'filter.match_' . $this->match);

        if ($this->chipField === self::CHIP_TYPE) {
            $typeChip = Style::new()->reverse()->bold()->render($typeChip);
        }
        if ($this->chipField === self::CHIP_MATCH) {
            $matchChip = Style::new()->reverse()->bold()->render($matchChip);
        }

        return $this->bar->render($this->cols - 2) . '    ' . $typeChip . '    ' . $matchChip;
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

        // The seam's fill loop and the batching live in the planner; a cell
        // whose URL demurs keeps its skeleton (null -> skipped).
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
                    static fn (\Phlix\Console\Media\PosterLoadResult $result): Msg => new GridPosterLoadedMsg(
                        $index,
                        $result->marker,
                        $generation,
                        $result->imageId,
                        $result->digest,
                    ),
                    static fn (\Throwable $e): ?Msg => null,
                ));
            },
        );
    }

    /**
     * Build the grid cards for a page of results, fuzzy-highlighting the matched
     * characters of each title against the query that produced them (so the user
     * sees *why* a result matched). The plain title is kept for identity/sort.
     *
     * @param array<int, \Phlix\Console\Api\Dto\MediaItem> $items
     * @return array<int, \SugarCraft\Gallery\PosterCard>
     */
    private function cards(array $items): array
    {
        $query = (string) $this->query->search;

        $cards = [];
        foreach ($items as $index => $item) {
            $card = PosterCardFactory::fromMediaItem($item);

            $styled = $this->styledTitle($query, $card);
            if ($styled !== null) {
                $card = $card->withStyledTitle($styled);
            }

            $cards[$index] = $card;
        }

        return $cards;
    }

    /**
     * The bolded-highlight title for one card under the current query, scored at
     * most once per (query, id): the memo answers a re-landed window without
     * touching the matcher, which is the whole cost of a fetch burst
     * [review console__screens-020]. Null means the title carries no highlight
     * (the matcher found no alignment, or the cached answer was "plain").
     */
    private function styledTitle(string $query, PosterCard $card): ?string
    {
        $key = $query . "\x00" . $card->id;
        if (array_key_exists($key, $this->titleStyles)) {
            $cached = $this->titleStyles[$key];

            return $cached === false ? null : $cached;
        }

        $match = $this->matcher->match($query, $card->title);
        if ($match === null || $match->isEmpty()) {
            $this->titleStyles[$key] = false;

            return null;
        }

        $styled = $this->highlighter->highlight(
            $match,
            static fn (string $matched): string => Style::new()->bold()->render($matched),
        );
        $this->titleStyles[$key] = $styled;

        return $styled;
    }

    /** @return array{self, ?\Closure} */
    private function onResize(int $cols, int $rows): array
    {
        $grid = $this->grid->withViewport(GridSweep::fitCols($cols), GridSweep::fitRows($rows));

        $next = clone $this;
        $next->cols = $cols;
        $next->rows = $rows;
        $next->grid = $grid;

        return $next->hasSearched ? $next->afterGridChange($grid) : [$next, null];
    }


    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('search.title');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function searchText(): string
    {
        return $this->searchText;
    }

    public function hasSearched(): bool
    {
        return $this->hasSearched;
    }

    /**
     * True exactly while the screen shows its "Searching…" shimmer body — i.e.
     * a query has been issued and its first page is still in flight. The initial
     * "type to search" prompt is NOT a loading state.
     */
    public function isLoading(): bool
    {
        return $this->hasSearched && !$this->loaded && $this->error === null;
    }

    public function grid(): PosterGrid
    {
        return $this->grid;
    }

    public function query(): MediaQuery
    {
        return $this->query;
    }


    /** The partial-error disclosure reason, or null while no scroll page has failed. */
    public function partialError(): ?string
    {
        return $this->partialError;
    }

    /**
     * The failed scroll window awaiting an 'r' retry (its dedup range was
     * rewound, so scrolling toward it also refetches) [review console__screens-019].
     *
     * @return array{0:int,1:int}|null
     */
    public function retryWindow(): ?array
    {
        return $this->sweep->retryWindow();
    }

    /**
     * The last absolute window requested (the dedup range) — pinned by the
     * hole-after-failure regression tests [review console__screens-019].
     *
     * @return array{0:int,1:int}
     */
    public function requestedRange(): array
    {
        return $this->sweep->requestedRange();
    }

    /** The composed filter instrument [phlix-console-once-029] */
    public function filterBar(): FilterBar
    {
        return $this->bar;
    }

    /** The TYPE chip's current value ('' = no type filter) */
    public function typeValue(): string
    {
        return $this->type;
    }

    /** The MATCH chip's current value (null = no metadata filter) */
    public function matchValue(): ?string
    {
        return $this->match;
    }

    public function isFiltering(): bool
    {
        return $this->filtering;
    }
}
