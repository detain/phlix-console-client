<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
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
use Phlix\Console\Msg\SessionExpiredMsg;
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
final class BooksScreen implements Breadcrumbed, Loadable, Shimmering, Themed
{
    use PosterAccept;
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResolvesUrls;
    use PosterFetchPolicy;

    private const CARD_WIDTH = 14;
    private const POSTER_HEIGHT = 9;
    private const H_SPACING = 2;
    private const V_SPACING = 1;
    private const PAGE_LIMIT = 50;
    private const OVERSCAN = 1;
    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_MORE_FAILED = "Could not load more books.";
    private const HINT = '↑↓←→  move      ⏎  open      Esc  back';
    /** Failed-load hint: names only keys the error state arms [CON-44]. */
    private const ERROR_HINT = 'r  retry      Esc  back';

    private PosterGrid $grid;
    private bool $loaded = false;
    private int $generation = 0;
    /** @var array<int, string> digest by item index, for releaseAllExcept */
    private array $digestByIndex = [];
    /** @var array{0:int,1:int} the last absolute window requested (dedups fetches) */
    private array $requestedRange;
    private ?string $error = null;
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
        $this->grid = PosterGrid::new(self::CARD_WIDTH, self::POSTER_HEIGHT, self::H_SPACING, self::V_SPACING)
            ->withViewport(self::viewportCols($cols), self::viewportRows($rows))
            ->reset(max(0, $total));
        $this->requestedRange = [0, $this->initialWindowEnd()];
    }

    public function init(): \Closure
    {
        return $this->fetchRange(0, $this->initialWindowEnd());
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
        if ($msg instanceof BooksRangeLoadedMsg) {
            return $this->onRange($msg->books, $msg->generation);
        }
        if ($msg instanceof GridPosterLoadedMsg) {
            return [$this->onPoster($msg->index, $msg->ansi, $msg->imageId, $msg->digest), null];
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
            return Chrome::frame($this->name, "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()), self::ERROR_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        if (!$this->loaded) {
            // First-load: a full-body shimmer skeleton (animated by the App's
            // gated shimmer tick via $this->shimmerPhase) under a "Loading…" line,
            // replacing the empty grid until the first window arrives.
            $body = Lang::t('detail.loading') . "\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 2), $this->shimmerPhase(), $this->theme());

            return Chrome::frame($this->name, $body, self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $total = $this->grid->total();
        if ($total === 0) {
            $header = 'No books';
        } else {
            $header = $total . ' books   ·   ' . ($this->grid->cursorIndex() + 1) . '/' . $total;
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
        if ($this->error !== null && $msg->type === KeyType::Char && ($msg->rune === 'r' || $msg->rune === 'R')) {
            // Failed load: 'r' is the retry the error hint publishes [CON-44].
            $next = clone $this;
            $next->error = null;
            $next->requestedRange = [0, $this->initialWindowEnd()];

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
     * not already covered) and load covers for the cells now on screen.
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

        [$start, $end] = $grid->visibleRange(self::OVERSCAN);

        $cmds = [];
        $requested = $this->requestedRange;
        if ($grid->needsFetch($requested, self::OVERSCAN)) {
            $cmds[] = $this->fetchRange($start, $end);
            $requested = [$start, $end];
        }
        $coverCmd = $this->loadVisibleCovers($grid);
        if ($coverCmd !== null) {
            $cmds[] = $coverCmd;
        }

        $next = clone $this;
        $next->grid = $grid;
        $next->requestedRange = $requested;

        return [$next, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    /**
     * @param array<int, Book> $books absolute index → book
     *
     * @return array{self, ?\Closure}
     */
    private function onRange(array $books, int $generation): array
    {
        if ($generation !== $this->generation) {
            return [$this, null]; // a superseded window's result
        }

        $grid = $this->grid->withItems($this->cards($books));

        $next = clone $this;
        $next->grid = $grid;
        $next->loaded = true;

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
        $map = $this->digestByIndex;
        if ($digest !== null) {
            $map[$index] = $digest;
        }
        $next->digestByIndex = $map;

        return $next->withGrid($this->grid->withItem($index, $newCard));
    }

    private function fetchRange(int $start, int $end): \Closure
    {
        $generation = $this->generation;

        return Cmd::promise(fn () => $this->books->ensureRange($this->libraryId, $this->total, $start, $end, self::PAGE_LIMIT)->then(
            static fn (array $books): Msg => new BooksRangeLoadedMsg($books, $generation),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new BooksFailedMsg('Could not load this library.'),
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
        $cmds = [];
        $everyCardIsFillable = static fn (PosterCard $card): bool => true;
        foreach ($grid->indicesNeedingPoster(self::OVERSCAN, $everyCardIsFillable) as $index) {
            $card = $grid->item($index);
            if ($card === null) {
                continue; // unreachable: the seam only reports loaded cells
            }
            $cmds[] = $this->loadCover($index, $card->id);
        }

        return $cmds === [] ? null : Cmd::batch(...$cmds);
    }

    private function loadCover(int $index, string $bookId): \Closure
    {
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

                return $this->posters->load($url, self::CARD_WIDTH, self::POSTER_HEIGHT);
            },
        )->then(
            static fn (?PosterLoadResult $result): ?Msg => $result !== null
                ? new GridPosterLoadedMsg($index, $result->marker, $result->imageId, $result->digest)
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
}
