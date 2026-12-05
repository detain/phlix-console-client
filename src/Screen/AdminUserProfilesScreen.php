<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminUserProfilesClient;
use Phlix\Console\Api\Dto\Admin\Profile;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminProfileActionDoneMsg;
use Phlix\Console\Msg\AdminProfileActionFailedMsg;
use Phlix\Console\Msg\AdminProfilesFailedMsg;
use Phlix\Console\Msg\AdminProfilesLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAdminParentalControlsMsg;
use Phlix\Console\Msg\ShowToastMsg;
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
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\Form;

/**
 * The admin viewer-profiles surface for ONE user, pushed from the AdminUsersScreen
 * (`P` on a selected user): a windowed {@see Table} of that user's profiles
 * (Name · Rating · Active ✓/– · PIN-for-admin ✓/–), driven by per-row actions.
 *
 * `c` opens an embedded sugar-forms create form (a name {@see Input} + a rating
 * {@see Select} of the seven content-rating ENUM labels, defaulting to `R`); on
 * submit the name is client-validated (1–50) and the SELECTED rating index is sent
 * as `rating`. `E` opens a pre-filled edit form (the current name + the rating
 * pre-selected from {@see Profile::ratingIndex()}); only CHANGED fields are sent.
 * `x` arms an inline (y/n) delete confirm. `p` opens a PIN input — the value is
 * client-validated to 4 OR 6 digits (a 5-digit / non-digit value re-opens with an
 * error and issues NO request) then POSTed. `k` arms an inline (y/n) clear-PIN
 * confirm (DELETE). `r` refreshes; ↑/↓ select; Esc/q → NavigateBack.
 *
 * Every form intercepts sugar-forms' own quit (abort → cancel / submit → validate
 * then act) so it never exits the app. On success the server message is toasted
 * and the list refetched; on failure the server `error` is toasted and the list is
 * left unchanged; an auth failure surfaces a session expiry.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * loaded data, selection, busy flag, the pending confirm, and the embedded forms
 * are private mutable view state set via clone-mutate (the established idiom).
 */
final class AdminUserProfilesScreen implements Breadcrumbed, Themed, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use TranslatesAuthErrors;
    use HostsConfirmGate;
    use GateBusyStates;

    // [review phlix-console-admin-005] the load failure routes through Lang::t at the
    // call site — a const would freeze the English sentence at class-load time.
    private const HINT = 'c  create      E  edit      x  delete      p  set-PIN      k  clear-PIN      r  refresh      q/Esc  back';
    private const FORM_HINT = 'Tab/↑↓  field      ⏎  save      Esc  cancel';
    private const PIN_HINT = '⏎  save      Esc  cancel';

    private const MAX_NAME = 50;

    /** Confirmable actions that arm an inline (y/n) prompt before firing. */
    private const ACTION_DELETE = 'delete';
    private const ACTION_CLEAR_PIN = 'clear-pin';

    /** @var list<Profile> */
    private array $profiles = [];
    private bool $loaded = false;
    private ?string $error = null;

    private int $selected = 0;

    /** A fetch is in flight (a dispatched mutation rides `$actionBusy`). */
    private bool $busy = false;

    /** The embedded create / edit form while open, else null. */
    private ?Form $form = null;

    /** The profile being edited (null while creating or with no form open). */
    private ?Profile $editing = null;

    /** The embedded set-PIN input while open, else null. */
    private ?Form $pinForm = null;

    /** The profile whose PIN is being set (null with no PIN form open). */
    private ?Profile $pinProfile = null;

    /** A client-side validation note shown above an open form, or null. */
    private ?string $formError = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminUserProfilesClient $admin,
        private readonly string $userId,
        private readonly string $userLabel,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd();
    }

    // ---- fetch ---------------------------------------------------------

    private function fetchCmd(): \Closure
    {
        return Cmd::promise(fn () => $this->admin->userProfiles($this->userId)->then(
            /** @param list<Profile> $profiles */
            static fn (array $profiles): Msg => new AdminProfilesLoadedMsg($profiles),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminProfilesFailedMsg(Lang::t('admin.user_profiles.load_failed'))),
        ));
    }

    /**
     * Map a profile-action mutation to the shared done / failed flow (toast +
     * refetch on success; the server `error` toasted on failure; an auth failure
     * to a session expiry). The mutation fires only when the command is
     * dispatched.
     *
     * @param \Closure(): PromiseInterface<string> $mutation
     */
    private function actionCmd(\Closure $mutation, string $fallback): \Closure
    {
        return Cmd::promise(static fn () => $mutation()->then(
            static fn (string $message): Msg => new AdminProfileActionDoneMsg($message === '' ? $fallback : $message),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminProfileActionFailedMsg(ExceptionSentences::sentence($e, 'admin-user-profiles-screen'))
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
        // An open embedded form / PIN input captures every other message.
        if ($this->form !== null) {
            return $this->updateForm($msg, $this->form);
        }
        if ($this->pinForm !== null && $this->pinProfile !== null) {
            return $this->updatePin($msg, $this->pinForm, $this->pinProfile);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminProfilesLoadedMsg) {
            return [$this->withProfiles($msg->profiles), null];
        }
        if ($msg instanceof AdminProfilesFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminProfileActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminProfileActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    /**
     * [review console__a11y, CU-007] While either embedded form focuses a text
     * field, printable keys belong to the field: the App's global `/`/`:` gate
     * asks this through {@see HostsTextInput} instead of hijacking them.
     */
    public function isEditingText(): bool
    {
        return $this->form?->focusedField() instanceof Input || $this->pinForm?->focusedField() instanceof Input;
    }

    public function view(): string
    {
        if ($this->form !== null) {
            $title = $this->editing !== null
                ? Lang::t('admin.user_profiles.title_edit')
                : Lang::t('admin.user_profiles.title_create');

            return Chrome::frame($title, $this->formBody($this->form), self::FORM_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }
        if ($this->pinForm !== null && $this->pinProfile !== null) {
            return Chrome::frame(Lang::t('admin.user_profiles.title_pin'), $this->pinBody($this->pinForm, $this->pinProfile), self::PIN_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.user_profiles.title'), $this->body(), self::HINT . Table::positionIndicator(count($this->profiles), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // An armed confirm captures y/n/Esc before anything else.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fire($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: static fn (): never => throw new \LogicException('AdminUserProfilesScreen: a y/n gate never types'),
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

        // The remaining keys mutate; they need an idle screen.
        if ($this->busy || $this->actionBusy) {
            return [$this, null];
        }
        // Create needs no selected profile; open it before the selection guard.
        if ($rune === 'c') {
            return [$this->openCreate(), null];
        }

        $profile = $this->selectedProfile();
        if ($profile === null) {
            return [$this, null];
        }

        return match ($rune) {
            'C' => [$this, Cmd::send(new OpenAdminParentalControlsMsg($profile->id, $profile->name))],
            'E' => [$this->openEdit($profile), null],
            'p' => [$this->openPin($profile), null],
            'x' => [$this->arm(self::ACTION_DELETE, $profile), null],
            'k' => [$this->arm(self::ACTION_CLEAR_PIN, $profile), null],
            default => [$this, null],
        };
    }

    /**
     * The confirmed arm: carry out the gate's action on its profile payload.
     *
     * [review phlix-console-admin-024] this replaced a per-confirm handler
     * method that re-implemented the y/n state machine.
     *
     * @return array{self, ?\Closure}
     */
    private function fire(ConfirmGate $gate): array
    {
        $profile = $gate->payload;
        if (!$profile instanceof Profile) {
            throw new \LogicException('AdminUserProfilesScreen: a confirm gate must carry a Profile payload.');
        }

        return match ($gate->label) {
            self::ACTION_DELETE => [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->deleteProfile($profile->id), Lang::t('admin.user_profiles.toast_deleted'))],
            self::ACTION_CLEAR_PIN => [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->clearProfilePin($profile->id), Lang::t('admin.user_profiles.toast_pin_cleared'))],
            default => throw new \LogicException("AdminUserProfilesScreen: no fire for gate label '{$gate->label}'."),
        };
    }

    // ---- create / edit form (embedded sugar-forms) ---------------------

    /**
     * Drive the embedded create / edit form. sugar-forms' Form returns Cmd::quit()
     * on submit/abort; we intercept that — an abort closes the form, a submit
     * client-validates (keeping the form open with an error note on a failure, so a
     * guaranteed-400 never round-trips) then fires the create / edit request.
     *
     * @return array{self, ?\Closure}
     */
    private function updateForm(Msg $msg, Form $form): array
    {
        /** @var array{0: Form, 1: ?\Closure} $result sugar-forms' Form::update returns Model's loose `:array`; narrow it. */
        $result = $form->update($msg);
        [$next, $cmd] = $result;

        if ($next->isAborted()) {
            return [$this->closeForm(), null];
        }
        if ($next->isSubmitted()) {
            return $this->editing !== null
                ? $this->submitEdit($next, $this->editing)
                : $this->submitCreate($next);
        }

        return [$this->withForm($next, $this->editing), $cmd];
    }

    /**
     * Validate + fire a create. An invalid name keeps the form open with an error
     * note and issues NO request; a valid name posts (with the selected rating
     * index) and (on the shared done/failed flow) toasts + refetches.
     *
     * @return array{self, ?\Closure}
     */
    private function submitCreate(Form $form): array
    {
        $name = trim($form->getString('name'));
        $rating = self::ratingIndexOf($form->getString('rating'));

        $error = self::validateName($name);
        if ($error !== null) {
            return [$this->reopenCreate($name, $rating, $error), null];
        }

        return [$this->closeForm()->working()->withAction(), $this->actionCmd(
            fn (): PromiseInterface => $this->admin->createProfile($this->userId, $name, $rating),
            Lang::t('admin.user_profiles.toast_created'),
        )];
    }

    /**
     * Validate + fire an edit. Only CHANGED fields are sent: an unchanged name is
     * omitted (null), and an unchanged rating index is omitted (null). A changed
     * name that fails validation keeps the form open with an error note and issues
     * NO request.
     *
     * @return array{self, ?\Closure}
     */
    private function submitEdit(Form $form, Profile $profile): array
    {
        $name = trim($form->getString('name'));
        $rating = self::ratingIndexOf($form->getString('rating'));

        $newName = $name === $profile->name ? null : $name;
        $newRating = $rating === $profile->ratingIndex() ? null : $rating;

        $error = $newName !== null ? self::validateName($newName) : null;
        if ($error !== null) {
            return [$this->reopenEdit($profile, $name, $rating, $error), null];
        }

        return [$this->closeForm()->working()->withAction(), $this->actionCmd(
            fn (): PromiseInterface => $this->admin->updateProfile($profile->id, $newName, $newRating),
            Lang::t('admin.user_profiles.toast_updated'),
        )];
    }

    /** The create form: name {@see Input} + rating {@see Select} (default `R`). */
    private static function buildCreateForm(): Form
    {
        return Form::new(
            Input::new('name')
                ->withTitle(Lang::t('admin.user_profiles.field_name'))
                ->withPlaceholder(Lang::t('admin.user_profiles.field_name_placeholder')),
            self::ratingSelect(Profile::DEFAULT_RATING_INDEX),
        );
    }

    /**
     * The edit form: name + rating, pre-filled from the profile (the rating
     * pre-selected from its 0-6 index).
     */
    private static function buildEditForm(Profile $profile): Form
    {
        return Form::new(
            Input::new('name')
                ->withTitle(Lang::t('admin.user_profiles.field_name'))
                ->withValue($profile->name),
            self::ratingSelect($profile->ratingIndex()),
        );
    }

    /** A rating Select of the seven ENUM labels, pre-selected by index. */
    private static function ratingSelect(int $index): Select
    {
        return Select::new('rating')
            ->withTitle(Lang::t('admin.user_profiles.field_rating_title'))
            ->withOptions(...Profile::RATINGS)
            ->withSelectedIndex($index);
    }

    /**
     * Map a selected rating LABEL back to its 0-6 index; an unknown label falls
     * back to the default (`R`).
     */
    private static function ratingIndexOf(string $label): int
    {
        $index = array_search($label, Profile::RATINGS, true);

        return $index === false ? Profile::DEFAULT_RATING_INDEX : $index;
    }

    /** Validate a profile name (1–50 chars after trim); null when valid. */
    private static function validateName(string $name): ?string
    {
        $length = mb_strlen($name);
        if ($length < 1 || $length > self::MAX_NAME) {
            return Lang::t('admin.user_profiles.err_name_length', ['max' => self::MAX_NAME]);
        }

        return null;
    }

    // ---- set-PIN input (embedded sugar-forms) --------------------------

    /**
     * Drive the embedded PIN input. An abort cancels; a submit client-validates the
     * PIN (4 OR 6 digits) — an invalid value re-opens the input with an error toast
     * and issues NO request — then POSTs the PIN.
     *
     * @return array{self, ?\Closure}
     */
    private function updatePin(Msg $msg, Form $form, Profile $profile): array
    {
        /** @var array{0: Form, 1: ?\Closure} $result sugar-forms' Form::update returns Model's loose `:array`; narrow it. */
        $result = $form->update($msg);
        [$next, $cmd] = $result;

        if ($next->isAborted()) {
            return [$this->closePin(), null];
        }
        if ($next->isSubmitted()) {
            return $this->submitPin($next->getString('pin'), $profile);
        }

        return [$this->withPinForm($next, $profile), $cmd];
    }

    /**
     * Validate + fire a set-PIN. An invalid PIN (not 4 or 6 digits) re-opens the
     * input with an error toast and issues no request; a valid PIN POSTs.
     *
     * @return array{self, ?\Closure}
     */
    private function submitPin(string $pin, Profile $profile): array
    {
        if (!self::isValidPin($pin)) {
            $fresh = self::buildPinForm();

            return [$this->withPinForm($fresh, $profile), Cmd::batch(
                Cmd::send(ShowToastMsg::error(Lang::t('admin.user_profiles.err_pin'))),
                $fresh->init(),
            )];
        }

        return [$this->closePin()->working()->withAction(), $this->actionCmd(
            fn (): PromiseInterface => $this->admin->setProfilePin($profile->id, $pin),
            Lang::t('admin.user_profiles.toast_pin_updated'),
        )];
    }

    private static function buildPinForm(): Form
    {
        return Form::new(
            Input::new('pin')
                ->withTitle(Lang::t('admin.user_profiles.field_pin_title'))
                ->withPassword(),
        );
    }

    /** A PIN is valid when it is exactly 4 OR 6 ASCII digits. */
    private static function isValidPin(string $pin): bool
    {
        return preg_match('/^(\d{4}|\d{6})$/', $pin) === 1;
    }

    // ---- post-action ---------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminProfileActionDoneMsg $msg): array
    {
        $toast = ShowToastMsg::success($msg->message === '' ? Lang::t('admin.user_profiles.toast_done') : $msg->message);

        return [$this->actionLanded(), Cmd::batch(Cmd::send($toast), $this->fetchCmd())];
    }

    // ---- clone-mutate copies -------------------------------------------

    /** @param list<Profile> $profiles */
    private function withProfiles(array $profiles): self
    {
        $next = clone $this;
        $next->profiles = $profiles;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->pending = null;
        $next->selected = $profiles === [] ? 0 : min($this->selected, count($profiles) - 1);

        return $next;
    }

    private function arm(string $action, Profile $profile): self
    {
        $next = clone $this;
        $next->pending = ConfirmGate::yesNo($action, $this->confirmQuestion($action, $profile), $profile);

        return $next;
    }

    // ---- form open / close / reopen ------------------------------------

    private function openCreate(): self
    {
        return $this->withForm(self::buildCreateForm(), null);
    }

    private function openEdit(Profile $profile): self
    {
        return $this->withForm(self::buildEditForm($profile), $profile);
    }

    private function openPin(Profile $profile): self
    {
        return $this->withPinForm(self::buildPinForm(), $profile);
    }

    /** Reopen a fresh create form pre-filled with the entered values + an error. */
    private function reopenCreate(string $name, int $rating, string $error): self
    {
        $form = Form::new(
            Input::new('name')->withTitle(Lang::t('admin.user_profiles.field_name'))->withValue($name),
            self::ratingSelect($rating),
        );
        $next = $this->withForm($form, null);
        $next->formError = $error;

        return $next;
    }

    /** Reopen a fresh edit form pre-filled with the entered values + an error. */
    private function reopenEdit(Profile $profile, string $name, int $rating, string $error): self
    {
        $form = Form::new(
            Input::new('name')->withTitle(Lang::t('admin.user_profiles.field_name'))->withValue($name),
            self::ratingSelect($rating),
        );
        $next = $this->withForm($form, $profile);
        $next->formError = $error;

        return $next;
    }

    private function closeForm(): self
    {
        return $this->withForm(null, null);
    }

    private function withForm(?Form $form, ?Profile $editing): self
    {
        $next = clone $this;
        $next->form = $form;
        $next->editing = $form === null ? null : $editing;
        $next->formError = null;
        $next->pending = null;
        // Opening a create/edit form supersedes any PIN input.
        $next->pinForm = null;
        $next->pinProfile = null;

        return $next;
    }

    private function closePin(): self
    {
        $next = clone $this;
        $next->pinForm = null;
        $next->pinProfile = null;

        return $next;
    }

    private function withPinForm(Form $form, Profile $profile): self
    {
        $next = clone $this;
        $next->pinForm = $form;
        $next->pinProfile = $profile;
        $next->pending = null;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->profiles);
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
            return "\n  " . Lang::t('admin.user_profiles.loading');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->profiles === []) {
            return "\n" . $this->headerLine() . "\n\n  " . Lang::t('admin.user_profiles.empty') . "\n\n" . $this->statusLine();
        }

        $rows = [];
        foreach ($this->profiles as $profile) {
            $rows[] = [
                $profile->name === '' ? '—' : $profile->name,
                $profile->contentRating === '' ? '—' : $profile->contentRating,
                $profile->isActive ? '✓' : '–',
                $profile->pinRequiredForAdmin ? '✓' : '–',
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.user_profiles.field_name'), 'width' => 0],
            ['title' => Lang::t('admin.user_profiles.col_rating'), 'width' => 10],
            ['title' => Lang::t('admin.user_profiles.col_active'), 'width' => 8],
            ['title' => 'PIN-admin', 'width' => 10],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());

        return "\n" . $this->headerLine() . "\n" . $table . "\n\n" . $this->statusLine();
    }

    /** The header: the owning user and the profile count. */
    private function headerLine(): string
    {
        return Lang::t('admin.user_profiles.header_line', ['user' => $this->userLabel, 'count' => $this->countLabel()]);
    }

    private function countLabel(): string
    {
        $count = count($this->profiles);

        return $count === 1
            ? Lang::t('admin.user_profiles.count_one')
            : Lang::t('admin.user_profiles.count_many', ['count' => $count]);
    }

    /**
     * The status line under the table: the armed confirm prompt when one is
     * pending, else a busy note, else a hint.
     */
    private function statusLine(): string
    {
        if ($this->pending !== null) {
            return '  ' . $this->pending->prompt();
        }
        if ($this->busy || $this->actionBusy) {
            return '  ' . Lang::t('admin.chrome.working');
        }

        return Lang::t('admin.user_profiles.hint_status');
    }

    /**
     * The gate's consequence sentence (the (y/n) suffix is appended by
     * ConfirmGate::prompt()).
     */
    private function confirmQuestion(string $action, Profile $profile): string
    {
        $name = $profile->name === '' ? Lang::t('admin.user_profiles.this_profile') : "'{$profile->name}'";

        // Each arm names verb + object + consequence [review phlix-console-admin-020];
        // an unknown action fails loud instead of borrowing the PIN sentence.
        return match ($action) {
            self::ACTION_DELETE => Lang::t('admin.user_profiles.confirm_delete', ['name' => $name]),
            self::ACTION_CLEAR_PIN => Lang::t('admin.user_profiles.confirm_clear_pin', ['name' => $name]),
            default => throw new \LogicException("AdminUserProfilesScreen: no prompt for action '{$action}'"),
        };
    }

    private function formBody(Form $form): string
    {
        $intro = $this->editing !== null
            ? Lang::t('admin.user_profiles.form_intro_edit', ['name' => $this->editing->name])
            : Lang::t('admin.user_profiles.form_intro_create', ['user' => $this->userLabel]);
        $lines = [$intro];
        if ($this->formError !== null) {
            $lines[] = '! ' . $this->formError;
        }
        $lines[] = '';

        return implode("\n", $lines) . $form->view();
    }

    private function pinBody(Form $form, Profile $profile): string
    {
        $name = $profile->name === '' ? Lang::t('admin.user_profiles.this_profile') : "'{$profile->name}'";
        $lines = [
            Lang::t('admin.user_profiles.pin_intro', ['name' => $name]),
            Lang::t('admin.user_profiles.pin_note'),
            '',
        ];

        return implode("\n", $lines) . $form->view();
    }

    private function viewportRows(): int
    {
        // The frame body holds the header line, then the table (header + rule = 2
        // extra rows), then a blank line + the status line. Window the data rows to
        // the body height less those chrome rows so the selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 5);
    }

    private function selectedProfile(): ?Profile
    {
        return $this->profiles[$this->selected] ?? null;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('admin.user_profiles.crumb');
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

    /** @return list<Profile> */
    public function profileList(): array
    {
        return $this->profiles;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function pendingActionLabel(): ?string
    {
        return $this->pending?->label;
    }

    public function isCreating(): bool
    {
        return $this->form !== null && $this->editing === null;
    }

    public function isEditing(): bool
    {
        return $this->form !== null && $this->editing !== null;
    }

    public function isSettingPin(): bool
    {
        return $this->pinForm !== null;
    }

    public function formError(): ?string
    {
        return $this->formError;
    }
}
