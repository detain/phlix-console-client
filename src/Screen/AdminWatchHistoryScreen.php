<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminWatchHistoryClient;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminWatchHistoryFailedMsg;
use Phlix\Console\Msg\AdminWatchHistoryLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Ui\CellBar;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Table;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * The admin cross-user watch-history surface: a scrollable list of every
 * user's recently-watched items, with user + media metadata, progress, and
 * status.
 *
 * `r` refetches; `u` opens a filter-by-user form (enter a userId or leave blank
 * to clear); Esc/q go back. A fetch failure shows a line plus a retry hint; an
 * auth failure surfaces a session expiry.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient god-client field — the sub-client is local too).
 * Stable collaborators are readonly; the
 * loaded data + flags are private mutable view state set via clone-mutate (the
 * established screen idiom).
 */
final class AdminWatchHistoryScreen implements Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsPrevious;
    use TranslatesAuthErrors;
    use LoadState;

    private const HINT = 'u  filter-user      r  refresh      q/Esc  back';

    /** Default page size. */
    private const PAGE_SIZE = 50;

    /** @var list<WatchHistoryEntry> */
    private array $entries = [];
    private int $selectedIndex = 0;
    /** @var list<string> */
    private array $crumbs = [];

    /** @var array<string, mixed>|null */
    private ?array $formContext = null;

    public function __construct(
        private readonly AdminWatchHistoryClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd(null);
    }

    /**
     * Build a refetch command, optionally filtered by a userId.
     *
     * @return \Closure
     */
    private function fetchCmd(?string $userId): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->admin->watchHistory($userId, self::PAGE_SIZE)
            ->then(
                static fn (array $entries): AdminWatchHistoryLoadedMsg => new AdminWatchHistoryLoadedMsg($entries),
                static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminWatchHistoryFailedMsg(Lang::t('admin.watch_history.load_failed'))),
            ));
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
        if ($msg instanceof AdminWatchHistoryLoadedMsg) {
            $next = clone $this;
            $next->entries = $msg->entries;
            $next->loading = false;
            $next->error = null;
            $next->selectedIndex = 0;
            $next->formContext = null;

            return [$next, null];
        }
        if ($msg instanceof AdminWatchHistoryFailedMsg) {
            return [$this->withError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            Lang::t('admin.watch_history.title'),
            $this->body(),
            // M-CONSOLE-75 position tail on the width-managed hint line.
            self::HINT . Table::positionIndicator(count($this->entries), $this->selectedIndex),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return [$this->reloading(), $this->fetchCmd($this->currentUserId())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'u') {
            return [$this->withFormContext(['userId' => null]), null];
        }
        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }
        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        return [$this, null];
    }

    // ---- selection -----------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function selectNext(): array
    {
        if ($this->selectedIndex < count($this->entries) - 1) {
            return [$this->withSelectedIndex($this->selectedIndex + 1), null];
        }

        return [$this, null];
    }

    private function withSelectedIndex(int $index): self
    {
        $next = clone $this;
        $next->selectedIndex = $index;

        return $next;
    }

    // ---- error ---------------------------------------------------------

    private function reloading(): self
    {
        $next = clone $this;
        $next->loading = true;
        $next->error = null;

        return $next;
    }

    // ---- form context --------------------------------------------------

    /**
     * @param array{userId: ?string} $context
     */
    private function withFormContext(array $context): self
    {
        $next = clone $this;
        $next->formContext = $context;

        return $next;
    }

    private function currentUserId(): ?string
    {
        return is_string(($this->formContext['userId'] ?? null)) ? ($this->formContext['userId']) : null;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  " . Lang::t('admin.watch_history.loading') . "\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 4), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->entries === []) {
            return "\n\n  " . Lang::t('admin.watch_history.empty');
        }

        $userFilter = $this->currentUserId();

        return "\n" . Table::render(
            [
                ['title' => Lang::t('admin.watch_history.col_user'), 'width' => 16],
                ['title' => Lang::t('admin.watch_history.col_profile'), 'width' => 12],
                ['title' => Lang::t('admin.watch_history.col_media'), 'width' => 0],
                ['title' => Lang::t('admin.watch_history.col_progress'), 'width' => 9, 'align' => 'right'],
                ['title' => Lang::t('admin.watch_history.col_status'), 'width' => 7],
                ['title' => Lang::t('admin.watch_history.col_last_watched'), 'width' => 20],
            ],
            $this->tableRows(),
            $this->selectedIndex,
            $this->cols - 4,
            $this->viewportRows(),
        );
    }

    private function viewportRows(): int
    {
        // The body holds a blank line, then the table (header + rule = 2 extra
        // rows). Window the data rows to the body height less that chrome so the
        // selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 3);
    }

    /** @return list<array{string}> */
    private function tableRows(): array
    {
        $rows = [];
        foreach ($this->entries as $entry) {
            $progress = $this->renderProgress($entry->progressPercent);
            $status = $entry->statusSymbol();
            $lastWatched = $this->formatTimestamp($entry->lastWatchedAt);

            $rows[] = [
                $entry->username,
                $entry->profileName,
                Truncate::withEllipsis($entry->mediaName, $this->cols - 72),
                $progress,
                $status,
                $lastWatched,
            ];
        }

        return $rows;
    }

    private function renderProgress(float $percent): string
    {
        // The shared helper owns the clamp and rounding [S-cadmin-016]; this
        // local fork drew 6 cells over an unclamped percent, so a wire 120
        // filled 7 cells and str_repeat() threw on the negative remainder.
        return CellBar::fromPercent($percent, 6);
    }

    private function formatTimestamp(string $ts): string
    {
        if ($ts === '') {
            return '—';
        }

        try {
            $dt = new \DateTimeImmutable($ts);

            return $dt->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return $ts;
        }
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.watch_history');
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors -----------------------------------------------------

    /** @return list<WatchHistoryEntry> */
    public function entries(): array
    {
        return $this->entries;
    }

    public function selectedIndex(): int
    {
        return $this->selectedIndex;
    }

    public function pageSize(): int
    {
        return self::PAGE_SIZE;
    }
}
