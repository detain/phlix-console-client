<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminUsersClient;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminUserActionDoneMsg;
use Phlix\Console\Msg\AdminUserActionFailedMsg;
use Phlix\Console\Msg\AdminUsersFailedMsg;
use Phlix\Console\Msg\AdminUsersLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAdminUserProfilesMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\EmbeddedForm;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Table;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\Form;

/**
 * The admin Users surface: a windowed {@see Table} of every server user (Username
 * · Email · Role · Status · Last Login), cycled through a status filter and
 * driven by per-row actions.
 *
 * `f` cycles the status filter (All → Pending → Active → Disabled → All),
 * refetching on change; the header shows the active filter and the row count.
 * Row actions operate on the selected user: `a` approve, `d` disable, `x` delete,
 * `j` reject, `m` toggle admin, `p` reset password, `r` refresh. Destructive
 * actions arm an inline confirm shown on the status line, on two tiers
 * [review phlix-console-admin-036]: reject / disable / password-reset arm a
 * y/n gate (`y` performs, `n`/Esc cancel), while the security-state mutations
 * — delete and toggle-admin — climb to the typed-word tier (type `delete` /
 * `admin`; a reflex `y` only fills the buffer). A password reset reveals the
 * new password ONCE on the status line
 * with a copy-it-now instruction — the reveal lives for exactly one
 * interaction: the NEXT keypress of any kind hides it (and that key is
 * consumed, so the dismissing keystroke never fires an action), and the secret
 * is deliberately never duplicated into the toast channel
 * [review phlix-console-admin-035]. `c` opens an embedded sugar-forms create form
 * (username · email · password · is-admin); `E` opens a pre-filled edit form for
 * the selected user (a blank password leaves it unchanged, and only changed
 * fields are sent). Both forms client-validate before any request (so a
 * guaranteed-400 never round-trips) and intercept sugar-forms' own quit so they
 * never exit the app. On success the server message is toasted and the list
 * refetched; on failure the server `error` is toasted and the list is left
 * unchanged; an auth failure surfaces a session expiry.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * loaded data, selection, filter, busy flag, the pending confirm, the status
 * note, and the embedded create / edit form are private mutable view state set
 * via clone-mutate (the established screen idiom).
 *
 * `P` on the selected user opens that user's viewer-profiles management (the
 * AdminUserProfilesScreen, pushed at App level via OpenAdminUserProfilesMsg).
 *
 * SCOPE: list + filter + per-row actions + create / edit forms + the profiles
 * jump-off.
 */
final class AdminUsersScreen implements Breadcrumbed, Themed, Loadable, Shimmering, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;
    use TracksActionBusy;
    use ShimmeringScreen;
    use ResizesTo;
    use TranslatesAuthErrors;
    use HostsConfirmGate;
    use EmbeddedForm;

    private const HINT = 'c  create      E  edit      P  profiles      f  filter      a  approve      d  disable      x  delete      j  reject      m  admin      p  reset-pw      r  refresh      Esc  back';
    private const FORM_HINT = 'Tab/↑↓  field      ↵  save      Esc  cancel';

    /** The username rule mirrors the server: 3–50 of [A-Za-z0-9_]. */
    private const USERNAME_PATTERN = '/^[A-Za-z0-9_]{3,50}$/';
    private const MIN_PASSWORD = 8;

    /**
     * [review phlix-console-admin-045] The is_admin Select's option VALUES.
     *
     * sugar-forms' picker has no value/label split — the option string it
     * holds IS what it reports — so those strings are locale-neutral
     * sentinels (the pair {@see Form::getBool()} already understands, the same
     * read ParentalControlsScreen uses), never the translated
     * 'admin.chrome.yes/no' labels. Keying the flag off a label made it
     * self-consistent only while build and submit shared one locale: a label
     * reword, or a mixed-locale fixture, flipped it silently and created the
     * wrong kind of account.
     */
    private const ADMIN_NO = 'no';
    private const ADMIN_YES = 'yes';

    /** The status filter cycle: index → server status (null = all). */
    private const FILTERS = [null, 'pending', 'active', 'disabled'];
    // [S-admin-31bb] filter labels catalog-routed: the cycle positions map onto
    // admin.users.filter_* keys so each locale reads its own words.
    private const FILTER_KEYS = [
        'admin.users.filter_all',
        'admin.users.filter_pending',
        'admin.users.filter_active',
        'admin.users.filter_disabled',
    ];

    /** Destructive actions that arm an inline confirm before firing. */
    private const ACTION_DISABLE = 'disable';
    private const ACTION_DELETE = 'delete';
    private const ACTION_REJECT = 'reject';
    private const ACTION_SET_ADMIN = 'set-admin';
    private const ACTION_RESET = 'reset-password';

    /**
     * The fixed app words of the typed tier [review phlix-console-admin-036]:
     * the security-state mutations (grant/remove admin, delete the account)
     * climb from the reflex (y/n) gate to type-the-word, mirroring the
     * delete-all / restore posture. APP TEXT, never server data
     * [review phlix-console-admin-004] — deliberately untranslated.
     */
    private const DELETE_WORD = 'delete';
    private const ADMIN_WORD = 'admin';

    /**
     * [review phlix-console-admin-030] Curated verb+object sentences admitted
     * ONLY when the server reply is silent ({@see actionCmd()}); wire prose
     * always rides first. Same voice as the {@see mutationCmd()} fallbacks.
     *
     * @var array<string, string>
     */
    private const ACTION_SENTENCES = [
        'approve' => 'admin.users.approved',
        self::ACTION_DISABLE => 'admin.users.disabled',
        self::ACTION_DELETE => 'admin.users.deleted',
        self::ACTION_REJECT => 'admin.users.rejected',
        self::ACTION_SET_ADMIN => 'admin.users.admins_updated',
    ];

    /** @var list<AdminUser> */
    private array $users = [];
    private bool $loaded = false;
    private ?string $error = null;

    private int $selected = 0;
    private int $filter = 0;

    /** A fetch is in flight (a dispatched mutation rides `$actionBusy`). */
    private bool $busy = false;

    /**
     * A transient status-line note, or null. A revealed reset password lives
     * here for exactly one interaction: the next keystroke clears it
     * [review phlix-console-admin-035].
     */
    private ?string $note = null;

    /** The embedded create / edit form while open, else null. */
    private ?Form $form = null;

    /** The user being edited (null while creating or with no form open). */
    private ?AdminUser $editing = null;

    /** A client-side validation note shown above an open form, or null. */
    private ?string $formError = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminUsersClient $admin,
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
        $status = self::FILTERS[$this->filter];

        return Cmd::promise(fn () => $this->admin->users($status)->then(
            /** @param list<AdminUser> $users */
            static fn (array $users): Msg => new AdminUsersLoadedMsg($users),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminUsersFailedMsg(Lang::t('admin.users.load_failed'))),
        ));
    }

    /**
     * Build the command for a fired action: the action's mutation fires only
     * when the command is dispatched, then maps to a done/failed Msg. A
     * reset-password resolves the new password (revealed); the others resolve
     * the server message.
     */
    private function actionCmd(string $action, AdminUser $user): \Closure
    {
        $name = $user->label();
        $isReset = $action === 'reset-password';

        // [review phlix-console-admin-030] the server's own prose rides first;
        // the curated verb+object sentence is admitted ONLY on a silent reply.
        return Cmd::promise(fn () => $this->actionPromise($action, $user)->then(
            function (string $result) use ($isReset, $name, $action): Msg {
                if ($isReset) {
                    // [review phlix-console-admin-035] an empty success payload
                    // has no secret to reveal — a distinct sentence beats the
                    // dangling colon of "New password for bob: ".
                    if ($result === '') {
                        return new AdminUserActionFailedMsg(Lang::t('admin.users.no_password', ['name' => $name]));
                    }

                    $reveal = Lang::t('admin.users.password_reveal', ['name' => $name, 'password' => $result]);

                    return new AdminUserActionDoneMsg($reveal, $result);
                }

                $sentence = $result !== '' ? $result : Lang::t(self::ACTION_SENTENCES[$action] ?? 'admin.users.updated');

                return new AdminUserActionDoneMsg($sentence);
            },
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminUserActionFailedMsg(ExceptionSentences::sentence($e, 'admin-users-screen'))
            ),
        ));
    }

    /** @return PromiseInterface<string> */
    private function actionPromise(string $action, AdminUser $user): PromiseInterface
    {
        return match ($action) {
            'approve' => $this->admin->approveUser($user->id),
            self::ACTION_DISABLE => $this->admin->disableUser($user->id),
            self::ACTION_DELETE => $this->admin->deleteUser($user->id),
            self::ACTION_REJECT => $this->admin->rejectUser($user->id),
            self::ACTION_SET_ADMIN => $this->admin->setUserAdmin($user->id, !$user->isAdmin),
            default => $this->admin->resetUserPassword($user->id),
        };
    }

    // ---- create / edit form (embedded sugar-forms) ---------------------

    /**
     * Drive the embedded create / edit form. sugar-forms' Form returns
     * Cmd::quit() on submit/abort; we intercept that — an abort closes the form,
     * a submit client-validates (keeping the form open with an error note on a
     * failure, so a guaranteed-400 never round-trips) then fires the create / edit
     * request.
     *
     * @return array{self, ?\Closure}
     */
    private function updateForm(Msg $msg, Form $form): array
    {
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->closeForm(), null];
        }
        if ($state === 'submit') {
            return $this->editing !== null
                ? $this->submitEdit($next, $this->editing)
                : $this->submitCreate($next);
        }

        return [$this->withForm($next, $this->editing), $cmd];
    }

    /**
     * Validate + fire a create. An invalid field keeps the form open with an
     * error note and issues NO request; a valid set posts and (on the shared
     * done/failed flow) toasts + refetches.
     *
     * @return array{self, ?\Closure}
     */
    private function submitCreate(Form $form): array
    {
        $username = trim($form->getString('username'));
        $email = trim($form->getString('email'));
        $password = $form->getString('password');
        // [review phlix-console-admin-045] the flag rides the sentinel option
        // value ('yes'/'no'), never a label comparison: the same read
        // ParentalControlsScreen's isActive Select uses.
        $isAdmin = $form->getBool('is_admin');

        $error = self::validateUsername($username)
            ?? self::validateEmail($email)
            ?? self::validatePassword($password);
        if ($error !== null) {
            return [$this->reopenCreate($username, $email, $isAdmin, $error), null];
        }

        return [$this->closeForm()->working()->withAction(), $this->mutationCmd(
            $this->admin->createUser($username, $email, $password, $isAdmin),
            Lang::t('admin.users.created'),
        )];
    }

    /**
     * Validate + fire an edit. Only CHANGED fields are sent: an unchanged
     * username / email is omitted (null), and a blank password is omitted
     * (= leave unchanged). A changed field that fails validation keeps the form
     * open with an error note and issues NO request.
     *
     * @return array{self, ?\Closure}
     */
    private function submitEdit(Form $form, AdminUser $user): array
    {
        $username = trim($form->getString('username'));
        $email = trim($form->getString('email'));
        $password = $form->getString('password');

        $newUsername = $username === $user->username ? null : $username;
        $newEmail = $email === $user->email ? null : $email;
        $newPassword = $password === '' ? null : $password;

        $error = ($newUsername !== null ? self::validateUsername($newUsername) : null)
            ?? ($newEmail !== null ? self::validateEmail($newEmail) : null)
            ?? ($newPassword !== null ? self::validatePassword($newPassword) : null);
        if ($error !== null) {
            return [$this->reopenEdit($user, $username, $email, $error), null];
        }

        return [$this->closeForm()->working()->withAction(), $this->mutationCmd(
            $this->admin->updateUser($user->id, $newUsername, $newEmail, $newPassword),
            Lang::t('admin.users.updated'),
        )];
    }

    /**
     * Map a create / edit promise to the shared done / failed flow (toast +
     * refetch on success; the server `error` toasted on failure; an auth failure
     * to a session expiry).
     *
     * @param PromiseInterface<string> $promise
     */
    private function mutationCmd(PromiseInterface $promise, string $fallback): \Closure
    {
        return Cmd::promise(static fn () => $promise->then(
            static fn (string $message): Msg => new AdminUserActionDoneMsg($message === '' ? $fallback : $message),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminUserActionFailedMsg(ExceptionSentences::sentence($e, 'admin-users-screen'))
            ),
        ));
    }

    /**
     * The create form: username · email · password · is-admin. The is-admin
     * Select is create-only (the update endpoint does NOT change it — admin is
     * toggled via `m` on the list).
     */
    private static function buildCreateForm(): Form
    {
        return Form::new(
            Input::new('username')
                ->withTitle(Lang::t('admin.users.label_username'))
                ->withPlaceholder('alice_99'),
            Input::new('email')
                ->withTitle(Lang::t('admin.users.label_email'))
                ->withPlaceholder('alice@example.com'),
            Input::new('password')
                ->withTitle(Lang::t('admin.users.label_password'))
                ->withPassword(),
            Select::new('is_admin')
                ->withTitle(Lang::t('admin.users.label_administrator'))
                ->withOptions(self::ADMIN_NO, self::ADMIN_YES),
        );
    }

    /**
     * The edit form: username · email · password, pre-filled from the user (a
     * blank password leaves it unchanged). No is-admin field — the update
     * endpoint does not touch the admin flag.
     */
    private static function buildEditForm(AdminUser $user): Form
    {
        return Form::new(
            Input::new('username')
                ->withTitle(Lang::t('admin.users.label_username'))
                ->withValue($user->username),
            Input::new('email')
                ->withTitle(Lang::t('admin.users.label_email'))
                ->withValue($user->email),
            Input::new('password')
                ->withTitle(Lang::t('admin.users.label_new_password'))
                ->withPlaceholder(Lang::t('admin.users.placeholder_password_keep'))
                ->withPassword(),
        );
    }

    /** Validate a username (3–50 of [A-Za-z0-9_]); null when valid. */
    private static function validateUsername(string $username): ?string
    {
        return preg_match(self::USERNAME_PATTERN, $username) === 1
            ? null
            : Lang::t('admin.users.err_username');
    }

    /** Validate an email (basic format); null when valid. */
    private static function validateEmail(string $email): ?string
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? null
            : Lang::t('admin.users.err_email');
    }

    /**
     * Validate a password (≥ {@see MIN_PASSWORD} characters). Counted in
     * CODEPOINTS, not bytes — a multibyte passphrase must not pass the policy
     * on its UTF-8 length [review phlix-console-admin-065].
     */
    private static function validatePassword(string $password): ?string
    {
        return mb_strlen($password) >= self::MIN_PASSWORD
            ? null
            : Lang::t('admin.users.err_password_min', ['min' => self::MIN_PASSWORD]);
    }

    // ---- update --------------------------------------------------------

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            // A revealed one-time password must not survive a resize [review
            // phlix-console-admin-046]: resizedTo clones the whole state, and a
            // resize is not a keystroke, so the keypress expiry in handleKey
            // never fires — the plaintext note re-rendered in the new
            // geometry. The resized copy retires the reveal.
            return [$this->resizedTo($msg->cols, $msg->rows)->withoutNote(), null];
        }
        // An open embedded form captures every other message.
        if ($this->form !== null) {
            return $this->updateForm($msg, $this->form);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminUsersLoadedMsg) {
            return [$this->withUsers($msg->users), null];
        }
        if ($msg instanceof AdminUsersFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminUserActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminUserActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    /**
     * The create / edit session form — the one embedded surface the
     * {@see EmbeddedForm} concern drives and the `/`/`:` gate must watch.
     *
     * @return list<?Form>
     */
    protected function embeddedForms(): array
    {
        return [$this->form];
    }

    public function view(): string
    {
        if ($this->form !== null) {
            $title = $this->editing !== null ? Lang::t('admin.users.title_edit') : Lang::t('admin.users.title_create');

            return Chrome::frame($title, $this->formBody($this->form), self::FORM_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.users.title'), $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // A revealed password expires on the NEXT keystroke of any kind; the
        // dismissing key is consumed and fires nothing, so the reveal lives for
        // exactly one interaction [review phlix-console-admin-035].
        if ($this->note !== null) {
            $next = clone $this;
            $next->note = null;

            return [$next, null];
        }

        // An armed confirm captures y/n/Esc before anything else.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fireGate($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: fn (ConfirmGate $next): array => [$this->withPending($next), null],
            );

            return $handled ?? [$this, null];
        }

        if ($msg->type === KeyType::Escape) {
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
        if ($rune === 'f') {
            return $this->cycleFilter();
        }
        if ($rune === 'r') {
            return $this->refresh();
        }

        // The remaining keys mutate; they need an idle screen.
        if ($this->busy || $this->actionBusy) {
            return [$this, null];
        }
        // Create needs no selected user; open it before the selection guard.
        if ($rune === 'c') {
            return [$this->openCreate(), null];
        }

        $user = $this->selectedUser();
        if ($user === null) {
            return [$this, null];
        }

        return match ($rune) {
            'E' => [$this->openEdit($user), null],
            'P' => [$this, Cmd::send(new OpenAdminUserProfilesMsg($user->id, $user->label()))],
            'a' => $this->fire('approve', $user),
            // A reset invalidates the user's current credentials server-side —
            // it arms the gate with the entity echo like its siblings instead of
            // firing on the keypress [review phlix-console-admin-016].
            'p' => [$this->arm(self::ACTION_RESET, $user), null],
            'd' => [$this->arm(self::ACTION_DISABLE, $user), null],
            'x' => [$this->arm(self::ACTION_DELETE, $user), null],
            'j' => [$this->arm(self::ACTION_REJECT, $user), null],
            'm' => [$this->arm(self::ACTION_SET_ADMIN, $user), null],
            default => [$this, null],
        };
    }

    /**
     * The confirmed gate arm: the payload belt resolves the armed user.
     *
     * [review phlix-console-admin-024] this replaced a per-confirm handler
     * method that re-implemented the y/n state machine.
     *
     * @return array{self, ?\Closure}
     */
    private function fireGate(ConfirmGate $gate): array
    {
        $user = $gate->payload;
        if (!$user instanceof AdminUser) {
            throw new \LogicException('AdminUsersScreen: a confirm gate must carry an AdminUser payload.');
        }

        return $this->fire($gate->label, $user);
    }

    // ---- actions -------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function fire(string $action, AdminUser $user): array
    {
        return [$this->working()->withAction(), $this->actionCmd($action, $user)];
    }

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminUserActionDoneMsg $msg): array
    {
        // Reveal a reset password on the status line; refetch the list so the
        // change (status / role / removal) is reflected.
        $next = $this->actionLanded();
        $next->note = $msg->revealedPassword !== null ? $msg->message : null;

        // [review phlix-console-admin-030] every producer of this Msg now
        // guarantees substance (server prose or a curated verb+object), so the
        // content-free 'Done' toast literal is gone.
        //
        // [review phlix-console-admin-035] a reveal is deliberately NOT
        // duplicated into the toast channel: a transient overlay resurrecting a
        // one-time secret is the opposite of once-shown. The status line holds
        // it until the next keystroke retires it.
        if ($msg->revealedPassword !== null) {
            return [$next, $this->fetchCmd()];
        }

        $toast = ShowToastMsg::success($msg->message);

        return [$next, Cmd::batch(Cmd::send($toast), $this->fetchCmd())];
    }

    /** @return array{self, ?\Closure} */
    private function cycleFilter(): array
    {
        $next = clone $this;
        $next->filter = ($this->filter + 1) % count(self::FILTERS);
        $next->selected = 0;
        $next->loaded = false;
        $next->error = null;
        $next->note = null;

        return [$next, $next->fetchCmd()];
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;
        $next->pending = null;
        $next->note = null;

        return [$next, $next->fetchCmd()];
    }

    // ---- clone-mutate copies -------------------------------------------

    /** @param list<AdminUser> $users */
    private function withUsers(array $users): self
    {
        $next = clone $this;
        $next->users = $users;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->pending = null;
        $next->selected = $users === [] ? 0 : min($this->selected, count($users) - 1);

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loaded = false;
        $next->busy = false;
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

    /** Retire the transient status-line note [review phlix-console-admin-046]. */
    private function withoutNote(): self
    {
        $next = clone $this;
        $next->note = null;

        return $next;
    }

    private function arm(string $action, AdminUser $user): self
    {
        // Two tiers [review phlix-console-admin-036]: the data-severing
        // mutations (delete, role grant/removal) arm the typed-word gate — the
        // same posture the delete-all / restore rails set — while disable,
        // reject and password-reset keep the lighter (y/n) gate.
        $question = $this->confirmQuestion($action, $user);
        $gate = match ($action) {
            self::ACTION_DELETE => ConfirmGate::typedAutoFire($action, $question, $user, self::DELETE_WORD),
            self::ACTION_SET_ADMIN => ConfirmGate::typedAutoFire($action, $question, $user, self::ADMIN_WORD),
            default => ConfirmGate::yesNo($action, $question, $user),
        };

        $next = clone $this;
        $next->pending = $gate;
        $next->note = null;

        return $next;
    }

    /**
     * The consequence sentence for an armed action (the (y/n) suffix or the
     * typed-word instruction is appended by ConfirmGate::prompt()).
     *
     * [review phlix-console-admin-020] Every arm names its consequence in the
     * question sentence — the house standard the library/backup prompts already
     * set — so the operator sees what the keypress costs before pressing it.
     * The sentences are kept short so a typical name still fits the status
     * leaf's cols-4 budget head-first (the echo/(y/n) tail is what a long
     * name clips first — the same posture the library delete set). The old
     * catch-all "Confirm action on ..." arm asked permission for an unnamed
     * action; an unknown verb now fails loud instead.
     */
    private function confirmQuestion(string $action, AdminUser $user): string
    {
        $name = $user->label();

        return match ($action) {
            'delete' => Lang::t('admin.users.confirm_delete', ['name' => $name]),
            'reject' => Lang::t('admin.users.confirm_reject', ['name' => $name]),
            'disable' => Lang::t('admin.users.confirm_disable', ['name' => $name]),
            self::ACTION_RESET => Lang::t('admin.users.confirm_reset_password', ['name' => $name]),
            'set-admin' => $user->isAdmin
                ? Lang::t('admin.users.confirm_remove_admin', ['name' => $name])
                : Lang::t('admin.users.confirm_make_admin', ['name' => $name]),
            default => throw new \LogicException("AdminUsersScreen: no prompt for action '{$action}'"),
        };
    }

    private function cancelPending(): self
    {
        $next = clone $this;
        $next->pending = null;

        return $next;
    }

    // ---- form open / close / reopen ------------------------------------

    private function openCreate(): self
    {
        return $this->withForm(self::buildCreateForm(), null);
    }

    private function openEdit(AdminUser $user): self
    {
        return $this->withForm(self::buildEditForm($user), $user);
    }

    /** Reopen a fresh create form pre-filled with the entered values + an error. */
    private function reopenCreate(string $username, string $email, bool $isAdmin, string $error): self
    {
        $form = Form::new(
            Input::new('username')->withTitle(Lang::t('admin.users.label_username'))->withValue($username),
            Input::new('email')->withTitle(Lang::t('admin.users.label_email'))->withValue($email),
            Input::new('password')->withTitle(Lang::t('admin.users.label_password'))->withPassword(),
            Select::new('is_admin')->withTitle(Lang::t('admin.users.label_administrator'))->withOptions(self::ADMIN_NO, self::ADMIN_YES)->withSelected($isAdmin ? self::ADMIN_YES : self::ADMIN_NO),
        );
        $next = $this->withForm($form, null);
        $next->formError = $error;

        return $next;
    }

    /** Reopen a fresh edit form pre-filled with the entered values + an error. */
    private function reopenEdit(AdminUser $user, string $username, string $email, string $error): self
    {
        $form = Form::new(
            Input::new('username')->withTitle(Lang::t('admin.users.label_username'))->withValue($username),
            Input::new('email')->withTitle(Lang::t('admin.users.label_email'))->withValue($email),
            Input::new('password')->withTitle(Lang::t('admin.users.label_new_password'))->withPlaceholder(Lang::t('admin.users.placeholder_password_keep'))->withPassword(),
        );
        $next = $this->withForm($form, $user);
        $next->formError = $error;

        return $next;
    }

    private function closeForm(): self
    {
        return $this->withForm(null, null);
    }

    private function withForm(?Form $form, ?AdminUser $editing): self
    {
        $next = clone $this;
        $next->form = $form;
        $next->editing = $form === null ? null : $editing;
        $next->formError = null;
        $next->pending = null;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->users);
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
        if ($this->isLoading()) {
            // M-CONSOLE-76: the App's gated shimmer tick animates this skeleton
            // while the first page is in flight (see isLoading()).
            return "\n  " . Lang::t('admin.users.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows, Chrome::SKELETON_LEAD_SPACED), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->users === []) {
            // [review phlix-console-admin-031] the catalog carries the full
            // sentence per filter (admin.users.empty_*), so the 'No all users.'
            // adjective quirk never composes in code and each locale reads in
            // its own grammar.
            $emptyKey = match (self::FILTERS[$this->filter]) {
                'pending' => 'admin.users.empty_pending',
                'active' => 'admin.users.empty_active',
                'disabled' => 'admin.users.empty_disabled',
                default => 'admin.users.empty',
            };

            // [review console-admin-026] the cited :847 arm: the per-filter
            // empty sentence is locale prose riding the body seam — clamped at
            // build time like the status line it rides above.
            $empty = Chrome::clampLine('  ' . Lang::t($emptyKey), $this->cols);

            return "\n" . $empty . "\n\n" . $this->statusLine();
        }

        $rows = [];
        foreach ($this->users as $user) {
            // [console-admin-048 / S-cadmin-031] every wire-sourced cell passes
            // Sanitize::cellValue at the table boundary: untrustedForDisplay
            // deliberately keeps LF/TAB, and a display name or filename with
            // either would split a row or shift column geometry. cellValue
            // collapses newlines to ↵ and control bytes to ·.
            $rows[] = [
                Sanitize::cellValue($user->label()),
                Sanitize::cellValue($user->email),
                $user->roleLabel(),
                Sanitize::cellValue(match ($user->status) {
                    'pending' => Lang::t('admin.users.filter_pending'),
                    'active' => Lang::t('admin.users.filter_active'),
                    'disabled' => Lang::t('admin.users.filter_disabled'),
                    default => ucfirst($user->status),
                }),
                Sanitize::cellValue($user->lastLoginAt ?? '—'),
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.users.label_username'), 'width' => 0],
            ['title' => Lang::t('admin.users.label_email'), 'width' => 30],
            ['title' => Lang::t('admin.users.col_role'), 'width' => 8],
            ['title' => Lang::t('admin.users.col_status'), 'width' => 10],
            ['title' => Lang::t('admin.users.col_last_login'), 'width' => 20],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());

        return "\n" . $this->headerLine() . "\n" . $table . "\n\n" . $this->statusLine();
    }

    /** The header: the active filter and the row count. */
    private function headerLine(): string
    {
        $filter = Lang::t(self::FILTER_KEYS[$this->filter]);

        // Position tail so a scrolled user sees where the cursor sits in the
        // full list (M-CONSOLE-75, the LibraryScreen count-line idiom).
        // [review console-admin-026] clamped at build time: the filter label is
        // locale prose and the tail rides it, so the composed line has no
        // static bound — a wrap here costs the table a viewport row.
        $line = '  ' . Lang::t('admin.users.filter_line', ['filter' => $filter, 'count' => $this->countLabel()])
            . Table::positionIndicator(count($this->users), $this->selected);

        return Chrome::clampLine($line, $this->cols);
    }

    private function countLabel(): string
    {
        $count = count($this->users);

        return $count === 1 ? Lang::t('admin.users.count_one') : Lang::t('admin.users.count_many', ['count' => $count]);
    }

    /**
     * The status line under the table: the armed confirm prompt when one is
     * pending, else a revealed password (after a reset), else a hint.
     */
    private function statusLine(): string
    {
        // [review console-admin-026] the note arm echoes a server-supplied
        // message (the revealed-password sentence), and the prompt arm carries
        // a display name off the wire — both are raw echoes with no static
        // bound, so each is clamped at build time.
        $pending = $this->pending;
        if ($pending !== null) {
            return Chrome::clampLine('  ' . $pending->prompt(), $this->cols);
        }
        if ($this->note !== null) {
            return Chrome::clampLine('  ' . $this->note, $this->cols);
        }
        if ($this->busy || $this->actionBusy) {
            return Chrome::clampLine('  ' . Lang::t('admin.chrome.working'), $this->cols);
        }

        return Chrome::clampLine('  ' . Lang::t('admin.users.hint_actions'), $this->cols);
    }

    private function formBody(Form $form): string
    {
        $intro = $this->editing !== null
            ? Lang::t('admin.users.form_intro_edit', ['name' => $this->editing->label()])
            : Lang::t('admin.users.form_intro_create');
        $lines = [$intro];
        if ($this->formError !== null) {
            $lines[] = '! ' . $this->formError;
        }
        $lines[] = '';

        return implode("\n", $lines) . $form->view();
    }

    private function viewportRows(): int
    {
        // The frame body holds the header line, then the table (header + rule = 2
        // extra rows), then a blank line + the status line. Window the data rows to
        // the body height less those chrome rows so the selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 5);
    }

    private function selectedUser(): ?AdminUser
    {
        return $this->users[$this->selected] ?? null;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.users');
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

    /**
     * True exactly while the body renders the loading skeleton [review
     * console__uxdesign, M-CONSOLE-76]: the App gates its shimmer tick on this
     * (a failed first page falls to the retry screen instead of ticking forever).
     */
    public function isLoading(): bool
    {
        return !$this->isLoaded() && $this->error === null;
    }

    /** @return list<AdminUser> */
    public function userList(): array
    {
        return $this->users;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function filterLabel(): string
    {
        return Lang::t(self::FILTER_KEYS[$this->filter]);
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function note(): ?string
    {
        return $this->note;
    }

    public function isCreating(): bool
    {
        return $this->form !== null && $this->editing === null;
    }

    public function isEditing(): bool
    {
        return $this->form !== null && $this->editing !== null;
    }

    public function formError(): ?string
    {
        return $this->formError;
    }
}
