<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminDashboardClient;
use Phlix\Console\Api\Dto\Admin\LogFile;
use Phlix\Console\Api\Dto\Admin\LogTail;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminLogFailedMsg;
use Phlix\Console\Msg\AdminLogFilesLoadedMsg;
use Phlix\Console\Msg\AdminLogsFollowRetryMsg;
use Phlix\Console\Msg\AdminLogsFollowTickMsg;
use Phlix\Console\Msg\AdminLogTailLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Ui\Chrome;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * The admin Logs viewer: a two-pane log tailer. The left pane lists the server's
 * log files ({@see AdminDashboardClient::logFiles()}) with an "All logs (merged)" entry at
 * the top; selecting an entry tails it ({@see AdminDashboardClient::tailLog()} for a single
 * file, {@see AdminDashboardClient::tailAllLogs()} for the merged view) into the right
 * pane's scrollable viewport.
 *
 * Tab (or ←/→) switches focus between the file list and the viewport: when the
 * list is focused ↑/↓ move the selection and Enter tails it; when the viewport is
 * focused ↑/↓ and PgUp/PgDn scroll the lines. `r` refetches the current selection
 * (or the file list when nothing is tailed yet); `f` toggles follow mode — a
 * repeating refresh that pins the viewport to the newest physical row — and the
 * first Esc while following stops following instead of leaving the screen;
 * q/Esc go back. A failed fetch shows the error plus a retry hint; an auth
 * failure surfaces a session expiry.
 *
 * Paging is row-true [finding 037]: entries that carry embedded newlines are
 * flattened into physical rows (continuations hang-indented under their entry)
 * before slicing, so the scroll range and the "lines a-b / total" readout count
 * exactly what the pane draws. The file list is windowed around the selection
 * with a numeric position tail [finding 018], so a long log directory stays
 * navigable on a 24-row terminal. Every rendered byte passes a C0/DEL/C1
 * display belt first [finding 019, widened S-admin-13b, tightened by its
 * fix1] — the belt is redundant with the DTO's entry scrub, because the
 * LogTail/LogFile constructors are public and a screen must never be the
 * thing that lets a terminal bell or a cursor-move byte into a frame, in any
 * UTF-8 encoding that byte can hide in; well-formed multibyte UTF-8 passes
 * the same belt byte-identical.
 *
 * Those rows are flattened once per arrival rather than once per frame
 * [finding 059]: the flatten plus belt sweep runs when a tail loads, and every
 * later draw reads that cached slice, so a follow-mode viewport repainting a
 * buffer that cannot have changed between ticks pays nothing for it.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminDashboardClient field). Stable collaborators are readonly; the
 * loaded data, selection, focus, and scroll offset are private mutable view state
 * set via clone-mutate (the established screen idiom).
 */
final class AdminLogsScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TranslatesAuthErrors;

    private const HINT = 'Tab  focus     ↑↓/PgUp/PgDn  move     ↵  open     r  refresh     f  follow     q/Esc  back';

    /** How many lines a tail request asks the server for. */
    private const LINES = 200;

    /** Follow-mode refresh cadence in seconds [finding 051]. */
    private const FOLLOW_INTERVAL = 2.0;

    /** Width of the file-list pane (the rest is the viewport). */
    private const LIST_WIDTH = 28;

    /** Which pane has focus. */
    private const FOCUS_LIST = 0;
    private const FOCUS_VIEWER = 1;

    /** @var list<LogFile> */
    private array $files = [];
    private bool $filesLoaded = false;
    private ?LogTail $tail = null;

    /**
     * The flattened physical rows of {@see self::$tail}, computed once when the
     * tail arrives [finding 059]: the draw path reads this slice instead of
     * re-running the flatten + belt sweep every frame. Set together with
     * $tail in {@see self::withTail()}, so it always belongs to the tail shown.
     *
     * @var list<string>
     */
    private array $tailRowCache = [];
    private bool $tailing = false;
    private ?string $error = null;

    private int $selected = 0;
    private int $focus = self::FOCUS_LIST;
    private int $scroll = 0;

    /** Follow mode: repeating refresh pinned to the newest row [finding 051]. */
    private bool $following = false;

    /**
     * Follow-chain generation. Bumped on every toggle so a tick armed under a
     * superseded epoch is dropped (the CastScreen poll idiom).
     */
    private int $followEpoch = 0;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminDashboardClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->listCmd();
    }

    // ---- fetch commands ------------------------------------------------

    private function listCmd(): \Closure
    {
        return Cmd::promise(fn () => $this->admin->logFiles()->then(
            /** @param list<LogFile> $files */
            static fn (array $files): Msg => new AdminLogFilesLoadedMsg($files),
            static fn (\Throwable $e): Msg => self::failure($e, Lang::t('admin.logs.list_failed')),
        ));
    }

    private function tailCmd(): \Closure
    {
        // Index 0 is the synthetic "all logs" entry; any other index maps to a
        // real file (offset by 1).
        $selected = $this->selected;
        if ($selected === 0) {
            return Cmd::promise(fn () => $this->admin->tailAllLogs(self::LINES)->then(
                static fn (LogTail $tail): Msg => new AdminLogTailLoadedMsg($tail),
                static fn (\Throwable $e): Msg => self::failure($e, Lang::t('admin.logs.tail_failed')),
            ));
        }

        // The selection is clamped to the entry count by moveSelection, so this
        // index is always in range; a defensive empty name falls back to the list.
        $logFile = $this->files[$selected - 1] ?? null;
        $file = $logFile === null ? '' : $logFile->name;
        if ($file === '') {
            return $this->listCmd();
        }

        return Cmd::promise(fn () => $this->admin->tailLog($file, self::LINES)->then(
            static fn (LogTail $tail): Msg => new AdminLogTailLoadedMsg($tail),
            static fn (\Throwable $e): Msg => self::failure($e, Lang::t('admin.logs.tail_failed')),
        ));
    }

    private static function failure(\Throwable $e, string $message): Msg
    {
        return self::expiredOr($e, new AdminLogFailedMsg($message));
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
        if ($msg instanceof AdminLogFilesLoadedMsg) {
            return [$this->withFiles($msg->files), null];
        }
        if ($msg instanceof AdminLogTailLoadedMsg) {
            // Settle-path re-arm [phlix-console-admin-022]: the next follow
            // tick is armed only when THIS fetch lands (the libraries
            // scan-status idiom), never beside it at batch-build time — a
            // poll slower than FOLLOW_INTERVAL used to stack pipelines. An
            // arrival tagged with a superseded epoch (or the untagged manual
            // tail, epoch 0) paints the viewport but never re-arms.
            $next = $this->withTail($msg->tail);
            if ($msg->epoch !== 0 && $this->following && $msg->epoch === $this->followEpoch) {
                return [$next, $this->followTickCmd($msg->epoch)];
            }

            return [$next, null];
        }
        if ($msg instanceof AdminLogsFollowRetryMsg) {
            // A failed poll is best-effort — the last-good view stays — but
            // it still settles the chain: the tick re-arms on the failure
            // path too, or one dropped request would strand follow forever.
            if ($this->following && $msg->epoch === $this->followEpoch) {
                return [$this, $this->followTickCmd($msg->epoch)];
            }

            return [$this, null];
        }
        if ($msg instanceof AdminLogFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminLogsFollowTickMsg) {
            return $this->onFollowTick($msg->epoch);
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(Lang::t('admin.logs.title'), $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape && $this->following) {
            // Modal escape [finding 051]: the first Esc while following disarms
            // follow; it takes you back only when there is nothing to stop.
            return [$this->stoppedFollowing(), null];
        }
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->refresh();
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'f') {
            return $this->toggleFollow();
        }
        if ($msg->type === KeyType::Tab) {
            return [$this->toggleFocus(), null];
        }
        if ($msg->type === KeyType::Left) {
            return [$this->focusedOn(self::FOCUS_LIST), null];
        }
        if ($msg->type === KeyType::Right) {
            return [$this->focusedOn(self::FOCUS_VIEWER), null];
        }

        return $this->focus === self::FOCUS_LIST
            ? $this->handleListKey($msg)
            : [$this->handleViewerKey($msg), null];
    }

    /** @return array{self, ?\Closure} */
    private function handleListKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Up) {
            return [$this->moveSelection(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveSelection(1), null];
        }
        if ($msg->type === KeyType::Enter) {
            return [$this->tailingSelection(), $this->tailCmd()];
        }

        return [$this, null];
    }

    private function handleViewerKey(KeyMsg $msg): self
    {
        return match ($msg->type) {
            KeyType::Up => $this->scrollBy(-1),
            KeyType::Down => $this->scrollBy(1),
            KeyType::PageUp => $this->scrollBy(-$this->viewportRows()),
            KeyType::PageDown => $this->scrollBy($this->viewportRows()),
            KeyType::Home => $this->scrolledTo(0),
            KeyType::End => $this->scrolledTo($this->maxScroll()),
            default => $this,
        };
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        // Refetch whatever is currently shown: the active tail when one exists,
        // otherwise the file list.
        if ($this->tail !== null || $this->tailing) {
            return [$this->tailingSelection(), $this->tailCmd()];
        }

        $next = clone $this;
        $next->filesLoaded = false;
        $next->error = null;

        return [$next, $this->listCmd()];
    }

    // ---- follow mode ---------------------------------------------------

    /**
     * `f`: arm (or disarm) the repeating refresh. Turning follow on fetches the
     * current selection immediately and arms the first tick under a fresh epoch;
     * turning it off bumps the epoch so any in-flight tick chain dies [051].
     *
     * @return array{self, ?\Closure}
     */
    private function toggleFollow(): array
    {
        if ($this->following) {
            return [$this->stoppedFollowing(), null];
        }

        $next = clone $this;
        $next->following = true;
        $next->followEpoch = $this->followEpoch + 1;
        $next->focus = self::FOCUS_VIEWER;

        return [$next, Cmd::batch($this->tailCmd(), $next->followTickCmd($next->followEpoch))];
    }

    /** Disarm follow, bumping the epoch so a stale tick is dropped. */
    private function stoppedFollowing(): self
    {
        $next = clone $this;
        $next->following = false;
        $next->followEpoch = $this->followEpoch + 1;

        return $next;
    }

    /**
     * Handle a follow tick. A tick armed under a superseded epoch (or when
     * follow has since been turned off) is dropped so its chain dies; a live
     * one refetches the current selection under the same epoch. The next tick
     * is NOT armed beside the fetch [phlix-console-admin-022] — it re-arms in
     * the settle path when this fetch's tagged arrival lands (the libraries
     * idiom), so a poll slower than FOLLOW_INTERVAL can no longer stack
     * pipelines.
     *
     * @return array{self, ?\Closure}
     */
    private function onFollowTick(int $epoch): array
    {
        if (!$this->following || $epoch !== $this->followEpoch) {
            return [$this, null];
        }

        return [$this, $this->followFetchCmd($epoch)];
    }

    /**
     * The tick's refetch: unlike the user-driven tail, a background follow poll
     * must not blank the viewport into the "Loading…" state (that would flicker
     * every interval). On success it delivers the new tail tagged with $epoch;
     * on failure it keeps the last-good view and settles the chain through
     * AdminLogsFollowRetryMsg — best-effort still means best-effort [051],
     * but a null settle would strand the chain instead of retrying it
     * [phlix-console-admin-022]. Auth failures still surface as a session
     * expiry.
     */
    private function followFetchCmd(int $epoch): \Closure
    {
        // Index 0 is the synthetic "all logs" entry; any other index maps to a
        // real file (offset by 1).
        $selected = $this->selected;
        $fetch = $selected === 0
            ? fn () => $this->admin->tailAllLogs(self::LINES)
            : $this->fileTailFetch($selected);

        return Cmd::promise(fn () => $fetch()->then(
            static fn (LogTail $tail): Msg => new AdminLogTailLoadedMsg($tail, $epoch),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminLogsFollowRetryMsg($epoch)),
        ));
    }

    /** Build the promise for tailing a real (non-merged) file by its index. */
    private function fileTailFetch(int $selected): \Closure
    {
        return function () use ($selected) {
            $file = $this->files[$selected - 1]->name ?? '';
            if ($file === '') {
                return $this->admin->tailAllLogs(self::LINES);
            }

            return $this->admin->tailLog($file, self::LINES);
        };
    }

    /** Schedule the next follow tick under $epoch. */
    private function followTickCmd(int $epoch): \Closure
    {
        return Cmd::tick(self::FOLLOW_INTERVAL, static fn (): Msg => new AdminLogsFollowTickMsg($epoch));
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if (!$this->filesLoaded && $this->error === null) {
            return "\n  " . Lang::t('admin.logs.loading');
        }
        if ($this->error !== null && !$this->filesLoaded) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }

        $listWidth = min(self::LIST_WIDTH, max(10, $this->cols - 20));
        $listLines = $this->listLines($listWidth);
        $viewerLines = $this->viewerLines();

        $rows = max(count($listLines), count($viewerLines), 1);
        $out = [];
        $sep = $this->focus === self::FOCUS_VIEWER ? ' │ ' : ' ┊ ';
        for ($i = 0; $i < $rows; ++$i) {
            $left = Width::padRight($listLines[$i] ?? '', $listWidth);
            $right = $viewerLines[$i] ?? '';
            $out[] = '  ' . $left . $sep . $right;
        }

        return "\n" . implode("\n", $out);
    }

    /**
     * The file-list pane rows, WINDOWED around the selection [finding 018]: at
     * most `viewportRows()` labels are emitted, the selected one kept in view,
     * and when the list overflows a numeric position tail (`first-last/total`)
     * is appended so the operator always knows where in a long directory they
     * are. The selected row is marked (and accented when the list has focus).
     * Every label passes the C0/DEL display belt [finding 019].
     *
     * @return list<string>
     */
    private function listLines(int $width): array
    {
        $labels = [Lang::t('admin.logs.all_logs')];
        foreach ($this->files as $file) {
            $labels[] = $file->name;
        }

        $total = count($labels);
        $rows = $this->viewportRows();
        $hasTail = $rows > 0 && $total > $rows;
        // Reserve the last pane row for the position tail when one is shown.
        $capacity = $hasTail ? max(1, $rows - 1) : max(1, $rows);

        $start = 0;
        if ($total > $capacity) {
            // "Reveal the cursor": center the selection in the window, clamped
            // to the list ends so the window is always full.
            $start = max(0, min($this->selected - intdiv($capacity, 2), $total - $capacity));
        }
        $visible = array_slice($labels, $start, $capacity);

        $accent = Style::new()->bold();
        $lines = [];
        $offset = $start;
        foreach ($visible as $i => $label) {
            $index = $offset + $i;
            $marker = $index === $this->selected ? '› ' : '  ';
            // [console-admin-048 / S-cadmin-031] the file label is a cell in a
            // fixed-geometry pane: scrubDisplay deliberately spares TAB and a
            // surviving LF would split the row, so the label also passes
            // Sanitize::cellValue (newlines → ↵, control bytes → ·).
            $text = Width::truncate($marker . Sanitize::cellValue(self::scrubDisplay($label)), $width);
            if ($index === $this->selected && $this->focus === self::FOCUS_LIST) {
                $text = $accent->render($text);
            }
            $lines[] = $text;
        }

        if ($hasTail) {
            $from = $start + 1;
            $to = $start + count($visible);
            $lines[] = Width::truncate(sprintf('%d-%d/%d', $from, $to, $total), $width);
        }

        return $lines;
    }

    /**
     * The viewport pane rows: the scrolled window of tail lines, each truncated to
     * the available width, with a header and (when truncated) an omitted-lines note.
     *
     * @return list<string>
     */
    private function viewerLines(): array
    {
        $width = $this->viewerWidth();
        $tail = $this->tail;

        if ($this->tailing) {
            return [Width::truncate(Lang::t('admin.logs.loading_brief'), $width)];
        }
        if ($this->error !== null) {
            return [
                Chrome::errorLine($this->error, $width + 6, $this->theme()),
                Width::truncate(Lang::t('admin.chrome.retry_hint'), $width),
            ];
        }
        if ($tail === null) {
            return [Width::truncate(Lang::t('admin.logs.select_hint'), $width)];
        }
        if ($tail->lines === []) {
            return [Width::truncate('(empty)', $width)];
        }

        // [finding 037] Page over PHYSICAL rows, not entries: embedded newlines
        // are flattened (continuations hang-indented) so the slice, the scroll
        // range, and the readout below all count what the pane actually draws.
        // [finding 059] The rows were flattened on arrival; the draw path just
        // slices the cached list.
        $allRows = $this->tailRowCache;
        $rows = $this->viewerCapacity($tail);
        $offset = min($this->scroll, max(0, count($allRows) - $rows));
        $window = array_slice($allRows, $offset, $rows);

        $out = [];
        // [finding 051] The position readout: which physical rows are on screen
        // out of the whole tail.
        $position = Lang::t('adminlogs.lines_position', [
            'from' => $offset + 1,
            'to' => $offset + count($window),
            'total' => count($allRows),
        ]);
        if ($this->following) {
            $position .= '  ' . Lang::t('adminlogs.following');
        }
        $out[] = Width::truncate($position, $width);
        if ($tail->truncated) {
            $out[] = Width::truncate(Lang::t('admin.logs.truncated_note'), $width);
        }
        foreach ($window as $line) {
            $out[] = Width::truncate($line, $width);
        }

        return $out;
    }

    /**
     * The tail's entries exploded into physical display rows [finding 037]:
     * a `\n` inside an entry (stack traces, wrapped JSON) produces one row per
     * line, continuations hang-indented two spaces so entry boundaries stay
     * legible without a non-ASCII glyph. Every row passes the C0/DEL display
     * belt [finding 019]. Run once per tail when it loads and the result
     * cached [finding 059] — never from the per-frame draw path.
     *
     * @return list<string>
     */
    private static function tailRows(LogTail $tail): array
    {
        $rows = [];
        foreach ($tail->lines as $entry) {
            $parts = explode("\n", $entry);
            foreach ($parts as $k => $part) {
                $scrubbed = self::scrubDisplay($part);
                $rows[] = $k === 0 ? $scrubbed : '  ' . $scrubbed;
            }
        }

        return $rows;
    }

    /**
     * The display belt's byte class — kept md5-identical to the DTO belt
     * {@see \Phlix\Console\Api\Dto\Admin\LogTail} carries: the C1 codepoints
     * (U+0080-U+009F) as UTF-8 pairs (\xc2\x9b = CSI), as overlong non-
     * canonical encodings (E0 82 9B, F0 80 82 9B — refused by the Table 3-7
     * exact shelter ranges, so their 80-9F bytes fall to the raw class), and
     * as raw stray bytes, with well-formed multibyte sequences sheltered whole
     * so real text stays byte-identical. No /u flag: an invalid subject must
     * still lose its control bytes, which a /u pattern would refuse to touch.
     * The mirror test pins this site directly so the two belts cannot drift
     * silently.
     */
    private const BELT_PATTERN = '/
          \xC2[\x80-\x9F]
        |(?:
            [\xC2-\xDF][\x80-\xBF]
            |\xE0[\xA0-\xBF][\x80-\xBF]
            |[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}
            |\xED[\x80-\x9F][\x80-\xBF]
            |\xF0[\x90-\xBF][\x80-\xBF]{2}
            |[\xF1-\xF3][\x80-\xBF]{3}
            |\xF4[\x80-\x8F][\x80-\xBF]{2}
        )(*SKIP)(*FAIL)
        |[\x00-\x08\x0B-\x1F\x7F\x80-\x9F]
    /x';

    /**
     * Display-boundary belt [finding 019; widened S-admin-13b, tightened by
     * its fix1]: drop every C0 control except TAB (which renders as spacing)
     * plus DEL, and the C1 class in every UTF-8 encoding it can hide in, and
     * fold stray CRs. Redundant with the DTO/Coerce entry scrubs by design —
     * the DTO constructors are public and a frame must never carry a bell or
     * a cursor-move byte.
     */
    private static function scrubDisplay(string $text): string
    {
        $folded = str_replace(["\r\n", "\r"], "\n", $text);

        return preg_replace(self::BELT_PATTERN, '', $folded) ?? '';
    }

    private function viewerWidth(): int
    {
        $listWidth = min(self::LIST_WIDTH, max(10, $this->cols - 20));

        // body indent (2) + list pane + separator (3).
        return max(10, $this->cols - 4 - 2 - $listWidth - 3);
    }

    /** How many tail lines the viewport shows at the current height. */
    private function viewportRows(): int
    {
        return max(1, Chrome::bodyHeight($this->rows) - 1);
    }

    /** The greatest scroll offset that still shows a full window of rows. */
    private function maxScroll(): int
    {
        return $this->scrollExtent();
    }

    /**
     * The scroll range over the current tail's PHYSICAL rows (not entries) so
     * paging and the readout agree with what the pane draws [finding 037].
     * Counts the cached rows [finding 059]; 0 when nothing is tailed.
     */
    private function scrollExtent(): int
    {
        $tail = $this->tail;
        if ($tail === null) {
            return 0;
        }

        return max(0, count($this->tailRowCache) - $this->viewerCapacity($tail));
    }

    /**
     * How many tail ROWS the viewport shows after its header: one position
     * readout, plus the omitted-lines note when the tail is truncated.
     */
    private function viewerCapacity(LogTail $tail): int
    {
        return max(1, $this->viewportRows() - 1 - ($tail->truncated ? 1 : 0));
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    /** @param list<LogFile> $files */
    private function withFiles(array $files): self
    {
        $next = clone $this;
        $next->files = $files;
        $next->filesLoaded = true;
        $next->error = null;

        return $next;
    }

    private function withTail(LogTail $tail): self
    {
        $next = clone $this;
        $next->tail = $tail;
        // [finding 059] Flatten + belt-sweep the entries once, here on arrival,
        // so every later frame reads the cached rows instead of recomputing.
        $next->tailRowCache = self::tailRows($tail);
        $next->tailing = false;
        $next->error = null;
        // A manual open starts at the oldest shown row; a follow refresh pins to
        // the newest [finding 051] — incident-watching must never read stale air.
        $next->scroll = $next->following ? $next->scrollExtent() : 0;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->tailing = false;

        return $next;
    }

    /** Enter the loading state for a fresh tail of the current selection. */
    private function tailingSelection(): self
    {
        $next = clone $this;
        $next->tailing = true;
        $next->error = null;
        $next->focus = self::FOCUS_VIEWER;

        return $next;
    }

    private function toggleFocus(): self
    {
        return $this->focusedOn($this->focus === self::FOCUS_LIST ? self::FOCUS_VIEWER : self::FOCUS_LIST);
    }

    private function focusedOn(int $focus): self
    {
        if ($focus === $this->focus) {
            return $this;
        }
        $next = clone $this;
        $next->focus = $focus;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->files) + 1; // +1 for the "all logs" entry
        $selected = max(0, min($count - 1, $this->selected + $delta));
        if ($selected === $this->selected) {
            return $this;
        }
        $next = clone $this;
        $next->selected = $selected;

        return $next;
    }

    private function scrollBy(int $delta): self
    {
        return $this->scrolledTo($this->scroll + $delta);
    }

    private function scrolledTo(int $offset): self
    {
        $offset = max(0, min($this->maxScroll(), $offset));
        if ($offset === $this->scroll) {
            return $this;
        }
        $next = clone $this;
        $next->scroll = $offset;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.logs');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function filesLoaded(): bool
    {
        return $this->filesLoaded;
    }

    /** @return list<LogFile> */
    public function fileList(): array
    {
        return $this->files;
    }

    public function tail(): ?LogTail
    {
        return $this->tail;
    }

    public function isTailing(): bool
    {
        return $this->tailing;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function viewerFocused(): bool
    {
        return $this->focus === self::FOCUS_VIEWER;
    }

    public function scrollOffset(): int
    {
        return $this->scroll;
    }

    public function isFollowing(): bool
    {
        return $this->following;
    }

    public function followEpoch(): int
    {
        return $this->followEpoch;
    }
}
