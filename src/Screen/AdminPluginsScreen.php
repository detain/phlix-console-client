<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Dto\Admin\Plugin;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminPluginActionDoneMsg;
use Phlix\Console\Msg\AdminPluginActionFailedMsg;
use Phlix\Console\Msg\AdminPluginsFailedMsg;
use Phlix\Console\Msg\AdminPluginsLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAdminPluginCatalogMsg;
use Phlix\Console\Msg\OpenAdminPluginDetailMsg;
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
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * The admin Plugins surface: a windowed {@see Table} of every installed plugin
 * (Name · Version · Type · Enabled · Signed) driven by per-row lifecycle actions.
 *
 * Row actions operate on the selected plugin: `e` toggles enable/disable (calling
 * enable or disable per the current state), `x` uninstalls (an inline y/n confirm
 * on the status line — the same arm-then-y mechanism the Users surface uses),
 * `r` refresh. `i` opens an inline sugar-forms text input for an install URL; on
 * submit it installs the plugin, on Esc it cancels. On success the action's
 * message is toasted and the list refetched; a non-https install URL is refused
 * LOCALLY with an explicit warning toasted before any request is sent, and any
 * other failure toasts the server `error` (e.g. "signature invalid") with the
 * list left unchanged; an auth failure surfaces a session expiry.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminPluginsClient field). Stable collaborators are readonly; the
 * loaded data, selection, busy flag, the pending uninstall, and the embedded
 * install form are private mutable view state set via clone-mutate (the
     * established screen idiom).
     */
final class AdminPluginsScreen implements Breadcrumbed, Themed, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use TranslatesAuthErrors;
    use HostsConfirmGate;
    use GateBusyStates;
    use EmbeddedForm;

    private const HINT = 'e  enable/disable      D  detail/settings      C  catalog      x  uninstall      i  install URL      r  refresh      q/Esc  back';
    private const INSTALL_HINT = '↵  install      Esc  cancel';

    /** @var list<Plugin> */
    private array $plugins = [];
    private bool $loaded = false;
    private ?string $error = null;

    private int $selected = 0;

    /** A fetch is in flight (a dispatched mutation rides `$actionBusy`). */
    private bool $busy = false;

    /** The embedded install-URL form while the install input is open, else null. */
    private ?Form $installForm = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminPluginsClient $admin,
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
        return Cmd::promise(fn () => $this->admin->plugins()->then(
            /** @param list<Plugin> $plugins */
            static fn (array $plugins): Msg => new AdminPluginsLoadedMsg($plugins),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminPluginsFailedMsg(Lang::t('admin.plugins.load_failed'))),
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
            static fn (mixed $_): Msg => new AdminPluginActionDoneMsg($success),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminPluginActionFailedMsg(ExceptionSentences::sentence($e, 'admin-plugins-screen'))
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
        // While the install input is open it captures all keys.
        if ($this->installForm !== null) {
            return $this->updateInstall($msg, $this->installForm);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminPluginsLoadedMsg) {
            return [$this->withPlugins($msg->plugins), null];
        }
        if ($msg instanceof AdminPluginsFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminPluginActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminPluginActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    /**
     * The install form — the one embedded surface the {@see EmbeddedForm} concern drives and the `/`/`:` gate must watch.
     *
     * @return list<?Form>
     */
    protected function embeddedForms(): array
    {
        return [$this->installForm];
    }

    public function view(): string
    {
        if ($this->installForm !== null) {
            return Chrome::frame(Lang::t('admin.plugins.title_install'), $this->installBody($this->installForm), self::INSTALL_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.plugins.title'), $this->body(), self::HINT . Table::positionIndicator(count($this->plugins), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // An armed uninstall captures y/n/Esc before anything else.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fire($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: static fn (): never => throw new \LogicException('AdminPluginsScreen: a y/n gate never types'),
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
        if ($rune === 'i') {
            return [$this->openInstall(), null];
        }
        if ($rune === 'C') {
            return [$this, Cmd::send(new OpenAdminPluginCatalogMsg())];
        }

        // The remaining keys are per-row actions; they need a selected plugin and
        // an idle screen.
        if ($this->busy || $this->actionBusy) {
            return [$this, null];
        }
        $plugin = $this->selectedPlugin();
        if ($plugin === null) {
            return [$this, null];
        }

        return match ($rune) {
            'e' => $this->toggleEnable($plugin),
            'D' => [$this, Cmd::send(new OpenAdminPluginDetailMsg($plugin->name))],
            'x' => [$this->arm($plugin), null],
            default => [$this, null],
        };
    }

    /**
     * The confirmed arm: uninstall the gate's plugin.
     *
     * [review phlix-console-admin-024] this replaced a per-confirm handler
     * method that re-implemented the y/n state machine.
     *
     * @return array{self, ?\Closure}
     */
    private function fire(ConfirmGate $gate): array
    {
        $plugin = $gate->payload;
        if (!$plugin instanceof Plugin) {
            throw new \LogicException('AdminPluginsScreen: an uninstall gate must carry a Plugin payload.');
        }

        return [$this->working()->withAction(), $this->actionCmd(
            fn (): PromiseInterface => $this->admin->uninstallPlugin($plugin->name),
            Lang::t('admin.plugins.uninstalled', ['name' => $plugin->name]),
        )];
    }

    // ---- install input (embedded sugar-forms) --------------------------

    /**
     * Drive the embedded install form. sugar-forms' Form returns Cmd::quit() on
     * submit/abort (it's built to run standalone); we intercept that and
     * substitute our own intent: a non-empty https:// submitted URL installs the
     * plugin, an empty one re-opens the input with an error, a non-https one is
     * refused locally (warning toasted, no request sent — AdminPluginsClient pre-checks
     * the same boundary), and an abort cancels.
     *
     * @return array{self, ?\Closure}
     */
    private function updateInstall(Msg $msg, Form $form): array
    {
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->closeInstall(), null];
        }

        if ($state === 'submit') {
            $url = trim($next->getString('url'));
            if ($url === '') {
                // Re-open a fresh input rather than installing an empty URL.
                $fresh = self::buildInstallForm();

                return [$this->withInstallForm($fresh), Cmd::batch(Cmd::send(ShowToastMsg::error(Lang::t('admin.plugins.need_plugin_url'))), $fresh->init())];
            }

            if (!AdminPluginsClient::isSecureSourceUrl($url)) {
                // Local refusal: the explicit warning surfaces before any install
                // action runs — the URL never leaves the client (AdminPluginsClient
                // pre-checks the same boundary). [review console-admin-004] the
                // sentence renders from the catalog (admin.plugins.insecure_url,
                // byte-identical to the client's belt constant) instead of the
                // client's English being toasted verbatim in every locale.
                $fresh = self::buildInstallForm();

                return [$this->withInstallForm($fresh), Cmd::batch(Cmd::send(ShowToastMsg::error(Lang::t('admin.plugins.insecure_url'))), $fresh->init())];
            }

            return [$this->closeInstall()->working()->withAction(), $this->actionCmd(
                fn (): PromiseInterface => $this->admin->installPlugin($url),
                Lang::t('admin.plugins.installed'),
            )];
        }

        return [$this->withInstallForm($next), $cmd];
    }

    private static function buildInstallForm(): Form
    {
        return Form::new(
            Input::new('url')
                ->withTitle(Lang::t('admin.plugins.field_plugin_url'))
                ->withPlaceholder('https://github.com/owner/repo')
                ->required(),
        );
    }

    // ---- actions -------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function toggleEnable(Plugin $plugin): array
    {
        $mutation = $plugin->enabled
            ? fn (): PromiseInterface => $this->admin->disablePlugin($plugin->name)
            : fn (): PromiseInterface => $this->admin->enablePlugin($plugin->name);
        $success = $plugin->enabled
            ? Lang::t('admin.plugins.disabled', ['name' => $plugin->name])
            : Lang::t('admin.plugins.enabled', ['name' => $plugin->name]);

        return [$this->working()->withAction(), $this->actionCmd($mutation, $success)];
    }

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminPluginActionDoneMsg $msg): array
    {
        // Refetch the list so the change (enabled state / install / removal) shows.
        return [$this->actionLanded(), Cmd::batch(Cmd::send(ShowToastMsg::success($msg->message)), $this->fetchCmd())];
    }

    // ---- clone-mutate copies -------------------------------------------

    /** @param list<Plugin> $plugins */
    private function withPlugins(array $plugins): self
    {
        $next = clone $this;
        $next->plugins = $plugins;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->pending = null;
        $next->selected = $plugins === [] ? 0 : min($this->selected, count($plugins) - 1);

        return $next;
    }

    private function arm(Plugin $plugin): self
    {
        $next = clone $this;
        // Names what is lost [review phlix-console-admin-020]: uninstall
        // removes the plugin's files and its database row server-side.
        $next->pending = ConfirmGate::yesNo(
            'uninstall',
            Lang::t('admin.plugins.confirm_uninstall', ['name' => $plugin->name]),
            $plugin,
        );

        return $next;
    }

    private function openInstall(): self
    {
        return $this->withInstallForm(self::buildInstallForm());
    }

    private function closeInstall(): self
    {
        return $this->withInstallForm(null);
    }

    private function withInstallForm(?Form $form): self
    {
        $next = clone $this;
        $next->installForm = $form;
        $next->pending = null;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->plugins);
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
            return "\n  " . Lang::t('admin.plugins.loading');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->plugins === []) {
            return "\n  " . Lang::t('admin.plugins.empty') . "\n\n" . $this->statusLine();
        }

        $rows = [];
        foreach ($this->plugins as $plugin) {
            $rows[] = [
                $plugin->name,
                $plugin->version === '' ? '—' : $plugin->version,
                $plugin->type === '' ? '—' : $plugin->type,
                $plugin->enabled ? '✓' : '–',
                $plugin->signed ? '✓' : '–',
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.plugins.col_name'), 'width' => 0],
            ['title' => Lang::t('admin.plugins.col_version'), 'width' => 14],
            ['title' => Lang::t('admin.plugins.col_type'), 'width' => 14],
            ['title' => Lang::t('admin.plugins.col_enabled'), 'width' => 9, 'align' => 'right'],
            ['title' => Lang::t('admin.plugins.col_signed'), 'width' => 8, 'align' => 'right'],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());

        return "\n" . $this->headerLine() . "\n" . $table . "\n\n" . $this->statusLine();
    }

    /** The header: the installed-plugin count. */
    private function headerLine(): string
    {
        return Lang::t('admin.plugins.label_installed') . $this->countLabel();
    }

    private function countLabel(): string
    {
        $count = count($this->plugins);

        return $count === 1 ? Lang::t('admin.plugins.count_one') : Lang::t('admin.plugins.count_many', ['count' => $count]);
    }

    /**
     * The status line under the table: the armed uninstall prompt when one is
     * pending, else the busy note, else a hint.
     */
    private function statusLine(): string
    {
        if ($this->pending !== null) {
            return '  ' . $this->pending->prompt();
        }
        if ($this->busy || $this->actionBusy) {
            return '  ' . Lang::t('admin.chrome.working');
        }

        return Lang::t('admin.plugins.hint_footer');
    }

    private function installBody(Form $form): string
    {
        $lines = [Lang::t('admin.plugins.install_intro'), ''];

        return implode("\n", $lines) . $form->view();
    }

    private function viewportRows(): int
    {
        // The frame body holds the header line, then the table (header + rule = 2
        // extra rows), then a blank line + the status line. Window the data rows to
        // the body height less those chrome rows so the selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 5);
    }

    private function selectedPlugin(): ?Plugin
    {
        return $this->plugins[$this->selected] ?? null;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.plugins');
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

    /** @return list<Plugin> */
    public function pluginList(): array
    {
        return $this->plugins;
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

    public function pendingUninstall(): ?Plugin
    {
        $gate = $this->pending;

        return $gate !== null && $gate->payload instanceof Plugin ? $gate->payload : null;
    }

    public function isInstalling(): bool
    {
        return $this->installForm !== null;
    }
}
