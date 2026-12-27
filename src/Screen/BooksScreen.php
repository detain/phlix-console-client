<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\Book;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\BookCardFactory;
use Phlix\Console\Media\PosterLoadResult;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\BooksFailedMsg;
use Phlix\Console\Msg\BooksRangeLoadedMsg;
use Phlix\Console\Msg\GridPosterLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenBookMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Store\BooksStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;

use function React\Promise\resolve;

/**
 * A `book`-type library's grid: a 2-D virtualized {@see PosterGrid} over the
 * library's whole book count. It fetches only the visible window (plus a row of
 * overscan) via {@see BooksStore::ensureRange()} and splices books in at their
 * absolute index, so a large library scrolls smoothly. ↑↓←→ move, PgUp/PgDn
 * page, Home/End jump, Enter opens a book's detail, Esc returns.
 *
 * The one real difference from {@see LibraryScreen}: a book carries no cover URL
 * in the list shape, so each card's cover is resolved LAZILY per cell — fetch
 * the book's detail (which mints a signed `cover_url`), then render that to ANSI.
 * Cover loading is strictly best-effort: a null cover or any fetch/render
 * failure simply leaves the placeholder, never crashing the grid.
 *
 * The grid total is the library's item count, PASSED IN at construction (the
 * `/books` endpoint sends none) — any trailing gap shows as skeleton cells.
 * Stable collaborators are readonly; mutable view state is private and copied via
 * clone-mutate (the established screen idiom). Unlike LibraryScreen there is no
 * A–Z rail (books have no letter index) and no filter bar.
 */
final class BooksScreen implements Teardownable, Breadcrumbed, Loadable, Shimmering, Themed
{
    use PosterAccept;
    use ReleasesSweepArt;
    use SubscriptionCapable;
    use ThemedScreen;
    use LoadState;
    use ShimmeringScreen;
    use ResolvesUrls;
    use PosterFetchPolicy;
    use TranslatesAuthErrors;

    private const PAGE_LIMIT = 50;
    private const LOAD_MORE_FAILED = "Could not load more books.";

    private PosterGrid $grid;
    private bool $loaded = false;
    /** The sweep/ownership protocol state: window dedup, digests [phlix-console-screens-012]. */
    private GridSweep $sweep;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly BooksStore $books,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private readonly string $libraryId,
        private readonly string $name,
        private readonly int $total,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        $this->grid = GridSweep::newGrid()
            ->withViewport(GridSweep::fitCols($cols), GridSweep::fitRows($rows))
            ->withReset(max(0, $total));
        $this->sweep = GridSweep::start()->withFreshWindow($this->grid);
    }

    public function init(): \Closure
    {
        return $this->fetchRange(0, GridSweep::windowEnd($this->grid));
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        // [phlix-console-client__screens::S-screens-041] A torn-down frame
        // drops every late message: a shelf page in flight when teardown() ran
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
        if ($msg instanceof BooksRangeLoadedMsg) {
            return $this->onRange($msg->books, $msg->generation);
        }
        if ($msg instanceof GridPosterLoadedMsg) {
            return [$this->onPoster($msg->index, $msg->marker, $msg->imageId, $msg->digest), null];
        }
        if ($msg instanceof BooksFailedMsg) {
            // A failure that blocked the first load replaces the body; a transient
            // scroll-time error keeps the populated grid and surfaces a toast.
            return $this->loaded
                ? [$this, Cmd::send(ShowToastMsg::error(self::LOAD_MORE_FAILED))]
                : [$this->withError($msg->reason), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->error !== null) {
            return Chrome::frame($this->name, "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()), Lang::t('books.error_hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        if (!$this->loaded) {
            // First-load: a full-body shimmer skeleton (animated by the App's
            // gated shimmer tick via $this->shimmerPhase) under a "Loading…" line,
            // replacing the empty grid until the first window arrives.
            $body = Lang::t('detail.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows, Chrome::SKELETON_LEAD_CAPTION), $this->shimmerPhase(), $this->theme());

            return Chrome::frame($this->name, $body, Lang::t('books.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $total = $this->grid->total();
        if ($total === 0) {
            $header = Lang::t('books.none');
        } else {
            $header = Lang::t($total === 1 ? 'books.count_line_one' : 'books.count_line_many', ['count' => $total, 'position' => $this->grid->cursorIndex() + 1]);
        }

        $body = $header . "\n\n" . $this->grid->render(true);

        return Chrome::frame($this->name, $body, Lang::t('books.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($this->error !== null && $msg->type === KeyType::Char && ($msg->rune === 'r' || $msg->rune === 'R')) {
            // Failed load: 'r' is the retry the error hint publishes [CON-44].
            $next = clone $this;
            $next->error = null;
            $next->loading = true;
            $next->sweep = $this->sweep->withFreshWindow($this->grid);

            return [$next, $this->init()];
        }
        if ($msg->type === KeyType::Enter) {
            $card = $this->grid->cursorCard();

            return $card !== null
                ? [$this, Cmd::send(new OpenBookMsg($card->id, $card->title))]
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
     * After the grid's cursor/viewport moved: fetch the new visible window (if
     * not already covered) and load covers for the cells now on screen.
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
        // prune the item map and its digest twin to the overscan window before
        // the sweep records the new dispatch, so a long shelf stays bounded to
        // the live region.
        [$sweep, $grid] = $this->sweep->evictOutsideWindow($grid);

        [$sweep, $cmd] = $sweep->sweepVisible(
            $grid,
            fn (int $start, int $end): \Closure => $this->fetchRange($start, $end),
            fn (): ?\Closure => $this->loadVisibleCovers($grid),
        );

        $next = clone $this;
        $next->grid = $grid;
        $next->sweep = $sweep;

        return [$next, $cmd];
    }

    /**
     * @param array<int, Book> $books absolute index → book
     *
     * @return array{self, ?\Closure}
     */
    private function onRange(array $books, int $generation): array
    {
        if (!$this->sweep->isCurrent($generation)) {
            return [$this, null]; // a superseded window's result
        }

        $grid = $this->grid->withItems($this->cards($books));

        $next = clone $this;
        $next->grid = $grid;
        $next->loaded = true;
        $next->loading = false;

        return [$next, $next->loadVisibleCovers($grid)];
    }

    private function onPoster(int $index, string $ansi, ?int $imageId = null, ?string $digest = null): self
    {
        $card = $this->grid->item($index);
        if ($card === null) {
            return $this;
        }

        $newCard = $this->acceptPoster($card, $ansi, $imageId);

        $next = clone $this;
        $next->sweep = $this->sweep->recordDigest($index, $digest);

        return $next->withGrid($this->grid->withItem($index, $newCard));
    }

    private function fetchRange(int $start, int $end): \Closure
    {
        $generation = $this->sweep->generation();

        return Cmd::promise(fn () => $this->books->ensureRange($this->libraryId, $this->total, $start, $end, self::PAGE_LIMIT)->then(
            static fn (array $books): Msg => new BooksRangeLoadedMsg($books, $generation),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new BooksFailedMsg(Lang::t('errors.load_failed_library'))),
        ));
    }

    /**
     * Lazily load covers for the loaded, cover-less cells of the visible window
     * (widened by overscan) via the sugar-gallery seam. Every loaded cell is
     * fillable by definition — the list shape carries no cover URL, so the
     * transport here is `book(id)` detail → fetch-policy check → render
     * ({@see self::loadCover()}); the detail fetch is what lazily discovers the
     * URL. [phlix-console-screens-016] Because the URL does not exist until the
     * detail resolves, the always-true arm above only queues the DISCOVERY
     * fetch; the transport policy (resolve → http/https scheme check) runs in
     * {@see self::loadCover()} on the discovered URL before the load promise is
     * constructed — a missing, empty or non-fetchable cover never reaches the
     * loader. Any failure is swallowed so the cell keeps its placeholder.
     */
    private function loadVisibleCovers(PosterGrid $grid): ?\Closure
    {
        $everyCardIsFillable = static fn (PosterCard $card): bool => true;

        return GridSweep::fillBatch(
            $grid,
            $everyCardIsFillable,
            function (int $index) use ($grid): ?\Closure {
                $card = $grid->item($index);
                if ($card === null) {
                    return null; // unreachable: the seam only reports loaded cells
                }

                return $this->loadCover($index, $card->id);
            },
        );
    }

    private function loadCover(int $index, string $bookId): \Closure
    {
        // Tag the dispatch with the generation this screen holds at send time,
        // so the consumer can refuse a cover that raced a superseded query
        // [phlix-console-screens-025] [phlix-console-msg-008].
        $generation = $this->sweep->generation();

        return Cmd::promise(fn () => $this->books->book($bookId)->then(
            function (Book $book): PromiseInterface {
                // [phlix-console-screens-016] Detail discovery is where the
                // cover URL first exists, so this is where the transport policy
                // runs: resolve → scheme-check BEFORE the poster-load promise is
                // built, as the card-shaped screens do at queue time. No
                // cover — or a missing, empty, malformed or non-http(s) one —
                // keeps the placeholder without a loader round-trip.
                $url = $this->fetchableUrl($book->coverUrl ?? '');
                if ($url === null) {
                    return resolve(null); // nothing fetchable → keep the placeholder
                }

                return $this->posters->load($url, GridSweep::CARD_WIDTH, GridSweep::POSTER_HEIGHT);
            },
        )->then(
            static fn (?PosterLoadResult $result): ?Msg => $result !== null
                ? new GridPosterLoadedMsg($index, $result->marker, $generation, $result->imageId, $result->digest)
                : null,
            static fn (\Throwable $e): ?Msg => null, // best-effort: a broken cover keeps its skeleton
        ));
    }

    /** Resolve a (possibly relative) URL against the server base; absolute/empty pass through. */
    /**
     * @param array<int, Book> $books
     * @return array<int, PosterCard>
     */
    private function cards(array $books): array
    {
        $cards = [];
        foreach ($books as $index => $book) {
            $cards[$index] = BookCardFactory::fromBook($book);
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
}
