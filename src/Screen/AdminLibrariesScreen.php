<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Dto\Admin\ScanJob;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaItemType;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminLibrariesFailedMsg;
use Phlix\Console\Msg\AdminLibrariesLoadedMsg;
use Phlix\Console\Msg\AdminLibraryActionDoneMsg;
use Phlix\Console\Msg\AdminLibraryActionFailedMsg;
use Phlix\Console\Msg\AdminLibraryScanHistoryFailedMsg;
use Phlix\Console\Msg\AdminLibraryScanHistoryLoadedMsg;
use Phlix\Console\Msg\AdminScanStatusLoadedMsg;
use Phlix\Console\Msg\AdminScanStatusTickMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\Table;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;

/**
 * The admin Libraries surface: a windowed {@see Table} of every media library
 * (Name · Type · Items) beside a status panel for the SELECTED library showing
 * its latest {@see ScanJob} readout.
 *
 * Row actions operate on the selected library: `s` scan (add new items), `R`
 * rescan (an inline y/n confirm — purge + rescan, so it is gated), `m`
 * match-metadata, `r` refresh the list. On a queued action the server `message`
 * is toasted and the selected library's scan-status is fetched immediately
 * (starting the live poll). ↑/↓ move the selection, re-fetching the new
 * selection's status and resetting the poll epoch.
 *
 * LIVE POLL: while the selected library's job {@see ScanJob::isActive()}, an
 * epoch-guarded {@see Cmd::tick} re-fetches scan-status for the CURRENT selection
 * and re-arms only while still active. The epoch is bumped on a selection change
 * and on leaving (Esc/q), so any in-flight tick / late status is dropped. A
 * status that resolves for a NON-CURRENT library id is dropped too (the
 * owner-tagged-async pattern).
 *
 * HONEST PROGRESS: the scan-job row carries no total / denominator, so the panel
 * shows a status badge + found/added/updated/removed counters + a truncated
 * current path + an error when failed — NOT a fake percentage bar.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * loaded data, selection, the selected library's status, the poll epoch, the busy
 * flag, and the armed confirm gate (rescan y/n or a destructive library action)
 * are private mutable view state set via clone-mutate (the established screen
 * idiom).
 *
 * SCOPE: list + scan/rescan/match + live status + a read-only scan-history
 * sub-view. Pressing `h` overlays a windowed {@see Table} of the selected
 * library's recent {@see ScanJob}s (newest first); while it is open ↑/↓ scroll
 * the history, `r` refetches it, and `h`/Esc closes the sub-view (Esc does NOT
 * pop the whole screen). The history is its own loading/empty/error state and is
 * owner-tagged with the libraryId (a history resolving after the selection moved
 * is dropped). The history is READ-ONLY: opening it does not disturb the live
 * scan-status poll, which keeps running for the selected library underneath.
 */
final class AdminLibrariesScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use TranslatesAuthErrors;
    use HostsConfirmGate;
    use GateBusyStates;

    /** Seconds between scan-status polls while the selected job is active. */
    private const STATUS_INTERVAL = 2.0;

    /** How many recent scan jobs to request for the history sub-view. */
    private const HISTORY_LIMIT = 20;

    // [review phlix-console-admin-005] both load failures route through Lang::t at the
    // call sites — a const would freeze the English sentence at class-load time.
    private const HINT = 'c  create      u  update      d  delete      p  prune      M  clear-metadata      A  clear-artwork      D  delete-all      s  scan      R  rescan      m  match      h  history      r  refresh      q/Esc  back';
    private const HISTORY_HINT = '↑/↓  scroll      r  refresh      h/Esc  close';
    private const CREATE_HINT = '↑↓  type      ↵  next field      Esc  cancel';
    private const UPDATE_HINT = '↑↓  type      ↵  update      Esc  cancel';

    /** The fields for the create/edit form, in order. */
    private const FORM_FIELDS = ['name', 'type', 'path'];

    /** @var list<Library> */
    private array $libraries = [];
    private bool $loaded = false;
    private ?string $error = null;

    private int $selected = 0;

    /** The selected library's latest scan-status, or null (no job / not yet loaded). */
    private ?ScanJob $status = null;

    /** The status-poll generation; an armed status tick / fetch carries this. */
    private int $pollEpoch = 0;

    /** A fetch is in flight (a dispatched mutation rides `$actionBusy`). */
    private bool $busy = false;

    /** Whether the read-only scan-history sub-view is overlaid. */
    private bool $historyOpen = false;

    /** Whether a history fetch has resolved (false = still loading). */
    private bool $historyLoaded = false;

    /** A history fetch error, or null. */
    private ?string $historyError = null;

    /** @var list<ScanJob> The selected library's recent scan jobs (newest first). */
    private array $history = [];

    /** The cursor row within the history list. */
    private int $historySelected = 0;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminLibrariesClient $admin,
        private readonly LibrariesStore $librariesStore,
        private readonly MediaStore $mediaStore,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    // ---- library administration state -------------------------------------

    /** Whether the create/edit form is open. */
    private bool $formOpen = false;

    /** 'create' or 'update'. */
    private string $formMode = 'create';

    /** The library being edited (for update mode), or null for create. */
    private ?Library $formLibrary = null;

    /** The current form field index (0=name, 1=type, 2=path). */
    private int $formFieldIndex = 0;

    /** @var array<string, string> The current form field values. */
    private array $formValues = ['name' => '', 'type' => '', 'path' => ''];

    public function init(): \Closure
    {
        return $this->fetchCmd();
    }

    // ---- fetch ---------------------------------------------------------

    private function fetchCmd(): \Closure
    {
        return Cmd::promise(fn () => $this->admin->libraries()->then(
            /** @param list<Library> $libraries */
            static fn (array $libraries): Msg => new AdminLibrariesLoadedMsg($libraries),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminLibrariesFailedMsg(Lang::t('admin.libraries.load_failed'))),
        ));
    }

    /**
     * Fetch the given library's scan-status under the caller-supplied poll epoch
     * (passed at issue time), tagging the resolved Msg with the library id (so a
     * status for a since-changed selection is dropped) and the epoch (so a stale
     * generation's status is dropped instead of arming a second tick chain).
     */
    private function statusFetchCmd(string $libraryId, int $epoch): \Closure
    {
        return Cmd::promise(fn (): PromiseInterface => $this->admin->libraryScanStatus($libraryId)->then(
            static fn (?ScanJob $job): Msg => new AdminScanStatusLoadedMsg($libraryId, $job, $epoch),
            // A failed status poll is best-effort — keep the last-known readout,
            // never crash; surface only an auth failure.
            static fn (\Throwable $e): ?Msg => self::expiredOrNull($e, null),
        ));
    }

    private function statusTickCmd(int $epoch): \Closure
    {
        return Cmd::tick(self::STATUS_INTERVAL, static fn (): Msg => new AdminScanStatusTickMsg($epoch));
    }

    /**
     * Fetch the given library's scan-history, tagging the resolved Msg with the
     * library id so a history for a since-changed selection is dropped (the
     * owner-tagged-async pattern). This is read-only and does NOT touch the
     * scan-status poll. A failure surfaces an in-history error (auth → session
     * expiry).
     */
    private function historyFetchCmd(string $libraryId): \Closure
    {
        return Cmd::promise(fn (): PromiseInterface => $this->admin->libraryScanHistory($libraryId, self::HISTORY_LIMIT)->then(
            /** @param list<ScanJob> $history */
            static fn (array $history): Msg => new AdminLibraryScanHistoryLoadedMsg($libraryId, $history),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminLibraryScanHistoryFailedMsg(Lang::t('admin.libraries.history_failed'))),
        ));
    }

    /**
     * Build the command for a fired action: the mutation fires only when the
     * command is dispatched, then maps to a done/failed Msg with the given
     * success message. On success, the browse
     * caches (LibrariesStore + MediaStore) are invalidated so the user sees
     * fresh data when they navigate back.
     *
     * @param \Closure(): PromiseInterface<string> $mutation
     */
    private function actionCmd(\Closure $mutation): \Closure
    {
        return Cmd::promise(fn () => $mutation()->then(
            function (string $message): Msg {
                // Invalidate browse caches so navigating back shows fresh data.
                $this->librariesStore->invalidate();
                $this->mediaStore->invalidate();

                return new AdminLibraryActionDoneMsg($message);
            },
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminLibraryActionFailedMsg(ExceptionSentences::sentence($e, 'admin-libraries-screen'))
            ),
        ));
    }

    // ---- update --------------------------------------------------------

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminLibrariesLoadedMsg) {
            return $this->onLibrariesLoaded($msg->libraries);
        }
        if ($msg instanceof AdminLibrariesFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminScanStatusLoadedMsg) {
            return $this->onStatusLoaded($msg->libraryId, $msg->pollEpoch, $msg->job);
        }
        if ($msg instanceof AdminScanStatusTickMsg) {
            return $this->onStatusTick($msg->epoch);
        }
        if ($msg instanceof AdminLibraryActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminLibraryActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }
        if ($msg instanceof AdminLibraryScanHistoryLoadedMsg) {
            return $this->onHistoryLoaded($msg->libraryId, $msg->history);
        }
        if ($msg instanceof AdminLibraryScanHistoryFailedMsg) {
            return [$this->withHistoryError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->formOpen) {
            $title = $this->formMode === 'create'
                ? Lang::t('admin.libraries.title_create')
                : Lang::t('admin.libraries.title_update');
            $hint = $this->formMode === 'create' ? self::CREATE_HINT : self::UPDATE_HINT;

            return Chrome::frame($title, $this->formBody(), $hint, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }
        if ($this->historyOpen) {
            return Chrome::frame(Lang::t('admin.libraries.title_history'), $this->historyBody(), self::HISTORY_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.libraries.title'), $this->body(), self::HINT . Table::positionIndicator(count($this->libraries), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // The form captures ALL input while open.
        if ($this->formOpen) {
            return $this->handleFormKey($msg);
        }
        // The history sub-view owns ALL input while open (it never coexists with an
        // armed rescan), so it is checked before anything else.
        if ($this->historyOpen) {
            return $this->handleHistoryKey($msg);
        }
        // An armed confirm (rescan y/n or a library action, typed or y/n) owns the
        // whole key capture until it is answered.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fireGate($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: fn (ConfirmGate $next): array => [$this->withPending($next), null],
            );

            return $handled ?? [$this, null];
        }

        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            // Leaving: bump the epoch so any in-flight tick / late status is dropped.
            return [$this->leaving(), Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Up) {
            return $this->moveSelection(-1);
        }
        if ($msg->type === KeyType::Down) {
            return $this->moveSelection(1);
        }
        if ($msg->type === KeyType::Char) {
            return $this->handleCharKey($msg->rune);
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleCharKey(string $rune): array
    {
        if ($rune === 'r') {
            return $this->refresh();
        }

        // `h` overlays the read-only scan-history sub-view for the selected library.
        // It is read-only (it does not touch the live status poll) but still needs a
        // selected library to fetch for.
        if ($rune === 'h') {
            return $this->openHistory();
        }

        // The remaining keys are per-row actions; they need a selected library and
        // an idle screen.
        if ($this->busy || $this->actionBusy) {
            return [$this, null];
        }
        $library = $this->selectedLibrary();
        if ($library === null) {
            return [$this, null];
        }

        return match ($rune) {
            // Create and update forms
            'c' => [$this->openCreateForm(), null],
            'u' => [$this->openUpdateForm($library), null],
            // Destructive actions (all require confirmation)
            'd' => [$this->armLibraryAction('delete', $library), null],
            'p' => [$this->armLibraryAction('prune', $library), null],
            'M' => [$this->armLibraryAction('clear-metadata', $library), null],
            'A' => [$this->armLibraryAction('clear-artwork', $library), null],
            'D' => [$this->armLibraryAction('delete-all', $library), null],
            // Existing scan actions
            's' => [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->scanLibrary($library->id))],
            'm' => [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->matchLibraryMetadata($library->id))],
            'R' => [$this->arm($library), null],
            default => [$this, null],
        };
    }

    /**
     * Execute the armed gate; the label routes to the rail it confirms. working()
     * clears the shared slot, so a fire is one-shot [review phlix-console-admin-024]
     * — the old library-action survived the fire armed, letting a stray second
     * keypress re-issue the mutation.
     *
     * @return array{self, ?\Closure}
     */
    private function fireGate(ConfirmGate $gate): array
    {
        $library = $gate->payload;
        if (!$library instanceof Library) {
            throw new \LogicException('AdminLibrariesScreen: a confirm gate must carry a Library payload.');
        }

        $mutation = match ($gate->label) {
            'rescan' => fn (): PromiseInterface => $this->admin->rescanLibrary($library->id),
            'delete' => fn (): PromiseInterface => $this->admin->deleteLibrary($library->id),
            'prune' => fn (): PromiseInterface => $this->admin->pruneLibrary($library->id),
            'clear-metadata' => fn (): PromiseInterface => $this->admin->clearMetadata($library->id),
            'clear-artwork' => fn (): PromiseInterface => $this->admin->clearArtwork($library->id),
            'delete-all' => fn (): PromiseInterface => $this->admin->deleteAllLibraryItems($library->id),
            default => throw new \LogicException("AdminLibrariesScreen: no rail for gate label '{$gate->label}'"),
        };

        return [$this->working()->withAction(), $this->actionCmd($mutation)];
    }

    /** @return array{self, ?\Closure} */
    private function handleFormKey(KeyMsg $msg): array
    {
        // Escape closes the form
        if ($msg->type === KeyType::Escape) {
            return [$this->closeForm(), null];
        }

        // Up/Down navigates between fields
        if ($msg->type === KeyType::Up) {
            return [$this->moveFormField(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveFormField(1), null];
        }

        // Enter advances to next field, or submits on the last field
        if ($msg->type === KeyType::Enter) {
            // On the last field, submit the form
            if ($this->formFieldIndex >= count(self::FORM_FIELDS) - 1) {
                return $this->submitForm();
            }

            // Otherwise, advance to next field
            return [$this->withFormField($this->formFieldIndex + 1), null];
        }

        // Character input: accumulate into current field.
        // Modifier-free typing only [review console__tuispec, M-CONSOLE-65 / CONSOLIDATED M16]:
        // ctrl/alt combos carry commands, not text.
        if ($msg->type === KeyType::Char && $msg->rune !== '' && !$msg->ctrl && !$msg->alt) {
            return [$this->typeInForm($msg->rune), null];
        }

        return [$this, null];
    }

    /**
     * Handle a key while the read-only history sub-view is open: ↑/↓ scroll the
     * history, `r` refetches it (for the still-selected library), `h`/Esc close the
     * sub-view back to the main list (NEVER popping the whole screen). All other keys
     * are no-ops — the underlying list / poll is untouched.
     *
     * @return array{self, ?\Closure}
     */
    private function handleHistoryKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'h')) {
            return [$this->closingHistory(), null];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->scrollHistory(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->scrollHistory(1), null];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->openHistory();
        }

        return [$this, null];
    }

    /**
     * Open (or refetch, on an in-history `r`) the read-only scan-history sub-view for
     * the selected library. A no-op when nothing is selected (the empty list). The
     * fetch is owner-tagged with the library id and does NOT disturb the live status
     * poll.
     *
     * @return array{self, ?\Closure}
     */
    private function openHistory(): array
    {
        $library = $this->selectedLibrary();
        if ($library === null) {
            return [$this, null];
        }

        return [$this->openingHistory(), $this->historyFetchCmd($library->id)];
    }

    // ---- async handlers ------------------------------------------------

    /**
     * The list arrived: store it, clamp the selection, and (when non-empty) fetch
     * the selected library's scan-status under a fresh poll epoch.
     *
     * @param list<Library> $libraries
     * @return array{self, ?\Closure}
     */
    private function onLibrariesLoaded(array $libraries): array
    {
        $next = $this->withLibraries($libraries);
        $library = $next->selectedLibrary();
        if ($library === null) {
            return [$next, null];
        }

        return [$next, $next->statusFetchCmd($library->id, $next->pollEpoch)];
    }

    /**
     * A scan-status resolved. Drop it unless it was issued under the CURRENT poll
     * epoch (a stale generation's fetch must not arm a second tick chain — the
     * poll-chain fork cure) and belongs to the CURRENTLY-selected library (the
     * owner tag). Store it; when the job is still active, arm the next poll tick
     * under the current epoch.
     *
     * @return array{self, ?\Closure}
     */
    private function onStatusLoaded(string $libraryId, int $pollEpoch, ?ScanJob $job): array
    {
        if ($pollEpoch !== $this->pollEpoch) {
            return [$this, null];
        }

        $library = $this->selectedLibrary();
        if ($library === null || $library->id !== $libraryId) {
            return [$this, null];
        }

        $next = $this->withStatus($job);
        if ($job !== null && $job->isActive()) {
            return [$next, $next->statusTickCmd($next->pollEpoch)];
        }

        return [$next, null];
    }

    /**
     * A poll tick fired. Drop a stale generation's tick (the selection moved / the
     * screen is leaving). Otherwise re-fetch the current selection's scan-status
     * under the same epoch (the re-arm happens when that status resolves & is still
     * active).
     *
     * @return array{self, ?\Closure}
     */
    private function onStatusTick(int $epoch): array
    {
        $library = $this->selectedLibrary();
        if ($epoch !== $this->pollEpoch || $library === null) {
            return [$this, null];
        }

        return [$this, $this->statusFetchCmd($library->id, $this->pollEpoch)];
    }

    /**
     * An action (scan/rescan/match) was queued: toast the server message, leave the
     * busy state, and immediately fetch the selected library's scan-status under a
     * FRESH epoch (which starts the live poll). The epoch bump is essential: an
     * action can be fired while a scan is already running (actions are gated on
     * `busy`/`actionBusy`, not on an active poll), so a tick may already be armed
     * under the old epoch — bumping strands it so only ONE live poll chain survives.
     *
     * @return array{self, ?\Closure}
     */
    private function onActionDone(AdminLibraryActionDoneMsg $msg): array
    {
        $next = $this->actionSettled();
        $next->pollEpoch = $this->pollEpoch + 1;
        $library = $next->selectedLibrary();
        $toast = Cmd::send(ShowToastMsg::success($msg->message === '' ? Lang::t('admin.libraries.job_queued') : $msg->message));
        if ($library === null) {
            return [$next, $toast];
        }

        return [$next, Cmd::batch($toast, $next->statusFetchCmd($library->id, $next->pollEpoch))];
    }

    /**
     * A scan-history resolved. Drop it unless the history sub-view is still open AND
     * it belongs to the CURRENTLY-selected library (the owner tag) — a history that
     * resolves after the selection moved or after the sub-view closed is ignored.
     * Otherwise store it, clamp the cursor, and mark the sub-view loaded.
     *
     * @param list<ScanJob> $history
     * @return array{self, ?\Closure}
     */
    private function onHistoryLoaded(string $libraryId, array $history): array
    {
        $library = $this->selectedLibrary();
        if (!$this->historyOpen || $library === null || $library->id !== $libraryId) {
            return [$this, null];
        }

        return [$this->withHistory($history), null];
    }

    // ---- selection / refresh -------------------------------------------

    /** @return array{self, ?\Closure} */
    private function moveSelection(int $delta): array
    {
        $count = count($this->libraries);
        if ($count === 0) {
            return [$this, null];
        }
        $selected = max(0, min($count - 1, $this->selected + $delta));
        if ($selected === $this->selected) {
            return [$this, null];
        }

        // Moving the selection bumps the poll epoch (stranding the old library's
        // poll) and clears the shown status, then fetches the new selection's
        // status. $selected is clamped into range, so the row is always present.
        $library = $this->libraries[$selected];
        $next = clone $this;
        $next->selected = $selected;
        $next->status = null;
        $next->pollEpoch = $this->pollEpoch + 1;

        return [$next, $next->statusFetchCmd($library->id, $next->pollEpoch)];
    }

    /**
     * Intentionally overrides GateBusyStates::refresh(): this screen's rotation
     * also bumps the poll epoch, which the trait body cannot know.
     *
     * @return array{self, ?\Closure}
     */
    private function refresh(): array
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;
        $next->status = null;
        $next->pending = null;
        $next->pollEpoch = $this->pollEpoch + 1;

        return [$next, $next->fetchCmd()];
    }

    // ---- clone-mutate copies -------------------------------------------

    /** @param list<Library> $libraries */
    private function withLibraries(array $libraries): self
    {
        $next = clone $this;
        $next->libraries = $libraries;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->pending = null;
        $next->selected = $libraries === [] ? 0 : min($this->selected, count($libraries) - 1);
        // A fresh list starts a fresh poll generation.
        $next->pollEpoch = $this->pollEpoch + 1;

        return $next;
    }

    private function withStatus(?ScanJob $status): self
    {
        $next = clone $this;
        $next->status = $status;

        return $next;
    }

    /** Open (or re-open for a refresh) the history sub-view in its loading state. */
    private function openingHistory(): self
    {
        $next = clone $this;
        $next->historyOpen = true;
        $next->historyLoaded = false;
        $next->historyError = null;
        $next->history = [];
        $next->historySelected = 0;

        return $next;
    }

    /** Close the history sub-view back to the main list, discarding its view state. */
    private function closingHistory(): self
    {
        $next = clone $this;
        $next->historyOpen = false;
        $next->historyLoaded = false;
        $next->historyError = null;
        $next->history = [];
        $next->historySelected = 0;

        return $next;
    }

    /** @param list<ScanJob> $history */
    private function withHistory(array $history): self
    {
        $next = clone $this;
        $next->history = $history;
        $next->historyLoaded = true;
        $next->historyError = null;
        $next->historySelected = $history === [] ? 0 : min($this->historySelected, count($history) - 1);

        return $next;
    }

    private function withHistoryError(string $error): self
    {
        $next = clone $this;
        $next->historyError = $error;
        $next->historyLoaded = false;

        return $next;
    }

    /** Move the history cursor by $delta, clamped into range (a no-op copy if empty). */
    private function scrollHistory(int $delta): self
    {
        $count = count($this->history);
        if ($count === 0) {
            return $this;
        }
        $next = clone $this;
        $next->historySelected = max(0, min($count - 1, $this->historySelected + $delta));

        return $next;
    }

    private function arm(Library $library): self
    {
        $name = $library->name === '' ? $library->id : $library->name;

        return $this->withPending(ConfirmGate::yesNo(
            'rescan',
            Lang::t('admin.libraries.confirm_rescan', ['name' => $name]),
            $library,
        ));
    }

    // ---- library administration helpers ---------------------------------

    /** Arm a destructive library action for confirmation. */
    private function armLibraryAction(string $action, ?Library $library): self
    {
        if ($library === null) {
            return $this;
        }

        return $this->withPending($this->libraryGate($action, $library));
    }

    /**
     * The consequence gate for an armed library action [review
     * phlix-console-admin-024]: every sentence byte-identical to the retired
     * LibraryPendingAction copy; the (y/n) suffix and the typed-word frame come
     * from ConfirmGate::prompt(). An unknown verb fails loud at arm time (the old
     * VO threw at render time, inside the status panel).
     */
    private function libraryGate(string $action, Library $library): ConfirmGate
    {
        $name = $library->name === '' ? $library->id : $library->name;

        return match ($action) {
            'delete' => ConfirmGate::yesNo(
                $action,
                Lang::t('admin.libraries.confirm_delete', ['name' => $name]),
                $library,
            ),
            'prune' => ConfirmGate::yesNo(
                $action,
                Lang::t('admin.libraries.confirm_prune', ['name' => $name]),
                $library,
            ),
            'clear-metadata' => ConfirmGate::yesNo(
                $action,
                Lang::t('admin.libraries.confirm_clear_metadata', ['name' => $name]),
                $library,
            ),
            'clear-artwork' => ConfirmGate::yesNo(
                $action,
                Lang::t('admin.libraries.confirm_clear_artwork', ['name' => $name]),
                $library,
            ),
            'delete-all' => ConfirmGate::typedAutoFire(
                $action,
                Lang::t('admin.libraries.confirm_delete_all', ['name' => $name]),
                $library,
                'delete',
            ),
            default => throw new \LogicException("AdminLibrariesScreen: no prompt for action '{$action}'"),
        };
    }

    /** Open the create library form. */
    private function openCreateForm(): self
    {
        $next = clone $this;
        $next->formOpen = true;
        $next->formMode = 'create';
        $next->formLibrary = null;
        $next->formFieldIndex = 0;
        $next->formValues = ['name' => '', 'type' => '', 'path' => ''];

        return $next;
    }

    /** Open the update library form pre-filled with the library's current values. */
    private function openUpdateForm(Library $library): self
    {
        $next = clone $this;
        $next->formOpen = true;
        $next->formMode = 'update';
        $next->formLibrary = $library;
        $next->formFieldIndex = 0;
        $next->formValues = [
            'name' => $library->name,
            'type' => $library->type,
            'path' => $library->paths[0] ?? '',
        ];

        return $next;
    }

    private function closeForm(): self
    {
        $next = clone $this;
        $next->formOpen = false;
        $next->formLibrary = null;
        $next->formValues = ['name' => '', 'type' => '', 'path' => ''];

        return $next;
    }

    private function moveFormField(int $delta): self
    {
        $count = count(self::FORM_FIELDS);
        $next = clone $this;
        $next->formFieldIndex = max(0, min($count - 1, $this->formFieldIndex + $delta));

        return $next;
    }

    private function withFormField(int $index): self
    {
        $count = count(self::FORM_FIELDS);
        $next = clone $this;
        $next->formFieldIndex = max(0, min($count - 1, $index));

        return $next;
    }

    private function typeInForm(string $char): self
    {
        $field = self::FORM_FIELDS[$this->formFieldIndex] ?? 'name';
        $next = clone $this;
        $next->formValues[$field] = $this->formValues[$field] . $char;

        return $next;
    }

    /**
     * Submit the create/update form.
     * @return array{self, ?\Closure}
     */
    private function submitForm(): array
    {
        $name = trim($this->formValues['name']);
        $type = trim($this->formValues['type']);
        $path = trim($this->formValues['path']);

        // Validate required fields
        if ($name === '' || $type === '' || $path === '') {
            return [$this->closeForm(), Cmd::send(ShowToastMsg::error(Lang::t('admin.libraries.err_required')))];
        }

        // Validate type is a valid library type
        if (!in_array($type, MediaItemType::validLibraryTypes(), true)) {
            return [$this->closeForm(), Cmd::send(ShowToastMsg::error(Lang::t('admin.libraries.err_invalid_type', ['type' => $type])))];
        }

        // Create or update
        if ($this->formMode === 'create') {
            return [$this->closeForm(), $this->actionCmd(fn (): PromiseInterface => $this->admin->createLibrary($name, $type, [$path]))];
        }

        // Update mode
        $library = $this->formLibrary;
        if ($library === null) {
            return [$this->closeForm(), Cmd::send(ShowToastMsg::error(Lang::t('admin.libraries.err_no_update')))];
        }

        // The id rides a by-value capture: formLibrary is a mutable property the
        // deferred closure could otherwise re-read torn (or absent) at run time.
        // S-cadmin-042: the update rail takes named params — no field bag here.
        $mutation = fn (): PromiseInterface => $this->admin->updateLibrary($library->id, $name, $type, [$path]);

        return [$this->closeForm(), $this->actionCmd($mutation)];
    }

    /** Bump the poll epoch so any in-flight tick / late status is stranded on exit. */
    private function leaving(): self
    {
        $next = clone $this;
        $next->pollEpoch = $this->pollEpoch + 1;
        $next->pending = null;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if (!$this->loaded && $this->error === null) {
            return "\n  " . Lang::t('admin.libraries.loading');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->libraries === []) {
            return "\n  " . Lang::t('admin.libraries.empty');
        }

        $rows = [];
        foreach ($this->libraries as $library) {
            $rows[] = [
                $library->name === '' ? '(unnamed)' : $library->name,
                $library->type === '' ? '—' : $library->type,
                (string) $library->itemCount,
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.libraries.col_name'), 'width' => 0],
            ['title' => Lang::t('admin.libraries.col_type'), 'width' => 16],
            ['title' => Lang::t('admin.libraries.col_items'), 'width' => 10, 'align' => 'right'],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());

        return "\n" . $this->headerLine() . "\n" . $table . "\n\n" . $this->statusPanel();
    }

    private function headerLine(): string
    {
        $count = count($this->libraries);

        return $count === 1
            ? Lang::t('admin.libraries.header_one')
            : Lang::t('admin.libraries.header_many', ['count' => $count]);
    }

    /**
     * The status panel for the selected library: the armed confirm prompt (rescan
     * y/n or a library action, typed or y/n) when one is pending, the busy note, or
     * the selected library's scan-job readout.
     */
    private function statusPanel(): string
    {
        // An armed confirm owns the status line until it is answered.
        if ($this->pending !== null) {
            return '  ' . $this->pending->prompt();
        }
        if ($this->busy || $this->actionBusy) {
            return '  ' . Lang::t('admin.chrome.working');
        }

        return $this->scanReadout();
    }

    /**
     * The create/update library form body: shows the three fields (name, type, path)
     * with the current field highlighted, and navigation hints.
     */
    private function formBody(): string
    {
        $lines = [];
        $validTypes = MediaItemType::validLibraryTypes();

        foreach (self::FORM_FIELDS as $index => $field) {
            $value = $this->formValues[$field] ?? '';
            $current = $index === $this->formFieldIndex;
            $prefix = $current ? '> ' : '  ';
            $label = ucfirst($field);

            if ($field === 'type') {
                // Show type selection
                $typeOptions = implode(', ', $validTypes);
                $display = $value === '' ? "[{$typeOptions}]" : $value . " ({$typeOptions})";
                $lines[] = "{$prefix}{$label}: {$display}";
            } else {
                $display = $value === '' ? '—' : $value;
                $lines[] = "{$prefix}{$label}: {$display}";
            }
        }

        $lines[] = '';
        $lines[] = '  ↑↓ navigate   Enter next/submit   Esc cancel';

        return "\n  " . ($this->formMode === 'create'
            ? Lang::t('admin.libraries.form_create_title')
            : Lang::t('admin.libraries.form_update_title')) . "\n\n" . implode("\n", $lines);
    }

    /**
     * An HONEST scan readout for the selected library: the status badge + counters
     * (found/added/updated/removed) + a truncated current path + an error when
     * failed. There is NO percentage — the job row carries no total.
     */
    private function scanReadout(): string
    {
        $job = $this->status;
        if ($job === null) {
            return Lang::t('admin.libraries.no_scan');
        }

        // [S-cadmin-006] fully catalog-composed: the line receives the
        // translated state word and the structured int counts, never a prose
        // blob. ScanJob carries no denominator, so the counters stay bare.
        $lines = [Lang::t('admin.libraries.scan_status_line', [
            'status' => Lang::t($job->stateLabel()),
            'found' => $job->itemsFound,
            'added' => $job->itemsAdded,
            'updated' => $job->itemsUpdated,
            'removed' => $job->itemsRemoved,
        ])];

        if ($job->currentPath !== null) {
            $lines[] = Width::truncate(Lang::t('admin.libraries.row_path', ['path' => $job->currentPath]), max(10, $this->cols - 4));
        }
        if ($job->error !== null) {
            $lines[] = Width::truncate(Lang::t('admin.libraries.row_error', ['error' => $job->error]), max(10, $this->cols - 4));
        }

        return implode("\n", $lines);
    }

    /**
     * The read-only scan-history sub-view body: a loading / error / empty state, or
     * a windowed table of the recent jobs (Type · Status · Found/+Added/~Updated/
     * -Removed · When) with the selected library's name in the header.
     */
    private function historyBody(): string
    {
        if (!$this->historyLoaded && $this->historyError === null) {
            return "\n  " . Lang::t('admin.libraries.history_loading');
        }
        if ($this->historyError !== null) {
            return "\n  {$this->historyError}\n\n  " . Lang::t('admin.libraries.history_retry_close');
        }
        if ($this->history === []) {
            return "\n  " . Lang::t('admin.libraries.history_empty') . "\n\n  " . Lang::t('admin.libraries.history_close');
        }

        $rows = [];
        foreach ($this->history as $job) {
            $rows[] = [
                $job->type === '' ? '—' : $job->type,
                $job->status === '' ? 'unknown' : $job->status,
                sprintf('%d / +%d ~%d -%d', $job->itemsFound, $job->itemsAdded, $job->itemsUpdated, $job->itemsRemoved),
                $this->historyWhen($job),
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.libraries.col_type'), 'width' => 14],
            ['title' => Lang::t('admin.libraries.col_status'), 'width' => 12],
            ['title' => Lang::t('admin.libraries.col_counts'), 'width' => 0],
            ['title' => Lang::t('admin.libraries.col_when'), 'width' => 22],
        ], $rows, $this->historySelected, $this->cols - 4, $this->historyViewportRows());

        return "\n" . $this->historyHeaderLine() . "\n" . $table;
    }

    private function historyHeaderLine(): string
    {
        $library = $this->selectedLibrary();
        $name = $library === null || $library->name === '' ? '(library)' : $library->name;
        $count = count($this->history);

        return $count === 1
            ? Lang::t('admin.libraries.history_header_one', ['name' => $name])
            : Lang::t('admin.libraries.history_header_many', ['name' => $name, 'count' => $count]);
    }

    /** The job's when-column: its completed time, else queued, else an em dash, truncated. */
    private function historyWhen(ScanJob $job): string
    {
        $when = $job->completedAt ?? $job->queuedAt;

        return $when === null ? '—' : Width::truncate($when, 22);
    }

    private function historyViewportRows(): int
    {
        // The history body holds the header line, then the table (header + rule = 2
        // extra rows). Window the data rows to the body height less that chrome.
        return max(1, Chrome::bodyHeight($this->rows) - 4);
    }

    private function viewportRows(): int
    {
        // The frame body holds the header line, then the table (header + rule = 2
        // extra rows), then a blank line + up to 3 status-panel lines (status, path,
        // error). Window the data rows to the body height less that chrome so the
        // selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 7);
    }

    private function selectedLibrary(): ?Library
    {
        return $this->libraries[$this->selected] ?? null;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.libraries');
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

    /** @return list<Library> */
    public function libraryList(): array
    {
        return $this->libraries;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function scanStatus(): ?ScanJob
    {
        return $this->status;
    }

    /** The current scan-status poll generation (an armed tick / fetch carries this). */
    public function pollEpoch(): int
    {
        return $this->pollEpoch;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    /** The armed rescan confirm's library, or null when no rescan is pending. */
    public function pendingRescan(): ?Library
    {
        $pending = $this->pending;
        if ($pending === null || $pending->label !== 'rescan') {
            return null;
        }
        $library = $pending->payload;

        return $library instanceof Library ? $library : null;
    }

    public function isHistoryOpen(): bool
    {
        return $this->historyOpen;
    }

    public function isHistoryLoaded(): bool
    {
        return $this->historyLoaded;
    }

    public function historyError(): ?string
    {
        return $this->historyError;
    }

    /** @return list<ScanJob> */
    public function historyList(): array
    {
        return $this->history;
    }

    public function historySelectedIndex(): int
    {
        return $this->historySelected;
    }
}
