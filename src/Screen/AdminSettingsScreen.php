<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminServerSettingsClient;
use Phlix\Console\Api\Dto\Admin\ServerSetting;
use Phlix\Console\Api\Dto\Admin\ServerSettings;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminSettingActionDoneMsg;
use Phlix\Console\Msg\AdminSettingActionFailedMsg;
use Phlix\Console\Msg\AdminSettingsFailedMsg;
use Phlix\Console\Msg\AdminSettingsLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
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
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * The admin Server-Settings surface: a windowed {@see Table} of every effective
 * setting (Key · Value · Type · Overridden) driven by per-key edits.
 *
 * The server controller validates the INTERNAL TYPE only (not enums), and the
 * client has no schema access, so the surface is fully driven by the GET
 * response's `types` map. Editing is type-based:
 *   - a **bool** key (`e`/Enter) re-reads the server FIRST and PUTs the flip of
 *     that fresh reading — the explicit desired value, never a flip of the
 *     loaded snapshot (review console-admin-013); no form;
 *   - a **non-bool** key (int/float/string/json) opens an embedded sugar-forms
 *     {@see Input} pre-filled with the current display value; the sugar-forms
 *     quit-intercept (abort → cancel / submit → coerce + PUT) keeps the embedded
 *     `Cmd::quit()` from exiting the app (the Plugins/Backup pattern). The input
 *     is coerced by type BEFORE sending: int rejects a non-`^-?\d+$` value, float
 *     a non-numeric one, json must decode to an array — an invalid value re-opens
 *     the input with an error toast and issues NO request; a string passes
 *     through verbatim.
 *
 * After a successful PUT the screen REFETCHES via GET (the PUT response carries
 * no `types`), so the list pins the server's post-write value; the bool toggle
 * additionally GETs BEFORE it PUTs (review console-admin-013), so the desired
 * value is always the flip of the FRESH server reading rather than of a
 * possibly-stale snapshot a concurrent admin edit could flip the wrong way.
 * On failure the server `error` is toasted and the list left unchanged; an
 * auth failure surfaces a session expiry.
 *
 * Secret display belt (review phlix-console-admin-053): a key whose NAME looks
 * secret-ish renders masked in the Value column ({@see ServerSetting::
 * maskedDisplay()}) even when the server sent it unflagged; the edit never
 * repaints the fetched value — a secret-named key opens BLANK with the
 * blank-to-keep policy (review console-admin-017, shared helper
 * {@see ServerSetting::blankKeepsStoredSecret()}), and a blank or still-masked
 * submit closes the editor without issuing a request. A validation-error
 * re-open carries the operator's typed buffer, never the fetched value.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * loaded data, selection, busy flag, and the embedded edit form (plus the key it
 * edits) are private mutable view state set via clone-mutate (the established
 * screen idiom).
 */
final class AdminSettingsScreen implements Breadcrumbed, Themed, HostsTextInput, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use ShimmeringScreen;
    use TranslatesAuthErrors;
    use BusyRotationStates;
    use EmbeddedForm;

    private const HINT = '↑↓  select      e/↵  edit      r  refresh      q/Esc  back';
    private const EDIT_HINT = '↵  save      Esc  cancel';

    /**
     * The value-editor width bound [review console-admin-051]: the server stores
     * an override in `server_settings.setting_value`, a MySQL TEXT capped at
     * 65,535 BYTES (phlix-server migration 026) and validates no length of its
     * own — the settings schema declares `minimum`/`maximum` for numbers and no
     * `maxLength` for strings at all. sugar-forms measures its buffer in
     * characters, so the bound is the largest character count that cannot exceed
     * the byte cap for any UTF-8 input: 16,383 × 4 = 65,532 bytes. Applied at
     * construction (BEFORE the pre-fill, so a long stored value clamps to the
     * declared bound rather than to the widget's generic 4,096 default) and
     * re-checked by the submit-path validator belt.
     */
    private const MAX_VALUE_CHARS = 16383;

    /** @var list<ServerSetting> */
    private array $settings = [];

    private int $selected = 0;

    /** The embedded edit form while the value input is open, else null. */
    private ?Form $editForm = null;

    /** The key being edited (so the submit knows which setting to coerce), else null. */
    private ?ServerSetting $editing = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminServerSettingsClient $admin,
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
        return Cmd::promise(fn () => $this->admin->serverSettings()->then(
            static fn (ServerSettings $settings): Msg => new AdminSettingsLoadedMsg($settings),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminSettingsFailedMsg(Lang::t('admin.settings.load_failed'))),
        ));
    }

    /**
     * Build the command for a fired PUT: the mutation fires only when the
     * command is dispatched, then maps to a done/failed Msg (the server
     * `message` on success, the server `error` on failure, a session expiry on
     * auth).
     *
     * @param \Closure(): PromiseInterface<string> $mutation
     */
    private function actionCmd(\Closure $mutation): \Closure
    {
        return Cmd::promise(static fn () => $mutation()->then(
            static fn (string $message): Msg => new AdminSettingActionDoneMsg($message === '' ? Lang::t('admin.settings.updated') : $message),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminSettingActionFailedMsg(ExceptionSentences::sentence($e, 'admin-settings-screen'))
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
        // While the edit input is open it captures all keys.
        if ($this->editForm !== null && $this->editing !== null) {
            return $this->updateEdit($msg, $this->editForm, $this->editing);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminSettingsLoadedMsg) {
            return [$this->withSettings($msg->settings->settings), null];
        }
        if ($msg instanceof AdminSettingsFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminSettingActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminSettingActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    /**
     * The value-edit form — the one embedded surface the {@see EmbeddedForm} concern drives and the `/`/`:` gate must watch.
     *
     * @return list<?Form>
     */
    protected function embeddedForms(): array
    {
        return [$this->editForm];
    }

    public function view(): string
    {
        if ($this->editForm !== null && $this->editing !== null) {
            return Chrome::frame(Lang::t('admin.settings.title_edit'), $this->editBody($this->editForm, $this->editing), self::EDIT_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.settings.title'), $this->body(), self::HINT . Table::positionIndicator(count($this->settings), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // Modifier-free keys only [review console__tuispec, M-CONSOLE-65 / CONSOLIDATED M16]:
        // the terminal reports the printable rune under ctrl/alt too, and those
        // combos carry commands (or belong to the terminal), not this screen's
        // plain-letter shortcuts.
        $plainChar = $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt;
        if ($msg->type === KeyType::Escape || ($plainChar && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->moveSelection(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveSelection(1), null];
        }
        if ($plainChar && $msg->rune === 'r') {
            return $this->refresh();
        }
        if ($this->busy || $this->actionBusy) {
            return [$this, null];
        }
        if ($msg->type === KeyType::Enter || ($plainChar && $msg->rune === 'e')) {
            return $this->beginEdit();
        }

        return [$this, null];
    }

    /**
     * Begin editing the selected setting: a bool key re-reads the server and
     * PUTs the flip of that FRESH reading immediately (review
     * console-admin-013 — never a flip of the loaded snapshot); any other key
     * opens the pre-filled value input.
     *
     * @return array{self, ?\Closure}
     */
    private function beginEdit(): array
    {
        $setting = $this->selectedSetting();
        if ($setting === null) {
            return [$this, null];
        }
        if ($setting->isBool()) {
            $key = $setting->key;

            return [$this->working()->withAction(), $this->actionCmd(
                // The PUT fires only after the pre-read GET lands, so the
                // written value is the explicit desired flip of the server's
                // CURRENT state — a concurrent admin's edit can no longer make
                // this toggle ship the wrong bool.
                fn (): PromiseInterface => $this->admin->serverSettings()->then(
                    fn (ServerSettings $fresh): PromiseInterface => $this->admin->updateServerSetting(
                        $key,
                        self::freshToggleValue($fresh, $key),
                    ),
                ),
            )];
        }

        return [$this->openEdit($setting), null];
    }

    /**
     * The explicit desired bool for a toggle: the flip of the key's FRESH
     * server reading [review console-admin-013]. A key that vanished or
     * changed type between the list load and the pre-read rejects the chain —
     * no value is guessed; the failure toast and the settle-path refetch
     * re-pin the list. The diagnostic tokens are log-surface identifiers, not
     * display prose.
     */
    private static function freshToggleValue(ServerSettings $settings, string $key): bool
    {
        foreach ($settings->settings as $setting) {
            if ($setting->key !== $key) {
                continue;
            }
            if (!$setting->isBool()) {
                throw new \RuntimeException('admin-settings-pre-read-type-drift');
            }

            return !$setting->boolValue();
        }

        throw new \RuntimeException('admin-settings-pre-read-key-vanished');
    }

    // ---- value-edit input (embedded sugar-forms) -----------------------

    /**
     * Drive the embedded value form. sugar-forms' Form returns Cmd::quit() on
     * submit/abort; we intercept that — an abort cancels, a submit coerces the
     * raw input by the setting's type (rejecting an invalid value with an error
     * toast and re-opening, issuing no request) and PUTs the coerced value.
     *
     * @return array{self, ?\Closure}
     */
    private function updateEdit(Msg $msg, Form $form, ServerSetting $setting): array
    {
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->closeEdit(), null];
        }

        if ($state === 'submit') {
            return $this->submitEdit($next->getString('value'), $setting);
        }

        return [$this->withEditForm($next, $setting), $cmd];
    }

    /**
     * Coerce the raw input by the setting's internal type and PUT it; an invalid
     * value re-opens the input with an error toast and issues no request —
     * carrying the OPERATOR's buffer, never the fetched value (review
     * console-admin-017: re-reading displayValue repainted a true secret on
     * every failed coercion). A blank or still-masked submit on a secret-named
     * key is blank-to-keep: the editor closes and NO request fires, because the
     * server stores blank and no-ops only its own wire sentinel (the sentinel
     * contract in {@see ServerSetting}'s docblock).
     *
     * @return array{self, ?\Closure}
     */
    private function submitEdit(string $raw, ServerSetting $setting): array
    {
        if (ServerSetting::blankKeepsStoredSecret($setting->secretNamed, $raw)) {
            // Leave-blank-to-keep: never re-send the mask, never store blank.
            return [$this->closeEdit(), null];
        }

        $value = $this->coerce($raw, $setting->type);
        if ($value === null) {
            $fresh = self::buildEditForm($setting, $raw);

            return [$this->withEditForm($fresh, $setting), Cmd::batch(Cmd::send(ShowToastMsg::error($this->coerceError($setting->type))), $fresh->init())];
        }

        [$coerced] = $value;

        return [$this->closeEdit()->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->updateServerSetting($setting->key, $coerced))];
    }

    /**
     * Coerce a raw input to the setting's internal type, or null when invalid.
     * Returns a single-element tuple `{value}` so a legitimately-falsey coerced
     * value (e.g. `0`, `''`, `[]`) is still distinguishable from a rejection.
     *
     * @return array{0: int|float|string|array<array-key,mixed>}|null
     */
    private function coerce(string $raw, string $type): ?array
    {
        return match ($type) {
            'int' => preg_match('/^-?\d+$/', $raw) === 1 ? [(int) $raw] : null,
            'float' => is_numeric($raw) ? [(float) $raw] : null,
            'json' => self::coerceJson($raw),
            default => [$raw],
        };
    }

    /**
     * Decode a JSON string to an array (the server requires an array for a json
     * setting), or null when it is not valid JSON or not an array.
     *
     * @return array{0: array<array-key,mixed>}|null
     */
    private static function coerceJson(string $raw): ?array
    {
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? [$decoded] : null;
    }

    /** The error toast for an invalid value of the given type. */
    private function coerceError(string $type): string
    {
        return match ($type) {
            'int' => Lang::t('admin.settings.err_int'),
            'float' => Lang::t('admin.settings.err_float'),
            'json' => Lang::t('admin.settings.err_json'),
            default => Lang::t('admin.settings.err_invalid'),
        };
    }

    private static function buildEditForm(ServerSetting $setting, string $value): Form
    {
        $input = Input::new('value')
            ->withTitle(Lang::t('admin.settings.field_new_value'))
            ->withCharLimit(self::MAX_VALUE_CHARS)
            ->withValue($value)
            ->maxlength(self::MAX_VALUE_CHARS);
        if ($setting->secretNamed) {
            $input = $input->withPlaceholder(Lang::t('admin.settings.placeholder_secret'));
        }

        return Form::new($input);
    }

    // ---- post-action ---------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminSettingActionDoneMsg $msg): array
    {
        // Refetch via GET so the change shows (the PUT response carries no types).
        return [$this->actionLanded(), Cmd::batch(Cmd::send(ShowToastMsg::success($msg->message)), $this->fetchCmd())];
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;

        return [$next, $next->fetchCmd()];
    }

    // ---- clone-mutate copies -------------------------------------------

    /** @param list<ServerSetting> $settings */
    private function withSettings(array $settings): self
    {
        $next = clone $this;
        $next->settings = $settings;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->selected = $settings === [] ? 0 : min($this->selected, count($settings) - 1);

        return $next;
    }

    /** Enter the busy (in-flight) state. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;

        return $next;
    }

    private function openEdit(ServerSetting $setting): self
    {
        if ($setting->secretNamed) {
            // Belt (review console-admin-017): a secret-named key opens BLANK
            // (blank-to-keep) — the fetched value is never painted into the
            // editor. Opening an edit on a secret-named key still leaves a
            // trace on the log surface (error_log is the repo's log channel;
            // stdout is the TUI canvas). The key name is stripped to a safe
            // charset so a hostile wire key can never inject log lines.
            error_log(sprintf(
                'phlix-console: admin settings edit opened for secret-named key "%s"; stored value not revealed (blank-to-keep)',
                preg_replace('/[^\w.\-]/', '', $setting->key) ?? '',
            ));
        }

        $prefill = $setting->secretNamed ? '' : $setting->displayValue;

        return $this->withEditForm(self::buildEditForm($setting, $prefill), $setting);
    }

    private function closeEdit(): self
    {
        $next = clone $this;
        $next->editForm = null;
        $next->editing = null;

        return $next;
    }

    private function withEditForm(Form $form, ServerSetting $setting): self
    {
        $next = clone $this;
        $next->editForm = $form;
        $next->editing = $setting;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->settings);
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
            // Shimmer skeleton while the first fetch is outstanding, like the
            // sibling admin surfaces [review phlix-console-admin-052].
            return "\n\n  " . Lang::t('admin.settings.loading') . "\n\n" . Skeleton::bars(
                $this->cols - 4,
                Chrome::skeletonHeight($this->rows),
                $this->shimmerPhase(),
                $this->theme(),
            );
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->settings === []) {
            return "\n  " . Lang::t('admin.settings.empty') . "\n\n" . $this->statusLine();
        }

        $rows = [];
        foreach ($this->settings as $setting) {
            $rows[] = [
                $setting->key,
                // Belt (phlix-console-admin-053): a secret-named key shows the
                // mask here; its true value surfaces only through the explicit
                // edit affordance below.
                $setting->displayValue === '' ? '—' : $setting->maskedDisplay(),
                $setting->type === '' ? '—' : $setting->type,
                $setting->overridden ? '✓' : '–',
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.settings.col_key'), 'width' => 0],
            ['title' => Lang::t('admin.settings.col_value'), 'width' => 28],
            ['title' => Lang::t('admin.settings.col_type'), 'width' => 8],
            ['title' => Lang::t('admin.settings.col_override'), 'width' => 9, 'align' => 'right'],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());

        return "\n" . $table . "\n\n" . $this->statusLine();
    }

    /** The status line under the table: the busy note, else a hint. */
    private function statusLine(): string
    {
        if ($this->busy || $this->actionBusy) {
            return '  ' . Lang::t('admin.chrome.working');
        }

        return Lang::t('admin.settings.hint_footer');
    }

    private function editBody(Form $form, ServerSetting $setting): string
    {
        $lines = [
            Lang::t('admin.settings.editing_title', ['key' => $setting->key, 'type' => $setting->type]),
        ];
        if ($setting->secretNamed) {
            $lines[] = Lang::t('admin.settings.secret_note');
        }
        $lines[] = '';

        return implode("\n", $lines) . $form->view();
    }

    private function viewportRows(): int
    {
        // The frame body holds the table (header + rule = 2 extra rows), then a
        // blank line + the status line. Window the data rows to the body height
        // less those chrome rows so the selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 4);
    }

    private function selectedSetting(): ?ServerSetting
    {
        return $this->settings[$this->selected] ?? null;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('admin.settings.crumb');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    /** True exactly while the body renders the loading skeleton [review phlix-console-admin-052]. */
    public function isLoading(): bool
    {
        return !$this->loaded && $this->error === null;
    }

    /** @return list<ServerSetting> */
    public function settingList(): array
    {
        return $this->settings;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function isEditing(): bool
    {
        return $this->editForm !== null;
    }

    public function editingKey(): ?string
    {
        return $this->editing?->key;
    }
}
