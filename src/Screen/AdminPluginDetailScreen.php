<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Dto\Admin\PluginDetail;
use Phlix\Console\Api\Dto\Admin\PluginSettingField;
use Phlix\Console\Api\Dto\Admin\ServerSetting;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminPluginDetailFailedMsg;
use Phlix\Console\Msg\AdminPluginDetailLoadedMsg;
use Phlix\Console\Msg\AdminPluginSettingFailedMsg;
use Phlix\Console\Msg\AdminPluginSettingSavedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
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
 * The admin Plugin-detail surface: a header (name · version · type · enabled ·
 * installed-at) over a windowed {@see Table} of the plugin's settings-schema
 * fields (Label · Type · Value · Required), driven by per-field edits.
 *
 * The field set comes from the plugin's `settings_schema` (the authoritative
 * keys); editing mirrors the Server-Settings P8.6 typed editor:
 *   - a **bool** field (`e`/Enter) re-reads the server FIRST and PUTs the flip
 *     of that fresh reading — the explicit desired value, never a flip of the
 *     loaded snapshot (review console-admin-013); no form;
 *   - any **non-bool** field opens an embedded sugar-forms {@see Input}; the
 *     sugar-forms quit-intercept (abort → cancel / submit → coerce + PUT) keeps
 *     the embedded `Cmd::quit()` from exiting the app. The input is coerced by the
 *     field type BEFORE sending: int rejects a non-`^-?\d+$` value, float a
 *     non-numeric one, json must decode to an array — an invalid value re-opens
 *     the input with an error toast and issues NO request; a string passes
 *     through verbatim.
 *   - a **secret** field is special: the input pre-fills BLANK (with a "leave
 *     blank to keep" note — the masked value is never put back), and a blank
 *     submit is a NO-OP (the input closes, no request fires). That policy is
 *     the shared {@see ServerSetting::blankKeepsStoredSecret()} helper, the one
 *     home for both editor screens (review console-admin-017 / 032), and an
 *     invalid re-open carries the operator's typed buffer rather than refetching
 *     anything.
 *   - the display mask is {@see ServerSetting::MASK}, the one mask constant
 *     repo-wide (review console-admin-032).
 *
 * UNLIKE the Server-Settings screen, the PUT response carries the REFRESHED
 * detail (`{plugin}`), so a successful save swaps the whole detail in directly —
 * no refetch. On failure the server `error` is toasted and the detail is left
 * unchanged; an auth failure surfaces a session expiry.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminPluginsClient field). Stable collaborators are readonly; the
 * loaded detail, selection, busy flag, and the embedded edit form (plus the field
 * it edits) are private mutable view state set via clone-mutate (the established
 * screen idiom).
 */
final class AdminPluginDetailScreen implements Breadcrumbed, Themed, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use TranslatesAuthErrors;
    use BusyRotationStates;
    use EmbeddedForm;

    private const HINT = '↑↓  select      e/↵  edit      r  refresh      q/Esc  back';
    private const EDIT_HINT = '↵  save      Esc  cancel';

    private ?PluginDetail $detail = null;

    private int $selected = 0;

    /** The embedded edit form while the value input is open, else null. */
    private ?Form $editForm = null;

    /** The field being edited (so the submit knows which key to coerce), else null. */
    private ?PluginSettingField $editing = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminPluginsClient $admin,
        private readonly string $pluginName,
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
        return Cmd::promise(fn () => $this->admin->pluginDetail($this->pluginName)->then(
            static fn (PluginDetail $detail): Msg => new AdminPluginDetailLoadedMsg($detail),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminPluginDetailFailedMsg(Lang::t('admin.plugin_detail.load_failed'))),
        ));
    }

    /**
     * Build the command for a fired PUT: the update promise mapped to a
     * saved/failed Msg. On success the server returns the REFRESHED detail, so the
     * saved Msg carries it (no refetch); on failure the server `error` is surfaced
     * (a session expiry on auth).
     *
     * @param PromiseInterface<PluginDetail> $promise
     */
    private function saveCmd(PromiseInterface $promise): \Closure
    {
        return Cmd::promise(static fn () => $promise->then(
            static fn (PluginDetail $detail): Msg => new AdminPluginSettingSavedMsg($detail),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminPluginSettingFailedMsg(ExceptionSentences::sentence($e, 'admin-plugin-detail-screen'))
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
        if ($msg instanceof AdminPluginDetailLoadedMsg) {
            return [$this->withDetail($msg->detail), null];
        }
        if ($msg instanceof AdminPluginDetailFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminPluginSettingSavedMsg) {
            return $this->onSaved($msg);
        }
        if ($msg instanceof AdminPluginSettingFailedMsg) {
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
            return Chrome::frame(Lang::t('admin.plugin_detail.title_edit'), $this->editBody($this->editForm, $this->editing), self::EDIT_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.plugin_detail.title'), $this->body(), self::HINT . Table::positionIndicator(count($this->fields()), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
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
     * Begin editing the selected field: a bool field re-reads the server and
     * PUTs the flip of that FRESH reading immediately (review
     * console-admin-013 — never a flip of the loaded snapshot); any other field
     * opens the value input (pre-filled, or BLANK for a secret).
     *
     * @return array{self, ?\Closure}
     */
    private function beginEdit(): array
    {
        $field = $this->selectedField();
        if ($field === null) {
            return [$this, null];
        }
        if ($field->isBool()) {
            $key = $field->key;

            return [$this->working()->withAction(), $this->saveCmd(
                // The PUT fires only after the pre-read GET lands, so the
                // written value is the explicit desired flip of the server's
                // CURRENT state; the PUT response (the refreshed detail) is
                // itself the post-write re-read that pins the server value.
                $this->admin->pluginDetail($this->pluginName)->then(
                    fn (PluginDetail $fresh): PromiseInterface => $this->admin->updatePluginSetting(
                        $this->pluginName,
                        $key,
                        self::freshToggleValue($fresh, $key),
                    ),
                ),
            )];
        }

        return [$this->openEdit($field), null];
    }

    /**
     * The explicit desired bool for a toggle: the flip of the field's FRESH
     * server reading [review console-admin-013]. A field that vanished or
     * changed type between the detail load and the pre-read rejects the chain —
     * no value is guessed; the failure toast and the `r` affordance let the
     * operator retry against a re-pinned detail. The diagnostic tokens are
     * log-surface identifiers, not display prose.
     */
    private static function freshToggleValue(PluginDetail $detail, string $key): bool
    {
        foreach ($detail->fields as $field) {
            if ($field->key !== $key) {
                continue;
            }
            if (!$field->isBool()) {
                throw new \RuntimeException('admin-plugin-detail-pre-read-type-drift');
            }

            return !$field->boolValue();
        }

        throw new \RuntimeException('admin-plugin-detail-pre-read-key-vanished');
    }

    // ---- value-edit input (embedded sugar-forms) -----------------------

    /**
     * Drive the embedded value form. sugar-forms' Form returns Cmd::quit() on
     * submit/abort; we intercept that — an abort cancels, a submit coerces the raw
     * input by the field's type (rejecting an invalid value with an error toast and
     * re-opening, issuing no request) and PUTs the coerced value. A blank secret
     * submit is a no-op (the input just closes).
     *
     * @return array{self, ?\Closure}
     */
    private function updateEdit(Msg $msg, Form $form, PluginSettingField $field): array
    {
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->closeEdit(), null];
        }

        if ($state === 'submit') {
            return $this->submitEdit($next->getString('value'), $field);
        }

        return [$this->withEditForm($next, $field), $cmd];
    }

    /**
     * Coerce the raw input by the field's type and PUT it; an invalid value
     * re-opens the input with an error toast and issues no request, carrying the
     * operator's buffer (review console-admin-017). A blank or still-masked
     * secret submit is a no-op (closes the input, keeps the stored value, no
     * request) through the shared {@see ServerSetting::blankKeepsStoredSecret()}
     * policy.
     *
     * @return array{self, ?\Closure}
     */
    private function submitEdit(string $raw, PluginSettingField $field): array
    {
        if (ServerSetting::blankKeepsStoredSecret($field->secret, $raw)) {
            // Leave-blank-to-keep: never re-send the masked value.
            return [$this->closeEdit(), null];
        }

        $value = $this->coerce($raw, $field->kind());
        if ($value === null) {
            $fresh = self::buildEditForm($field, $raw);

            return [$this->withEditForm($fresh, $field), Cmd::batch(Cmd::send(ShowToastMsg::error($this->coerceError($field->kind()))), $fresh->init())];
        }

        [$coerced] = $value;

        return [$this->closeEdit()->working()->withAction(), $this->saveCmd($this->admin->updatePluginSetting($this->pluginName, $field->key, $coerced))];
    }

    /**
     * Coerce a raw input to the field's normalized {@see PluginSettingField::kind()}
     * (`int|float|json|string` — a `bool` field never reaches here, it toggles),
     * or null when invalid. Returns a single-element tuple `{value}` so a
     * legitimately-falsey coerced value (e.g. `0`, `''`, `[]`) is still
     * distinguishable from a rejection.
     *
     * @return array{0: bool|int|float|string|array<array-key,mixed>}|null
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
     * Decode a JSON string to an array (a json field requires an array), or null
     * when it is not valid JSON or not an array.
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
            'int' => Lang::t('admin.plugin_detail.err_int'),
            'float' => Lang::t('admin.plugin_detail.err_float'),
            'json' => Lang::t('admin.plugin_detail.err_json'),
            default => Lang::t('admin.plugin_detail.err_invalid'),
        };
    }

    private static function buildEditForm(PluginSettingField $field, string $value): Form
    {
        $input = Input::new('value')
            ->withTitle(Lang::t('admin.plugin_detail.field_new_value'))
            ->withValue($value);
        if ($field->secret) {
            $input = $input->withPlaceholder(Lang::t('admin.plugin_detail.placeholder_secret'));
        }

        return Form::new($input);
    }

    // ---- post-save -----------------------------------------------------

    /**
     * A save landed with the refreshed detail: swap it in (the load handler
     * clears fetch-busy; this handler releases the dispatched mutation's
     * `$actionBusy`) and toast success. No refetch — the PUT already returned
     * the fresh detail.
     *
     * @return array{self, ?\Closure}
     */
    private function onSaved(AdminPluginSettingSavedMsg $msg): array
    {
        $next = $this->withDetail($msg->detail);
        $next->actionBusy = false;

        return [$next, Cmd::send(ShowToastMsg::success(Lang::t('admin.plugin_detail.setting_updated')))];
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

    private function withDetail(PluginDetail $detail): self
    {
        $next = clone $this;
        $next->detail = $detail;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->editForm = null;
        $next->editing = null;
        $count = count($detail->fields);
        $next->selected = $count === 0 ? 0 : min($this->selected, $count - 1);

        return $next;
    }

    /** Enter the busy (in-flight) state. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;

        return $next;
    }

    private function openEdit(PluginSettingField $field): self
    {
        // A secret pre-fills BLANK (leave-blank-to-keep); everything else
        // pre-fills the current display value.
        $prefill = $field->secret ? '' : $field->value;

        return $this->withEditForm(self::buildEditForm($field, $prefill), $field);
    }

    private function closeEdit(): self
    {
        $next = clone $this;
        $next->editForm = null;
        $next->editing = null;

        return $next;
    }

    private function withEditForm(Form $form, PluginSettingField $field): self
    {
        $next = clone $this;
        $next->editForm = $form;
        $next->editing = $field;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->fields());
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
            return "\n  " . Lang::t('admin.plugin_detail.loading');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }

        $fields = $this->fields();
        if ($fields === []) {
            // [review console-admin-026] the cited site: the composed empty
            // block (header + placeholder + status). The placeholder leg is
            // 39 cells in English and longer in other locales — clamped at
            // build time like the two legs it rides between.
            $empty = Chrome::clampLine('  ' . Lang::t('admin.plugin_detail.empty'), $this->cols);

            return "\n" . $this->headerLine() . "\n\n" . $empty . "\n\n" . $this->statusLine();
        }

        $rows = [];
        foreach ($fields as $field) {
            $rows[] = [
                $field->displayLabel(),
                $field->type === '' ? '—' : $field->type,
                $this->fieldValue($field),
                $field->required ? '✓' : '–',
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.plugin_detail.col_setting'), 'width' => 0],
            ['title' => Lang::t('admin.plugin_detail.col_type'), 'width' => 8],
            ['title' => Lang::t('admin.plugin_detail.col_value'), 'width' => 28],
            ['title' => Lang::t('admin.plugin_detail.col_required'), 'width' => 9, 'align' => 'right'],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());

        return "\n" . $this->headerLine() . "\n" . $table . "\n\n" . $this->statusLine();
    }

    /** A field's display value: a secret is shown masked; a blank is an em dash. */
    private function fieldValue(PluginSettingField $field): string
    {
        if ($field->secret) {
            return $field->value === '' ? '—' : ServerSetting::MASK;
        }

        return $field->value === '' ? '—' : $field->value;
    }

    /** The header: name · version · type · enabled · installed-at. */
    private function headerLine(): string
    {
        $detail = $this->detail;
        if ($detail === null) {
            return '  ' . $this->pluginName;
        }
        $parts = [$detail->name === '' ? $this->pluginName : $detail->name];
        if ($detail->version !== '') {
            $parts[] = 'v' . $detail->version;
        }
        if ($detail->type !== '') {
            $parts[] = $detail->type;
        }
        $parts[] = $detail->enabled ? 'enabled' : 'disabled';
        if ($detail->installedAt !== null) {
            $parts[] = Lang::t('admin.plugin_detail.label_installed') . $detail->installedAt;
        }

        // [review console-admin-026] every part is catalog/wire text (plugin
        // name, version, type, installed-at), so the joined header line has no
        // static bound and its wrap would steal a table row.
        return Chrome::clampLine('  ' . implode(' · ', $parts), $this->cols);
    }

    /** The status line under the table: the busy note, else a hint. */
    private function statusLine(): string
    {
        // [review console-admin-026] composed at build time like the header.
        if ($this->busy || $this->actionBusy) {
            return Chrome::clampLine('  ' . Lang::t('admin.chrome.working'), $this->cols);
        }

        return Chrome::clampLine(Lang::t('admin.plugin_detail.hint_footer'), $this->cols);
    }

    private function editBody(Form $form, PluginSettingField $field): string
    {
        $lines = [Lang::t('admin.plugin_detail.editing_title', ['name' => $field->displayLabel(), 'type' => $field->type])];
        if ($field->secret) {
            $lines[] = Lang::t('admin.plugin_detail.secret_note');
        }
        if ($field->description !== '') {
            $lines[] = $field->description;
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

    /** @return list<PluginSettingField> */
    private function fields(): array
    {
        return $this->detail === null ? [] : $this->detail->fields;
    }

    private function selectedField(): ?PluginSettingField
    {
        return $this->fields()[$this->selected] ?? null;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('admin.plugin_detail.crumb');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function detail(): ?PluginDetail
    {
        return $this->detail;
    }

    /** @return list<PluginSettingField> */
    public function fieldList(): array
    {
        return $this->fields();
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
