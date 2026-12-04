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
use Phlix\Console\Msg\CreateLibrariesLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\PlaylistCreateFailedMsg;
use Phlix\Console\Msg\PlaylistCreatedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Help;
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

    private const HINT = 'q/Esc  back      ↑↓  navigate      ⏎  open      d  delete      n  new';
    /** Failed-load hint: names only keys the error state arms [CON-44]; both back keys are armed there [S-screens-21]. */
    private const ERROR_HINT = 'r  retry      q/Esc  back';
    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_FAILED = 'Could not load the collections.';
    private const DELETE_CONFIRM_CANCELLED = 'Delete cancelled.';

    /** @var list<MediaItem> */
    private array $items = [];
    private int $selectedIndex = 0;
    private bool $loading = true;
    private ?string $error = null;
    /** @var list<string> */
    private array $crumbs = [];
    private ?CollectionPendingAction $pendingDelete = null;

    private ?PlaylistCreateState $pendingCreate = null;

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
            return [$this->withError($msg->reason), null];
        }

        if ($msg instanceof CreateLibrariesLoadedMsg) {
            // Only the armed flow's loading phase consumes the fetch; a late
            // response after a cancel is dropped [S-console-once-14b].
            if ($this->pendingCreate !== null && $this->pendingCreate->phase === PlaylistCreateState::PHASE_LOADING) {
                $next = clone $this;
                $next->pendingCreate = $this->pendingCreate->withLibraries($msg->libraries);

                return [$next, null];
            }

            return [$this, null];
        }

        if ($msg instanceof PlaylistCreatedMsg) {
            $next = clone $this;
            $next->loading = true;
            $next->error = null;
            $next->pendingCreate = null;

            // The re-read rides the created arm — server truth, never a
            // locally-appended row [phlix-console-screens-005].
            return [
                $next,
                Cmd::batch(
                    Cmd::send(ShowToastMsg::success(str_replace('{name}', $msg->name, Lang::t('playlist.created')))),
                    $this->listCommand(),
                ),
            ];
        }

        if ($msg instanceof PlaylistCreateFailedMsg) {
            if ($msg->stage === PlaylistCreateFailedMsg::STAGE_LIBRARIES) {
                // The picker never materialised: the flow tears down.
                return [$this->withPendingCreate(null), Cmd::send(ShowToastMsg::error($msg->reason))];
            }

            if ($this->pendingCreate !== null && $this->pendingCreate->phase === PlaylistCreateState::PHASE_SUBMIT) {
                $next = clone $this;
                $next->pendingCreate = $this->pendingCreate->toNamePhase();

                return [$next, Cmd::send(ShowToastMsg::error($msg->reason))];
            }

            return [$this, Cmd::send(ShowToastMsg::error($msg->reason))];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            'Collections',
            $this->body(),
            $this->hintBar(),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    /**
     * Compose the status-bar hint from the affordances the CURRENT state arms
     * [phlix-console-screens-057]: the static list frame used to promise
     * 'd  delete' inside loading and empty frames where the key is inert.
     * The all-live list frame returns the HINT literal byte-identically — the
     * docs census (CollectionsClaimsDocsTest) parses that constant by source,
     * so composition is runtime-only and the literal stays intact.
     */
    private function hintBar(): string
    {
        if ($this->error !== null) {
            return self::ERROR_HINT;
        }

        if ($this->pendingDelete !== null) {
            // The confirm frame arms exactly one key: Escape unwinds it. The
            // typed 'delete' confirmation is spelled by the prompt line, and
            // q is NOT a cancel here (handleDeleteConfirmKey accumulates it).
            return Help::bar([['key' => 'Esc', 'label' => 'cancel']]);
        }

        if ($this->pendingCreate !== null) {
            return $this->createHintBar($this->pendingCreate);
        }

        [$allLive, $live] = Help::segments([
            [Help::BACK_DUAL, true],
            ['↑↓  navigate', count($this->items) >= 2],
            ['⏎  open', $this->items !== []],
            ['d  delete', $this->items !== []],
            ['n  new', !$this->loading],
        ]);

        if ($allLive) {
            return self::HINT;
        }

        return $live;
    }

    /**
     * The create flow arms per-phase keys only: transport keys are inert while
     * the POST is in flight, so those frames carry an empty bar rather than
     * advertising dead letters [phlix-console-screens-057].
     */
    private function createHintBar(PlaylistCreateState $create): string
    {
        if (
            $create->phase === PlaylistCreateState::PHASE_LOADING
            || $create->phase === PlaylistCreateState::PHASE_SUBMIT
        ) {
            return '';
        }

        $entries = [];

        if ($create->phase === PlaylistCreateState::PHASE_LIBRARY) {
            if (count($create->libraries) >= 2) {
                $entries[] = ['key' => '↑↓', 'label' => 'choose'];
            }

            if ($create->libraries !== []) {
                // Enter advances the picked library to the name step — the
                // same spelling the overlay's own hint line uses.
                $entries[] = ['key' => Help::ENTER, 'label' => 'name'];
            }

            // Escape tears the whole create flow down.
            $entries[] = ['key' => 'Esc', 'label' => 'cancel'];
        } else {
            // PHASE_NAME: submit is gated on a typed name and a picked library.
            if ($create->name !== '' && $create->libraryId() !== '') {
                $entries[] = ['key' => Help::ENTER, 'label' => 'create'];
            }

            // Escape unwinds one step, back to the library picker.
            $entries[] = ['key' => 'Esc', 'label' => 'back'];
        }

        return Help::bar($entries);
    }

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // Handle delete confirmation first if pending
        if ($this->pendingDelete !== null) {
            return $this->handleDeleteConfirmKey($msg);
        }

        // The create flow owns every key while it is on screen.
        if ($this->pendingCreate !== null) {
            return $this->handleCreateKey($msg);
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

        // 'd' or 'D' - Arm delete confirmation
        if ($msg->type === KeyType::Char && ($msg->rune === 'd' || $msg->rune === 'D')) {
            return $this->armDelete();
        }

        // 'n' or 'N' - create a playlist: library picker, typed name, then
        // the real POST [S-console-once-14b]. Only from a settled list.
        if (
            $msg->type === KeyType::Char
            && ($msg->rune === 'n' || $msg->rune === 'N')
            && !$msg->ctrl
            && !$msg->alt
            && !$this->loading
            && $this->error === null
        ) {
            return $this->armCreate();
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
        $next->pendingCreate = null;

        return $next;
    }

    private function withPendingDelete(?CollectionPendingAction $pending): self
    {
        $next = clone $this;
        $next->pendingDelete = $pending;

        return $next;
    }

    private function withPendingCreate(?PlaylistCreateState $pending): self
    {
        $next = clone $this;
        $next->pendingCreate = $pending;

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function armCreate(): array
    {
        return [
            $this->withPendingCreate(PlaylistCreateState::loading()),
            Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->api->libraries()->then(
                static function (array $libraries): CreateLibrariesLoadedMsg {
                    $rows = [];
                    foreach ($libraries as $library) {
                        $rows[] = ['id' => $library->id, 'name' => $library->name];
                    }

                    return new CreateLibrariesLoadedMsg($rows);
                },
                static function (\Throwable $e): PlaylistCreateFailedMsg|SessionExpiredMsg {
                    return $e instanceof AuthError
                        ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                        : new PlaylistCreateFailedMsg(Lang::t('playlist.create_libraries_failed'), PlaylistCreateFailedMsg::STAGE_LIBRARIES);
                },
            )),
        ];
    }

    /** @return array{self, ?\Closure} */
    private function handleCreateKey(KeyMsg $msg): array
    {
        $state = $this->pendingCreate;
        if ($state === null) {
            return [$this, null];
        }

        if ($msg->type === KeyType::Escape) {
            if ($state->phase === PlaylistCreateState::PHASE_NAME) {
                return [$this->withPendingCreate($state->toLibraryPhase()), null];
            }

            if ($state->phase === PlaylistCreateState::PHASE_SUBMIT) {
                // The POST is in flight; keys wait for its verdict.
                return [$this, null];
            }

            return [$this->withPendingCreate(null), Cmd::send(ShowToastMsg::info(Lang::t('playlist.create_cancelled')))];
        }

        if ($state->phase === PlaylistCreateState::PHASE_LOADING) {
            return [$this, null];
        }

        if ($state->phase === PlaylistCreateState::PHASE_LIBRARY) {
            if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
                return [$this->withPendingCreate($state->prevLibrary()), null];
            }

            if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
                return [$this->withPendingCreate($state->nextLibrary()), null];
            }

            if ($msg->type === KeyType::Enter) {
                if ($state->libraries === []) {
                    return [$this, null];
                }

                return [$this->withPendingCreate($state->toNamePhase()), null];
            }

            return [$this, null];
        }

        if ($state->phase === PlaylistCreateState::PHASE_SUBMIT) {
            return [$this, null];
        }

        // PHASE_NAME: modifier-free typing only, same law as the typed
        // delete-confirm accumulation [M-CONSOLE-65]; space rides its own
        // key type with a ' ' rune [SearchScreen/FilterBar shape].
        if (
            ($msg->type === KeyType::Char || $msg->type === KeyType::Space)
            && $msg->rune !== ''
            && !$msg->ctrl
            && !$msg->alt
        ) {
            return [$this->withPendingCreate($state->withNameTyped($msg->rune)), null];
        }

        if ($msg->type === KeyType::Backspace) {
            return [$this->withPendingCreate($state->backspace()), null];
        }

        if ($msg->type === KeyType::Enter) {
            if ($state->name === '' || $state->libraryId() === '') {
                return [$this, null];
            }

            return $this->executeCreate($state->name, $state->libraryId());
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function executeCreate(string $name, string $libraryId): array
    {
        $next = clone $this;
        $next->pendingCreate = $next->pendingCreate?->toSubmitPhase();
        $next->error = null;

        return [
            $next,
            Cmd::promise(function () use ($name, $libraryId): \React\Promise\PromiseInterface {
                return $this->api->createPlaylist($name, $libraryId)->then(
                    fn (): PlaylistCreatedMsg => new PlaylistCreatedMsg($name),
                    static function (\Throwable $e): PlaylistCreateFailedMsg|SessionExpiredMsg {
                        return $e instanceof AuthError
                            ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                            : new PlaylistCreateFailedMsg(Lang::t('playlist.create_failed'), PlaylistCreateFailedMsg::STAGE_CREATE);
                    },
                );
            }),
        ];
    }

    private function createOverlay(): string
    {
        $state = $this->pendingCreate;
        if ($state === null) {
            return '';
        }

        if ($state->phase === PlaylistCreateState::PHASE_LOADING) {
            return '  ' . Lang::t('playlist.create_libraries_loading') . "\n\n";
        }

        if ($state->phase === PlaylistCreateState::PHASE_SUBMIT) {
            return '  ' . str_replace('{name}', $state->name, Lang::t('playlist.create_submitting')) . "\n\n";
        }

        if ($state->phase === PlaylistCreateState::PHASE_LIBRARY) {
            if ($state->libraries === []) {
                return '  ' . Lang::t('playlist.create_empty_notice') . "\n\n";
            }

            return '  ' . Lang::t('playlist.create_picker_title') . "\n"
                . '  ▶ ' . Width::truncate($state->libraryName(), max(8, $this->cols - 6)) . "\n"
                . '  ' . Lang::t('playlist.create_picker_hint') . "\n\n";
        }

        return '  ' . Lang::t('playlist.create_name_prompt') . $state->name . "\n"
            . '  ' . Lang::t('playlist.create_name_hint') . "\n\n";
    }

    /** @return array{self, ?\Closure} */
    private function openSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $item = $this->items[$this->selectedIndex];

        return [$this, Cmd::send(new OpenDetailMsg($item->id, $item->name, 'collection'))];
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
        // The create overlay takes the screen over the list — including the
        // empty-list case: n-from-empty is the first-run creation path
        // [S-console-once-14b].
        if ($this->pendingCreate !== null) {
            [$visible, $offset] = $this->listWindow($this->items, hiddenRows: 4);

            $lines = [];
            foreach ($visible as $relative => $item) {
                $prefix = $offset + $relative === $this->selectedIndex ? '▶ ' : '  ';
                $lines[] = $prefix . $this->renderItem($item);
            }

            return "\n\n" . $this->createOverlay() . implode("\n", $lines);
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

            // The in-body colon cancel footer is extinct [S-screens-21]:
            // the status bar now spells 'Esc  cancel' for this frame (hintBar).
            return $prompt . implode("\n", $lines);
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
