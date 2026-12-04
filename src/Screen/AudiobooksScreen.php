<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AudiobooksFailedMsg;
use Phlix\Console\Msg\AudiobooksRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAudiobookMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Store\AudiobookRange;
use Phlix\Console\Store\AudiobooksStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Table;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

/**
 * An audiobook library's list, rendered as a borderless sugar-table via
 * {@see Table} (Title · Author · Narrator · Duration) with reverse-video row
 * selection. Audiobooks have no usable cover art server-side (the `cover_url`
 * is a raw filesystem path), so the screen is text-forward, exactly like
 * {@see MusicScreen}. ↑/↓ move the selection, Enter opens the audiobook's
 * detail (an {@see OpenAudiobookMsg} the App turns into an
 * {@see AudiobookDetailScreen}), Esc/q go back.
 *
 * The list windows lazily through {@see AudiobooksStore::ensureRange()}: the
 * screen fetches only the window around the cursor (plus overscan) and a Down
 * press pinned at the bottom of the loaded window fetches the next one, so
 * opening a large library issues ONE page request instead of draining the
 * endpoint. The `/audiobooks` endpoint carries no total, so the known item
 * count is an optional constructor argument (0 = unknown): when unknown, a
 * window that arrives short of its requested end marks the list exhausted.
 *
 * Stable collaborators are readonly; the mutable view state is private and
 * copied via clone-mutate (the established screen idiom), while the fetch
 * bookkeeping (generation / requested window) rides the instance that issued
 * the fetch, mirroring {@see MusicScreen}.
 */
final class AudiobooksScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use RowMemoized;

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    // Fixed columns; the flex Title column fills whatever is left.
    private const AUTHOR_WIDTH = 24;
    private const NARRATOR_WIDTH = 20;
    private const DURATION_WIDTH = 10;
    /** The server caps a page at 100; windows are requested in page blocks. */
    private const PAGE_LIMIT = 100;
    /** Rows fetched beyond the cursor before the next window is requested. */
    private const OVERSCAN = 5;

    /** @var array<int, Audiobook> sparse map keyed by ABSOLUTE index */
    private array $audiobooks = [];
    private int $loadedMin = 0;
    private int $loadedMax = 0;
    private int $total;
    /** Unknown-total bookkeeping: a short arrival means nothing lives beyond it. */
    private bool $exhausted = false;
    private int $selected = 0;
    private bool $loaded = false;
    private ?string $error = null;
    private int $generation = 0;
    /** @var array{int, int} inclusive absolute window the screen is covering */
    private array $requestedRange = [0, -1];
    /** @var list<string> */
    private array $crumbs = [];

    /**
     * @param int $total  known number of audiobooks in the library, or 0 for
     *                    unknown (the endpoint sends no total — the screen then
     *                    bounds the cursor by the loaded window and infers the
     *                    end of the list from a short arrival)
     */
    public function __construct(
        private readonly AudiobooksStore $store,
        private readonly ?string $libraryId,
        private readonly string $name,
        private int $cols = 80,
        private int $rows = 24,
        int $total = 0,
    ) {
        $this->total = max(0, $total);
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
        if ($msg instanceof AudiobooksRangeLoadedMsg) {
            return $this->onAudiobooksRange($msg);
        }
        if ($msg instanceof AudiobooksFailedMsg) {
            return [$this->withError($msg->reason), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame($this->title(), $this->body(), Lang::t('audiobooks.hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- fetching ------------------------------------------------------

    /**
     * Request the window [$start, $end] from the store under a fresh
     * generation, so an arrival of an earlier fetch is dropped once the
     * screen moved on. Windows already covering the request (TTL pages)
     * settle without any network at the store layer.
     */
    private function fetchRange(int $start, int $end): \Closure
    {
        $this->requestedRange = [max(0, $start), $end];
        ++$this->generation;
        $generation = $this->generation;

        return Cmd::promise(fn () => $this->store->ensureRange($this->libraryId, $this->total, $start, $end, self::PAGE_LIMIT)->then(
            fn (AudiobookRange $range): Msg => new AudiobooksRangeLoadedMsg($range->audiobooks, $generation, $end),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new AudiobooksFailedMsg(Lang::t('audiobooks.load_failed')),
        ));
    }

    /** @return array{self, ?\Closure} */
    private function onAudiobooksRange(AudiobooksRangeLoadedMsg $msg): array
    {
        if ($msg->generation !== $this->generation) {
            return [$this, null];
        }

        $next = clone $this;
        foreach ($msg->audiobooks as $index => $audiobook) {
            $next->audiobooks[$index] = $audiobook;
        }

        if ($msg->audiobooks !== []) {
            // [S-screens-34/phlix-console-screens-029] A merge that lands new
            // books advances the row data version: the next frame rebuilds the
            // visible window once, unchanged re-frames rebuild nothing.
            $next->rowsVersion++;
            $keys = array_keys($msg->audiobooks);
            $first = min($keys);
            $last = max($keys);
            if ($this->audiobooks === []) {
                $next->loadedMin = $first;
                $next->loadedMax = $last;
            } else {
                $next->loadedMin = min($next->loadedMin, $first);
                $next->loadedMax = max($next->loadedMax, $last);
            }
            // The window the screen now covers without asking again is exactly
            // what has landed (the store ksorts arrivals).
            $next->requestedRange = [$next->loadedMin, $next->loadedMax];
        }

        if ($next->total === 0) {
            $lastKey = $msg->audiobooks === [] ? -1 : max(array_keys($msg->audiobooks));
            if ($lastKey < $msg->requestedEnd) {
                // A short arrival means the server has nothing beyond it.
                $next->exhausted = true;
            }
        }

        $next->loaded = true;
        $next->error = null;
        $count = $next->totalCount();
        if ($count > 0 && $next->selected >= $count) {
            $next->selected = $count - 1;
        }

        return [$next, null];
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Enter) {
            $audiobook = $this->audiobooks[$this->selected] ?? null;
            if ($audiobook === null) {
                return [$this, null];
            }

            return [$this, Cmd::send(new OpenAudiobookMsg($audiobook->id, $audiobook->title))];
        }
        if ($msg->type === KeyType::Up) {
            return $this->moveSelection(-1);
        }
        if ($msg->type === KeyType::Down) {
            return $this->moveSelection(1);
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function moveSelection(int $delta): array
    {
        $count = $this->totalCount();
        if ($count === 0) {
            return [$this, null];
        }
        $nextSelected = max(0, min($count - 1, $this->selected + $delta));

        if ($nextSelected === $this->selected) {
            // Pinned at the bottom with an unknown total and no exhaustion
            // marker yet: fetch the next window; the cursor moves as soon as
            // the items land (each press coalesces into one page request at
            // the store).
            if ($this->total === 0 && !$this->exhausted && $delta > 0) {
                $start = $this->loadedMax + 1;

                return [$this, $this->fetchRange($start, $start + $this->fetchAhead())];
            }

            return [$this, null];
        }

        $next = clone $this;
        $next->selected = $nextSelected;

        if ($nextSelected < $next->requestedRange[0] || $nextSelected > $next->requestedRange[1]) {
            $start = max(0, $nextSelected - $next->fetchAhead());
            $end = min($count - 1, $nextSelected + $next->fetchAhead());

            return [$next, $next->fetchRange($start, $end)];
        }

        return [$next, null];
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if (!$this->loaded) {
            return "\n  " . Lang::t('audiobooks.loading');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }
        if ($this->audiobooks === []) {
            return "\n  " . Lang::t('audiobooks.no_audiobooks');
        }

        $vRows = $this->viewportRows();
        $lastIndex = $this->total > 0 ? $this->total - 1 : $this->loadedMax;
        $start = max(0, min($this->selected - $vRows + 1, max(0, $lastIndex - $vRows + 1)));
        $end = min($lastIndex, $this->selected + $vRows - 1);
        if ($end < $start) {
            $end = $start;
        }

        $rows = [];
        $relativeSelected = 0;
        for ($i = $start; $i <= $end; $i++) {
            $audiobook = $this->audiobooks[$i] ?? null;
            if ($audiobook === null) {
                continue;
            }
            if ($i === $this->selected) {
                $relativeSelected = count($rows);
            }
            // [S-screens-34/phlix-console-screens-029] Cell views memoized per
            // (version, index): the readonly DTO fields are the only inputs,
            // so identical re-frames reuse every cached row (zero builds).
            $rows[] = $this->memoRowCells(
                'a' . $i,
                $this->rowsVersion . ':' . $i,
                function () use ($audiobook): array {
                    $duration = $audiobook->durationLabel();

                    return [
                        $audiobook->title,
                        $audiobook->author ?? '—',
                        $audiobook->narrator ?? '—',
                        $duration === '' ? '—' : $duration,
                    ];
                },
            );
        }

        return Table::render([
            ['title' => Lang::t('audiobooks.col_title'), 'width' => 0],
            ['title' => Lang::t('audiobooks.col_author'), 'width' => self::AUTHOR_WIDTH],
            ['title' => Lang::t('audiobooks.col_narrator'), 'width' => self::NARRATOR_WIDTH],
            ['title' => Lang::t('audiobooks.col_duration'), 'width' => self::DURATION_WIDTH, 'align' => 'right'],
        ], $rows, $relativeSelected, $this->cols - 4, $vRows);
    }

    private function viewportRows(): int
    {
        // The content panel fills the frame; window the table to that body height
        // less the table's own header + separator (2), so the selected row is
        // never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 2);
    }

    /** The number of list positions the cursor may address. */
    private function totalCount(): int
    {
        return $this->total > 0 ? $this->total : count($this->audiobooks);
    }

    /** Rows fetched on each side of the cursor when a move needs new pages. */
    private function fetchAhead(): int
    {
        return max(1, $this->viewportRows() - 1 + self::OVERSCAN);
    }

    /** The first window: the viewport plus overscan, one page request at most. */
    private function initialWindowEnd(): int
    {
        return max(0, $this->viewportRows() - 1 + self::OVERSCAN);
    }

    /** The library name when known, else a generic "Audiobooks" fallback. */
    private function title(): string
    {
        return $this->name !== '' ? $this->name : Lang::t('audiobooks.title');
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
        return $this->title();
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

    public function error(): ?string
    {
        return $this->error;
    }

    public function selectedAudiobook(): ?Audiobook
    {
        return $this->audiobooks[$this->selected] ?? null;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    /** @return array<int, Audiobook> the loaded window, keyed by absolute index */
    public function audiobooks(): array
    {
        return $this->audiobooks;
    }
}
