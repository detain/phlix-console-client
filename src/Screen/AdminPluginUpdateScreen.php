<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminPluginUpdateActionDoneMsg;
use Phlix\Console\Msg\AdminPluginUpdateActionFailedMsg;
use Phlix\Console\Msg\AdminPluginUpdateFailedMsg;
use Phlix\Console\Msg\AdminPluginUpdateLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Style\Style;

/**
 * The admin Plugin Updates surface: shows available plugin updates, lets the
 * admin toggle auto-update, choose the catalog channel from the two the
 * server accepts (`stable` | `dev` — PUT /api/v1/admin/plugins/catalog/
 * channel), and apply updates after an "update" confirmation.
 *
 * `c` arms an inline picker instead of firing a request [review
 * console__a11y, CU-008]: pressing it used to PUT the ALREADY-LOADED channel
 * back — theater dressed as a control. The choice (s/d) is what ships;
 * Escape cancels in place.
 *
 * A failed apply (or load) no longer hides the list forever [review
 * phlix-console-admin-007]: the error renders ABOVE whatever list is loaded,
 * a successful refetch clears it, and `r` refetches from any non-modal state.
 * An action in flight sets the busy flag [review phlix-console-admin-007]:
 * u/a/c are ignored until it lands, so a second Enter cannot re-dispatch
 * applyPluginUpdates. While the first fetch is outstanding the loading body
 * shimmers a skeleton like the sibling admin screens
 * [review phlix-console-admin-052].
 *
 * The client is injected (built locally by the App from its shared ApiClient,
 * so the App holds no AdminClient field). Stable collaborators are readonly;
 * the loaded updates and mutable view state are set via clone-mutate (the
 * established screen idiom).
 */
final class AdminPluginUpdateScreen implements Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use ShimmeringScreen;

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_FAILED = 'Could not load the plugin updates.';
    private const HINT = 'a  toggle auto-update   c  set channel   u  apply updates   r  refresh   Esc  back';
    // A rejected word names the expected token, not the instruction repeated
    // back as an error [review phlix-console-admin-029].
    private const UPDATE_MISMATCH = "That didn't match 'update'. Nothing was done.";

    /** The two channels the server's channel endpoint accepts. */
    private const CHANNEL_STABLE = 'stable';
    private const CHANNEL_DEV = 'dev';

    /** @var list<array{name:string,current_version:string,latest_version:string}> */
    private array $updates = [];
    private bool $loaded = false;
    private ?string $error = null;

    /** A fetch / action is in flight (input that mutates is ignored while busy). */
    private bool $busy = false;
    private bool $autoUpdate = false;
    private string $channel = 'stable';
    private ?string $pendingApply = null;
    private ?string $pendingChannel = null;
    private string $typed = '';

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminClient $admin,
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
        return Cmd::promise(function (): \React\Promise\PromiseInterface {
            return \React\Promise\all([
                $this->admin->pluginUpdates(),
                $this->admin->pluginAutoUpdate(),
                $this->admin->pluginCatalogChannel(),
            ])->then(
                /** @param array<int, mixed> $results */
                static function (array $results): Msg {
                    /** @var list<array{name:string,current_version:string,latest_version:string}> $updates */
                    $updates = $results[0];
                    /** @var bool $autoUpdate */
                    $autoUpdate = $results[1];
                    /** @var string $channel */
                    $channel = $results[2];

                    return new AdminPluginUpdateLoadedMsg($channel, $autoUpdate, $updates);
                },
                static fn (\Throwable $e): Msg => $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new AdminPluginUpdateFailedMsg(self::LOAD_FAILED),
            );
        });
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
        if ($msg instanceof AdminPluginUpdateLoadedMsg) {
            return [$this->withUpdates($msg), null];
        }
        if ($msg instanceof AdminPluginUpdateFailedMsg) {
            return [$this->idle()->withError($msg->message), null];
        }
        if ($msg instanceof AdminPluginUpdateActionDoneMsg) {
            // Stay busy across the refetch: the fresh list clears it (withUpdates),
            // so the toast + reload window never accepts a second mutating key.
            return [$this->working(), Cmd::batch(
                Cmd::send(ShowToastMsg::success($msg->message)),
                $this->fetchCmd(),
            )];
        }
        if ($msg instanceof AdminPluginUpdateActionFailedMsg) {
            // The list survives the failure; the error renders above it
            // [review phlix-console-admin-007].
            return [$this->idle()->withError($msg->message), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    // ---- key handling -------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // The channel picker is modal while armed — Escape cancels it in
        // place, so this arm outranks the back-nav below [CU-008].
        if ($this->pendingChannel !== null) {
            return $this->handleChannelKey($msg);
        }

        // The typed-confirm is modal too and outranks back-nav (the
        // PlaylistsScreen family's ordering): named keys belong to the
        // confirm while it is armed. [CU-008 fold] The old arms compared
        // $msg->string() against 'Escape'/'Enter' — KeyType's values are
        // LOWERCASE, so every named key here was dead: after typing the
        // confirm word the screen dead-locked (Enter never applied, Escape
        // never cancelled, q was capped out of the buffer).
        if ($this->pendingApply !== null) {
            return $this->handleConfirmKey($msg);
        }

        if ($msg->type === KeyType::Escape || $msg->string() === 'q') {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // `r` refetches from any non-modal state — including a failed load or a
        // failed apply — like the sibling admin surfaces [review phlix-console-admin-007].
        if ($msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt && $msg->rune === 'r') {
            return [$this->reloading(), $this->fetchCmd()];
        }

        // A fetch or action in flight ignores mutating input [review phlix-console-admin-010]:
        // doApplyUpdates clears pendingApply synchronously, so a re-arm plus a second
        // Enter could otherwise re-dispatch applyPluginUpdates, and 'a'/'c' would
        // PUT mid-apply.
        if ($this->busy) {
            return [$this, null];
        }

        $key = $msg->string();

        if ($key === 'u') {
            return [$this->armApply(), null];
        }

        if ($key === 'a') {
            return [$this->working(), $this->toggleAutoUpdateCmd()];
        }

        if ($key === 'c') {
            return [$this->withPendingChannel('armed'), null];
        }

        return [$this, null];
    }

    /**
     * The two-option channel picker: `s` ships stable, `d` ships dev, Escape
     * cancels — every other key is swallowed while the picker is open.
     *
     * @return array{self, ?\Closure}
     */
    private function handleChannelKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingChannel(null), null];
        }

        // Modifier-free selection only [CONSOLIDATED M16 doctrine]: ctrl/alt
        // chords carry commands, never channel choices.
        if ($msg->type !== KeyType::Char || $msg->ctrl || $msg->alt || $msg->rune === '') {
            return [$this, null];
        }

        $channel = match ($msg->rune) {
            's' => self::CHANNEL_STABLE,
            'd' => self::CHANNEL_DEV,
            default => null,
        };
        if ($channel === null) {
            return [$this, null];
        }

        return [$this->withPendingChannel(null), $this->setChannelCmd($channel)];
    }

    /** @return array{self, ?\Closure} */
    private function handleConfirmKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Enter) {
            if ($this->typed === 'update') {
                return $this->doApplyUpdates();
            }

            return [$this->withError(self::UPDATE_MISMATCH)->withPendingApply(null)->withTyped(''), null];
        }
        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingApply(null)->withTyped(''), null];
        }

        // Modifier-free typing only [review console__tuispec, M-CONSOLE-65 / CONSOLIDATED M16]:
        // ctrl/alt combos carry commands, not text — and the confirm word has
        // no spaces, so a Space-type key falls through like any other command.
        if ($msg->type !== KeyType::Char || $msg->ctrl || $msg->alt || $msg->rune === '') {
            return [$this, null];
        }

        $newTyped = mb_strlen($this->typed, 'UTF-8') < 6 ? $this->typed . $msg->rune : $this->typed;

        return [$this->withTyped($newTyped), null];
    }

    // ---- actions ------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function doApplyUpdates(): array
    {
        return [
            $this->withPendingApply(null)->withTyped('')->working(),
            $this->applyUpdatesCmd(),
        ];
    }

    private function applyUpdatesCmd(): \Closure
    {
        return Cmd::promise(function (): \React\Promise\PromiseInterface {
            return $this->admin->applyPluginUpdates()->then(
                // [review phlix-console-admin-030] server prose rides first; the
                // curated sentence carries the action only when it is silent.
                fn (string $server): Msg => new AdminPluginUpdateActionDoneMsg($server !== '' ? $server : 'Plugin updates applied'),
                static fn (\Throwable $e): Msg => $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    // [review phlix-console-admin-030] verb+object context: the
                    // shared bare 'Failed' could not tell this action from the
                    // auto-update toggle or the channel switch.
                    : new AdminPluginUpdateActionFailedMsg(ExceptionSentences::composed('Plugin updates apply failed', $e, 'admin-plugin-update')),
            );
        });
    }

    private function toggleAutoUpdateCmd(): \Closure
    {
        $autoUpdate = $this->autoUpdate;

        return Cmd::promise(function () use ($autoUpdate): \React\Promise\PromiseInterface {
            return $this->admin->setPluginAutoUpdate(!$autoUpdate)->then(
                // [review phlix-console-admin-030] server prose first, curated state on silence.
                fn (string $server): Msg => new AdminPluginUpdateActionDoneMsg(
                    $server !== '' ? $server : 'Auto-update ' . (!$autoUpdate ? 'enabled' : 'disabled'),
                ),
                static fn (\Throwable $e): Msg => $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    // [review phlix-console-admin-030] verb+object context (was bare 'Failed').
                    : new AdminPluginUpdateActionFailedMsg(ExceptionSentences::composed('Auto-update toggle failed', $e, 'admin-plugin-update')),
            );
        });
    }

    private function setChannelCmd(string $channel): \Closure
    {
        return Cmd::promise(function () use ($channel): \React\Promise\PromiseInterface {
            return $this->admin->setPluginCatalogChannel($channel)->then(
                // [review phlix-console-admin-030] server prose first, curated derivation on silence.
                fn (string $server): Msg => new AdminPluginUpdateActionDoneMsg($server !== '' ? $server : 'Channel set to ' . $channel),
                static fn (\Throwable $e): Msg => $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    // [review phlix-console-admin-030] per-action verb+object context, like the
                    // estate's 'Delete failed'/'Merge failed' voice — not a bare 'Failed'.
                    : new AdminPluginUpdateActionFailedMsg(ExceptionSentences::composed('Update channel set failed', $e, 'admin-plugin-update')),
            );
        });
    }

    // ---- clone-mutate -------------------------------------------------

    private function withUpdates(AdminPluginUpdateLoadedMsg $msg): self
    {
        $next = clone $this;
        $next->updates = $msg->updates;
        $next->autoUpdate = $msg->autoUpdate;
        $next->channel = $msg->channel;
        $next->loaded = true;
        // A landed fetch supersedes any earlier error and the in-flight flag
        // [review phlix-console-admin-007]: the stale banner must not outlive
        // the data that proves it wrong.
        $next->error = null;
        $next->busy = false;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;

        return $next;
    }

    private function withPendingApply(?string $pending): self
    {
        $next = clone $this;
        $next->pendingApply = $pending;

        return $next;
    }

    private function withTyped(string $typed): self
    {
        $next = clone $this;
        $next->typed = $typed;

        return $next;
    }

    private function withPendingChannel(?string $pending): self
    {
        $next = clone $this;
        $next->pendingChannel = $pending;

        return $next;
    }

    private function armApply(): self
    {
        return $this->withPendingApply('armed');
    }

    private function idle(): self
    {
        $next = clone $this;
        $next->busy = false;

        return $next;
    }

    /** Enter the busy (in-flight) state [review phlix-console-admin-010]. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;

        return $next;
    }

    /** `r` from any non-modal state: refetch, dropping a stale error. */
    private function reloading(): self
    {
        $next = clone $this;
        $next->busy = true;
        $next->error = null;

        return $next;
    }

    // ---- Loadable ------------------------------------------------------

    /** True exactly while the body renders the loading skeleton. */
    public function isLoading(): bool
    {
        return !$this->loaded && $this->error === null;
    }

    // ---- Breadcrumbed --------------------------------------------------

    public function crumbLabel(): string
    {
        return 'Plugin Updates';
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- Themed --------------------------------------------------------

    public function view(): string
    {
        return Chrome::frame('Admin · Plugin Updates', $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- render --------------------------------------------------------

    private function body(): string
    {
        $out = '';

        // Error and data coexist [review phlix-console-admin-007]: the banner
        // renders ABOVE whatever list is loaded, never instead of it — after a
        // failed apply the still-valid list is exactly what the admin needs.
        if ($this->error !== null) {
            $out .= "  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n  Press r to retry.\n\n";
        }

        if ($this->loaded) {
            if ($this->updates === []) {
                $out .= "  No plugin updates available.\n\n";
            } else {
                $out .= "  Available updates:\n\n";
                foreach ($this->updates as $update) {
                    $name = $update['name'];
                    $current = $update['current_version'];
                    $latest = $update['latest_version'];
                    $out .= "  {$name}: {$current} → {$latest}\n";
                }
                $out .= "\n";
            }
        } elseif ($this->error === null) {
            // First fetch outstanding: shimmer skeleton like the sibling admin
            // surfaces [review phlix-console-admin-052].
            $out .= "  Loading plugin updates…\n\n" . Skeleton::bars(
                $this->cols - 4,
                max(1, Chrome::bodyHeight($this->rows) - 4),
                $this->shimmerPhase(),
                $this->theme()
            ) . "\n\n";
        }

        $status = 'Auto-update: ' . ($this->autoUpdate ? 'ON' : 'OFF') . '   Channel: ' . $this->channel;
        $out .= "  {$status}\n";

        if ($this->busy) {
            $out .= "\n  Working…\n";
        }

        if ($this->pendingChannel !== null) {
            $out .= "\n  Channel — s  " . self::CHANNEL_STABLE . '   d  ' . self::CHANNEL_DEV . "   (current: {$this->channel})   Esc  cancel\n";
        }

        if ($this->pendingApply !== null) {
            $out .= "  ⚠ Plugin updates can destroy settings including OAuth tokens (Trakt, Last.fm, etc.)\n\n";
            // Bold the confirm word at render time [review phlix-console-admin-054];
            // the instruction keeps its source literal (str_replace over the same
            // sentence) so the family template stays greppable.
            $instruction = str_replace("'update'", Style::new()->bold()->render("'update'"), "Type 'update' and press Enter to confirm");
            $out .= "  {$instruction}: " . $this->typed . "\n";
        }

        return $out;
    }
}
