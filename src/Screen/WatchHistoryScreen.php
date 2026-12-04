<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\RecentlyWatchedItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\HistoryClearDoneMsg;
use Phlix\Console\Msg\HistoryClearFailedMsg;
use Phlix\Console\Msg\HistoryRemoveDoneMsg;
use Phlix\Console\Msg\HistoryRemoveFailedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\WatchHistoryLoadedMsg;
use Phlix\Console\Msg\WatchHistoryFailedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;

/**
 * Displays the user's recently watched items.
 *
 * Fetches from GET /api/v1/users/me/recently-watched and displays
 * items in a scrollable list with progress indicators.
 */
final class WatchHistoryScreen implements Model, Teardownable, Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use RetriesFailedLoad;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsNext;
    use SelectsPrevious;
    use WindowedList;

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_FAILED = 'Could not load the watch history.';

    /** @var list<RecentlyWatchedItem> */
    private array $items = [];
    private int $selectedIndex = 0;
    private bool $loading = true;
    private ?string $error = null;
    /** Typed clear-all gate [S-console-once-21]: non-null arms the word prompt. */
    private ?HistoryClearPendingAction $pendingClear = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly ApiClient $api,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return Cmd::promise($this->listPromise());
    }

    /**
     * The list fetch as a reusable closure: mount, retry and the post-clear
     * re-read all resolve through the same arms [S-console-once-21].
     */
    private function listPromise(): \Closure
    {
        return fn (): \React\Promise\PromiseInterface => $this->api->recentlyWatched()->then(
            static function (array $items): WatchHistoryLoadedMsg {
                return new WatchHistoryLoadedMsg($items);
            },
            static function (\Throwable $e): WatchHistoryFailedMsg|SessionExpiredMsg {
                return $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new WatchHistoryFailedMsg(self::LOAD_FAILED);
            },
        );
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
        if ($msg instanceof WatchHistoryLoadedMsg) {
            $next = clone $this;
            $next->items = $msg->items;
            $next->loading = false;
            $next->error = null;

            return [$next, null];
        }
        if ($msg instanceof WatchHistoryFailedMsg) {
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof HistoryRemoveDoneMsg) {
            return [$this->withRemoved($msg), null];
        }
        if ($msg instanceof HistoryRemoveFailedMsg) {
            // Non-fatal: show the error and keep the current list [CON-44 shape].
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof HistoryClearDoneMsg) {
            // Server accepted; answer with a fresh read rather than trusting a
            // locally blanked list (PlaylistsScreen reload-after-mutate law).
            return [$this, Cmd::promise($this->listPromise())];
        }
        if ($msg instanceof HistoryClearFailedMsg) {
            return [$this->withError($msg->reason), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            'Recently Watched',
            $this->body(),
            $this->error !== null ? Lang::t('history.error_hint') : Lang::t('history.hint'),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    public function teardown(): void
    {
        // Nothing to tear down - no external resources held.
    }

    public function crumbLabel(): string
    {
        return 'History';
    }

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // While the clear-all gate is armed, EVERY key routes to it first:
        // the typed word 'clear' is the only thing that fires the destructive
        // write (d4b0716 grammar; the PlaylistsScreen precedent).
        if ($this->pendingClear !== null) {
            return $this->handleClearConfirmKey($msg);
        }

        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // 'r' retries a failed load [CON-44]: the error hint publishes it, so the
        // arm must exist. Inert otherwise.
        if ($this->error !== null && $msg->type === KeyType::Char && ($msg->rune === 'r' || $msg->rune === 'R')) {
            return $this->retryLoad();
        }

        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        if ($msg->type === KeyType::Enter) {
            return $this->openSelected();
        }

        // [S-console-once-21] `d` removes the row under the cursor (immediate,
        // the rec-dismiss precedent); `D` arms the typed clear-all gate.
        if ($msg->type === KeyType::Char && $msg->rune === 'd') {
            return $this->removeSelected();
        }

        if ($msg->type === KeyType::Char && $msg->rune === 'D') {
            return $this->armClear();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function removeSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $id = $this->items[$this->selectedIndex]->mediaItemId;

        return [$this, Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->api->removeFromHistory($id)->then(
            fn (bool $_): HistoryRemoveDoneMsg => new HistoryRemoveDoneMsg($id),
            static function (\Throwable $e): HistoryRemoveFailedMsg|SessionExpiredMsg {
                return $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new HistoryRemoveFailedMsg(Lang::t('history.remove_failed'));
            },
        ))];
    }

    /** @return array{self, ?\Closure} */
    private function armClear(): array
    {
        if ($this->items === []) {
            return [$this, null];
        }

        return [$this->withPendingClear(new HistoryClearPendingAction()), null];
    }

    /** @return array{self, ?\Closure} */
    private function handleClearConfirmKey(KeyMsg $msg): array
    {
        $pending = $this->pendingClear;

        if ($pending === null) {
            return [$this, null];
        }

        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingClear(null), Cmd::send(ShowToastMsg::info(Lang::t('history.clear_cancelled')))];
        }

        // Modifier-free typing only [review console__tuispec, M-CONSOLE-65]:
        // ctrl/alt combos carry commands, not text.
        if ($msg->type === KeyType::Char && $msg->rune !== '' && !$msg->ctrl && !$msg->alt) {
            $next = $pending->withTyped($msg->rune);
            if ($next->isConfirmed()) {
                return $this->executeClear();
            }

            return [$this->withPendingClear($next), null];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function executeClear(): array
    {
        $next = $this->withPendingClear(null);
        $next->loading = true;
        $next->error = null;

        return [$next, Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->api->clearHistory()->then(
            static fn (bool $_): HistoryClearDoneMsg => new HistoryClearDoneMsg(),
            static function (\Throwable $e): HistoryClearFailedMsg|SessionExpiredMsg {
                return $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new HistoryClearFailedMsg(Lang::t('history.clear_failed'));
            },
        ))];
    }

    /** @return array{self, ?\Closure} */
    private function openSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $item = $this->items[$this->selectedIndex];

        return [$this, Cmd::send(new OpenDetailMsg($item->mediaItemId, $item->name))];
    }

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  Loading watch history…\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 4), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }
        if ($this->items === []) {
            return "\n\n  No watch history yet.\n  Start watching to build your history!";
        }

        // [S-console-once-21] the typed clear-all gate replaces the list body
        // with its prompt, PlaylistsScreen shape: warning, live echo, cancel.
        if ($this->pendingClear !== null) {
            [$visible, $offset] = $this->listWindow($this->items, hiddenRows: 4);
            $prompt = "\n\n  ⚠ " . $this->pendingClear->prompt();
            $lines = [];
            foreach ($visible as $relative => $item) {
                $prefix = $offset + $relative === $this->selectedIndex ? '▶ ' : '  ';
                $lines[] = $prefix . $this->renderItem($item);
            }

            // Colon dialect extinct [S-screens-21]: house space form.
            return $prompt . implode("\n", $lines) . "\n  Esc  cancel";
        }

        [$visible, $offset] = $this->listWindow($this->items);

        $lines = [];
        foreach ($visible as $relative => $item) {
            $prefix = $offset + $relative === $this->selectedIndex ? '▶ ' : '  ';
            $lines[] = $prefix . $this->renderItem($item);
        }

        return "\n\n" . implode("\n", $lines);
    }

    private function renderItem(RecentlyWatchedItem $item): string
    {
        $name = Width::truncate($item->name, $this->cols - 30);
        $progress = $item->progress();
        $progressBar = $this->renderProgressBar($progress);
        $status = $this->shortStatus($item->playbackStatus);

        return "{$name}  {$progressBar}  {$status}";
    }

    private function renderProgressBar(float $progress): string
    {
        $barWidth = 10;
        $filled = (int) round($progress * $barWidth);
        $empty = $barWidth - $filled;

        return '[' . str_repeat('█', $filled) . str_repeat('░', $empty) . ']';
    }

    private function shortStatus(string $status): string
    {
        return match ($status) {
            'completed' => '✓',
            'playing' => '▶',
            'paused' => '⏸',
            default => '○',
        };
    }

    public function withSelectedIndex(int $index): self
    {
        $next = clone $this;
        $next->selectedIndex = $index;

        return $next;
    }

    public function withError(?string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loading = false;

        return $next;
    }

    private function withPendingClear(?HistoryClearPendingAction $pending): self
    {
        $next = clone $this;
        $next->pendingClear = $pending;

        return $next;
    }

    /**
     * Optimistic removal of one row: filter it out, clamp the selection into
     * the surviving range (RecommendationsScreen::withDismissed shape).
     */
    private function withRemoved(HistoryRemoveDoneMsg $msg): self
    {
        $filtered = [];
        foreach ($this->items as $item) {
            if ($item->mediaItemId !== $msg->mediaItemId) {
                $filtered[] = $item;
            }
        }

        $next = clone $this;
        $next->items = $filtered;

        $count = count($filtered);
        if ($count === 0) {
            $next->selectedIndex = 0;

            return $next;
        }

        if ($next->selectedIndex >= $count) {
            $next->selectedIndex = $count - 1;
        }

        return $next;
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    /** @return list<RecentlyWatchedItem> */
    public function items(): array
    {
        return $this->items;
    }

    public function selectedIndex(): int
    {
        return $this->selectedIndex;
    }

    public function isLoading(): bool
    {
        return $this->loading;
    }

    public function error(): ?string
    {
        return $this->error;
    }
}
