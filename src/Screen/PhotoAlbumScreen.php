<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PhotoCardFactory;
use Phlix\Console\Media\PosterLoadResult;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenPhotoMsg;
use Phlix\Console\Ui\Chrome;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;

/**
 * One photo album's thumbnail grid: a 2-D virtualized {@see PosterGrid} over the
 * album's photos. ↑↓←→ move, PgUp/PgDn page, Home/End jump, Esc returns.
 *
 * The album carries its photos in memory (each with a signed `thumbnail_url`),
 * so there is NO data fetch at all — but the cards are still built LAZILY, one
 * window at a time [phlix-console-screens-021]: the constructor constructs the
 * factory exactly for the initial window and every move outside the built
 * window builds the covering one, so first paint costs the same for a 500-photo
 * album as for a 50-photo one and the grid's sparse map is honoured rather than
 * defeated by a full pre-splice.
 * Each card's thumbnail is KNOWN UPFRONT (built in as `posterUrl`), so the grid
 * loads visible thumbnails DIRECTLY (no per-card detail fetch); a photo with no
 * thumbnail keeps its placeholder. Thumbnail loading is strictly best-effort:
 * any fetch/render failure leaves the placeholder, never crashing.
 *
 * Enter opens the fullscreen photo viewer at the cursor's photo — it emits an
 * {@see OpenPhotoMsg} carrying the whole album + the cursor index, which the App
 * turns into a pushed {@see PhotoViewerScreen}. A no-op when the album is empty.
 *
 * Stable collaborators are readonly; mutable view state is private and copied via
 * clone-mutate (the established screen idiom).
 */
final class PhotoAlbumScreen implements Teardownable, Breadcrumbed, Themed
{
    use PosterAccept;
    use ReleasesSweepArt;
    use SubscriptionCapable;
    use ThemedScreen;
    use PosterFetchPolicy;
    use ResolvesUrls;

    private PosterGrid $grid;
    /** The sweep/ownership protocol state: digests [phlix-console-screens-012]. */
    private GridSweep $sweep;
    /**
     * The keep-set the last releaseAllExcept() sweep released against
     * [phlix-console-screens-051]. Only the active screen places images, so an
     * unchanged keep-set means the tracked set has only grown by digests this
     * sweep already keeps — repeating the release is pure loader turnover.
     *
     * @var ?list<string>
     */
    private ?array $lastKeepSet = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly PhotoAlbum $album,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        $grid = GridSweep::newGrid()
            ->withViewport(GridSweep::fitCols($cols), GridSweep::fitRows($rows))
            ->withReset(count($album->photos));

        // [phlix-console-screens-021] Cards are built LAZILY per visible window,
        // not wholesale: the constructor constructs the factory only for the
        // first window (the same [0, windowEnd] the paged screens fetch by) and
        // seeds the sweep's requested window to it. A 3,000-photo album pays the
        // same construction cost as a 300-photo one; scrolling builds more
        // (afterGridChange). The grid's sparse map renders the unbuilt indices
        // as skeletons on its own.
        $this->grid = $grid->withItems($this->buildCards(0, GridSweep::windowEnd($grid)));
        $this->sweep = GridSweep::start()->withFreshWindow($grid);
    }

    public function init(): ?\Closure
    {
        // No data fetch — the album carries its photos. Just load the initially
        // visible thumbnails (each card already has its signed thumbnail URL).
        return $this->loadVisibleCovers($this->grid);
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        // [phlix-console-client__screens::S-screens-041] A torn-down frame
        // drops every late message: a cover fetch in flight when teardown()
        // ran would re-splice its placement into the digest map the teardown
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
        if ($msg instanceof GridPosterLoadedMsg) {
            return [$this->onPoster($msg->index, $msg->marker, $msg->imageId, $msg->digest), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        $total = $this->grid->total();
        if ($total === 0) {
            $header = Lang::t('photo_album.no_photos');
        } else {
            $header = Lang::t($total === 1 ? 'photo_album.count_line_one' : 'photo_album.count_line_many', ['count' => $total, 'position' => $this->grid->cursorIndex() + 1]);
        }

        $body = $header . "\n\n" . $this->grid->render(true);

        return Chrome::frame($this->album->date, $body, Lang::t('photo_album.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Enter) {
            // Open the fullscreen viewer at the cursor's photo (the App pushes a
            // PhotoViewerScreen). A no-op when the album is empty.
            return $this->album->photos !== [] && $this->grid->cursorCard() !== null
                ? [$this, Cmd::send(new OpenPhotoMsg($this->album, $this->grid->cursorIndex()))]
                : [$this, null];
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
     * After the grid's cursor/viewport moved: build the cards for a window the
     * cursor has moved outside (the lazy half of [phlix-console-screens-021] —
     * the ctor seeds only the first window), then load thumbnails for the cells
     * now on screen. All photo data is already in memory, so there is NO fetch —
     * only the local card construction and the lazy thumbnail render.
     *
     * @return array{self, ?\Closure}
     */
    private function afterGridChange(PosterGrid $grid): array
    {
        // The build dedup rides the planner's window bookkeeping exactly like a
        // remote page fetch would — needsFetch/withWindow are the shared law.
        // It composes them locally rather than through sweepVisible() because
        // the "fetch" here is a synchronous splice into the grid, not a command
        // to batch: a move still inside the built window builds nothing, a move
        // outside it builds the covering overscan window.
        $sweep = $this->sweep;
        if ($sweep->needsFetch($grid)) {
            [$start, $end] = $grid->visibleRange(GridSweep::OVERSCAN);
            $grid = $grid->withItems($this->buildCards($start, $end));
            $sweep = $sweep->withWindow($start, $end);
        }

        // Release image layer entries that are no longer in the visible window.
        // The keep-set is the loaded cards inside the overscan window (the seam's
        // visibleCards — skeleton cells hold no art and pin nothing); their
        // digests come from the sweep, populated by onPoster as loads land.
        // [phlix-console-screens-051] The release runs only when the keep-set
        // changed since the last sweep: a cursor move that does not shift the
        // overscan window settles on the same digest set, and releaseAllExcept()
        // over an identical keep-set is a full unregister/re-place pass for zero
        // effect — the churn finding -053 measured. The memo lives beside the
        // sweep state so a cloned screen inherits it; $this is never mutated.
        $keep = $sweep->keepSet($grid);
        if ($keep !== $this->lastKeepSet) {
            $this->posters->releaseAllExcept($keep);
        }

        $next = clone $this;
        $next->grid = $grid;
        $next->sweep = $sweep;
        $next->lastKeepSet = $keep;

        return [$next, $next->loadVisibleCovers($grid)];
    }

    /**
     * Run the card factory over the inclusive index window [start,end], clamped
     * to the album's photos. This is the local stand-in for a paged screen's
     * range fetch: the album already holds every Photo in memory, so "fetching"
     * a window costs one PosterCard construction per index inside it and
     * nothing outside.
     *
     * @return array<int, PosterCard> absolute index → built card
     */
    private function buildCards(int $start, int $end): array
    {
        $cards = [];
        $last = min($end, count($this->album->photos) - 1);
        for ($i = max(0, $start); $i <= $last; $i++) {
            $cards[$i] = PhotoCardFactory::fromPhoto($this->album->photos[$i]);
        }

        return $cards;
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

    /**
     * Load thumbnails for the loaded, cover-less cells of the visible window
     * (widened by overscan) via the sugar-gallery seam. Each card already carries
     * its signed thumbnail as `posterUrl`, so the transport here renders it
     * DIRECTLY (no detail fetch) → {@see GridPosterLoadedMsg}. Policy stays local
     * in the fillability predicate ({@see PosterFetchPolicy}): the thumbnail must
     * resolve to an absolute http(s) URL or the cell keeps its placeholder; any
     * render failure is swallowed so the cell keeps its placeholder, never
     * crashing.
     */
    private function loadVisibleCovers(PosterGrid $grid): ?\Closure
    {
        return GridSweep::fillBatch(
            $grid,
            $this->isFillablePoster(...),
            function (int $index) use ($grid): ?\Closure {
                $card = $grid->item($index);
                $url = $card !== null ? $this->fetchablePosterUrl($card) : null;
                if ($url === null) {
                    return null; // unreachable: the seam already applied the predicate
                }

                return $this->loadCover($index, $url);
            },
        );
    }

    private function loadCover(int $index, string $thumbnailUrl): \Closure
    {
        // Tag the dispatch with the generation this screen holds at send time,
        // so the consumer can refuse a thumbnail that raced a superseded query
        // [phlix-console-screens-025] [phlix-console-msg-008].
        $generation = $this->sweep->generation();

        return Cmd::promise(fn () => $this->posters->load($thumbnailUrl, GridSweep::CARD_WIDTH, GridSweep::POSTER_HEIGHT)->then(
            static fn (PosterLoadResult $result): Msg => new GridPosterLoadedMsg(
                $index,
                $result->marker,
                $generation,
                $result->imageId,
                $result->digest
            ),
            static fn (\Throwable $e): ?Msg => null, // best-effort: a broken thumbnail keeps its skeleton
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

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return $this->album->date;
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function album(): PhotoAlbum
    {
        return $this->album;
    }

    public function grid(): PosterGrid
    {
        return $this->grid;
    }
}
