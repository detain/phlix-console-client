<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Album;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\MusicFailedMsg;
use Phlix\Console\Msg\MusicRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAlbumMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Store\MusicRange;
use Phlix\Console\Store\MusicStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Table;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

/**
 * A music library's album list, rendered as a borderless sugar-table via
 * {@see Table} (Album · Artist · Year · Tracks) with reverse-video row
 * selection. Music has no cover art server-side, so the screen is text-forward.
 * ↑/↓ move the selection (fetching more pages on scroll), Enter opens the
 * album's track list (an {@see OpenAlbumMsg}), Esc/q go back.
 *
 * The album list is paged via {@see MusicStore::ensureRange()}: only the
 * visible window (plus overscan) is fetched, so even a 5,000-album library
 * scrolls smoothly. Stable collaborators are readonly; the mutable view state
 * is private and copied via clone-mutate (the established screen idiom).
 */
final class MusicScreen implements Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const HINT = '↑↓  select      ⏎  open      q/Esc  back';
    /** Failed-load hint: names only keys the error state arms [CON-44]. */
    private const ERROR_HINT = 'r  retry      q/Esc  back';
    // Fixed columns; the flex Album column fills whatever is left.
    private const ARTIST_WIDTH = 22;
    private const YEAR_WIDTH = 6;
    private const TRACKS_WIDTH = 7;
    private const PAGE_LIMIT = 100;
    private const OVERSCAN = 5;
    private const LOAD_MORE_FAILED = "Could not load more albums.";

    /**
     * Sparse array of loaded albums, keyed by absolute index in the full result set.
     * @var array<int, Album>
     */
    private array $albums = [];
    /**
     * The lowest/highest absolute index present in {@see $albums}, merged in
     * per range arrival from that page's own bounds. The store hands ranges
     * over ksort-ed, so a page's ends are its array's first/last keys — no
     * scan of the ever-growing loaded map is ever needed again [screens-061].
     * Meaningful while {@see $albums} is non-empty; a fresh screen reads [0, 0].
     */
    private int $loadedMin = 0;
    private int $loadedMax = 0;
    private int $total = 0;
    private int $selected = 0;
    private bool $loaded = false;
    private ?string $error = null;
    private int $generation = 0;
    /** @var array{0:int,1:int} the last absolute window requested (dedups fetches) */
    private array $requestedRange;
    /**
     * @var array{0:int,1:int} the window requested before the current one —
     * the rewind target when a scroll page fails [review console__screens-020]
     */
    private array $rewindTarget = [0, 0];
    /** @var array{0:int,1:int}|null the failed scroll window awaiting an 'r' retry (null: nothing queued) */
    private ?array $retryWindow = null;
    /** @var ?string reason of a scroll-page failure shown over the loaded table (the partial-error state) */
    private ?string $partialError = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly MusicStore $music,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        $this->requestedRange = [0, $this->initialWindowEnd()];
    }

    public function init(): \Closure
    {
        return $this->fetchRange(0, $this->initialWindowEnd());
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof MusicRangeLoadedMsg) {
            return $this->onRange($msg->range, $msg->generation);
        }
        if ($msg instanceof MusicFailedMsg) {
            return $this->onFailed($msg);
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame('Music', $this->body(), $this->hint(), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    /**
     * The hint plus the position tail [review console__uxdesign, M-CONSOLE-75]:
     * this table windows a server-counted list, so the cursor's place belongs
     * on a line the chrome already width-manages (Chrome::fitHint) — not on a
     * new body row the viewport math has not budgeted for.
     */
    private function hint(): string
    {
        if ($this->error !== null) {
            return self::ERROR_HINT;
        }

        $count = $this->total > 0 ? $this->total : count($this->albums);
        $hint = self::HINT . Table::positionIndicator($count, $this->selected);

        if ($this->partialError !== null) {
            // Load-more failed over the kept table: the reason rides the hint
            // line (Chrome::fitHint already width-manages it) [screens-020].
            $hint .= '   ·   ' . $this->partialError . ($this->retryWindow !== null ? ' — press r to retry' : '');
        }

        return $hint;
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($this->isRetryKey($msg)) {
            // Failed load: 'r' is the retry the error hint publishes [CON-44];
            // bare 'r' only — modifier chords stay inert here [M-CONSOLE-65].
            return $this->error !== null ? $this->retryWholeFrame() : $this->retryHole();
        }
        if ($msg->type === KeyType::Enter) {
            $album = $this->albums[$this->selected] ?? null;

            return $album === null
                ? [$this, null]
                : [$this, Cmd::send(new OpenAlbumMsg($album))];
        }
        if ($msg->type === KeyType::Up) {
            return $this->moveSelection(-1);
        }
        if ($msg->type === KeyType::Down) {
            return $this->moveSelection(1);
        }

        return [$this, null];
    }

    /**
     * Load-more failure over an already-loaded table keeps the table and
     * discloses the reason inline [screens-020]; only a never-loaded screen
     * falls to the whole-frame error. Messages here are untagged — always the
     * current dispatch (this screen is its range's sole producer) — so the
     * failed window is queued and the dedup range rewinds to its predecessor.
     *
     * @return array{self, ?\Closure}
     */
    private function onFailed(MusicFailedMsg $msg): array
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
     * @return array{self, ?\Closure}
     */
    private function moveSelection(int $delta): array
    {
        $count = $this->total > 0 ? $this->total : count($this->albums);
        if ($count === 0) {
            return [$this, null];
        }

        $nextSelected = max(0, min($count - 1, $this->selected + $delta));

        if ($nextSelected === $this->selected) {
            return [$this, null];
        }

        $next = clone $this;
        $next->selected = $nextSelected;

        // If the new selection is outside our currently loaded range, fetch more.
        $cmds = [];
        if ($nextSelected < $next->requestedRange[0] || $nextSelected > $next->requestedRange[1]) {
            $fetchEnd = min($count - 1, $nextSelected + $this->fetchAhead());
            $window = [$nextSelected - $this->fetchAhead(), $fetchEnd];
            $cmds[] = $this->fetchRange($window[0], $window[1]);
            // The window this dispatch replaces is the rewind target if it fails [screens-020].
            $next->rewindTarget = $window === $this->requestedRange ? $this->rewindTarget : $this->requestedRange;
            $next->requestedRange = $window;
        }

        return [$next, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    // ---- data ---------------------------------------------------------

    private function fetchRange(int $start, int $end): \Closure
    {
        $generation = $this->generation;

        return Cmd::promise(fn () => $this->music->ensureRange($start, $end, self::PAGE_LIMIT)->then(
            static fn (MusicRange $range): Msg => new MusicRangeLoadedMsg($range, $generation),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new MusicFailedMsg(self::LOAD_MORE_FAILED),
        ));
    }

    /**
     * @return array{self, ?\Closure}
     */
    private function onRange(MusicRange $range, int $generation): array
    {
        if ($generation !== $this->generation) {
            return [$this, null]; // a superseded query's result
        }

        // Splice albums in at their absolute indices.
        $next = clone $this;
        $next->albums = $this->albums;
        foreach ($range->albums as $index => $album) {
            $next->albums[$index] = $album;
        }
        $next->total = $range->total;
        $next->loaded = true;
        $next->error = null;
        $next->partialError = null;
        $next->retryWindow = null;

        // Clamp selection to valid range.
        $count = $range->total > 0 ? $range->total : count($next->albums);
        if ($count > 0 && $next->selected >= $count) {
            $next->selected = $count - 1;
        }

        // Extend the requested window to cover what we now have loaded.
        // A scroll to the end of a thousands-item library used to rescan the
        // whole sparse map on every arrival; merging this page's own bounds
        // (its ksort-ed first/last keys, O(1)) keeps it O(1) per arrival [screens-061].
        $pageMin = array_key_first($range->albums);
        $pageMax = array_key_last($range->albums);
        if ($pageMin !== null && $pageMax !== null) {
            $wasEmpty = $this->albums === [];
            $next->loadedMin = $wasEmpty ? $pageMin : min($this->loadedMin, $pageMin);
            $next->loadedMax = $wasEmpty ? $pageMax : max($this->loadedMax, $pageMax);
        }
        $next->requestedRange = $next->albums === [] ? [0, 0] : [$next->loadedMin, $next->loadedMax];

        return [$next, null];
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if (!$this->loaded) {
            // M-CONSOLE-76: a live shimmer skeleton (the App's gated tick drives
            // it while isLoading() holds), not a static line that reads like a freeze.
            return "\n  Loading music…\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 3), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }
        if ($this->albums === [] && $this->total === 0) {
            return "\n  No albums in this library.";
        }

        $vRows = $this->viewportRows();
        $start = max(0, $this->selected - $vRows + 1);
        $end = min($this->total > 0 ? $this->total - 1 : count($this->albums) - 1, $this->selected + $vRows - 1);

        $rows = [];
        for ($i = $start; $i <= $end; $i++) {
            $album = $this->albums[$i] ?? null;
            if ($album === null) {
                // Gap in the sparse array — shouldn't happen, but be defensive.
                continue;
            }
            $rows[] = [
                $album->name,
                $album->artist ?? '—',
                $album->year !== null ? (string) $album->year : '—',
                (string) $album->trackCount,
            ];
        }

        // Table::render expects list<list<string>> and a single selected index
        // relative to the visible rows (not the full list). Remap selection.
        $relativeSelected = $this->selected - $start;

        return Table::render([
            ['title' => 'Album', 'width' => 0],
            ['title' => 'Artist', 'width' => self::ARTIST_WIDTH],
            ['title' => 'Year', 'width' => self::YEAR_WIDTH, 'align' => 'right'],
            ['title' => 'Tracks', 'width' => self::TRACKS_WIDTH, 'align' => 'right'],
        ], $rows, $relativeSelected, $this->cols - 4, $vRows);
    }

    private function viewportRows(): int
    {
        return max(1, Chrome::bodyHeight($this->rows) - 2);
    }

    private function initialWindowEnd(): int
    {
        return max(0, $this->viewportRows() - 1 + self::OVERSCAN);
    }

    private function fetchAhead(): int
    {
        return max(1, $this->viewportRows() - 1 + self::OVERSCAN);
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loaded = true;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return 'Music';
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    /**
     * True exactly while the body renders the loading skeleton (M-CONSOLE-76):
     * the App gates its shimmer tick on this, and a failed first page lands on
     * the error screen with loaded set — no free-running tick.
     */
    public function isLoading(): bool
    {
        return !$this->loaded;
    }

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function selectedAlbum(): ?Album
    {
        return $this->albums[$this->selected] ?? null;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function total(): int
    {
        return $this->total;
    }

    /** @return array<int, Album> */
    public function albumsByIndex(): array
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

    /** Reason of the scroll-page failure shown over the loaded table (null: none). */
    public function partialError(): ?string
    {
        return $this->partialError;
    }
}
