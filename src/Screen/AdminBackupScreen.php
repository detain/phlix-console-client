<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminBackupsClient;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminBackupActionDoneMsg;
use Phlix\Console\Msg\AdminBackupActionFailedMsg;
use Phlix\Console\Msg\AdminBackupFailedMsg;
use Phlix\Console\Msg\AdminBackupScheduleUpdatedMsg;
use Phlix\Console\Msg\AdminBackupsLoadedMsg;
use Phlix\Console\Msg\AdminBackupsPartialMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Bytes;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\EmbeddedForm;
use Phlix\Console\Ui\Table;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * The admin Backup surface: a windowed {@see Table} of every backup archive
 * (Label/ID · Created · Size · S3) plus a schedule line (auto-interval,
 * retention, next run) driven by lifecycle actions.
 *
 * Actions operate on the selected backup or the schedule: `c` create (with an
 * optional inline label via a sugar-forms input — empty allowed → null), `x`
 * delete (a y/n confirm), `R` restore (a STRONG confirm whose prompt warns it
 * OVERWRITES current data — it fires only after the word `restore` is typed,
 * never on a reflex `y`), `s` upload to S3 (a y/n
 * confirm), `e` edit the schedule (a small two-field numeric sugar-forms form,
 * each validated > 0 and within the server's int domain), `r` refresh. On success the server `message` is toasted
 * and the list (and schedule, when changed) refetched; on failure the server
 * `error` is toasted and the list left unchanged; an auth failure surfaces a
 * session expiry. The two fetch legs fail independently: a rejected schedule
 * leg keeps the loaded list and shows its own message inline on the schedule
 * line [review console-admin-012].
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient god-client field — the sub-client is local too).
 * Stable collaborators are readonly; the
 * loaded data, selection, busy flag, the pending confirm, and the embedded
 * label / schedule forms are private mutable view state set via clone-mutate
 * (the established screen idiom).
 *
 * SCOPE: list + schedule + create / delete / restore / S3-upload / edit-schedule
 * only. S3 download and the config-file editor are deferred.
 */
final class AdminBackupScreen implements Breadcrumbed, Themed, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use TranslatesAuthErrors;
    use HostsConfirmGate;
    use EmbeddedForm;

    // [review phlix-console-admin-005] the load failure routes through Lang::t at the
    // call site — a const would freeze the English sentence at class-load time.
    private const HINT = 'c  create      x  delete      R  restore      s  upload-S3      e  schedule      r  refresh      q/Esc  back';
    private const LABEL_HINT = '↵  create      Esc  cancel';
    private const SCHEDULE_HINT = '↵  save      Esc  cancel';

    /** Confirmable actions armed before firing. */
    private const ACTION_DELETE = 'delete';
    private const ACTION_RESTORE = 'restore';
    private const ACTION_UPLOAD_S3 = 'upload-s3';

    /** The fixed app word a restore demands [review phlix-console-admin-004]; a bare 'y' must never overwrite [review console__admin #009]. */
    private const RESTORE_WORD = 'restore';

    /**
     * The schedule fields' server ceiling, mirrored from the server schema.
     * The server declares no maximum below its int type: PUT
     * /api/v1/admin/backup/schedule is documented `auto_backup_interval_days`
     * int >= 0 / `retention_count` int >= 1 (phlix-server README, API table) and
     * BackupController::updateSchedule() enforces exactly that behind `(int)`
     * casts, which {@see \Phlix\Admin\Dto\BackupConfig} then stores as readonly
     * int properties. Above PHP_INT_MAX those casts saturate — and the console
     * reads its own field through Form::int()'s `(int)` cast too — so an
     * unbounded validator would ship a different number than the operator
     * typed [review console-admin-044].
     */
    private const MAX_SCHEDULE_VALUE = PHP_INT_MAX;

    /** @var list<Backup> */
    private array $backups = [];
    private ?BackupSchedule $schedule = null;
    private bool $loaded = false;
    private ?string $error = null;

    /** The schedule leg of the last fetch was rejected — the inline schedule-line error [review console-admin-012]. */
    private ?string $scheduleError = null;

    private int $selected = 0;

    /** A fetch is in flight (a dispatched mutation rides `$actionBusy`). */
    private bool $busy = false;

    /** The embedded create-label form while the label input is open, else null. */
    private ?Form $labelForm = null;

    /** The embedded schedule-edit form while open, else null. */
    private ?Form $scheduleForm = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminBackupsClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd();
    }

    // ---- fetch ---------------------------------------------------------

    /**
     * Fetch the list AND the schedule together; surface both via one Msg.
     * The legs fail independently [review console-admin-012]: a rejected
     * list leg blanks the screen with the whole-surface error, while a
     * rejected schedule leg keeps the list and shows its own distinct
     * message inline on the schedule line.
     */
    private function fetchCmd(): \Closure
    {
        $admin = $this->admin;

        return Cmd::promise(static fn () => $admin->backups()->then(
            /**
             * @param list<Backup> $backups
             * @return PromiseInterface<Msg>
             */
            static fn (array $backups): PromiseInterface => $admin->backupSchedule()->then(
                static fn (BackupSchedule $schedule): Msg => new AdminBackupsLoadedMsg($backups, $schedule),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new AdminBackupsPartialMsg($backups, Lang::t('admin.backup.schedule_load_failed')),
                ),
            ),
        )->then(
            static fn (Msg $msg): Msg => $msg,
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminBackupFailedMsg(Lang::t('admin.backup.load_failed'))),
        ));
    }

    /**
     * Build the command for a fired action: the mutation fires only when the
     * command is dispatched, then maps to a done/failed Msg with the given
     * success message (the server's own message).
     *
     * @param \Closure(): PromiseInterface<string> $mutation
     */
    private function actionCmd(\Closure $mutation, string $fallback): \Closure
    {
        return Cmd::promise(static fn () => $mutation()->then(
            static fn (string $message): Msg => new AdminBackupActionDoneMsg($message === '' ? $fallback : $message),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminBackupActionFailedMsg(ExceptionSentences::sentence($e, 'admin-backup-screen'))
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
        // An open embedded form captures all keys.
        if ($this->labelForm !== null) {
            return $this->updateLabel($msg, $this->labelForm);
        }
        if ($this->scheduleForm !== null) {
            return $this->updateSchedule($msg, $this->scheduleForm);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminBackupsLoadedMsg) {
            return [$this->withBackups($msg->backups, $msg->schedule), null];
        }
        if ($msg instanceof AdminBackupsPartialMsg) {
            return [$this->withPartialBackups($msg->backups, $msg->message), null];
        }
        if ($msg instanceof AdminBackupFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminBackupActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminBackupActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }
        if ($msg instanceof AdminBackupScheduleUpdatedMsg) {
            return $this->onScheduleUpdated($msg);
        }

        return [$this, null];
    }

    /**
     * The create-label and schedule forms — the two embedded surfaces the
     * {@see EmbeddedForm} concern drives and the `/`/`:` gate must watch.
     *
     * @return list<?Form>
     */
    protected function embeddedForms(): array
    {
        return [$this->labelForm, $this->scheduleForm];
    }

    public function view(): string
    {
        if ($this->labelForm !== null) {
            return Chrome::frame(Lang::t('admin.backup.title_create'), $this->labelBody($this->labelForm), self::LABEL_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }
        if ($this->scheduleForm !== null) {
            return Chrome::frame(Lang::t('admin.backup.title_schedule'), $this->scheduleBody($this->scheduleForm), self::SCHEDULE_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.backup.title'), $this->body(), self::HINT . Table::positionIndicator(count($this->backups), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // An armed confirm captures y/n/Esc before anything else — the single
        // state machine lives in Ui/ConfirmGate [review phlix-console-admin-024].
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fire($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: fn (ConfirmGate $next): array => [$this->withPending($next), null],
            );

            return $handled ?? [$this, null];
        }

        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->moveSelection(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveSelection(1), null];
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
        if ($this->busy || $this->actionBusy) {
            return [$this, null];
        }
        if ($rune === 'c') {
            return [$this->openLabel(), null];
        }
        if ($rune === 'e') {
            return [$this->openSchedule(), null];
        }

        // The remaining keys are per-row actions; they need a selected backup.
        $backup = $this->selectedBackup();
        if ($backup === null) {
            return [$this, null];
        }

        return match ($rune) {
            'x' => [$this->arm(self::ACTION_DELETE, $backup), null],
            'R' => [$this->arm(self::ACTION_RESTORE, $backup), null],
            's' => [$this->arm(self::ACTION_UPLOAD_S3, $backup), null],
            default => [$this, null],
        };
    }

    // ---- create-label input (embedded sugar-forms) ---------------------

    /**
     * Drive the embedded create-label form. sugar-forms' Form returns
     * Cmd::quit() on submit/abort; we intercept that — a submit (with an
     * optional, possibly-empty label) creates the backup, an abort cancels.
     *
     * @return array{self, ?\Closure}
     */
    private function updateLabel(Msg $msg, Form $form): array
    {
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->closeLabel(), null];
        }

        if ($state === 'submit') {
            $label = trim($next->getString('label'));

            return [$this->closeLabel()->working()->withAction(), $this->actionCmd(
                fn (): PromiseInterface => $this->admin->createBackup($label === '' ? null : $label),
                Lang::t('admin.backup.toast_created'),
            )];
        }

        return [$this->withLabelForm($next), $cmd];
    }

    private static function buildLabelForm(): Form
    {
        return Form::new(
            Input::new('label')
                ->withTitle(Lang::t('admin.backup.field_label_title'))
                ->withPlaceholder(Lang::t('admin.backup.field_label_placeholder')),
        );
    }

    // ---- schedule-edit form (embedded sugar-forms) ---------------------

    /**
     * Drive the embedded schedule-edit form. On submit both numeric fields
     * (each validated > 0 by the form) are pushed to the server and the
     * refreshed schedule is swapped in; an abort cancels.
     *
     * @return array{self, ?\Closure}
     */
    private function updateSchedule(Msg $msg, Form $form): array
    {
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->closeSchedule(), null];
        }

        if ($state === 'submit') {
            // sugar-forms gates submit on field validation, so both fields are
            // guaranteed whole numbers > 0 within the server's int domain here
            // (see their isPositiveInt / isWithinServerMax validators): an
            // invalid value keeps the form open with an inline error and never
            // reaches this branch.
            $interval = $next->getInt('interval');
            $retention = $next->getInt('retention');

            return [$this->closeSchedule()->working()->withAction(), Cmd::promise(fn () => $this->admin->updateBackupSchedule($interval, $retention)->then(
                static fn (BackupSchedule $schedule): Msg => new AdminBackupScheduleUpdatedMsg($schedule),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new AdminBackupActionFailedMsg(ExceptionSentences::sentence($e, 'admin-backup-screen'))
                ),
            ))];
        }

        return [$this->withScheduleForm($next), $cmd];
    }

    /** A two-field numeric form pre-filled from the current schedule. */
    private function buildScheduleForm(): Form
    {
        $schedule = $this->schedule;
        $interval = $schedule !== null ? (string) $schedule->autoBackupIntervalDays : '';
        $retention = $schedule !== null ? (string) $schedule->retentionCount : '';

        // sugar-forms chains validators in attach order and shows the first
        // failure, so the > 0 rule keeps its message for zero/junk and the
        // server-max rule owns the over-int-domain case.
        $maxError = Lang::t('admin.backup.err_max_value', ['max' => self::MAX_SCHEDULE_VALUE]);

        return Form::new(
            Input::new('interval')
                ->withTitle(Lang::t('admin.backup.field_interval_title'))
                ->withPlaceholder('7')
                ->withValue($interval)
                ->validation(static fn (string $v): bool => self::isPositiveInt($v), Lang::t('admin.backup.err_positive_int'))
                ->validation(static fn (string $v): bool => self::isWithinServerMax($v), $maxError),
            Input::new('retention')
                ->withTitle(Lang::t('admin.backup.field_retention_title'))
                ->withPlaceholder('5')
                ->withValue($retention)
                ->validation(static fn (string $v): bool => self::isPositiveInt($v), Lang::t('admin.backup.err_positive_int'))
                ->validation(static fn (string $v): bool => self::isWithinServerMax($v), $maxError),
        );
    }

    /** A value is a positive whole number (the schedule fields' rule). */
    private static function isPositiveInt(string $value): bool
    {
        return ctype_digit($value) && (int) $value > 0;
    }

    /**
     * A digit string the server can actually store: within the int domain the
     * schedule endpoint casts into (see {@see self::MAX_SCHEDULE_VALUE} for the
     * citation). Compared on the digit string — an `(int)` cast of an
     * over-domain value saturates, which is the very drift this rule rejects.
     */
    private static function isWithinServerMax(string $value): bool
    {
        if (!ctype_digit($value)) {
            return false;
        }

        $digits = ltrim($value, '0');
        if ($digits === '') {
            $digits = '0';
        }
        $max = (string) self::MAX_SCHEDULE_VALUE;

        // Equal-length digit strings compare lexicographically; a longer one is
        // always the larger number (leading zeros are gone).
        if (strlen($digits) !== strlen($max)) {
            return strlen($digits) < strlen($max);
        }

        return $digits <= $max;
    }

    // ---- actions -------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function fire(ConfirmGate $gate): array
    {
        $backup = $gate->payload;
        if (!$backup instanceof Backup) {
            throw new \LogicException('AdminBackupScreen: a backup gate must carry a Backup payload.');
        }

        $id = $backup->id;
        [$mutation, $fallback] = match ($gate->label) {
            self::ACTION_DELETE => [fn (): PromiseInterface => $this->admin->deleteBackup($id), Lang::t('admin.backup.toast_deleted')],
            self::ACTION_RESTORE => [fn (): PromiseInterface => $this->admin->restoreBackup($id), Lang::t('admin.backup.toast_restored')],
            default => [fn (): PromiseInterface => $this->admin->uploadBackupToS3($id), Lang::t('admin.backup.toast_uploaded_s3')],
        };

        return [$this->working()->withAction(), $this->actionCmd($mutation, $fallback)];
    }

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminBackupActionDoneMsg $msg): array
    {
        // Refetch the list (and schedule) so the change shows.
        return [$this->actionLanded(), Cmd::batch(Cmd::send(ShowToastMsg::success($msg->message)), $this->fetchCmd())];
    }

    /** @return array{self, ?\Closure} */
    private function onScheduleUpdated(AdminBackupScheduleUpdatedMsg $msg): array
    {
        $next = $this->actionSettled();
        $next->schedule = $msg->schedule;
        $next->scheduleError = null;

        return [$next, Cmd::send(ShowToastMsg::success(Lang::t('admin.backup.toast_schedule_updated')))];
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;
        $next->scheduleError = null;
        $next->pending = null;

        return [$next, $next->fetchCmd()];
    }

    // ---- clone-mutate copies -------------------------------------------

    /** @param list<Backup> $backups */
    private function withBackups(array $backups, BackupSchedule $schedule): self
    {
        $next = clone $this;
        $next->backups = $backups;
        $next->schedule = $schedule;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->scheduleError = null;
        $next->pending = null;
        $next->selected = $backups === [] ? 0 : min($this->selected, count($backups) - 1);

        return $next;
    }

    /**
     * The list landed but the schedule leg was rejected [review
     * console-admin-012]: keep the table, remember the inline schedule
     * error, and clear any stale schedule so the line cannot show old data.
     *
     * @param list<Backup> $backups
     */
    private function withPartialBackups(array $backups, string $scheduleError): self
    {
        $next = clone $this;
        $next->backups = $backups;
        $next->schedule = null;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->scheduleError = $scheduleError;
        $next->pending = null;
        $next->selected = $backups === [] ? 0 : min($this->selected, count($backups) - 1);

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loaded = false;
        $next->busy = false;
        $next->scheduleError = null;
        $next->pending = null;

        return $next;
    }

    /** Enter the busy (in-flight) state, clearing any armed confirm. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;
        $next->pending = null;

        return $next;
    }

    private function arm(string $action, Backup $backup): self
    {
        // Each arm names verb + object + consequence [review phlix-console-admin-020];
        // an unknown verb is a programming error and fails loud now, not at render.
        $name = $backup->displayLabel();
        $gate = match ($action) {
            self::ACTION_DELETE => ConfirmGate::yesNo($action, Lang::t('admin.backup.confirm_delete', ['name' => $name]), $backup),
            self::ACTION_RESTORE => ConfirmGate::typedAutoFire(
                $action,
                Lang::t('admin.backup.confirm_restore', ['name' => $name]),
                $backup,
                self::RESTORE_WORD,
                codepointBudget: mb_strlen(self::RESTORE_WORD, 'UTF-8'),
            ),
            self::ACTION_UPLOAD_S3 => ConfirmGate::yesNo($action, Lang::t('admin.backup.confirm_upload_s3', ['name' => $name]), $backup),
            default => throw new \LogicException("AdminBackupScreen: no gate for action '{$action}'"),
        };

        $next = clone $this;
        $next->pending = $gate;

        return $next;
    }

    private function cancelPending(): self
    {
        $next = clone $this;
        $next->pending = null;

        return $next;
    }

    private function openLabel(): self
    {
        return $this->withLabelForm(self::buildLabelForm());
    }

    private function closeLabel(): self
    {
        return $this->withLabelForm(null);
    }

    private function withLabelForm(?Form $form): self
    {
        $next = clone $this;
        $next->labelForm = $form;
        $next->pending = null;

        return $next;
    }

    private function openSchedule(): self
    {
        return $this->withScheduleForm($this->buildScheduleForm());
    }

    private function closeSchedule(): self
    {
        return $this->withScheduleForm(null);
    }

    private function withScheduleForm(?Form $form): self
    {
        $next = clone $this;
        $next->scheduleForm = $form;
        $next->pending = null;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->backups);
        if ($count === 0) {
            return $this;
        }
        $selected = max(0, min($count - 1, $this->selected + $delta));
        if ($selected === $this->selected) {
            return $this;
        }
        $next = clone $this;
        $next->selected = $selected;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if (!$this->loaded && $this->error === null) {
            return "\n" . $this->scheduleLine() . "\n\n  " . Lang::t('admin.backup.loading');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->backups === []) {
            return "\n" . $this->scheduleLine() . "\n\n  " . Lang::t('admin.backup.empty') . "\n\n" . $this->statusLine();
        }

        $rows = [];
        foreach ($this->backups as $backup) {
            $rows[] = [
                $backup->displayLabel(),
                $backup->createdAt ?? '—',
                Bytes::human($backup->sizeBytes),
                $backup->isS3 ? '✓' : '–',
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.backup.col_label'), 'width' => 0],
            ['title' => Lang::t('admin.backup.col_created'), 'width' => 20],
            ['title' => Lang::t('admin.backup.col_size'), 'width' => 12, 'align' => 'right'],
            ['title' => 'S3', 'width' => 4, 'align' => 'right'],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());

        return "\n" . $this->scheduleLine() . "\n" . $table . "\n\n" . $this->statusLine();
    }

    /** The schedule summary line: interval, retention, and next run. */
    private function scheduleLine(): string
    {
        $schedule = $this->schedule;
        if ($schedule === null) {
            // The schedule leg of the last fetch was rejected — the error
            // rides on this line, never on the list [review console-admin-012].
            if ($this->scheduleError !== null) {
                return '  ' . Chrome::errorLine($this->scheduleError, $this->cols - 2, $this->theme());
            }

            return Chrome::clampLine(Lang::t('admin.backup.schedule_none'), $this->cols);
        }

        $next = $schedule->nextScheduledBackup ?? Lang::t('admin.backup.next_not_scheduled');

        // [review console-admin-026] the next-run leg is the server's clock
        // string, so the composed line has no bounded length — clamped at build
        // time or its wrap steals a row from the table viewport below.
        return Chrome::clampLine(Lang::t('admin.backup.schedule_line', [
            'interval' => $schedule->autoBackupIntervalDays,
            'retention' => $schedule->retentionCount,
            'next' => $next,
        ]), $this->cols);
    }

    /**
     * The status line under the table: the armed confirm prompt when one is
     * pending, else the busy note, else a hint.
     */
    private function statusLine(): string
    {
        // [review console-admin-026] every arm of this line is composed text
        // (an armed gate prompt carrying a server-supplied backup name, or a
        // hint) — clamped at build time so a wrap never steals a table row.
        $pending = $this->pending;
        if ($pending !== null) {
            return Chrome::clampLine('  ' . $pending->prompt(), $this->cols);
        }
        if ($this->busy || $this->actionBusy) {
            return Chrome::clampLine('  ' . Lang::t('admin.chrome.working'), $this->cols);
        }

        return Chrome::clampLine(Lang::t('admin.backup.hint_status'), $this->cols);
    }

    private function labelBody(Form $form): string
    {
        $lines = [Lang::t('admin.backup.label_intro'), ''];

        return implode("\n", $lines) . $form->view();
    }

    private function scheduleBody(Form $form): string
    {
        $lines = [Lang::t('admin.backup.schedule_intro'), ''];

        return implode("\n", $lines) . $form->view();
    }

    private function viewportRows(): int
    {
        // The frame body holds the schedule line, then the table (header + rule =
        // 2 extra rows), then a blank line + the status line. Window the data rows
        // to the body height less those chrome rows so the selected row is never
        // clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 5);
    }

    private function selectedBackup(): ?Backup
    {
        return $this->backups[$this->selected] ?? null;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.backup');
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

    /** @return list<Backup> */
    public function backupList(): array
    {
        return $this->backups;
    }

    public function schedule(): ?BackupSchedule
    {
        return $this->schedule;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function scheduleError(): ?string
    {
        return $this->scheduleError;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function isCreating(): bool
    {
        return $this->labelForm !== null;
    }

    public function isEditingSchedule(): bool
    {
        return $this->scheduleForm !== null;
    }
}
