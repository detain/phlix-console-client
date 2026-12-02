<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\CollectionsFailedMsg;
use Phlix\Console\Msg\CollectionsLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Api\ApiClient;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;

/**
 * Displays the user's collections.
 *
 * Fetches from GET /api/v1/collections via {@see ApiClient::getPlaylists()}
 * and displays items in a scrollable list.
 */
final class CollectionsScreen implements Model, Teardownable, Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsNext;
    use SelectsPrevious;
    use WindowedList;
    use RetriesFailedLoad;

    private const HINT = 'q  back      ↑↓  navigate      ⏎  open      a/r  web only      d  delete';
    /** Failed-load hint: names only keys the error state arms [CON-44]. */
    private const ERROR_HINT = 'r  retry      Esc  back';
    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_FAILED = 'Could not load the collections.';
    private const ADD_ITEM_NOT_IMPLEMENTED = 'Item add/remove happens on the server web portal — not in the console.';
    private const DELETE_CONFIRM_CANCELLED = 'Delete cancelled.';

    /** @var list<MediaItem> */
    private array $items = [];
    private int $selectedIndex = 0;
    private bool $loading = true;
    private ?string $error = null;
    /** @var list<string> */
    private array $crumbs = [];
    private ?CollectionPendingAction $pendingDelete = null;

    public function __construct(
        private readonly ApiClient $api,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->listCommand();
    }

    /**
     * The mount fetch as a dispatchable command. Re-issued verbatim by the
     * delete flow after a successful removal ([phlix-console-screens-005]):
     * the list a user sees after deleting is the server's truth, never a
     * locally-synthesised (or empty) one.
     */
    private function listCommand(): \Closure
    {
        return Cmd::promise($this->listPromise());
    }

    private function listPromise(): \Closure
    {
        return fn (): \React\Promise\PromiseInterface => $this->api->getPlaylists()->then(
            static function (array $collections): CollectionsLoadedMsg {
                // Collections are returned as array{id, name, library_id} - convert to MediaItem-like for display
                $items = [];
                foreach ($collections as $collection) {
                    $items[] = MediaItem::fromArray([
                        'id' => $collection['id'],
                        'name' => $collection['name'] ?: 'Unnamed Collection',
                        'type' => 'collection',
                    ]);
                }

                return new CollectionsLoadedMsg($items);
            },
            static function (\Throwable $e): CollectionsFailedMsg|SessionExpiredMsg {
                return $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new CollectionsFailedMsg(self::LOAD_FAILED);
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
        if ($msg instanceof CollectionsLoadedMsg) {
            $next = clone $this;
            $next->items = $msg->items;
            $next->loading = false;
            $next->error = null;

            return [$next, null];
        }
        if ($msg instanceof CollectionsFailedMsg) {
            return [$this->withError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            'Collections',
            $this->body(),
            $this->error !== null ? self::ERROR_HINT : self::HINT,
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // Handle delete confirmation first if pending
        if ($this->pendingDelete !== null) {
            return $this->handleDeleteConfirmKey($msg);
        }

        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // 'r' retries a failed load [CON-44]: the error hint publishes it, so the
        // arm must exist. Inert otherwise; modifier chords stay inert [M-CONSOLE-65].
        if (
            $this->error !== null
            && $msg->type === KeyType::Char
            && ($msg->rune === 'r' || $msg->rune === 'R')
            && !$msg->ctrl
            && !$msg->alt
        ) {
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

        // 'a' - Add item to collection (not available from list view)
        if ($msg->type === KeyType::Char && $msg->rune === 'a') {
            return [$this, Cmd::send(ShowToastMsg::info(self::ADD_ITEM_NOT_IMPLEMENTED))];
        }

        // 'r' - Remove item from collection (not available from list view)
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return [$this, Cmd::send(ShowToastMsg::info(self::ADD_ITEM_NOT_IMPLEMENTED))];
        }

        // 'd' or 'D' - Arm delete confirmation
        if ($msg->type === KeyType::Char && ($msg->rune === 'd' || $msg->rune === 'D')) {
            return $this->armDelete();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleDeleteConfirmKey(KeyMsg $msg): array
    {
        $pending = $this->pendingDelete;
        if ($pending === null) {
            return [$this, null];
        }

        // Escape cancels the pending delete
        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingDelete(null), Cmd::send(ShowToastMsg::info(self::DELETE_CONFIRM_CANCELLED))];
        }

        // Accumulate typed characters for typed "delete" confirmation.
        // Modifier-free typing only [review console__tuispec, M-CONSOLE-65 / CONSOLIDATED M16]:
        // ctrl/alt combos carry commands, not text.
        if ($msg->type === KeyType::Char && $msg->rune !== '' && !$msg->ctrl && !$msg->alt) {
            $next = $pending->withTyped($msg->rune);
            if ($next->isConfirmed()) {
                // Confirmed! Execute delete
                return $this->executeDelete($pending->getCollection());
            }

            return [$this->withPendingDelete($next), null];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function armDelete(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $collection = $this->items[$this->selectedIndex];
        $pending = new CollectionPendingAction('delete', $collection);

        return [$this->withPendingDelete($pending), null];
    }

    /** @return array{self, ?\Closure} */
    private function executeDelete(MediaItem $collection): array
    {
        $next = $this->working();
        $reload = $this->listPromise();

        // [phlix-console-screens-005] a successful delete re-issues the list
        // command instead of dispatching an empty one; the continuation must
        // stay a legal command message, never a raw promise (S-admin-01
        // dispatch class under strict_types).
        return [
            $next,
            Cmd::promise(function () use ($collection, $reload): \React\Promise\PromiseInterface {
                return $this->api->deletePlaylist($collection->id)->then(
                    function () use ($reload): \React\Promise\PromiseInterface {
                        return $reload();
                    },
                    static function (\Throwable $e): CollectionsFailedMsg|SessionExpiredMsg {
                        return $e instanceof AuthError
                            ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                            : new CollectionsFailedMsg(
                                ExceptionSentences::composed('Delete failed', $e, 'collections')
                            );
                    },
                );
            }),
        ];
    }

    private function working(): self
    {
        $next = clone $this;
        $next->loading = true;
        $next->pendingDelete = null;

        return $next;
    }

    private function withPendingDelete(?CollectionPendingAction $pending): self
    {
        $next = clone $this;
        $next->pendingDelete = $pending;

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function openSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $item = $this->items[$this->selectedIndex];

        return [$this, Cmd::send(new OpenDetailMsg($item->id, $item->name))];
    }

    private function body(): string
    {
        if ($this->loading) {
            // Same affordance as the grid screens [review console__uxdesign,
            // M-CONSOLE-76]: a live shimmer skeleton the App's gated tick drives,
            // not a static line that reads like a freeze.
            return "\n\n  Loading collections…\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 4), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }
        if ($this->items === []) {
            return "\n\n  No collections yet.";
        }

        // Show delete confirmation prompt if pending
        if ($this->pendingDelete !== null) {
            [$visible, $offset] = $this->listWindow($this->items, hiddenRows: 4);

            $lines = [];
            foreach ($visible as $relative => $item) {
                $prefix = $offset + $relative === $this->selectedIndex ? '▶ ' : '  ';
                $lines[] = $prefix . $this->renderItem($item);
            }

            $prompt = "\n\n  ⚠ {$this->pendingDelete->prompt()}";
            $cancelHint = "\n  Esc: Cancel";

            return $prompt . implode("\n", $lines) . $cancelHint;
        }

        [$visible, $offset] = $this->listWindow($this->items);

        $lines = [];
        foreach ($visible as $relative => $item) {
            $prefix = $offset + $relative === $this->selectedIndex ? '▶ ' : '  ';
            $lines[] = $prefix . $this->renderItem($item);
        }

        return "\n\n" . implode("\n", $lines);
    }

    private function renderItem(MediaItem $item): string
    {
        $name = Width::truncate($item->name ?: 'Unnamed', $this->cols - 4);

        return "{$name}";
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

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    public function teardown(): void
    {
        // Nothing to tear down - no external resources held.
    }

    public function crumbLabel(): string
    {
        return 'Collections';
    }

    /** @return list<MediaItem> */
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
