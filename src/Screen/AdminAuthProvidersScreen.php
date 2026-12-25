<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminAuthProvidersClient;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminAuthProvidersFailedMsg;
use Phlix\Console\Msg\AdminAuthProvidersLoadedMsg;
use Phlix\Console\Msg\AdminAuthProvidersToggledMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Table;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

/**
 * The admin auth providers (OIDC/LDAP/GitHub) management screen.
 *
 * Lists all registered providers with their enabled and live status. The
 * server's rows carry {name, enabled, supports_authentication, live} — there
 * is no 'configured' flag on the wire — and arrive parsed as
 * {@see AuthProviderState}, whose boundary resolves `live` (falling back to
 * the legacy `supports_authentication` key on old servers).
 * `r` refetches; `e` toggles enable/disable on the selected provider — an
 * enable fires immediately, a disable arms an inline (y/n) confirm on the
 * status line first (a wrong disable is lockout-adjacent; only the server's
 * guard brakes it). While a toggle is in flight further `e` presses are
 * ignored, and a successful toggle re-issues the list GET so the rows update
 * in place instead of blanking. Esc/q goes back.
 *
 * The rows carry no secrets — the wire shape is {name, enabled,
 * supports_authentication, live} — so nothing here masks or logs provider
 * credentials. This docblock once claimed `s` opened a settings form: no key
 * handler ever implemented it, and the client config rails it would have
 * ridden had zero callers in src (console-admin-011). The claim and the dead
 * rails were deleted in S-cadmin-022 rather than built out.
 */
final class AdminAuthProvidersScreen implements Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsPrevious;
    use TranslatesAuthErrors;
    use LoadState;
    use HostsConfirmGate;

    private const HINT = 'e  toggle      r  refresh      q/Esc  back';

    /**
     * Provider rows arrive parsed: the {@see AuthProviderState} boundary has
     * already applied the terminal-sanitize law and resolved the legacy
     * `supports_authentication` fallback into `live`, so every read here is a
     * typed property access with no per-key guards.
     *
     * @var list<AuthProviderState>
     */
    private array $providers = [];
    private int $selectedIndex = 0;
    /** A toggle (or its authoritative refetch) is in flight — `e` is gated. */
    private bool $toggling = false;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminAuthProvidersClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd();
    }

    private function fetchCmd(): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->admin->listAuthProviders()
            ->then(
                // The msg carries the parsed AuthProviderState rows; the legacy
                // live/supports_authentication fallback resolved at the DTO
                // boundary (see AuthProviderState::fromArray).
                static fn (array $providers): AdminAuthProvidersLoadedMsg => new AdminAuthProvidersLoadedMsg($providers),
                static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminAuthProvidersFailedMsg(Lang::t('admin.auth_providers.load_failed'))),
            ));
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
        if ($msg instanceof AdminAuthProvidersLoadedMsg) {
            $next = clone $this;
            $next->providers = $msg->providers;
            $next->loading = false;
            $next->toggling = false;
            $next->error = null;
            $next->selectedIndex = 0;

            return [$next, null];
        }
        if ($msg instanceof AdminAuthProvidersToggledMsg) {
            // The toggle landed: re-issue the list GET for the authoritative
            // rows. The current rows stay on screen while it's in flight —
            // nothing blanks, unlike the old empty-payload resolution.
            return [$this, $this->fetchCmd()];
        }
        if ($msg instanceof AdminAuthProvidersFailedMsg) {
            return [$this->withError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            Lang::t('admin.auth_providers.title'),
            $this->body(),
            self::HINT . Table::positionIndicator(count($this->providers), $this->selectedIndex),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // An armed disable confirm captures y/n/Esc before anything else —
        // the question is answered or dismissed, never bypassed by other keys.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fireGate($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: static fn (): never => throw new \LogicException('AdminAuthProvidersScreen: a y/n gate never types'),
            );

            return $handled ?? [$this, null];
        }
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return [$this->reloading(), $this->fetchCmd()];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'e') {
            return $this->toggleSelected();
        }
        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }
        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        return [$this, null];
    }

    // ---- selection -----------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function selectNext(): array
    {
        if ($this->selectedIndex < count($this->providers) - 1) {
            return [$this->withSelectedIndex($this->selectedIndex + 1), null];
        }

        return [$this, null];
    }

    private function withSelectedIndex(int $index): self
    {
        $next = clone $this;
        $next->selectedIndex = $index;

        return $next;
    }

    // ---- toggle --------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function toggleSelected(): array
    {
        // Busy gate: while the list is loading or a toggle (or its refetch)
        // is in flight, 'e' is ignored — a double press must not start a
        // second request from the same stale snapshot.
        if ($this->loading || $this->toggling) {
            return [$this, null];
        }
        if ($this->providers === []) {
            return [$this, null];
        }

        $provider = $this->providers[$this->selectedIndex] ?? null;
        if ($provider === null) {
            return [$this, null];
        }

        $name = $provider->name;
        if ($name === '') {
            // An unaddressable row cannot toggle an enable/disable route.
            return [$this, null];
        }

        if (!$provider->enabled) {
            // Enabling unlocks nothing destructive — fire it directly.
            return $this->fireToggle($name, true);
        }

        // Disabling is lockout-adjacent: arm the inline (y/n) confirm first.
        // [phlix-console-admin-020] the question states the blast radius — a
        // wrong disable can lock out provider sign-in — and the gate holds
        // the provider name as its payload, identical whether answered from
        // the table row or the armed status line.
        $next = clone $this;
        $next->pending = ConfirmGate::yesNo(
            'disable',
            Lang::t('admin.auth_providers.confirm_disable', ['name' => $name]),
            $name,
        );

        return [$next, null];
    }

    /**
     * Answer to the armed disable confirm: `y` fires the disable, `n`/Esc
     * dismisses the question without any request.
     *
     * @return array{self, ?\Closure}
     */
    private function fireGate(ConfirmGate $gate): array
    {
        $name = $gate->payload;
        if (!is_string($name)) {
            throw new \LogicException('AdminAuthProvidersScreen: a disable gate must carry a string name payload.');
        }

        return $this->fireToggle($name, false);
    }

    /**
     * Arm the busy state and return the deferred toggle command — the HTTP
     * request is only started when the Program runs the closure, never during
     * key handling.
     *
     * @return array{self, ?\Closure}
     */
    private function fireToggle(string $name, bool $enabled): array
    {
        $next = clone $this;
        $next->toggling = true;
        $next->pending = null;
        $next->selectedIndex = 0;

        return [$next, $this->toggleCmd($name, $enabled)];
    }

    private function toggleCmd(string $name, bool $enabled): \Closure
    {
        return Cmd::promise(
            fn (): \React\Promise\PromiseInterface => ($enabled
                ? $this->admin->enableAuthProvider($name)
                : $this->admin->disableAuthProvider($name))
                ->then(
                    // The reply carries no rows; resolve a refetch trigger so
                    // the table re-reads the authoritative state in place
                    // instead of blanking on an empty LoadedMsg.
                    static fn (): Msg => new AdminAuthProvidersToggledMsg(),
                    static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminAuthProvidersFailedMsg(Lang::t('admin.auth_providers.load_failed'))),
                ),
        );
    }

    // ---- error ---------------------------------------------------------

    private function withError(string $reason): self
    {
        $next = clone $this;
        $next->error = $reason;
        $next->loading = false;
        $next->toggling = false;
        $next->pending = null;

        return $next;
    }

    private function reloading(): self
    {
        $next = clone $this;
        $next->loading = true;
        $next->error = null;
        $next->pending = null;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  " . Lang::t('admin.auth_providers.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->providers === []) {
            return "\n\n  " . Lang::t('admin.auth_providers.empty');
        }

        return "\n" . $this->renderTable();
    }

    /**
     * The table, plus the status line beneath it when there is one to show.
     * With no status note the rendering is byte-identical to the bare table;
     * when a note is present the data window yields its two rows to it.
     */
    private function renderTable(): string
    {
        $status = $this->statusLine();
        $table = Table::render(
            [
                ['title' => Lang::t('admin.auth_providers.col_provider'), 'width' => 0],
                ['title' => Lang::t('admin.auth_providers.col_enabled'), 'width' => 10],
                ['title' => Lang::t('admin.auth_providers.col_live'), 'width' => 12],
            ],
            $this->tableRows(),
            $this->selectedIndex,
            $this->cols - 4,
            $this->viewportRows($status !== ''),
        );

        return $status === '' ? $table : $table . "\n\n" . $status;
    }

    private function viewportRows(bool $hasStatus): int
    {
        // The body holds a blank line, then the table (header + rule = 2 extra
        // rows); when a status note is present it adds a blank line + the note
        // (2 more). Window the data rows to the body height less that chrome so
        // the selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - ($hasStatus ? 5 : 3));
    }

    /**
     * The line under the table: the armed disable confirm prompt, else the
     * in-flight toggle note, else nothing (no trailing rows).
     */
    private function statusLine(): string
    {
        if ($this->pending !== null) {
            return '  ' . $this->pending->prompt();
        }
        if ($this->toggling) {
            return '  ' . Lang::t('admin.auth_providers.toggling');
        }

        return '';
    }

    /** @return list<array{string}> */
    private function tableRows(): array
    {
        $rows = [];
        foreach ($this->providers as $provider) {
            $name = ucfirst($provider->name);
            $enabled = $provider->enabled ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no');
            // The server advertises live capability as `live`; pre-`live`
            // servers emitted only `supports_authentication` (equal value).
            // The fallback chain resolved at the DTO boundary
            // (AuthProviderState::fromArray) — a row carrying neither reads No.
            $live = $provider->live ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no');

            $rows[] = [$name, $enabled, $live];
        }

        return $rows;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.auth_providers');
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors -----------------------------------------------------

    /** @return list<AuthProviderState> */
    public function providers(): array
    {
        return $this->providers;
    }

    public function selectedIndex(): int
    {
        return $this->selectedIndex;
    }

    public function isToggling(): bool
    {
        return $this->toggling;
    }

    public function pendingDisable(): ?string
    {
        return $this->pending !== null && is_string($this->pending->payload) ? $this->pending->payload : null;
    }

    public function error(): ?string
    {
        return $this->error;
    }
}
