<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminDlnaClient;
use Phlix\Console\Api\Dto\Admin\DlnaServerStatus;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminDlnaActionDoneMsg;
use Phlix\Console\Msg\AdminDlnaActionFailedMsg;
use Phlix\Console\Msg\AdminDlnaFailedMsg;
use Phlix\Console\Msg\AdminDlnaStatusLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

/**
 * The admin DLNA-server surface: a read-only status panel (Enabled · Running ·
 * Server ID · Friendly name · Port · Base URL · message) plus immediate
 * start/stop controls.
 *
 * `s` starts the server (offered only when it is not running) and `t` stops it
 * (offered only when it is running); each gate is derived from the current
 * status. Start/stop are immediate state changes, so there is no live poll — on
 * success the confirmation is toasted and the status refetched; on failure the
 * friendly server `message` is toasted (the failure bodies use `message`, not
 * `error`, and the {@see AdminDlnaClient} re-surfaces it). An auth failure surfaces a
 * session expiry. `r` refreshes.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * loaded status, busy flag, and error are private mutable view state set via
 * clone-mutate (the established screen idiom).
 */
final class AdminDlnaScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use TranslatesAuthErrors;
    use BusyRotationStates;

    private ?DlnaServerStatus $status = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminDlnaClient $admin,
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
        $admin = $this->admin;

        return Cmd::promise(static fn () => $admin->dlnaStatus()->then(
            static fn (DlnaServerStatus $status): Msg => new AdminDlnaStatusLoadedMsg($status),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminDlnaFailedMsg(Lang::t('admin.dlna.load_failed'))),
        ));
    }

    /**
     * Build the command for a fired start/stop action: the mutation fires
     * only when the command is dispatched, then maps to a done/failed Msg.
     * On rejection the friendly server `message` (re-surfaced by the client)
     * is toasted.
     *
     * @param \Closure(): PromiseInterface<string> $mutation
     */
    private function actionCmd(\Closure $mutation): \Closure
    {
        return Cmd::promise(static fn () => $mutation()->then(
            static fn (string $message): Msg => new AdminDlnaActionDoneMsg($message),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminDlnaActionFailedMsg(ExceptionSentences::sentence($e, 'admin-dlna-screen'))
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
        if ($msg instanceof AdminDlnaStatusLoadedMsg) {
            return [$this->withStatus($msg->status), null];
        }
        if ($msg instanceof AdminDlnaFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminDlnaActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminDlnaActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(Lang::t('admin.dlna.title'), $this->body(), $this->hint(), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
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

        $status = $this->status;
        if ($status === null) {
            return [$this, null];
        }

        // `s` starts only when not running; `t` stops only when running. The
        // server enforces this too, but gating the keys keeps the controls honest.
        if ($rune === 's' && !$status->running) {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->startDlna())];
        }
        if ($rune === 't' && $status->running) {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->stopDlna())];
        }

        return [$this, null];
    }

    // ---- action results ------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminDlnaActionDoneMsg $msg): array
    {
        // Start/stop are immediate; just refetch the status so the change shows.
        return [$this->actionLanded(), Cmd::batch(Cmd::send(ShowToastMsg::success($msg->message)), $this->fetchCmd())];
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;
        $next->busy = true;

        return [$next, $next->fetchCmd()];
    }

    // ---- clone-mutate copies -------------------------------------------

    private function withStatus(DlnaServerStatus $status): self
    {
        $next = clone $this;
        $next->status = $status;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;

        return $next;
    }

    /** Enter the busy (in-flight) state. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }

        $status = $this->status;
        if ($status === null) {
            return "\n  " . Lang::t('admin.dlna.loading');
        }

        $lines = [
            '',
            Lang::t('admin.dlna.label_state') . Lang::t($status->stateLabel()),
            Lang::t('admin.dlna.label_enabled') . ($status->enabled ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no')),
            Lang::t('admin.dlna.label_running') . ($status->running ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no')),
            Lang::t('admin.dlna.label_server_id') . ($status->serverId ?? '—'),
            Lang::t('admin.dlna.label_friendly_name') . ($status->friendlyName ?? '—'),
            Lang::t('admin.dlna.label_port') . ($status->port !== null ? (string) $status->port : '—'),
            Lang::t('admin.dlna.label_base_url') . ($status->baseUrl ?? '—'),
        ];
        if ($status->message !== null) {
            $lines[] = Lang::t('admin.dlna.label_note') . $status->message;
        }
        $lines[] = '';
        $lines[] = '  ' . $this->statusLine($status);

        // [review console-admin-026 / UXD-010] the label legs concatenate raw
        // server strings (serverId, friendlyName, baseUrl, the note message),
        // so any of them can overrun the body panel. clampLine fits EVERY leg
        // of the block independently — each label keeps its line and only an
        // over-long value loses its tail.
        return Chrome::clampLine(implode("\n", $lines), $this->cols);
    }

    /** A line under the panel: the busy note, else a contextual control hint. */
    private function statusLine(DlnaServerStatus $status): string
    {
        if ($this->busy || $this->actionBusy) {
            return Lang::t('admin.chrome.working');
        }
        if ($status->running) {
            return Lang::t('admin.dlna.status_running');
        }

        return Lang::t('admin.dlna.status_stopped');
    }

    /** The frame hint reflects which action is sensible for the current status. */
    private function hint(): string
    {
        $status = $this->status;
        if ($status === null || $this->error !== null) {
            return 'r  refresh      Esc  back';
        }

        $action = $status->running ? 't  stop' : 's  start';

        return $action . '      r  refresh      Esc  back';
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.dlna');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function status(): ?DlnaServerStatus
    {
        return $this->status;
    }
}
