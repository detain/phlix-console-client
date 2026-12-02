<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterCardFactory;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\LibraryFailedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\SearchDebouncedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\DisplayCells;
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
use SugarCraft\Fuzzy\Highlighter;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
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
final class SearchScreen implements Breadcrumbed, CapturesSlash, Loadable, Shimmering, Themed, TakesModifierChords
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
    private const HINT = 'type to search      ↑↓←→  move      ⏎  open      Esc  back';

    private string $searchText = '';
    private MediaQuery $query;
    private PosterGrid $grid;
    private bool $loaded = false;
    private bool $hasSearched = false;
    private int $generation = 0;
    private int $searchSeq = 0;
    /** @var array{0:int,1:int} the last absolute window requested (dedups fetches) */
    private array $requestedRange = [0, 0];
    /**
     * @var array{0:int,1:int} the window requested before the current one —
     * the rewind target when a scroll page fails [review console__screens-019]
     */
    private array $rewindTarget = [0, 0];
    /** @var array{0:int,1:int}|null the failed scroll window awaiting an 'r' retry (null: nothing queued) */
    private ?array $retryWindow = null;
    /** @var ?string reason of a scroll-page failure shown over the loaded grid (the partial-error state) */
    private ?string $partialError = null;
    private ?string $error = null;
    /** @var list<string> */
    private array $crumbs = [];
    /** @var array<int, string> digest by item index, for releaseAllExcept */
    private array $digestByIndex = [];

    public function __construct(
        private readonly MediaStore $media,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        $this->query = new MediaQuery(topLevel: true, limit: self::PAGE_LIMIT);
        $this->grid = PosterGrid::new(self::CARD_WIDTH, self::POSTER_HEIGHT, self::H_SPACING, self::V_SPACING)
            ->withViewport(self::viewportCols($cols), self::viewportRows($rows));
    }

    public function init(): ?\Closure
    {
        return null; // nothing to fetch until the user types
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
            return $msg->seq === $this->searchSeq ? $this->applySearch() : [$this, null];
        }
        if ($msg instanceof MediaRangeLoadedMsg) {
            return $this->onRange($msg->range, $msg->generation);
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
            // A failure tagged to a superseded query must never paint over the
            // current one [review console__screens-019]; untagged producers
            // (null generation) are always treated as current.
            if ($msg->generation !== null && $msg->generation !== $this->generation) {
                return [$this, null];
            }

            return $this->onFailed($msg);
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

        if ($this->error !== null) {
            // Same law for the wire reason (capped at 160 cells upstream, still
            // wider than a 40-col panel): 2-space indent, budget cols - 6.
            // The retry arm is published right under it [review console__screens-019].
            $body = $inputLine . "\n\n  " . Truncate::withEllipsis($this->error, $this->cols - 6)
                . "\n  Press r to retry.";

            return Chrome::frame('Search', $body, self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        if (!$this->hasSearched) {
            $body = $inputLine . "\n\n  Type to search across your libraries.";

            return Chrome::frame('Search', $body, self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        if (!$this->loaded) {
            // A query is in flight: keep the live input + "Searching…" lines, but
            // show a shimmer skeleton (animated by the App's gated shimmer tick via
            // $this->shimmerPhase) where the results grid will land.
            $body = $inputLine . "\n" . 'Searching…' . "\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 2), $this->shimmerPhase(), $this->theme());

            return Chrome::frame('Search', $body, self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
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
            $note = $this->partialError . ($this->retryWindow !== null ? ' — press r to retry' : '');
            $count = Truncate::withEllipsis($count . '   ·   ' . $note, $this->cols - 4);
        }

        $body = $inputLine . "\n" . $count . "\n" . $this->grid->render(true);

        return Chrome::frame('Search', $body, self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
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
     * Edit the query text and (re)arm the debounce timer.
     *
     * @return array{self, ?\Closure}
     */
    private function editSearch(string $text): array
    {
        $next = clone $this;
        $next->searchText = $text;
        $next->searchSeq = $this->searchSeq + 1;
        $seq = $next->searchSeq;

        return [$next, Cmd::tick(self::SEARCH_DEBOUNCE, static fn (): Msg => new SearchDebouncedMsg($seq))];
    }

    /**
     * Apply the debounced query: rebuild it, reset the grid, refetch.
     *
     * @return array{self, ?\Closure}
     */
    private function applySearch(): array
    {
        $next = clone $this;
        $next->query = new MediaQuery(
            search: $this->searchText !== '' ? $this->searchText : null,
            topLevel: true,
            limit: self::PAGE_LIMIT,
        );
        $next->generation = $this->generation + 1;
        $next->grid = $this->grid->reset(0);
        $next->loaded = false;
        $next->error = null;
        // The reset grid holds none of the old cards' art, so the digest map
        // goes with it — a surviving entry pins superseded placements into
        // the keep-set and starves the release [phlix-console-screens-026].
        $next->digestByIndex = [];

        if ($this->searchText === '') {
            // Cleared the box → back to the prompt, no fetch.
            $next->hasSearched = false;
            $next->requestedRange = [0, 0];
            $next->rewindTarget = [0, 0];
            $next->retryWindow = null;
            $next->partialError = null;

            return [$next, null];
        }

        $next->hasSearched = true;
        $next->requestedRange = [0, $next->initialWindowEnd()];
        $next->rewindTarget = $next->requestedRange;
        $next->retryWindow = null;
        $next->partialError = null;

        // IMPORTANT: fetchRange must be called on $next (not $this) so the
        // closure captures $next->generation (the incremented value), not
        // $this->generation which is still 0. When the fetch completes and
        // onRange runs, it receives the correct generation to match $next.
        return [$next, $next->fetchRange(0, $next->initialWindowEnd())];
    }

    private function initialWindowEnd(): int
    {
        return max(0, $this->grid->columns() * ($this->grid->visibleRows() + self::OVERSCAN) - 1);
    }

    // ---- data ----------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function afterGridChange(PosterGrid $grid): array
    {
        [$start, $overScanEnd] = $grid->visibleRange(self::OVERSCAN);

        // Release image layer entries that are no longer in the visible window.
        // The keep-set is the loaded cards inside the overscan window (the seam's
        // visibleCards — skeleton cells hold no art and pin nothing).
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
        // Remember where to rewind if THIS dispatch fails: the window that was
        // requested immediately before the advance [review console__screens-019].
        $next->rewindTarget = $requested === $this->requestedRange ? $this->rewindTarget : $this->requestedRange;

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
        $next->partialError = null;
        $next->retryWindow = null;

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

        if ($msg->window !== null && $msg->window === $this->requestedRange) {
            $next->retryWindow = $this->requestedRange;
            $next->requestedRange = $this->rewindTarget;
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
            && ($this->error !== null || ($this->partialError !== null && $this->retryWindow !== null));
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

        if (!$next->hasSearched || $next->searchText === '') {
            return [$next, null];
        }

        $next->requestedRange = [0, $next->initialWindowEnd()];

        return [$next, $next->fetchRange(0, $next->initialWindowEnd())];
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
        if ($this->retryWindow === null) {
            return [$this, null];
        }

        [$start, $end] = $this->retryWindow;
        $next = clone $this;
        $next->partialError = null;
        $next->retryWindow = null;
        $next->requestedRange = [$start, $end];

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
        if ($digest !== null) {
            // Keyed write, never a spread rebuild: the spread renumbered the
            // integer keys, so a sparse card index (e.g. 20) landed at the
            // wrong position and its live art was dropped from the keep-set
            // on the next scroll [phlix-console-screens-027].
            $next->digestByIndex[$index] = $digest;
        }
        $next->grid = $this->grid->withItem($index, $newCard);

        return $next;
    }

    private function fetchRange(int $start, int $end): \Closure
    {
        $generation = $this->generation;

        return Cmd::promise(fn () => $this->media->ensureRange($this->query, $start, $end)->then(
            static fn (MediaRange $range): Msg => new MediaRangeLoadedMsg($range, $generation),
            // The failure carries its generation and window so the screen can
            // refuse a superseded one and rewind the right hole
            // [review console__screens-019].
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new LibraryFailedMsg('Could not run your search.', $generation, [$start, $end]),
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
                static fn (\Phlix\Console\Media\PosterLoadResult $result): Msg => new GridPosterLoadedMsg(
                    $index,
                    $result->marker,
                    $result->imageId,
                    $result->digest,
                    $generation,
                ),
                static fn (\Throwable $e): ?Msg => null,
            ));
        }

        return $cmds === [] ? null : Cmd::batch(...$cmds);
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
        $matcher = new SmithWatermanMatcher();
        $highlighter = new Highlighter();

        $cards = [];
        foreach ($items as $index => $item) {
            $card = PosterCardFactory::fromMediaItem($item);

            $match = $matcher->match($query, $card->title);
            if ($match !== null && !$match->isEmpty()) {
                $card = $card->withStyledTitle($highlighter->highlight(
                    $match,
                    static fn (string $matched): string => Style::new()->bold()->render($matched),
                ));
            }

            $cards[$index] = $card;
        }

        return $cards;
    }

    /** @return array{self, ?\Closure} */
    private function onResize(int $cols, int $rows): array
    {
        $grid = $this->grid->withViewport(self::viewportCols($cols), self::viewportRows($rows));

        $next = clone $this;
        $next->cols = $cols;
        $next->rows = $rows;
        $next->grid = $grid;

        return $next->hasSearched ? $next->afterGridChange($grid) : [$next, null];
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;

        return $next;
    }

    private static function viewportCols(int $cols): int
    {
        return max(self::CARD_WIDTH, $cols - 4);
    }

    private static function viewportRows(int $rows): int
    {
        // The content panel fills the frame; window the grid to that body height
        // less the search input line + the result-count line (2).
        return max(self::POSTER_HEIGHT + 2, Chrome::bodyHeight($rows) - 2);
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return 'Search';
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

    public function error(): ?string
    {
        return $this->error;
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
        return $this->retryWindow;
    }

    /**
     * The last absolute window requested (the dedup range) — pinned by the
     * hole-after-failure regression tests [review console__screens-019].
     *
     * @return array{0:int,1:int}
     */
    public function requestedRange(): array
    {
        return $this->requestedRange;
    }
}
