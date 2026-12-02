<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PhotoCardFactory;
use Phlix\Console\Media\PosterLoadResult;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenPhotoAlbumMsg;
use Phlix\Console\Msg\PhotoRangeLoadedMsg;
use Phlix\Console\Msg\PhotosFailedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Store\PhotoRange;
use Phlix\Console\Store\PhotosStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Gallery\PosterGrid;

/**
 * A `photo`-type library's album-cover grid: a 2-D virtualized {@see PosterGrid}
 * over the library's date-grouped albums. ↑↓←→ move, PgUp/PgDn page, Home/End
 * jump, Enter opens an album's thumbnail grid, Esc returns.
 *
 * The album list is paged via {@see PhotosStore::ensureRange()}: only the
 * visible window (plus overscan) is fetched, so even a large library scrolls
 * smoothly. Each album's cover `thumbnail_url` is KNOWN UPFRONT, so the card is
 * built WITH it as `posterUrl` and the grid loads visible covers DIRECTLY (no
 * per-card detail fetch). An album with no cover keeps its placeholder. Cover
 * loading is strictly best-effort: any fetch/render failure simply leaves the
 * placeholder, never crashing the grid.
 *
 * Stable collaborators are readonly; mutable view state is private and copied via
 * clone-mutate (the established screen idiom).
 */
final class PhotosScreen implements Breadcrumbed, Loadable, Shimmering, Themed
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
    private const OVERSCAN = 1;
    private const PAGE_LIMIT = 100;
    private const HINT = '↑↓←→  move      ⏎  open      Esc  back';
    /** Failed-load hint: names only keys the error state arms [CON-44]. */
    private const ERROR_HINT = 'r  retry      Esc  back';
    private const LOAD_MORE_FAILED = "Could not load more albums.";

    private PosterGrid $grid;
    /**
     * Sparse array of loaded albums, keyed by absolute index in the full result set.
     * @var array<int, PhotoAlbum>
     */
    private array $albums = [];
    private int $total = 0;
    private int $selected = 0;
    private bool $loaded = false;
    private ?string $error = null;
    private int $generation = 0;
    /** @var array<int, string> digest by item index, for releaseAllExcept */
    private array $digestByIndex = [];
    /** @var array{0:int,1:int} the last absolute window requested (dedups fetches) */
    private array $requestedRange;
    /**
     * @var array{0:int,1:int} the window requested before the current one —
     * the rewind target when a scroll page fails [review console__screens-020]
     */
    private array $rewindTarget = [0, 0];
    /** @var array{0:int,1:int}|null the failed scroll window awaiting an 'r' retry (null: nothing queued) */
    private ?array $retryWindow = null;
    /** @var ?string reason of a scroll-page failure shown over the loaded grid (the partial-error state) */
    private ?string $partialError = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly PhotosStore $store,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private readonly string $libraryId,
        private readonly string $name,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        $this->grid = PosterGrid::new(self::CARD_WIDTH, self::POSTER_HEIGHT, self::H_SPACING, self::V_SPACING)
            ->withViewport(self::viewportCols($cols), self::viewportRowsStatic($rows))
            ->reset(0);
        $this->requestedRange = [0, $this->initialWindowEnd()];
    }

    public function init(): \Closure
    {
        return $this->fetchRange(0, $this->initialWindowEnd());
    }

    /**
     * The first window is one full rows×cols screenful of cells plus overscan
     * [review console__screens-021]: the old rows-only estimate covered roughly
     * ONE COLUMN of a multi-column grid, so the first screen painted a sheet of
     * skeleton cells. Same formula as {@see BooksScreen::initialWindowEnd()},
     * derived from the grid's own geometry (which already knows the viewport).
     */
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
        if ($msg instanceof PhotoRangeLoadedMsg) {
            return $this->onRange($msg->range, $msg->generation);
        }
        if ($msg instanceof GridPosterLoadedMsg) {
            return [$this->onPoster($msg->index, $msg->ansi, $msg->imageId, $msg->digest), null];
        }
        if ($msg instanceof PhotosFailedMsg) {
            return $this->onFailed($msg);
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->error !== null) {
            // Whole-frame error: the hint names the armed keys and the body
            // publishes the retry arm right under the reason [review
            // console__screens-020, mirrors S-screens-10's SearchScreen].
            $body = "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n  Press r to retry.";

            return Chrome::frame($this->name, $body, self::ERROR_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        if (!$this->loaded) {
            // First-load: a full-body shimmer skeleton (animated by the App's
            // gated shimmer tick via $this->shimmerPhase) under a "Loading…" line,
            // until the album list arrives.
            $body = Lang::t('detail.loading') . "\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 2), $this->shimmerPhase(), $this->theme());

            return Chrome::frame($this->name, $body, self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $total = $this->grid->total();
        if ($total === 0) {
            $header = 'No photo albums';
        } else {
            $header = $total . ' albums   ·   ' . ($this->grid->cursorIndex() + 1) . '/' . $total;
        }

        // Partial-error state [review console__screens-020]: a failed scroll
        // page keeps the grid and rides the header line (budget cols - 4, the
        // S-screens-10 disclosure law) instead of replacing the whole body;
        // the retry note only rides along when a window is actually queued.
        if ($this->partialError !== null) {
            $note = $this->partialError . ($this->retryWindow !== null ? ' — press r to retry' : '');
            $header = Truncate::withEllipsis($header . '   ·   ' . $note, $this->cols - 4);
        }

        $body = $header . "\n\n" . $this->grid->render(true);

        return Chrome::frame($this->name, $body, self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($this->isRetryKey($msg)) {
            return $this->error !== null ? $this->retryWholeFrame() : $this->retryHole();
        }
        if ($msg->type === KeyType::Enter) {
            $album = $this->albums[$this->selected] ?? null;
            if ($album !== null) {
                return [$this, Cmd::send(new OpenPhotoAlbumMsg($album))];
            }

            // [review console__screens-021] Enter on a skeleton slot used to
            // vanish; re-issue the covering window instead. When it lands, the
            // next Enter opens (the store's flight ledger coalesces a duplicate
            // window and a cached page settles at once).
            return $this->fetchHoleWindow();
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
     * A load failure landed. Before the first page arrives there is nothing to
     * keep, so the whole body becomes the error frame; afterwards the grid
     * stays live and the failure surfaces as the partial-error state — with
     * the dedup window REWOUND so the hole is refetchable by scrolling, and
     * its exact window remembered for 'r' [review console__screens-020].
     *
     * The failure Msg is untagged (no window travels with it) and this screen
     * is its only producer, so it is taken as the current dispatch's failure.
     *
     * @return array{self, ?\Closure}
     */
    private function onFailed(PhotosFailedMsg $msg): array
    {
        if (!$this->loaded) {
            return [$this->withError($msg->reason), null];
        }

        $next = clone $this;
        $next->partialError = $msg->reason;
        $next->retryWindow = $this->requestedRange;
        $next->requestedRange = $this->rewindTarget;

        return [$next, null];
    }

    /**
     * True when a key press is the bare retry rune ('r'/'R', no modifiers —
     * chords stay inert [M-CONSOLE-65]) AND a failure is actionable: the
     * whole-frame error, or the partial state with a queued window.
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
     * 'r' on the whole-frame error: re-issue the first window from scratch.
     *
     * @return array{self, ?\Closure}
     */
    private function retryWholeFrame(): array
    {
        $next = clone $this;
        $next->error = null;
        $next->loaded = false;
        $next->partialError = null;
        $next->retryWindow = null;
        $next->rewindTarget = [0, 0];
        $next->requestedRange = [0, $this->initialWindowEnd()];

        return [$next, $this->init()];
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

        return [$next, $this->fetchRange($start, $end)];
    }

    /**
     * Enter on an unloaded slot: fetch the window around the cursor, applying
     * the same rewind bookkeeping as the scroll-driven fetch so a failure of
     * this dispatch lands in the partial-error state with its exact window
     * queued for 'r'. No-op while nothing is on grid (first load in flight,
     * whole-frame error, or an empty library — an empty grid has no unloaded
     * slot to rescue).
     *
     * @return array{self, ?\Closure}
     */
    private function fetchHoleWindow(): array
    {
        $count = max($this->total, count($this->albums));
        if (!$this->loaded || $count <= 0) {
            return [$this, null];
        }

        $start = max(0, $this->selected - $this->fetchBehind());
        $end = min($count - 1, $this->selected + $this->fetchAhead());

        $next = clone $this;
        $next->rewindTarget = [$start, $end] === $this->requestedRange
            ? $this->rewindTarget
            : $this->requestedRange;
        $next->requestedRange = [$start, $end];

        return [$next, $this->fetchRange($start, $end)];
    }

    /** @return array{self, ?\Closure} */
    private function onResize(int $cols, int $rows): array
    {
        $grid = $this->grid->withViewport(self::viewportCols($cols), self::viewportRowsStatic($rows));

        $next = clone $this;
        $next->cols = $cols;
        $next->rows = $rows;
        $next->grid = $grid;

        return $next->afterGridChange($grid);
    }

    // ---- data ----------------------------------------------------------

    /**
     * The paged album list landed: splice the page's albums in at their absolute
     * indices and load the covers for the cells now on screen.
     *
     * [review console__screens-009] Donor law from LibraryScreen::onRange: only
     * the FIRST arrival of a result set resets the grid (fresh cards, cursor at
     * top); a later page updates the total with withTotal(), which keeps the
     * cached cards and preserves the cursor, then fills ONLY the indices that
     * arrived. The old per-page `reset()` dropped the grid cursor to 0 while the
     * screen kept its own selection — desyncing pointer from highlight — and
     * rebuilt a card for every index, wiping decoded covers and re-queuing them
     * for a fresh decode. Unloaded slots need no placeholder cards: the seam
     * renders absent indices as skeleton cells (with the cursor surviving into
     * them) on its own.
     *
     * @return array{self, ?\Closure}
     */
    private function onRange(PhotoRange $range, int $generation): array
    {
        if ($generation !== $this->generation) {
            return [$this, null]; // a superseded query's result
        }

        // Splice albums in at their absolute indices.
        $next = clone $this;
        $next->albums = $this->albums;
        $cards = [];
        foreach ($range->albums as $index => $album) {
            $next->albums[$index] = $album;
            $cards[$index] = PhotoCardFactory::fromAlbum($album);
        }
        $next->total = $range->total;
        $next->loaded = true;
        $next->error = null;
        $next->partialError = null;   // data on the wire: the partial disclosure is stale
        $next->retryWindow = null;    // ...and the queued hole (refetched or refetchable by scroll)

        $count = $range->total > 0 ? $range->total : count($next->albums);

        $grid = $this->loaded ? $this->grid->withTotal($count) : $this->grid->reset($count);
        $next->grid = $grid->withItems($cards);

        // The grid cursor owns the highlight: withTotal keeps (and clamps) it,
        // reset parks it at the top. Re-anchor the selection to it so the two
        // can never disagree about which cell the pointer is on.
        $next->selected = $next->grid->cursorIndex();

        // Extend the requested window to cover what we now have loaded.
        $minIndex = $next->albums === [] ? 0 : min(array_keys($next->albums));
        $maxIndex = $next->albums === [] ? 0 : max(array_keys($next->albums));
        $next->requestedRange = [$minIndex, $maxIndex];

        return [$next, $next->loadVisibleCovers($next->grid)];
    }

    private function fetchRange(int $start, int $end): \Closure
    {
        $generation = $this->generation;

        return Cmd::promise(fn () => $this->store->ensureRange(
            $this->libraryId,
            $start,
            $end,
            self::PAGE_LIMIT,
        )->then(
            static fn (PhotoRange $range): Msg => new PhotoRangeLoadedMsg($range, $generation),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t('auth.session_expired'))
                : new PhotosFailedMsg(self::LOAD_MORE_FAILED),
        ));
    }

    /**
     * After the grid's cursor/viewport moved: load covers for the cells now on
     * screen, and if the cursor moved beyond our loaded range, fetch more albums.
     *
     * @return array{self, ?\Closure}
     */
    private function afterGridChange(PosterGrid $grid): array
    {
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

        $next = clone $this;
        $next->grid = $grid;
        $next->selected = $grid->cursorIndex();

        $cursor = $grid->cursorIndex();
        $cmds = [];

        // If cursor moved beyond our loaded window, fetch more.
        if ($cursor < $next->requestedRange[0] || $cursor > $next->requestedRange[1]) {
            $count = $next->total > 0 ? $next->total : count($next->albums);
            $fetchBehind = $this->fetchBehind();
            $fetchAhead = $this->fetchAhead();
            $fetchStart = max(0, $cursor - $fetchBehind);
            $fetchEnd = min($count - 1, $cursor + $fetchAhead);
            $cmds[] = $this->fetchRange($fetchStart, $fetchEnd);
            // The window we are replacing becomes the rewind target for the
            // next failure — unless we are only re-requesting it (the retry
            // hole's own window), in which case the old target still holds
            // [review console__screens-020, the S-screens-10 dispatch law].
            $next->rewindTarget = [$fetchStart, $fetchEnd] === $this->requestedRange
                ? $this->rewindTarget
                : $this->requestedRange;
            $next->requestedRange = [$fetchStart, $fetchEnd];
        }

        $coverCmd = $next->loadVisibleCovers($grid);

        if ($cmds === [] && $coverCmd === null) {
            return [$next, null];
        }
        if ($coverCmd === null) {
            return [$next, Cmd::batch(...$cmds)];
        }
        if ($cmds === []) {
            return [$next, $coverCmd];
        }
        $cmds[] = $coverCmd;

        return [$next, Cmd::batch(...$cmds)];
    }

    private function fetchBehind(): int
    {
        return max(0, $this->viewportRows() - 1 + self::OVERSCAN);
    }

    private function fetchAhead(): int
    {
        return max(1, $this->viewportRows() - 1 + self::OVERSCAN);
    }

    private function onPoster(int $index, string $ansi, ?int $imageId = null, ?string $digest = null): self
    {
        $card = $this->grid->item($index);
        if ($card === null) {
            return $this;
        }

        $newCard = $this->acceptPoster($card, $ansi, $imageId);

        $next = clone $this;
        $map = $this->digestByIndex;
        if ($digest !== null) {
            $map[$index] = $digest;
        }
        $next->digestByIndex = $map;

        return $next->withGrid($this->grid->withItem($index, $newCard));
    }

    /**
     * Load covers for the loaded, cover-less cells of the visible window (widened
     * by overscan) via the sugar-gallery seam. Each card already carries its
     * signed thumbnail as `posterUrl`, so the transport here renders it DIRECTLY
     * (no detail fetch) → {@see GridPosterLoadedMsg}. Policy stays local in the
     * fillability predicate ({@see PosterFetchPolicy}): the thumbnail must resolve
     * to an absolute http(s) URL or the cell keeps its placeholder; any render
     * failure is swallowed so the cell keeps its placeholder, never crashing.
     */
    private function loadVisibleCovers(PosterGrid $grid): ?\Closure
    {
        $cmds = [];
        foreach ($grid->indicesNeedingPoster(self::OVERSCAN, $this->isFillablePoster(...)) as $index) {
            $card = $grid->item($index);
            $url = $card !== null ? $this->fetchablePosterUrl($card) : null;
            if ($url === null) {
                continue; // unreachable: the seam already applied the predicate
            }
            $cmds[] = $this->loadCover($index, $url);
        }

        return $cmds === [] ? null : Cmd::batch(...$cmds);
    }

    private function loadCover(int $index, string $thumbnailUrl): \Closure
    {
        return Cmd::promise(fn () => $this->posters->load($thumbnailUrl, self::CARD_WIDTH, self::POSTER_HEIGHT)->then(
            static fn (PosterLoadResult $result): Msg => new GridPosterLoadedMsg(
                $index,
                $result->marker,
                $result->imageId,
                $result->digest
            ),
            static fn (\Throwable $e): ?Msg => null, // best-effort: a broken cover keeps its skeleton
        ));
    }

    /** Resolve a (possibly relative) URL against the server base; absolute/empty pass through. */
    // ---- immutable copies (clone-mutate) -------------------------------

    private function withGrid(PosterGrid $grid): self
    {
        $next = clone $this;
        $next->grid = $grid;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;

        return $next;
    }

    private function viewportRows(): int
    {
        return max(1, Chrome::bodyHeight($this->rows) - 2);
    }

    private static function viewportCols(int $cols): int
    {
        return max(self::CARD_WIDTH, $cols - 4);
    }

    private static function viewportRowsStatic(int $rows): int
    {
        // The content panel fills the frame; window the grid to that body height
        // less the count line + blank above it (2), so the bottom rows never clip.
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

    /** True exactly while the screen shows its first-load shimmer body. */
    public function isLoading(): bool
    {
        return !$this->loaded && $this->error === null;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    /** @return array<int, \Phlix\Console\Api\Dto\PhotoAlbum> */
    public function albums(): array
    {
        return $this->albums;
    }

    /** @return array{0:int,1:int} the dedup window currently requested */
    public function requestedRange(): array
    {
        return $this->requestedRange;
    }

    /** @return array{0:int,1:int}|null the failed scroll window awaiting 'r' */
    public function retryWindow(): ?array
    {
        return $this->retryWindow;
    }

    /** Reason of the scroll-page failure shown over the loaded grid (null: none). */
    public function partialError(): ?string
    {
        return $this->partialError;
    }
}
