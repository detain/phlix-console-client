<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Photo;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Api\Dto\PhotoExif;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterLoadResult;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\PhotoExifLoadedMsg;
use Phlix\Console\Msg\PhotoImageFailedMsg;
use Phlix\Console\Msg\PhotoImageLoadedMsg;
use Phlix\Console\Msg\PhotoSlideTickMsg;
use Phlix\Console\Msg\PhotoViewerSettleMsg;
use Phlix\Console\Store\PhotosStore;
use Phlix\Console\Ui\Chrome;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\ImageOverlay;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Layout;
use SugarCraft\Style\Style;

/**
 * The fullscreen photo viewer: the current photo's full image fills the body,
 * captioned with its name and position (`name · 3/42`), with ←/→ paging to the
 * prev/next photo (clamped at the ends), `i` toggling an EXIF side panel, and
 * `s` toggling an auto-advancing slideshow. Esc returns.
 *
 * The album carries every photo (each with a signed `full_url`), so paging and
 * the slideshow cycle CLIENT-SIDE with no extra round-trip; the image renders
 * asynchronously via {@see PosterLoader} (a dim placeholder shows meanwhile) and
 * the EXIF map is fetched lazily off the photo DETAIL ({@see PhotosStore::photo})
 * only on the panel's FIRST open and cached per photo after that
 * (phlix-console-screens-020): advancing slides with the panel closed spends
 * zero EXIF round-trips, and a revisit renders from the cache without refetching.
 * Both loads are strictly best-effort and never crash: a failed image fetch/decode
 * replaces the placeholder with a distinct "cannot display" notice
 * (phlix-console-screens-056), a failed EXIF leaves the "No EXIF data" panel, and
 * only an EXIF AuthError surfaces (as a session expiry) so the App can
 * re-authenticate. On terminals too narrow to fit the EXIF panel beside the image,
 * the panel collapses to full-width `Label: value` lines instead of silently
 * clipping (phlix-console-screens-050).
 *
 * TWO independent {@see Ticket} epochs guard the async work (the epoch-tick
 * discipline from AlbumScreen, applied twice):
 *   • `$gen` — the image+EXIF load ticket. Advanced on every nav / EXIF toggle
 *     / resize so a result resolved for a superseded photo or width is dropped
 *     by the shared {@see Ticket::holds()} law. Manual nav arms its load off a
 *     settle timer keyed to this epoch, so an arrow-key burst fetches only the
 *     slide the user stopped on (phlix-console-screens-062).
 *   • `$slideEpoch` — the slideshow countdown ticket. Advanced when the
 *     slideshow toggles off and on every MANUAL nav while it runs (resetting the
 *     countdown), so a leftover tick from a superseded chain is dropped — an
 *     auto-advance continues the SAME epoch (no advance) to keep one chain alive.
 *
 * This is deliberately NOT {@see Teardownable}: there is no subprocess to stop.
 * A slide tick that arrives after the screen is popped routes to the new top
 * screen (which ignores it), and the chain dies because it only re-arms while
 * THIS screen processes a live tick.
 *
 * Stable collaborators are readonly; mutable view state is private and copied
 * via clone-mutate (the established screen idiom) — never mutated in place.
 */
final class PhotoViewerScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResolvesUrls;
    use PosterFetchPolicy;
    use TranslatesAuthErrors;

    private const EXIF_WIDTH = 30;
    private const COL_GAP = 2;
    /**
     * The narrow threshold (phlix-console-screens-050): the two-column join needs
     * the image floor (20) + gap (2) + panel (EXIF_WIDTH) + chrome (4) = 56
     * columns; below it the EXIF view collapses to full-width pair lines instead
     * of silently clipping the panel tail.
     */
    private const EXIF_MIN_COLS = 56;
    /**
     * Manual-paging settle window (phlix-console-screens-062): arrow repeats
     * inside it collapse into one fetch for the slide the user stopped on. Snappier
     * than the LibraryScreen's 0.3s search debounce because photo paging is a
     * coarse position action, not a query keystroke.
     */
    private const NAV_SETTLE_SECONDS = 0.15;
    private const DECODE_FAILED_KEY = 'photo_viewer.decode_failed';

    private int $index;
    private ?string $imageAnsi = null;
    /** The displayed image's image-layer window digest (overlay mode), for release. */
    private ?string $imageDigest = null;
    /**
     * The current generation's image fetch/decode failed
     * (phlix-console-screens-056): the view renders a distinct notice instead of
     * the in-flight placeholder. Reset wherever the image is invalidated.
     */
    private bool $imageFailed = false;
    private ?PhotoExif $exif = null;
    private bool $exifLoaded = false;
    /**
     * [phlix-console-screens-020] Per-photo EXIF cache keyed by photo id: the
     * first panel open fetches the detail once, every later open or paging
     * revisit renders from here. A null value is a cached result too (no EXIF
     * block / degraded fetch), hence the array_key_exists membership tests.
     *
     * @var array<string, ?PhotoExif>
     */
    private array $exifCache = [];
    private bool $showExif = false;
    private bool $slideshow = false;
    /** The image+EXIF load ticket (advanced on nav / EXIF toggle / resize). */
    private Ticket $gen;
    /** The slideshow countdown ticket (advanced on toggle-off + manual nav). */
    private Ticket $slideEpoch;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly PhotoAlbum $album,
        int $index,
        private readonly PhotosStore $store,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private int $cols = 80,
        private int $rows = 24,
        private readonly float $slideInterval = 4.0,
    ) {
        // Clamp into [0, last]; an empty album floors to 0 (currentPhoto() is then
        // null and the view renders "No photos").
        $this->index = max(0, min($index, count($album->photos) - 1));
        $this->gen = Ticket::start();
        $this->slideEpoch = Ticket::start();
    }

    public function init(): ?\Closure
    {
        return $this->batchOrNull($this->loadCmdList());
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return $this->onResize($msg->cols, $msg->rows);
        }
        if ($msg instanceof PhotoImageLoadedMsg) {
            return [
                $this->gen->holds($msg->generation)
                    ? $this->withImage($msg->marker, $msg->imageId, $msg->digest)
                    : $this,
                null,
            ];
        }
        if ($msg instanceof PhotoImageFailedMsg) {
            return [
                $this->gen->holds($msg->generation)
                    ? $this->withImageFailed()
                    : $this,
                null,
            ];
        }
        if ($msg instanceof PhotoExifLoadedMsg) {
            return [$this->gen->holds($msg->generation) ? $this->withExif($msg->exif) : $this, null];
        }
        if ($msg instanceof PhotoViewerSettleMsg) {
            // [phlix-console-screens-062] Only the settle armed under the current
            // epoch fetches; superseded ticks from an arrow burst stay inert.
            return [
                $this,
                $this->gen->holds($msg->generation) ? $this->batchOrNull($this->loadCmdList()) : null,
            ];
        }
        if ($msg instanceof PhotoSlideTickMsg) {
            return $this->slideshow && $this->slideEpoch->holds($msg->epoch) ? $this->advanceSlide() : [$this, null];
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }

        return [$this, null];
    }

    public function view(): string
    {
        $photo = $this->currentPhoto();
        if ($photo === null) {
            return Chrome::frame($this->album->date, "\n  " . Lang::t('photo_viewer.no_photos'), Lang::t('photo_viewer.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        $caption = Width::truncate($this->captionText($photo), max(1, $this->cols - 4));
        // A failed decode swaps the (otherwise eternal) placeholder for a notice.
        $image = $this->imageAnsi ?? ($this->imageFailed ? $this->imageFailureNotice() : $this->imagePlaceholder());
        if (!$this->showExif) {
            $body = $image;
        } elseif ($this->cols < self::EXIF_MIN_COLS) {
            // [phlix-console-screens-050] too narrow for the join: collapse the
            // EXIF view to full-width pair lines rather than clip its tail.
            $body = $this->exifPanel();
        } else {
            $body = Layout::joinHorizontalWithSpacing(0.0, self::COL_GAP, $image, $this->exifColumn());
        }

        return Chrome::frame($photo->name, $caption . "\n\n" . $body, Lang::t('photo_viewer.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    /** The photo at the current index, or null when the album is empty. */
    public function currentPhoto(): ?Photo
    {
        return $this->album->photos[$this->index] ?? null;
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        return match (true) {
            $msg->type === KeyType::Left => $this->move(-1),
            $msg->type === KeyType::Right => $this->move(1),
            $msg->type === KeyType::Char && $msg->rune === 'i' => $this->toggleExif(),
            $msg->type === KeyType::Char && $msg->rune === 's' => $this->toggleSlideshow(),
            $msg->type === KeyType::Escape => $this->onLeave(),
            default => [$this, null],
        };
    }

    /**
     * Page $delta photos (clamped to the album bounds — NO wrap on manual nav).
     * Arms the new photo's image + EXIF load off a settle tick (bumping the load
     * generation so stale results and superseded settles drop —
     * phlix-console-screens-062); while the slideshow runs, also bumps the slide
     * epoch and re-arms the tick so manual paging resets the countdown.
     *
     * @return array{self, ?\Closure}
     */
    private function move(int $delta): array
    {
        $count = count($this->album->photos);
        if ($count === 0) {
            return [$this, null];
        }
        $new = max(0, min($count - 1, $this->index + $delta));
        if ($new === $this->index) {
            return [$this, null];
        }

        $this->releaseImage();

        $next = clone $this;
        $next->index = $new;
        $next->imageAnsi = null;
        $next->imageDigest = null;
        $next->imageFailed = false;
        $next->gen = $this->gen->next();
        // [phlix-console-screens-020] Paging back to a photo whose EXIF was
        // already fetched renders it from the per-photo cache; a fresh photo
        // leaves the loading notice up for the settle's lazy fetch — and with
        // the panel closed the settle arms no EXIF round-trip at all.
        $next->seedExif();

        // [phlix-console-screens-062] The fetch is armed off a settle timer, not the
        // keystroke: holding an arrow key pages through many slides, and the old
        // shape queued a full fetch + decode for every intermediate. Superseded
        // settles fall through the generation guard, so only the slide the user
        // stopped on is ever loaded (the SearchScreen debounce idiom).
        $gen = $next->gen->value();
        $cmds = [Cmd::tick(self::NAV_SETTLE_SECONDS, static fn (): Msg => new PhotoViewerSettleMsg($gen))];
        if ($next->slideshow) {
            // Manual nav resets the slideshow countdown: advance the epoch (dropping
            // the pending tick) and arm a fresh one from the new photo.
            $next->slideEpoch = $this->slideEpoch->next();
            $cmds[] = $next->slideTickCmd($next->slideEpoch->value());
        }

        return [$next, $this->batchOrNull($cmds)];
    }

    /**
     * Toggle the EXIF side panel. The image width changes (it shares the body
     * with the panel), so the image reloads at the new width under a fresh
     * generation; the placeholder shows in the meantime. [phlix-console-screens-020]
     * Opening the panel is where the EXIF fetch is LAZILY armed: a photo whose
     * detail is already cached renders at once, a first open shows the loading
     * notice until the fetch lands.
     *
     * @return array{self, ?\Closure}
     */
    private function toggleExif(): array
    {
        $this->releaseImage();

        $next = clone $this;
        $next->showExif = !$this->showExif;
        $next->gen = $this->gen->next();
        $next->imageAnsi = null;
        $next->imageDigest = null;
        $next->imageFailed = false;
        $next->seedExif();

        return [$next, $this->batchOrNull($next->loadCmdList())];
    }

    /**
     * Toggle the slideshow. Turning it on arms the first tick; turning it off
     * bumps the epoch so the pending tick is dropped. Either way the bump
     * supersedes any in-flight countdown.
     *
     * @return array{self, ?\Closure}
     */
    private function toggleSlideshow(): array
    {
        $next = clone $this;
        $next->slideshow = !$this->slideshow;
        $next->slideEpoch = $this->slideEpoch->next();

        return [$next, $next->slideshow ? $next->slideTickCmd($next->slideEpoch->value()) : null];
    }

    /**
     * Advance one photo on a valid slide tick (wrapping at the end), then re-arm
     * the SAME epoch to continue the chain (no bump — a bump would orphan it). A
     * single/empty album keeps the timer alive with no change.
     *
     * @return array{self, ?\Closure}
     */
    private function advanceSlide(): array
    {
        $count = count($this->album->photos);
        if ($count <= 1) {
            return [$this, $this->slideTickCmd($this->slideEpoch->value())];
        }

        $this->releaseImage();

        $next = clone $this;
        $next->index = ($this->index + 1) % $count;
        $next->imageAnsi = null;
        $next->imageDigest = null;
        $next->imageFailed = false;
        $next->gen = $this->gen->next();
        // [phlix-console-screens-020] Same lazy law as manual paging: a slide
        // advance with the panel closed fetches no EXIF, and the slideshow's
        // wrap back onto a visited photo renders it from the cache.
        $next->seedExif();

        $cmds = $next->loadCmdList();
        // Continue the SAME slide epoch (do NOT advance) so one chain stays alive.
        $cmds[] = $next->slideTickCmd($this->slideEpoch->value());

        return [$next, Cmd::batch(...$cmds)];
    }

    /** @return array{self, ?\Closure} */
    private function onResize(int $cols, int $rows): array
    {
        $this->releaseImage();

        $next = clone $this;
        $next->cols = $cols;
        $next->rows = $rows;
        // The rendered ANSI is sized to the old viewport, so invalidate it and
        // reload under a fresh generation. [phlix-console-screens-020] The EXIF
        // view state carries over untouched (a resize is not a photo change):
        // loadCmdList() re-arms a fetch only for a panel left open before its
        // first result landed, which the store de-duplicates.
        $next->gen = $this->gen->next();
        $next->imageAnsi = null;
        $next->imageDigest = null;
        $next->imageFailed = false;

        return [$next, $this->batchOrNull($next->loadCmdList())];
    }

    // ---- async loads ---------------------------------------------------

    /**
     * Build the load Cmds for the current photo under the current generation: the
     * full image (only when it has a fetchable `full_url`) and — only while the
     * EXIF panel is open and this photo's detail is not yet cached — its EXIF
     * (off the detail). [phlix-console-screens-020] EXIF is lazy: advancing
     * slides with the panel closed spends zero EXIF round-trips, the first open
     * fetches once, and the per-photo cache makes every later open or paging
     * revisit render without a fetch. [phlix-console-screens-016] The transport
     * policy (resolve → http/https scheme check, PosterFetchPolicy) runs BEFORE
     * the image promise is constructed, as the card-shaped screens do at queue
     * time: a missing, empty, malformed or non-http(s) full_url keeps the
     * placeholder without a loader round-trip. Both loads are best-effort — only
     * an EXIF AuthError surfaces (as a session expiry); a non-auth EXIF error
     * becomes a null-EXIF result so the panel shows "No EXIF data" rather than
     * hanging on "Loading EXIF…". A failed image load resolves a
     * PhotoImageFailedMsg so the body shows a distinct notice instead of the
     * placeholder (phlix-console-screens-056).
     *
     * @return list<\Closure>
     */
    private function loadCmdList(): array
    {
        $photo = $this->currentPhoto();
        if ($photo === null) {
            return [];
        }

        $gen = $this->gen->value();
        $cmds = [];

        $fullUrl = $photo->fullUrl !== null ? $this->fetchableUrl($photo->fullUrl) : null;
        if ($fullUrl !== null) {
            $cmds[] = Cmd::promise(fn () => $this->posters->load($fullUrl, $this->imageWidth(), $this->imageHeight())->then(
                static fn (PosterLoadResult $result): Msg => new PhotoImageLoadedMsg(
                    $gen,
                    $result->marker,
                    $result->imageId,
                    $result->digest
                ),
                // [phlix-console-screens-056] a broken image now surfaces as a distinct
                // failed-display notice instead of the eternal loading placeholder.
                static fn (\Throwable $e): Msg => new PhotoImageFailedMsg($gen),
            ));
        }

        if ($this->showExif && !array_key_exists($photo->id, $this->exifCache)) {
            $cmds[] = Cmd::promise(fn () => $this->store->photo($photo->id)->then(
                static fn (Photo $p): Msg => new PhotoExifLoadedMsg($gen, $p->exif),
                static fn (\Throwable $e): Msg => self::expiredOr($e, new PhotoExifLoadedMsg($gen, null)),
            ));
        }

        return $cmds;
    }

    /**
     * [phlix-console-screens-020] Seed the EXIF view state for the current photo
     * from the per-photo cache, after a clone changed index or panel visibility:
     * a hit fills the panel without any round-trip, a miss clears it to the
     * loading notice for the fetch {@see loadCmdList()} arms under an open panel
     * (and to nothing at all while the panel stays closed).
     */
    private function seedExif(): void
    {
        $photo = $this->currentPhoto();
        if ($photo !== null && array_key_exists($photo->id, $this->exifCache)) {
            $this->exif = $this->exifCache[$photo->id];
            $this->exifLoaded = true;

            return;
        }

        $this->exif = null;
        $this->exifLoaded = false;
    }

    private function slideTickCmd(int $epoch): \Closure
    {
        return Cmd::tick($this->slideInterval, static fn (): Msg => new PhotoSlideTickMsg($epoch));
    }

    /** The image width: narrowed for the EXIF panel when it is shown. */
    private function imageWidth(): int
    {
        return $this->showExif
            ? max(20, $this->cols - 4 - self::EXIF_WIDTH - self::COL_GAP)
            : max(1, $this->cols - 4);
    }

    /** The image height: the body less the caption + blank (2). */
    private function imageHeight(): int
    {
        return max(1, Chrome::bodyHeight($this->rows) - 2);
    }

    // ---- rendering -----------------------------------------------------

    private function captionText(Photo $photo): string
    {
        $caption = $photo->name . '   ·   ' . ($this->index + 1) . '/' . count($this->album->photos);
        if ($this->slideshow) {
            $caption .= '   ·   ' . Lang::t('photo_viewer.slideshow_badge');
        }

        return $caption;
    }

    /** A dim placeholder block the exact size of the image, shown until it loads. */
    private function imagePlaceholder(): string
    {
        $dim = Style::new()->faint();
        $row = $dim->render(str_repeat('░', $this->imageWidth()));

        return implode("\n", array_fill(0, $this->imageHeight(), $row));
    }

    /**
     * The EXIF side column (width {@see EXIF_WIDTH}): a "Loading EXIF…" /
     * "No EXIF data" notice, or a bold "EXIF" header above one bold label line +
     * its wrapped, indented value per non-null pair. Every line is width-clamped
     * so the column never bleeds into the image.
     */
    private function exifColumn(): string
    {
        $dim = Style::new()->faint();

        if (!$this->exifLoaded) {
            return $dim->render(Width::truncate(Lang::t('photo_viewer.exif_loading'), self::EXIF_WIDTH));
        }
        if ($this->exif === null || $this->exif->isEmpty()) {
            return $dim->render(Width::truncate(Lang::t('photo_viewer.exif_none'), self::EXIF_WIDTH));
        }

        $bold = Style::new()->bold();
        $lines = [$bold->render(Width::truncate(Lang::t('photo_viewer.exif_header'), self::EXIF_WIDTH))];
        foreach ($this->exif->displayPairs() as [$label, $value]) {
            $lines[] = $bold->render(Width::truncate($label, self::EXIF_WIDTH));
            foreach (explode("\n", Width::wrap($value, self::EXIF_WIDTH - 2)) as $valueLine) {
                $lines[] = Width::truncate('  ' . $valueLine, self::EXIF_WIDTH);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * [phlix-console-screens-050] The collapsed EXIF view for narrow terminals
     * (below {@see EXIF_MIN_COLS}): instead of the side-by-side join whose panel
     * tail Chrome silently clips, each pair renders as one `Label: value` line at
     * the full body width. The loading / no-data notices mirror the wide panel;
     * the image is one `i` press away (toggling off restores the full-width
     * image body).
     */
    private function exifPanel(): string
    {
        $width = max(1, $this->cols - 4);
        $dim = Style::new()->faint();

        if (!$this->exifLoaded) {
            return $dim->render(Width::truncate(Lang::t('photo_viewer.exif_loading'), $width));
        }
        if ($this->exif === null || $this->exif->isEmpty()) {
            return $dim->render(Width::truncate(Lang::t('photo_viewer.exif_none'), $width));
        }

        $bold = Style::new()->bold();
        $lines = [$bold->render(Width::truncate(Lang::t('photo_viewer.exif_header'), $width))];
        foreach ($this->exif->displayPairs() as [$label, $value]) {
            $lines[] = Width::truncate($label . ': ' . $value, $width);
        }

        return implode("\n", $lines);
    }

    /**
     * [phlix-console-screens-056] The failed-display notice: replaces the dim ░
     * placeholder block once the current image load is known to have failed, so a
     * broken photo reads differently from one still arriving.
     */
    private function imageFailureNotice(): string
    {
        $dim = Style::new()->faint();

        return $dim->render(Width::truncate(Lang::t(self::DECODE_FAILED_KEY), max(1, $this->imageWidth())));
    }

    /** Resolve a (possibly relative) URL against the server base; absolute/empty pass through. */
    /**
     * Batch the Cmds, or null when there are none (so init()/update can return null cleanly).
     *
     * @param list<\Closure> $cmds
     */
    private function batchOrNull(array $cmds): ?\Closure
    {
        return $cmds === [] ? null : Cmd::batch(...$cmds);
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    /**
     * Release the placement tracked for the currently displayed image. The viewer
     * holds exactly one image at a time, so a targeted release (never the
     * window-wide releaseAllExcept the grid screens use) is the right tool: it
     * cannot touch another screen's live art. Safe when untracked (already
     * pruned elsewhere) — PosterLoader::release maps a stale digest to nothing.
     */
    private function releaseImage(): void
    {
        if ($this->imageDigest !== null) {
            $this->posters->release($this->imageDigest);
        }
    }

    /**
     * Leaving the viewer: the displayed image's placement retires with it.
     *
     * @return array{self, ?\Closure}
     */
    private function onLeave(): array
    {
        $this->releaseImage();

        return [$this, Cmd::send(new NavigateBackMsg())];
    }

    private function withImage(string $ansi, ?int $imageId = null, ?string $digest = null): self
    {
        // Overlay modes embed a fresh marker block over the live layer image, sized
        // to the current layout (phlix-console-screens-014); the load-time block in
        // the marker may pre-date a resize. Inline modes (or an id whose placement
        // was evicted before delivery) paint the marker text as before.
        $body = $imageId !== null && !$this->posters->isInline() && isset($this->posters->imageLayer()[$imageId])
            ? ImageOverlay::markerBlock($imageId, $this->imageWidth(), $this->imageHeight())
            : $ansi;

        $next = clone $this;
        $next->imageAnsi = $body;
        $next->imageDigest = $digest;
        $next->imageFailed = false;

        return $next;
    }

    /**
     * [phlix-console-screens-056] The current generation's image fetch/decode
     * failed. The image stays unset (nothing to release — the placement never
     * existed), but the view swaps the eternal loading placeholder for a
     * distinct localized notice.
     */
    private function withImageFailed(): self
    {
        $next = clone $this;
        $next->imageAnsi = null;
        $next->imageDigest = null;
        $next->imageFailed = true;

        return $next;
    }

    private function withExif(?PhotoExif $exif): self
    {
        $next = clone $this;
        $next->exif = $exif;
        $next->exifLoaded = true;
        // [phlix-console-screens-020] The result lands in the per-photo cache
        // (a null is a cached result too — "No EXIF data" never refetches), so
        // reopening the panel or paging back to this photo is round-trip-free.
        $photo = $this->currentPhoto();
        if ($photo !== null) {
            $next->exifCache[$photo->id] = $exif;
        }

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return $this->currentPhoto()->name ?? $this->album->date;
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function index(): int
    {
        return $this->index;
    }

    public function showExif(): bool
    {
        return $this->showExif;
    }

    public function slideshow(): bool
    {
        return $this->slideshow;
    }

    public function exif(): ?PhotoExif
    {
        return $this->exif;
    }

    public function hasImage(): bool
    {
        return $this->imageAnsi !== null;
    }

    /** The current image+EXIF load epoch (a load result carries this raw tag). */
    public function gen(): int
    {
        return $this->gen->value();
    }

    /** The current slideshow countdown epoch (an armed slide tick carries this raw tag). */
    public function slideEpoch(): int
    {
        return $this->slideEpoch->value();
    }
}
