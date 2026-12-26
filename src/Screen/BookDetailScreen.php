<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\Book;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterLoadResult;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\BookDetailPosterLoadedMsg;
use Phlix\Console\Msg\BookFailedMsg;
use Phlix\Console\Msg\BookLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Store\BooksStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Layout;
use SugarCraft\Style\Style;

/**
 * A single book's detail: a hero cover beside a metadata column (title,
 * `by <author>`, the uppercased format) and a download area.
 *
 * There is no in-terminal reader (§6.9), so the screen surfaces the book's
 * signed `download_url` as copyable text with a hint to open it in a browser or
 * e-reader, and — when the detail mints one — the signed `read_url` as a second
 * copyable open-in-browser action alongside it (§6.9 in-browser read). The full
 * {@see Book} (with its signed cover/download/read URLs) is
 * fetched via {@see BooksStore::book()}; the cover renders asynchronously so the
 * screen appears instantly with a dim placeholder.
 *
 * Stable collaborators are readonly; mutable view state is private and copied via
 * clone-mutate (the established screen idiom). A leaf screen: there is nothing to
 * play, so `p`/Enter do nothing special.
 */
final class BookDetailScreen implements Breadcrumbed, Loadable, Shimmering, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use LoadState;
    use ShimmeringScreen;
    use PosterFetchPolicy;
    use ResolvesUrls;
    use TranslatesAuthErrors;

    private const HERO_WIDTH = 26;
    private const HERO_HEIGHT = 16;
    private const COL_GAP = 3;

    private ?Book $book = null;
    private bool $loaded = false;
    private ?string $heroAnsi = null;
    /** The hero's image-layer window digest (overlay mode), carried by the poster message, for release. */
    private ?string $heroDigest = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly BooksStore $books,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private readonly string $id,
        private readonly string $title,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchBook();
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            $next = clone $this;
            $next->cols = $msg->cols;
            $next->rows = $msg->rows;

            return [$next, null];
        }
        if ($msg instanceof KeyMsg) {
            if ($msg->type === KeyType::Escape) {
                // The hero is this screen's only placement; retire it on leave
                // (targeted release — a stale digest maps to nothing, safe no-op).
                if ($this->heroDigest !== null) {
                    $this->posters->release($this->heroDigest);
                }

                return [$this, Cmd::send(new NavigateBackMsg())];
            }

            return [$this, null];
        }
        if ($msg instanceof BookLoadedMsg) {
            return $this->onLoaded($msg->book);
        }
        if ($msg instanceof BookDetailPosterLoadedMsg) {
            // Drop a cover that resolved for a different screen: fetchHero
            // stamps the requested book id onto the carrier
            // [review console-msg-001], same law as DetailScreen's hero arm.
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            return [$this->withHero($msg->marker, $msg->digest), null];
        }
        if ($msg instanceof BookFailedMsg) {
            return [$this->withError($msg->reason), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->error !== null) {
            return Chrome::frame($this->headerTitle(), "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()), Lang::t('book_detail.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
        }
        if (!$this->loaded || $this->book === null) {
            return Chrome::frame($this->headerTitle(), "\n  " . Lang::t('detail.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme()), Lang::t('book_detail.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $hero = $this->heroAnsi ?? $this->heroPlaceholder();
        $column = $this->metadataColumn($this->book);
        $body = Layout::joinHorizontalWithSpacing(0.0, self::COL_GAP, $hero, $column);

        return Chrome::frame($this->headerTitle(), $body, Lang::t('book_detail.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- data ----------------------------------------------------------

    private function fetchBook(): \Closure
    {
        return Cmd::promise(fn () => $this->books->book($this->id)->then(
            static fn (Book $book): Msg => new BookLoadedMsg($book),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new BookFailedMsg(Lang::t('book_detail.load_failed'))),
        ));
    }

    /** @return array{self, ?\Closure} */
    private function onLoaded(Book $book): array
    {
        $next = clone $this;
        $next->book = $book;
        $next->loaded = true;
        $next->loading = false;

        // Load the hero cover (if the detail minted a signed one). The raw URL
        // rides to fetchHero, which applies the scheme gate before the promise.
        $cmd = ($book->coverUrl !== null && $book->coverUrl !== '') ? $next->fetchHero($book->coverUrl) : null;

        return [$next, $cmd];
    }

    private function fetchHero(string $url): ?\Closure
    {
        // Poster-url-resolution law [phlix-console-client__screens::S-screens-013]:
        // resolve → scheme-check BEFORE the load promise is built (the
        // discovery-time shape DetailScreen and BooksScreen run), so a
        // malformed or non-http(s) cover never reaches a fetch closure — it
        // keeps the placeholder with no loader round-trip.
        $fetchable = $this->fetchableUrl($url);
        if ($fetchable === null) {
            return null;
        }

        $id = $this->id;

        return Cmd::promise(fn () => $this->posters->load($fetchable, self::HERO_WIDTH, self::HERO_HEIGHT)->then(
            // Stamp the requested id at the request boundary [review console-msg-001].
            static fn (PosterLoadResult $result): Msg => new BookDetailPosterLoadedMsg($id, $result->marker, $result->imageId, $result->digest),
            static fn (\Throwable $e): ?Msg => null, // a broken cover keeps the placeholder
        ));
    }

    // ---- rendering -----------------------------------------------------

    private function metadataColumn(Book $book): string
    {
        $width = $this->columnWidth();
        $accent = Style::new()->bold();

        $lines = [$accent->render(Width::truncate($book->title, $width))];
        if ($book->author !== null && $book->author !== '') {
            $lines[] = Width::truncate(Lang::t('book_detail.by_prefix') . $book->author, $width);
        }
        if ($book->format !== null && $book->format !== '') {
            $lines[] = Width::truncate(strtoupper($book->format), $width);
        }

        $lines[] = '';
        if ($book->downloadUrl !== null && $book->downloadUrl !== '') {
            $lines[] = Width::truncate(Lang::t('book_detail.download_hint'), $width);
            // WRAP the (long, signed) URL across column lines rather than
            // truncating it — a cut-off URL is useless, and this is the only way
            // to fetch the book. Wrapping in the column (beside the hero) adds no
            // extra body height, so it stays within the frame's content region.
            foreach (explode("\n", Width::wrap($this->resolveUrl($book->downloadUrl), $width)) as $urlLine) {
                $lines[] = $urlLine;
            }
        } else {
            $lines[] = Width::truncate(Lang::t('book_detail.no_download'), $width);
        }
        if ($book->readUrl !== null && $book->readUrl !== '') {
            // The detail also mints a signed in-browser read URL [review
            // console-once-065]: still no in-terminal reader (§6.9), so offer
            // the read with the same open-in-browser copyable-text idiom as
            // the download, wrapped for the same reason (a cut-off signed URL
            // is useless).
            $lines[] = '';
            $lines[] = Width::truncate(Lang::t('books.read_hint'), $width);
            foreach (explode("\n", Width::wrap($this->resolveUrl($book->readUrl), $width)) as $urlLine) {
                $lines[] = $urlLine;
            }
        }

        return implode("\n", $lines);
    }

    /** A dim placeholder block the exact size of the hero, shown until it loads. */
    private function heroPlaceholder(): string
    {
        $dim = Style::new()->faint();
        $row = $dim->render(str_repeat('░', self::HERO_WIDTH));

        return implode("\n", array_fill(0, self::HERO_HEIGHT, $row));
    }

    private function columnWidth(): int
    {
        return max(20, $this->cols - 4 - self::HERO_WIDTH - self::COL_GAP);
    }

    private function headerTitle(): string
    {
        return $this->book->title ?? $this->title;
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    private function withHero(string $ansi, ?string $digest = null): self
    {
        $next = clone $this;
        $next->heroAnsi = $ansi;
        $next->heroDigest = $digest;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return $this->headerTitle();
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    public function book(): ?Book
    {
        return $this->book;
    }


    public function hasHero(): bool
    {
        return $this->heroAnsi !== null;
    }
}
