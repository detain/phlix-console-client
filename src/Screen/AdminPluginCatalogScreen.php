<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Dto\Admin\CatalogPlugin;
use Phlix\Console\Api\Dto\Admin\PluginCatalogResult;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminPluginCatalogActionDoneMsg;
use Phlix\Console\Msg\AdminPluginCatalogActionFailedMsg;
use Phlix\Console\Msg\AdminPluginCatalogFailedMsg;
use Phlix\Console\Msg\AdminPluginCatalogLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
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
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * The admin Plugin-Catalog surface: a windowed {@see Table} of every catalog
 * entry across the configured sources (Title · Type · Author · Installed · Enabled)
 * over a header listing the source(s) and any per-source fetch `errors`
 * (non-fatal). Pushed from the AdminPluginsScreen (`C`).
 *
 * Row actions on the selected entry:
 *   - **Enter / `i`** on a NOT-installed entry → install via its **`repo`** field
 *     (the install URL — there is no `url`/`version` on a catalog entry) behind an
 *     inline `y/n` confirm (it installs third-party code); on success the entry's
 *     catalog is refetched (so it flips to installed). On an ALREADY-installed entry
 *     it just shows an info toast and fires no request.
 *   - **`a`** add a catalog source: an embedded sugar-forms {@see Input} for the URL
 *     (the sugar-forms quit-intercept keeps the embedded `Cmd::quit()` from exiting
 *     the app); on submit it POSTs and refetches, on Esc it cancels.
 *   - **`x`** remove the source of the selected entry's catalog behind an inline
 *     `y/n` confirm → DELETE → refetch.
 *   - **`r`** refresh; **↑/↓** select; **Esc/`q`** → NavigateBack.
 *
 * On any action failure the server `error` is toasted and the catalog is left
 * unchanged; an auth failure surfaces a session expiry. The client is injected
 * (built locally by the App from its shared ApiClient, so the App holds no
 * AdminClient field). Stable collaborators are readonly; the loaded result,
 * selection, busy flag, the armed confirm gate (one slot: install or
 * source-removal, [S-cadmin-009] migrated off the bespoke per-action y/n arms
 * onto Ui/ConfirmGate), and the embedded add-source form are private mutable
 * view state set via clone-mutate (the established idiom).
 */
final class AdminPluginCatalogScreen implements Breadcrumbed, Themed, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TranslatesAuthErrors;
    use HostsConfirmGate;
    use GateBusyStates;
    use EmbeddedForm;

    private const HINT = '↑↓  select      ↵/i  install      a  add source      x  remove source      r  refresh      q/Esc  back';
    private const ADD_HINT = '↵  add      Esc  cancel';

    private const ACTION_INSTALL = 'install';
    private const ACTION_REMOVE_SOURCE = 'remove-source';

    /**
     * The loaded catalog. Empty until the first {@see AdminPluginCatalogLoadedMsg}
     * (use {@see $loaded} to tell "not yet" from "genuinely empty"), so the screen
     * never has to null-guard the result.
     */
    private PluginCatalogResult $result;
    private bool $loaded = false;
    private ?string $error = null;

    private int $selected = 0;

    /** A fetch / action is in flight (input that mutates is ignored while busy). */
    private bool $busy = false;

    /** The embedded add-source form while its input is open, else null. */
    private ?Form $sourceForm = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminPluginsClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        $this->result = PluginCatalogResult::fromArray([]);
    }

    public function init(): \Closure
    {
        return $this->fetchCmd();
    }

    // ---- fetch ---------------------------------------------------------

    private function fetchCmd(): \Closure
    {
        return Cmd::promise(fn () => $this->admin->pluginCatalog()->then(
            static fn (PluginCatalogResult $result): Msg => new AdminPluginCatalogLoadedMsg($result),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminPluginCatalogFailedMsg(Lang::t('admin.plugin_catalog.load_failed'))),
        ));
    }

    /**
     * Build the command for a fired action: the mutation fires only when the
     * command is dispatched, then maps to a done/failed Msg with the given
     * success message.
     *
     * @param \Closure(): PromiseInterface<mixed> $mutation
     */
    private function actionCmd(\Closure $mutation, string $success): \Closure
    {
        return Cmd::promise(static fn () => $mutation()->then(
            static fn (mixed $_): Msg => new AdminPluginCatalogActionDoneMsg($success),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminPluginCatalogActionFailedMsg(ExceptionSentences::sentence($e, 'admin-plugin-catalog-screen'))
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
        // While the add-source input is open it captures all keys.
        if ($this->sourceForm !== null) {
            return $this->updateAddSource($msg, $this->sourceForm);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminPluginCatalogLoadedMsg) {
            return [$this->withResult($msg->result), null];
        }
        if ($msg instanceof AdminPluginCatalogFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminPluginCatalogActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminPluginCatalogActionFailedMsg) {
            return [$this->idle(), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    /**
     * The add-source form — the one embedded surface the {@see EmbeddedForm} concern drives and the `/`/`:` gate must watch.
     *
     * @return list<?Form>
     */
    protected function embeddedForms(): array
    {
        return [$this->sourceForm];
    }

    public function view(): string
    {
        if ($this->sourceForm !== null) {
            return Chrome::frame(Lang::t('admin.plugin_catalog.title_add'), $this->addBody($this->sourceForm), self::ADD_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.plugin_catalog.title'), $this->body(), self::HINT . Table::positionIndicator(count($this->result->flatPlugins()), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // The armed gate owns the keys [S-cadmin-009 precedence law]: y/n/Esc
        // route through the one state machine before any of this screen's own
        // bindings; a stray key is ignored under the single stray policy.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fire($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: static fn (): never => throw new \LogicException('AdminPluginCatalogScreen: a y/n gate never types'),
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
        if ($msg->type === KeyType::Enter) {
            return $this->beginInstall();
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
        if ($rune === 'a') {
            return [$this->openAddSource(), null];
        }
        if ($this->busy) {
            return [$this, null];
        }

        return match ($rune) {
            'i' => $this->beginInstall(),
            'x' => $this->beginRemoveSource(),
            default => [$this, null],
        };
    }

    /**
     * Begin installing the selected entry: an already-installed entry just shows an
     * info toast (no request); a not-installed entry arms a y/n confirm (it installs
     * third-party code).
     *
     * @return array{self, ?\Closure}
     */
    private function beginInstall(): array
    {
        if ($this->busy) {
            return [$this, null];
        }
        $entry = $this->selectedPlugin();
        if ($entry === null) {
            return [$this, null];
        }
        if ($entry->installed) {
            return [$this, Cmd::send(ShowToastMsg::info(Lang::t('admin.plugin_catalog.already_installed', ['name' => $entry->displayTitle()])))];
        }

        return [$this->armInstall($entry), null];
    }

    /**
     * Begin removing the selected entry's catalog source: arms a y/n confirm. When
     * the source URL cannot be resolved (no catalog for the entry) it is a no-op.
     *
     * @return array{self, ?\Closure}
     */
    private function beginRemoveSource(): array
    {
        $source = $this->selectedSource();
        if ($source === null || $source === '') {
            return [$this, null];
        }

        return [$this->armRemoveSource($source), null];
    }

    /**
     * The confirmed arm: `y` fires the gate's action. [S-cadmin-009] the two
     * bespoke y/n handlers this replaces re-implemented the state machine per
     * action; the mutation POLICIES (the S-cadmin-011 URL belts on removal)
     * stay here, where they belong.
     *
     * @return array{self, ?\Closure}
     */
    private function fire(ConfirmGate $gate): array
    {
        // Every armed label routes to its mutation; an unknown one fails loud
        // rather than removing a source on someone else's confirm.
        return match ($gate->label) {
            self::ACTION_INSTALL => $this->fireInstall($gate),
            self::ACTION_REMOVE_SOURCE => $this->fireRemoveSource($gate),
            default => throw new \LogicException("AdminPluginCatalogScreen: no mutation for gate label '{$gate->label}'"),
        };
    }

    /** @return array{self, ?\Closure} */
    private function fireInstall(ConfirmGate $gate): array
    {
        $entry = $gate->payload;
        if (!$entry instanceof CatalogPlugin) {
            throw new \LogicException('AdminPluginCatalogScreen: an install gate must carry a CatalogPlugin payload.');
        }

        return [$this->working(), $this->actionCmd(
            fn (): PromiseInterface => $this->admin->installPlugin($entry->repo),
            Lang::t('admin.plugin_catalog.installing', ['name' => $entry->displayTitle()]),
        )];
    }

    /** @return array{self, ?\Closure} */
    private function fireRemoveSource(ConfirmGate $gate): array
    {
        $source = $gate->payload;
        if (!is_string($source)) {
            throw new \LogicException('AdminPluginCatalogScreen: a remove-source gate must carry a string payload.');
        }

        if (!AdminPluginsClient::isTransportOperatorUrl($source)) {
            // The stored row's scheme is not a web transport — the DELETE
            // could only ever come back invalid, so refuse it HERE with
            // the shared belt's sentence (S-cadmin-011 fix round). The
            // confirm is dropped but the row stays selected: `x` re-arms
            // the flow.
            return [$this->cancelPending(), Cmd::send(
                ShowToastMsg::error(AdminPluginsClient::INVALID_URL_WARNING),
            )];
        }

        if (!AdminPluginsClient::isSecureSourceUrl($source)) {
            // http:// rows are legitimately removable — the server's
            // catalog policy accepts cleartext sources, and sources added
            // via the SPA land in this list — so the belt warns and sends
            // rather than refusing (S-cadmin-011 fix round: the https-only
            // arm stranded an http:// row as unremovable from the console).
            return [$this->working(), Cmd::batch(
                Cmd::send(ShowToastMsg::warning(AdminPluginsClient::PLAINTEXT_URL_WARNING)),
                $this->actionCmd(
                    fn (): PromiseInterface => $this->admin->removeCatalogSource($source),
                    Lang::t('admin.plugin_catalog.removed_source', ['source' => $source]),
                ),
            )];
        }

        return [$this->working(), $this->actionCmd(
            fn (): PromiseInterface => $this->admin->removeCatalogSource($source),
            Lang::t('admin.plugin_catalog.removed_source', ['source' => $source]),
        )];
    }

    // ---- add-source input (embedded sugar-forms) -----------------------

    /**
     * Drive the embedded add-source form. sugar-forms' Form returns Cmd::quit() on
     * submit/abort (it's built to run standalone); we intercept that and substitute
     * our own intent: a non-empty submitted URL adds the source, an empty one
     * re-opens the input with an error, and an abort cancels.
     *
     * @return array{self, ?\Closure}
     */
    private function updateAddSource(Msg $msg, Form $form): array
    {
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->closeAddSource(), null];
        }

        if ($state === 'submit') {
            $url = trim($next->getString('url'));
            if ($url === '') {
                $fresh = self::buildAddSourceForm();

                return [$this->withSourceForm($fresh), Cmd::batch(Cmd::send(ShowToastMsg::error(Lang::t('admin.plugin_catalog.need_source_url'))), $fresh->init())];
            }

            return [$this->closeAddSource()->working(), $this->actionCmd(
                fn (): PromiseInterface => $this->admin->addCatalogSource($url),
                Lang::t('admin.plugin_catalog.added_source', ['url' => $url]),
            )];
        }

        return [$this->withSourceForm($next), $cmd];
    }

    private static function buildAddSourceForm(): Form
    {
        return Form::new(
            Input::new('url')
                ->withTitle(Lang::t('admin.plugin_catalog.field_source_url'))
                ->withPlaceholder('https://example.com/catalog.json')
                ->required(),
        );
    }

    // ---- post-action ---------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminPluginCatalogActionDoneMsg $msg): array
    {
        // Refetch the catalog so the change (install / source add or remove) shows.
        return [$this->working(), Cmd::batch(Cmd::send(ShowToastMsg::success($msg->message)), $this->fetchCmd())];
    }

    // ---- clone-mutate copies -------------------------------------------
    // The busy/error/refresh rotations ride GateBusyStates [S-cadmin-009]:
    // the catalog's hand-rolled clear-every-pending-field copies became
    // byte-clones of the pinned families the moment the two bespoke arms
    // collapsed onto the gate's single slot.

    private function withResult(PluginCatalogResult $result): self
    {
        $next = clone $this;
        $next->result = $result;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->pending = null;
        $count = count($result->flatPlugins());
        $next->selected = $count === 0 ? 0 : min($this->selected, $count - 1);

        return $next;
    }

    private function armInstall(CatalogPlugin $entry): self
    {
        // The bespoke y/n arm [S-cadmin-009] is now a yesNo gate: the prompt
        // composes through the gate (consequence + catalog (y/n) suffix).
        $question = Lang::t('admin.plugin_catalog.confirm_install', [
            'name' => $entry->displayTitle(),
            'repo' => $entry->repo,
        ]);

        return $this->withPending(ConfirmGate::yesNo(self::ACTION_INSTALL, $question, $entry));
    }

    private function armRemoveSource(string $source): self
    {
        // Removing a source keeps installed plugins [review
        // phlix-console-admin-020]: the sentence says so.
        $question = Lang::t('admin.plugin_catalog.confirm_remove_source', ['source' => $source]);

        return $this->withPending(ConfirmGate::yesNo(self::ACTION_REMOVE_SOURCE, $question, $source));
    }

    private function openAddSource(): self
    {
        return $this->withSourceForm(self::buildAddSourceForm());
    }

    private function closeAddSource(): self
    {
        return $this->withSourceForm(null);
    }

    private function withSourceForm(?Form $form): self
    {
        $next = clone $this;
        $next->sourceForm = $form;
        $next->pending = null;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->plugins());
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
            return "\n  " . Lang::t('admin.plugin_catalog.loading');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }

        $plugins = $this->result->flatPlugins();
        if ($plugins === []) {
            return "\n" . $this->headerLine($this->result) . "\n\n  " . Lang::t('admin.plugin_catalog.empty') . "\n\n" . $this->statusLine();
        }

        $rows = [];
        foreach ($plugins as $entry) {
            // [console-admin-048 / S-cadmin-031] the catalog cells are remote
            // text: Sanitize::cellValue at the table boundary collapses any
            // LF/TAB a hostile plugin title, type or author carries, so it
            // cannot split a row or shift the column geometry. The ✓/– marks
            // are app-authored and stay as they are.
            $rows[] = [
                Sanitize::cellValue($entry->displayTitle()),
                Sanitize::cellValue($entry->type === '' ? '—' : $entry->type),
                Sanitize::cellValue($entry->author === '' ? '—' : $entry->author),
                $entry->installed ? '✓' : '–',
                $entry->enabled ? '✓' : '–',
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.plugin_catalog.col_title'), 'width' => 0],
            ['title' => Lang::t('admin.plugin_catalog.col_type'), 'width' => 12],
            ['title' => Lang::t('admin.plugin_catalog.col_author'), 'width' => 18],
            ['title' => Lang::t('admin.plugin_catalog.col_installed'), 'width' => 10, 'align' => 'right'],
            ['title' => Lang::t('admin.plugin_catalog.col_enabled'), 'width' => 9, 'align' => 'right'],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());

        return "\n" . $this->headerLine($this->result) . "\n" . $table . "\n\n" . $this->statusLine();
    }

    /** The header: the configured source(s) + any per-source fetch errors. */
    private function headerLine(PluginCatalogResult $result): string
    {
        $sources = $result->sources === [] ? '(none)' : implode(', ', $result->sources);
        $line = Lang::t('admin.plugin_catalog.label_sources') . $sources;
        if ($result->errors !== []) {
            $line .= "\n  ! " . implode("\n  ! ", $result->errors);
        }

        // [review console-admin-026] source URLs and per-source fetch sentences
        // are remote text: this composed header can run several legs long, each
        // unbounded. clampLine fits EVERY leg to the body budget — a whole-
        // string cut would drop the error legs after the first.
        return Chrome::clampLine($line, $this->cols);
    }

    /**
     * The status line under the table: the armed confirm prompt when one is
     * pending, else the busy note, else a hint.
     */
    private function statusLine(): string
    {
        // [review console-admin-026] the prompt interpolates catalog
        // plugin/source names, so the composed line has no static bound.
        // [S-cadmin-009] both arms render through the one gate: the question
        // carries the consequence sentence and the gate appends the catalog
        // (y/n) suffix.
        if ($this->pending !== null) {
            return Chrome::clampLine($this->pending->prompt(), $this->cols);
        }
        if ($this->busy) {
            return Chrome::clampLine('  ' . Lang::t('admin.chrome.working'), $this->cols);
        }

        return Chrome::clampLine(Lang::t('admin.plugin_catalog.hint_footer'), $this->cols);
    }

    private function addBody(Form $form): string
    {
        $lines = [Lang::t('admin.plugin_catalog.add_source_intro'), ''];

        return implode("\n", $lines) . $form->view();
    }

    private function viewportRows(): int
    {
        // The frame body holds the header line (1, +1 when errors), then the table
        // (header + rule = 2 extra rows), then a blank line + the status line. Window
        // the data rows to the body height less those chrome rows so the selected row
        // is never clipped.
        $errorRows = $this->result->errors !== [] ? count($this->result->errors) : 0;

        return max(1, Chrome::bodyHeight($this->rows) - 5 - $errorRows);
    }

    /** @return list<CatalogPlugin> */
    private function plugins(): array
    {
        return $this->result->flatPlugins();
    }

    private function selectedPlugin(): ?CatalogPlugin
    {
        return $this->plugins()[$this->selected] ?? null;
    }

    /**
     * The source URL of the catalog the selected entry belongs to, or null when no
     * entry is selected / its catalog cannot be found.
     */
    private function selectedSource(): ?string
    {
        // Walk the catalogs counting flattened entries until the selected flat index
        // is reached; the owning catalog's source is returned. Out of range (no
        // selectable entry) yields null.
        $index = 0;
        foreach ($this->result->catalogs as $catalog) {
            foreach ($catalog->plugins as $_plugin) {
                if ($index === $this->selected) {
                    return $catalog->source;
                }
                $index++;
            }
        }

        return null;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('admin.plugin_catalog.crumb');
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

    public function result(): PluginCatalogResult
    {
        return $this->result;
    }

    /** @return list<CatalogPlugin> */
    public function pluginList(): array
    {
        return $this->plugins();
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

    public function pendingInstall(): ?CatalogPlugin
    {
        // [S-cadmin-009] derived view over the single gate slot: the armed
        // install's entry, or null when no install gate is pending.
        $gate = $this->pending;
        if ($gate === null || $gate->label !== self::ACTION_INSTALL) {
            return null;
        }
        $payload = $gate->payload;
        if (!$payload instanceof CatalogPlugin) {
            throw new \LogicException('AdminPluginCatalogScreen: an install gate must carry a CatalogPlugin payload.');
        }

        return $payload;
    }

    public function pendingRemoveSource(): ?string
    {
        $gate = $this->pending;
        if ($gate === null || $gate->label !== self::ACTION_REMOVE_SOURCE) {
            return null;
        }
        $payload = $gate->payload;
        if (!is_string($payload)) {
            throw new \LogicException('AdminPluginCatalogScreen: a remove-source gate must carry a string payload.');
        }

        return $payload;
    }

    public function isAddingSource(): bool
    {
        return $this->sourceForm !== null;
    }
}
