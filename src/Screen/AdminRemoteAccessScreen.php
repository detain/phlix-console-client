<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminHubClient;
use Phlix\Console\Api\Admin\AdminRemoteAccessClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
use Phlix\Console\Api\Dto\Admin\RemoteAccessStatus;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminPortForwardCandidatesFailedMsg;
use Phlix\Console\Msg\AdminPortForwardCandidatesLoadedMsg;
use Phlix\Console\Msg\AdminRemoteActionDoneMsg;
use Phlix\Console\Msg\AdminRemoteActionFailedMsg;
use Phlix\Console\Msg\AdminRemoteFailedMsg;
use Phlix\Console\Msg\AdminRemoteStatusLoadedMsg;
use Phlix\Console\Msg\HubPairingDoneMsg;
use Phlix\Console\Msg\HubPairingExpiredMsg;
use Phlix\Console\Msg\HubPairingPollDoneMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\Poll;
use Phlix\Console\Ui\Table;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Subscriptions;

/**
 * The admin remote-access surface: four stacked, individually-selectable status
 * panels — Hub pairing, managed Subdomain, Relay tunnel, and Port forwarding —
 * each fetched together (via {@see AdminRemoteAccessClient::remoteStatus()}) on init.
 *
 * ↑/↓ moves the selection between the four panels (clamped); the selected panel
 * is accented and its available actions appear in the hint. Action keys are
 * interpreted PER selected panel:
 *  - Hub: `u` unenroll (only when paired — inline `y/n` confirm; removes the
 *    pairing).
 *  - Subdomain: `c` claim (when not claimed), `x` release (when claimed — `y/n`).
 *  - Relay: `e` enable, `d` disable (inline `y/n` confirm — the severing rails
 *    never fire on a reflex key [review phlix-console-admin-015]), `p` ping
 *    (toasts the latency).
 *  - Port Forward: `e` enable, `d` disable (inline `y/n` confirm), `c`
 *    candidates (a read-only sub-view
 *    listing the discovered reachable hostname URLs · IP · Port).
 *
 * The Port Forward panel's `c` opens a read-only, PANEL-SCOPED candidates
 * sub-view: a windowed {@see Table} of the discovered {@see PortForwardCandidate}s
 * (Hostname · IP · Port) with its own loading / empty / error state. `c`/Esc close
 * the sub-view back to the panels WITHOUT popping the screen or changing the panel
 * selection. Keys are panel-scoped, so `c` here never collides with the Subdomain
 * panel's claim key. The sub-view is read-only — opening it leaves the four-panel
 * status untouched.
 *
 * After any successful action the confirmation is toasted and ALL four statuses
 * are refetched (no live poll — statuses are point-in-time). A failure toasts the
 * friendly server `message` (the failure bodies use `message`, not `error`; the
 * {@see AdminRemoteAccessClient} re-surfaces it) and leaves the statuses unchanged. An auth
 * failure surfaces a session expiry. `r` refreshes.
 *
 * A pairing poll that succeeds from a cancelled attempt still refetches the statuses, but
 * the reopened wizard keeps polling its own claim: the user reopened it, so closing it
 * would discard the claim they are now watching.
 *
 * Stable collaborators are readonly; the loaded status, selected panel, busy
 * flag, pending confirm, and error are private mutable view state set via
 * clone-mutate (the established screen idiom).
 */
final class AdminRemoteAccessScreen implements Breadcrumbed, Themed
{
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use TranslatesAuthErrors;
    use HostsConfirmGate;

    // [review phlix-console-admin-005] the load failures route through Lang::t at the
    // call sites — a const would freeze the English sentence at class-load time.
    private const CANDIDATES_HINT = '↑/↓  scroll      r  refresh      c/Esc  close';

    private const PANEL_HUB = 0;
    private const PANEL_SUBDOMAIN = 1;
    private const PANEL_RELAY = 2;
    private const PANEL_PORTFORWARD = 3;
    private const PANEL_COUNT = 4;

    private const MAX_POLLS = 10;

    /** Gap between pairing-poll attempts, in seconds. */
    private const POLL_INTERVAL_SECONDS = 3.0;

    /**
     * The hub-URL input bound [review console-admin-051]: the pairing wizard's
     * URL buffer is the one hand-rolled text input in this screen (it appends
     * runes with no cap), and the server stores the enrolled hub URL without a
     * length check of its own. 2,048 characters mirrors the estate's URL row
     * width (`webhook_subscriptions.url` VARCHAR(2048), phlix-server migration
     * 018), so an oversized paste can no longer round-trip into the form and
     * the claim request body unbounded.
     */
    private const MAX_HUB_URL_CHARS = 2048;

    /** HTTP 410 Gone: the hub has dropped the claim, whatever its body says. */
    private const CLAIM_GONE_STATUS = 410;

    /**
     * The poll answers an unconsumed claim as a 200 `{success:false}` envelope
     * rather than a failure status; ApiClient::decode() raises that envelope as
     * an ApiError carrying the 200. The server's envelope names NO `status`
     * member today, so a bare `{success:false}` alone is never classified as
     * pending or expired — see isPendingAnswer().
     */
    private const POLL_ENVELOPE_STATUS = 200;

    /**
     * The machine-readable claim verdicts, spelled as the hub's claim-status
     * enum spells them. FORWARD-LOOKING arms [review console-admin-049 fix r1]:
     * the server's poll endpoint answers both pending and expired as 200
     * `{success:false}` envelopes carrying only prose, and drops the hub's
     * `status` member when it re-emits, so the console sees neither value on
     * the wire until the server puts the verdict there (a phlix-server change,
     * outside this seat's Files list). Wire values, never display copy.
     */
    private const CLAIM_VERDICT_PENDING = 'pending';
    private const CLAIM_VERDICT_EXPIRED = 'expired';

    private ?RemoteAccessStatus $status = null;
    private bool $loaded = false;
    private ?string $error = null;

    /** Which of the four panels is selected (PANEL_* constant). */
    private int $panel = self::PANEL_HUB;

    /** A fetch is in flight (a dispatched mutation rides `$actionBusy`). */
    private bool $busy = false;

    /**
     * The armed confirm gate (the HostsConfirmGate slot): the gate label —
     * 'unenroll', 'release', 'relay-disable' or 'portforward-disable' — when a
     * y/n confirm is pending, else null. Under the single stray policy
     * [S-cadmin-009] a stray key is ignored and the gate stays armed.
     */

    /** Whether the read-only port-forward candidates sub-view is overlaid. */
    private bool $candidatesOpen = false;

    /** Whether a candidates fetch has resolved (false = still loading). */
    private bool $candidatesLoaded = false;

    /** A candidates fetch error, or null. */
    private ?string $candidatesError = null;

    /** @var list<PortForwardCandidate> The discovered candidates. */
    private array $candidates = [];

    /** The cursor row within the candidates list. */
    private int $candidatesSelected = 0;

    /** Hub pairing wizard state machine. */
    private PairingWizard $wizard;

    /**
     * Identifies the current pairing attempt. Bumped whenever the wizard starts or is
     * cancelled, so a request or poll result from an earlier attempt is recognised as
     * stale and dropped instead of reopening or closing the wizard the user sees now.
     */
    private int $pairingAttempt = 0;

    /**
     * Source of pairingAttempt values. Process-wide because the screen is rebuilt on
     * every open: a per-instance counter restarting at 0 would hand a request left
     * over from an earlier screen the same number as the current attempt.
     */
    private static int $pairingSequence = 0;

    /**
     * The live pairing-poll subscription, or null when no poll is wanted.
     * Held as a single object so the Program's reconcile can keep the armed
     * timer across update cycles (stable signature) and cancel it the moment
     * the wizard closes, cancels, or the screen is left [review console-admin-030].
     */
    private ?Poll $pairingPoll = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminRemoteAccessClient $admin,
        private readonly AdminHubClient $hub,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        $this->wizard = PairingWizard::idle();
    }

    /**
     * Declare the pairing poll while one is live; nothing else subscribes.
     * The Program diffs this set every update cycle: dropping the poll here
     * (wizard closed, cancelled, screen left) cancels the armed timer.
     */
    public function subscriptions(): ?Subscriptions
    {
        return $this->pairingPoll?->subscriptions();
    }

    public function init(): \Closure
    {
        return $this->fetchCmd();
    }

    // ---- fetch ---------------------------------------------------------

    private function fetchCmd(): \Closure
    {
        $admin = $this->admin;

        return Cmd::promise(static fn () => $admin->remoteStatus()->then(
            static fn (RemoteAccessStatus $status): Msg => new AdminRemoteStatusLoadedMsg($status),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminRemoteFailedMsg(Lang::t('admin.remote_access.load_failed'))),
        ));
    }

    /**
     * Build the command for a fired action: the mutation fires only when the
     * command is dispatched, then maps to a done/failed Msg. On rejection the
     * friendly server `message` (re-surfaced by the client) is toasted; an auth
     * failure becomes a session expiry.
     *
     * @param \Closure(): PromiseInterface<string> $mutation
     */
    private function actionCmd(\Closure $mutation): \Closure
    {
        return Cmd::promise(static fn () => $mutation()->then(
            static fn (string $message): Msg => new AdminRemoteActionDoneMsg($message),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminRemoteActionFailedMsg(ExceptionSentences::sentence($e, 'admin-remote-access-screen'))
            ),
        ));
    }

    /**
     * Fetch the discovered port-forward candidates for the read-only sub-view. A
     * failure surfaces an in-sub-view error (auth → session expiry); it never
     * touches the four-panel status.
     */
    private function candidatesFetchCmd(): \Closure
    {
        $admin = $this->admin;

        return Cmd::promise(static fn () => $admin->portForwardCandidates()->then(
            /** @param list<PortForwardCandidate> $candidates */
            static fn (array $candidates): Msg => new AdminPortForwardCandidatesLoadedMsg($candidates),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminPortForwardCandidatesFailedMsg(Lang::t('admin.remote_access.candidates_failed'))),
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
        if ($msg instanceof AdminRemoteStatusLoadedMsg) {
            return [$this->withStatus($msg->status), null];
        }
        if ($msg instanceof AdminRemoteFailedMsg) {
            // The open pairing wizard owns the body, and body() shows the error screen in
            // place of it, so a failed refetch (e.g. one a cancelled attempt started) would
            // hide the URL prompt or claim code. The failure is toasted and the status kept.
            if (!$this->wizard->isIdle()) {
                return [$this, Cmd::send(ShowToastMsg::error($msg->message))];
            }

            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminRemoteActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminRemoteActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }
        if ($msg instanceof AdminPortForwardCandidatesLoadedMsg) {
            return $this->onCandidatesLoaded($msg->candidates);
        }
        if ($msg instanceof AdminPortForwardCandidatesFailedMsg) {
            return [$this->withCandidatesError($msg->message), null];
        }
        if ($msg instanceof HubPairingDoneMsg) {
            if ($msg->attempt !== $this->pairingAttempt) {
                // The user cancelled while the request was in flight; the claim is dropped.
                return [$this, null];
            }
            // Claim code received — show it, arm the cancellable poll, and run its
            // first attempt on that same instance.
            return $this->withClaim($msg);
        }
        if ($msg instanceof HubPairingPollDoneMsg) {
            // The hub is paired whichever attempt saw it, so the statuses are refetched either
            // way. Only closing the wizard is gated on the attempt: a stale poll must not close
            // a wizard the user has reopened.
            if ($msg->attempt !== $this->pairingAttempt) {
                return [$this, $this->fetchCmd()];
            }

            return [$this->cancelPairingWizard(), $this->fetchCmd()];
        }
        if ($msg instanceof HubPairingExpiredMsg) {
            if ($msg->attempt !== $this->pairingAttempt) {
                return [$this, null];
            }
            // Pairing failed (claim expired, the request was refused, or the poll gave up) —
            // cancel the wizard and toast the reason it carries.
            return [$this->cancelPairingWizard(), Cmd::send(ShowToastMsg::error($msg->reason ?? Lang::t('admin.remote_access.pairing_failed')))];
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->candidatesOpen) {
            return Chrome::frame(Lang::t('admin.remote_access.candidates_title'), $this->candidatesBody(), self::CANDIDATES_HINT . Table::positionIndicator(count($this->candidates), $this->candidatesSelected), $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.remote_access.title'), $this->body(), $this->hint(), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // The read-only candidates sub-view owns ALL input while open (it never
        // coexists with an armed confirm), so it is checked before anything else —
        // `c`/Esc here close the sub-view rather than navigating back.
        if ($this->candidatesOpen) {
            return $this->handleCandidatesKey($msg);
        }
        // The pairing wizard captures all keys while active (URL input or poll).
        if (!$this->wizard->isIdle()) {
            return $this->handlePairingWizardKey($msg);
        }
        // The armed gate owns the keys [S-cadmin-009 precedence law]: every
        // key is routed through the gate before any of this screen's own
        // bindings. A stray key is ignored by the single stray policy — the
        // gate stays armed and no request is issued.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fire($gate),
                onCancel: fn (): array => [$this->disarm(), null],
                onTyped: static fn (): never => throw new \LogicException('AdminRemoteAccessScreen: a y/n gate never types'),
            );

            return $handled ?? [$this, null];
        }
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->movePanel(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->movePanel(1), null];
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

        return match ($this->panel) {
            self::PANEL_HUB => $this->hubAction($rune, $status),
            self::PANEL_SUBDOMAIN => $this->subdomainAction($rune, $status),
            self::PANEL_RELAY => $this->relayAction($rune),
            self::PANEL_PORTFORWARD => $this->portForwardAction($rune),
            default => [$this, null],
        };
    }

    /** @return array{self, ?\Closure} */
    private function hubAction(string $rune, RemoteAccessStatus $status): array
    {
        // `u` unenroll is offered only when paired, and arms a y/n confirm.
        if ($rune === 'u' && $status->hub->paired) {
            return [$this->armConfirm('unenroll'), null];
        }
        // `p` starts the hub pairing wizard when not paired. Not while the error block is up:
        // it replaces the wizard prompt, so a wizard opened behind it would capture keys unseen.
        if ($rune === 'p' && !$status->hub->paired && $this->error === null) {
            return [$this->startPairingWizard(), null];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function subdomainAction(string $rune, RemoteAccessStatus $status): array
    {
        if ($rune === 'c' && !$status->subdomain->claimed) {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->subdomainClaim())];
        }
        if ($rune === 'x' && $status->subdomain->claimed) {
            return [$this->armConfirm('release'), null];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function relayAction(string $rune): array
    {
        if ($rune === 'e') {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->relayEnable())];
        }
        // `d` severs the tunnel the operator is looking at — it arms the same
        // y/n posture as unenroll/release instead of firing on the keypress
        // [review phlix-console-admin-015].
        if ($rune === 'd') {
            return [$this->armConfirm('relay-disable'), null];
        }
        if ($rune === 'p') {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->relayPing())];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function portForwardAction(string $rune): array
    {
        if ($rune === 'e') {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->portForwardEnable())];
        }
        if ($rune === 'd') {
            return [$this->armConfirm('portforward-disable'), null];
        }
        // `c` opens the read-only candidates sub-view (panel-scoped: `c` only means
        // "claim" on the Subdomain panel, never here).
        if ($rune === 'c') {
            return [$this->openingCandidates(), $this->candidatesFetchCmd()];
        }

        return [$this, null];
    }

    /**
     * The confirmed arm: `y` performs the gate's action.
     *
     * [review phlix-console-admin-024] the old per-confirm state machine lives
     * in the gate; [S-cadmin-009] the stray key it used to cancel on is now
     * ignored under the single stray policy — the gate stays armed.
     *
     * @return array{self, ?\Closure}
     */
    private function fire(ConfirmGate $gate): array
    {
        // Every armed label routes to its mutation; an unknown one fails loud
        // rather than releasing the subdomain on someone else's confirm.
        $mutation = match ($gate->label) {
            'unenroll' => fn (): PromiseInterface => $this->hub->hubUnenroll(),
            'release' => fn (): PromiseInterface => $this->admin->subdomainRelease(),
            'relay-disable' => fn (): PromiseInterface => $this->admin->relayDisable(),
            'portforward-disable' => fn (): PromiseInterface => $this->admin->portForwardDisable(),
            default => throw new \LogicException("AdminRemoteAccessScreen: no mutation for gate label '{$gate->label}'"),
        };

        return [$this->disarmAndWork()->withAction(), $this->actionCmd($mutation)];
    }

    /**
     * Handle a key while the read-only candidates sub-view is open: ↑/↓ scroll the
     * list, `r` refetches it, `c`/Esc close the sub-view back to the panels (NEVER
     * popping the whole screen, NEVER changing the panel selection). All other keys
     * are no-ops — the underlying four-panel status is untouched.
     *
     * @return array{self, ?\Closure}
     */
    private function handleCandidatesKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'c')) {
            return [$this->closingCandidates(), null];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->scrollCandidates(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->scrollCandidates(1), null];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return [$this->openingCandidates(), $this->candidatesFetchCmd()];
        }

        return [$this, null];
    }

    // ---- action results ------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminRemoteActionDoneMsg $msg): array
    {
        // Actions are immediate; just refetch all four statuses so the change shows.
        return [$this->actionLanded(), Cmd::batch(Cmd::send(ShowToastMsg::success($msg->message)), $this->fetchCmd())];
    }

    /**
     * The candidates resolved. Drop them unless the sub-view is still open (a
     * candidates fetch that resolves after `c`/Esc closed it is ignored). Otherwise
     * store the list, clamp the cursor, and mark the sub-view loaded.
     *
     * @param list<PortForwardCandidate> $candidates
     * @return array{self, ?\Closure}
     */
    private function onCandidatesLoaded(array $candidates): array
    {
        if (!$this->candidatesOpen) {
            return [$this, null];
        }

        return [$this->withCandidates($candidates), null];
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;
        $next->busy = true;
        $next->pending = null;

        return [$next, $next->fetchCmd()];
    }

    // ---- clone-mutate copies -------------------------------------------

    private function withStatus(RemoteAccessStatus $status): self
    {
        $next = clone $this;
        $next->status = $status;
        $next->loaded = true;
        $next->busy = $this->settledBusy();
        $next->error = null;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loaded = false;
        $next->busy = $this->settledBusy();

        return $next;
    }

    /**
     * Whether a settled status or error leaves the busy flag set. While the pairing
     * wizard is open the flag belongs to its claim request, so a refetch started by a
     * cancelled attempt must not release it and let a second Enter claim again.
     */
    private function settledBusy(): bool
    {
        return !$this->wizard->isIdle() && $this->busy;
    }

    /** Move the panel selection by $delta, clamped to the four panels. */
    private function movePanel(int $delta): self
    {
        $panel = max(0, min(self::PANEL_COUNT - 1, $this->panel + $delta));
        if ($panel === $this->panel) {
            return $this;
        }
        $next = clone $this;
        $next->panel = $panel;

        return $next;
    }

    /** Arm a y/n confirm for the given action. */
    private function armConfirm(string $action): self
    {
        // Each arm names what stops [review phlix-console-admin-020]; the two
        // tunnel-severing rails joined the confirmed family
        // [review phlix-console-admin-015]. An unknown verb fails loud at arm
        // time.
        $question = match ($action) {
            'unenroll' => Lang::t('admin.remote_access.confirm_unenroll'),
            'release' => Lang::t('admin.remote_access.confirm_release'),
            'relay-disable' => Lang::t('admin.remote_access.confirm_relay_disable'),
            'portforward-disable' => Lang::t('admin.remote_access.confirm_portforward_disable'),
            default => throw new \LogicException("AdminRemoteAccessScreen: no prompt for action '{$action}'"),
        };

        $next = clone $this;
        $next->pending = ConfirmGate::yesNo($action, $question, $action);

        return $next;
    }

    /** Clear an armed confirm without acting. */
    private function disarm(): self
    {
        $next = clone $this;
        $next->pending = null;

        return $next;
    }

    /** Clear the confirm and enter the busy state (a confirmed action fired). */
    private function disarmAndWork(): self
    {
        $next = clone $this;
        $next->pending = null;
        $next->busy = true;

        return $next;
    }

    /** Enter the busy (in-flight) state. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;

        return $next;
    }

    /** Open (or re-open for a refresh) the candidates sub-view in its loading state. */
    private function openingCandidates(): self
    {
        $next = clone $this;
        $next->candidatesOpen = true;
        $next->candidatesLoaded = false;
        $next->candidatesError = null;
        $next->candidates = [];
        $next->candidatesSelected = 0;

        return $next;
    }

    /** Close the candidates sub-view back to the panels, discarding its view state. */
    private function closingCandidates(): self
    {
        $next = clone $this;
        $next->candidatesOpen = false;
        $next->candidatesLoaded = false;
        $next->candidatesError = null;
        $next->candidates = [];
        $next->candidatesSelected = 0;

        return $next;
    }

    /** @param list<PortForwardCandidate> $candidates */
    private function withCandidates(array $candidates): self
    {
        $next = clone $this;
        $next->candidates = $candidates;
        $next->candidatesLoaded = true;
        $next->candidatesError = null;
        $next->candidatesSelected = $candidates === [] ? 0 : min($this->candidatesSelected, count($candidates) - 1);

        return $next;
    }

    private function withCandidatesError(string $error): self
    {
        $next = clone $this;
        $next->candidatesError = $error;
        $next->candidatesLoaded = false;

        return $next;
    }

    /** Move the candidates cursor by $delta, clamped into range (same instance when unchanged). */
    private function scrollCandidates(int $delta): self
    {
        $count = count($this->candidates);
        if ($count === 0) {
            return $this;
        }
        $selected = max(0, min($count - 1, $this->candidatesSelected + $delta));
        if ($selected === $this->candidatesSelected) {
            return $this;
        }
        $next = clone $this;
        $next->candidatesSelected = $selected;

        return $next;
    }

    /**
     * Handle a keypress while the pairing wizard is active. When the wizard is
     * in WAITING_FOR_URL phase, Esc cancels the wizard and Enter submits the
     * buffered hub URL. Any other key appends to the URL buffer.
     *
     * @return array{self, ?\Closure}
     */
    private function handlePairingWizardKey(KeyMsg $msg): array
    {
        if ($this->wizard->isWaitingForUrl()) {
            if ($msg->type === KeyType::Escape) {
                return [$this->cancelPairingWizard(), null];
            }
            if ($msg->type === KeyType::Enter) {
                // A request is already in flight for this attempt; a second Enter must not
                // dispatch a duplicate claim the screen would then have to reconcile.
                if ($this->busy || $this->actionBusy) {
                    return [$this, null];
                }
                $url = trim($this->wizard->inputBuffer());
                if ($url === '') {
                    // Empty URL — stay in the wizard, no-op.
                    return [$this, null];
                }

                if (!AdminHubClient::isTransportOperatorUrl($url)) {
                    // Local refusal (S-cadmin-011 fix round): a URL that is
                    // not a web transport at all could only ever come back as
                    // the server's 400, so it never leaves the client. The
                    // wizard STAYS open on its URL prompt with the buffer
                    // intact — the plugins/webhook recovery shape — so the
                    // operator fixes the scheme instead of pressing `p`
                    // again and retyping.
                    return [
                        $this,
                        Cmd::send(ShowToastMsg::error(AdminHubClient::INVALID_URL_WARNING)),
                    ];
                }

                if (!AdminHubClient::isSecureOperatorUrl($url)) {
                    // http:// is sendable here — the server's pairing policy
                    // accepts cleartext (HubUrlPolicy::isHttpScheme; the hub's
                    // documented default is http://localhost) — so the belt
                    // warns and sends rather than refusing (S-cadmin-011 fix
                    // round: the https-only arm blocked the estate's default
                    // local hub URL).
                    return [
                        $this->working()->withAction(),
                        Cmd::batch(
                            Cmd::send(ShowToastMsg::warning(AdminHubClient::PLAINTEXT_URL_WARNING)),
                            $this->hubPairingRequestCmd($url, $this->pairingAttempt),
                        ),
                    ];
                }

                return [$this->working()->withAction(), $this->hubPairingRequestCmd($url, $this->pairingAttempt)];
            }
            if ($msg->type === KeyType::Char) {
                return [$this->wizardAppendChar($msg->rune), null];
            }

            return [$this, null];
        }

        // In any other wizard phase (SHOWING_CODE, POLLING), only Esc
        // is accepted — it cancels the wizard and returns to idle.
        if ($msg->type === KeyType::Escape) {
            return [$this->cancelPairingWizard(), null];
        }

        return [$this, null];
    }

    /** Start the pairing wizard — user presses `p` on an unpaired hub. */
    private function startPairingWizard(): self
    {
        $next = clone $this;
        $next->pairingAttempt = ++self::$pairingSequence;
        $next->pairingPoll = null;
        $next->wizard = PairingWizard::waitingForUrl();

        return $next;
    }

    /**
     * Cancel the pairing wizard (Esc during any wizard phase). The busy flag belongs to
     * the pairing request while the wizard is open, so it is cleared with it; the bumped
     * attempt makes any request or poll still in flight stale, and dropping the poll
     * here is what cancels its armed timer — the Program reconciles the subscription
     * away the moment this model becomes the live one [review console-admin-030].
     */
    private function cancelPairingWizard(): self
    {
        $next = clone $this;
        $next->pairingAttempt = ++self::$pairingSequence;
        $next->pairingPoll = null;
        $next->busy = false;
        $next->actionBusy = false;
        $next->wizard = PairingWizard::idle();

        return $next;
    }

    /** Append a character to the wizard's URL input buffer. */
    private function wizardAppendChar(string $char): self
    {
        // Bound the buffer at input construction [review console-admin-051]:
        // once the cap is reached further runes are refused, so the buffer
        // never grows past the declared bound (the same clamp posture the
        // sugar-forms fields take via withCharLimit).
        if (mb_strlen($this->wizard->inputBuffer(), 'UTF-8') >= self::MAX_HUB_URL_CHARS) {
            return $this;
        }
        $next = clone $this;
        $next->wizard = $this->wizard->appendChar($char);

        return $next;
    }

    /**
     * Build the command for the hub pairing request (Enter was pressed with a
     * URL in the buffer). The closure only resolves to a Msg: on success a
     * HubPairingDoneMsg carrying the claim, on failure a HubPairingExpiredMsg
     * carrying the friendly reason. update() moves the wizard, never this
     * closure, because the screen this was built from is not the one the
     * program renders once the request has been dispatched. The attempt tags the
     * outcome so update() can drop it when the user has cancelled in the meantime.
     */
    private function hubPairingRequestCmd(string $hubUrl, int $attempt): \Closure
    {
        $hub = $this->hub;

        return Cmd::promise(static function () use ($hub, $hubUrl, $attempt): PromiseInterface {
            return $hub->hubPair($hubUrl)->then(
                static fn (array $result): Msg => new HubPairingDoneMsg(
                    $result['claimCode'],
                    $result['claimId'],
                    $hubUrl,
                    $attempt,
                ),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new HubPairingExpiredMsg($attempt, ExceptionSentences::sentence($e, 'admin-remote-access-screen'))
                ),
            );
        });
    }

    /**
     * Move the wizard to SHOWING_CODE with the claim details from a successful
     * request, arm the bounded poll as a subscription, and hand back the command
     * running its first attempt. The request is done here and the wizard captures
     * input from now on, so the busy flag set when Enter was pressed is cleared:
     * the poll must not leave the screen reading "Working…" after the user
     * cancels with Esc.
     *
     * @return array{self, \Closure}
     */
    private function withClaim(HubPairingDoneMsg $msg): array
    {
        $next = clone $this;
        $next->busy = false;
        $next->actionBusy = false;
        $next->wizard = PairingWizard::showingCode($msg->claimCode, $msg->claimId, $msg->hubUrl);
        $next->pairingPoll = Poll::until(
            'hub-pairing-poll',
            self::POLL_INTERVAL_SECONDS,
            self::MAX_POLLS,
            fn (int $remaining, \Closure $settle): Msg => $next->pairingAttemptCmd(
                $msg->claimId,
                $msg->hubUrl,
                $msg->attempt,
                $remaining,
                $settle,
            ),
        );

        return [$next, $next->pairingPoll->first()];
    }

    /**
     * One pairing-poll attempt, started by the {@see Poll} armed in withClaim():
     * either the periodic tick (after the 3-second gap) or the first() command
     * dispatched the moment the claim lands. The attempt always hands the
     * Program an AsyncCmd; its promise resolves to HubPairingPollDoneMsg on
     * success, HubPairingExpiredMsg on expiry, timeout or final network
     * failure, or null for "still pending / transient — try the next tick"
     * (null skips the dispatch). $remaining is the attempt budget left AFTER
     * this one, so the countdown the Poll carries is what ends the chain —
     * no recursion, no sleep timers nobody can cancel [review console-admin-030].
     * Every outcome carries the attempt, so a poll outliving a cancelled
     * wizard cannot close or toast over the one that replaced it.
     */
    private function pairingAttemptCmd(
        string $claimId,
        string $hubUrl,
        int $attempt,
        int $remaining,
        \Closure $settle,
    ): Msg {
        $hub = $this->hub;

        // Terminal and retry outcomes both travel as the AsyncCmd's resolution:
        // a Msg is dispatched (closing the wizard through update()), null skips
        // the dispatch and leaves the wizard polling. The screen captured by
        // this closure is a snapshot a resize may have replaced, so nothing
        // here moves the live model — only the dispatched message does.
        return new AsyncCmd($hub->hubPoll($claimId, $hubUrl)->then(
            static function (array $result) use ($hubUrl, $attempt, $remaining, $settle): ?Msg {
                // The answer has landed: release the in-flight slot so the
                // next tick may start (or the Poll may stop being declared).
                $settle();
                if ($result['paired']) {
                    return new HubPairingPollDoneMsg($result['serverId'] ?? '', $hubUrl, $attempt);
                }

                // Still pending — the next tick polls again; the spent budget
                // ends the chain with the timeout verdict.
                return $remaining <= 0
                    ? new HubPairingExpiredMsg($attempt, Lang::t('admin.remote_access.pairing_timeout'))
                    : null;
            },
            static function (\Throwable $e) use ($attempt, $remaining, $settle): ?Msg {
                $settle();
                // Checked first: AuthError is an ApiError subtype, so a 401 must be
                // escalated as a session loss before the claim-verdict arms can see it.
                if (self::isSessionExpired($e)) {
                    return self::sessionExpired();
                }

                if (self::isClaimExpiry($e)) {
                    return new HubPairingExpiredMsg($attempt, self::expiryReason($e));
                }

                // A 200 {success:false} envelope that POSITIVELY names the
                // machine `pending` verdict is the same outcome as
                // paired:false, so it spends a poll like one. An envelope
                // without the verdict falls through to the transient arm
                // below rather than being guessed at [review
                // console-admin-049 fix r1].
                if (self::isPendingAnswer($e)) {
                    return $remaining <= 0
                        ? new HubPairingExpiredMsg($attempt, Lang::t('admin.remote_access.pairing_timeout'))
                        : null;
                }

                // Transient failure (hub unreachable, etc.) — the next tick
                // retries; the final attempt surfaces the server's own sentence.
                return $remaining <= 0
                    ? new HubPairingExpiredMsg(
                        $attempt,
                        ExceptionSentences::sentence($e, 'admin-remote-access-screen'),
                    )
                    : null;
            },
        ));
    }

    /**
     * The claim is gone: recognised by the machine signals only — a 410 Gone
     * status, or a body that names the `expired` verdict in its structured
     * `status` member (forward-looking: the server's poll endpoint drops that
     * member when it re-emits the hub's answer, see CLAIM_VERDICT_EXPIRED).
     * The server's prose is display copy and never a branch condition [review
     * console-admin-049]: a locale change or a reworded sentence cannot flip
     * the branch. A prose-only expired answer therefore falls to the transient
     * path, whose final attempt surfaces the server's own sentence.
     */
    private static function isClaimExpiry(\Throwable $e): bool
    {
        return $e instanceof ApiError
            && ($e->statusCode === self::CLAIM_GONE_STATUS
                || ($e->body['status'] ?? null) === self::CLAIM_VERDICT_EXPIRED);
    }

    /**
     * The pending answer, positively: the 200 `{success:false}` envelope
     * (decode() raises it as an ApiError carrying the 200) naming the
     * `pending` verdict in its structured `status` member — forward-looking,
     * like CLAIM_VERDICT_EXPIRED, because the server's envelope carries only
     * prose today. A bare `{success:false}` is NOT guessed as pending [review
     * console-admin-049 fix r1]: the same shape is the server's expired answer,
     * so guessing there misdiagnoses a lapsed claim as a timeout. An envelope
     * without the machine verdict rides the transient path, which spends the
     * same bounded polls and ends by surfacing the server's sentence — a true
     * statement either way. Nothing here inspects the message.
     */
    private static function isPendingAnswer(\Throwable $e): bool
    {
        return $e instanceof ApiError
            && $e->statusCode === self::POLL_ENVELOPE_STATUS
            && ($e->body['success'] ?? null) === false
            && ($e->body['status'] ?? null) === self::CLAIM_VERDICT_PENDING;
    }

    /**
     * The server's own sentence when it sent one. A bare 410 has only the HTTP status
     * line as its message, so the literal stands in for it.
     */
    private static function expiryReason(\Throwable $e): string
    {
        if ($e instanceof ApiError && $e->statusCode === self::CLAIM_GONE_STATUS) {
            $serverSentence = $e->body['message'] ?? $e->body['error'] ?? null;
            if (!is_string($serverSentence) || $serverSentence === '') {
                return Lang::t('admin.remote_access.claim_expired');
            }
        }

        return ExceptionSentences::sentence($e, 'admin-remote-access-screen', Lang::t('admin.remote_access.claim_expired'));
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }

        $status = $this->status;
        if ($status === null) {
            return "\n  " . Lang::t('admin.remote_access.loading');
        }

        $lines = [''];
        foreach ($this->panelLines($status) as $line) {
            $lines[] = $line;
        }
        $lines[] = '';
        $lines[] = '  ' . $this->statusLine();

        return implode("\n", $lines);
    }

    /**
     * Render the four panels in order, each headed by its (optionally accented)
     * title and followed by its detail lines.
     *
     * @return list<string>
     */
    private function panelLines(RemoteAccessStatus $status): array
    {
        $out = [];
        foreach ($this->hubPanel($status) as $line) {
            $out[] = $line;
        }
        $out[] = '';
        foreach ($this->subdomainPanel($status) as $line) {
            $out[] = $line;
        }
        $out[] = '';
        foreach ($this->relayPanel($status) as $line) {
            $out[] = $line;
        }
        $out[] = '';
        foreach ($this->portForwardPanel($status) as $line) {
            $out[] = $line;
        }

        return $out;
    }

    /** @return list<string> */
    private function hubPanel(RemoteAccessStatus $status): array
    {
        $hub = $status->hub;
        $lines = [
            $this->panelTitle(self::PANEL_HUB, Lang::t('admin.remote_access.panel_hub'), Lang::t($hub->stateLabel())),
        ];
        if ($hub->paired) {
            $lines[] = Lang::t('admin.remote_access.label_server_id') . ($hub->serverId ?? '—');
            $lines[] = Lang::t('admin.remote_access.label_hub_url') . ($hub->hubUrl ?? '—');
            $lines[] = Lang::t('admin.remote_access.label_enrolled_at') . ($hub->enrolledAt ?? '—');
        } else {
            $lines[] = Lang::t('admin.remote_access.pair_hint');
        }

        return $lines;
    }

    /** @return list<string> */
    private function subdomainPanel(RemoteAccessStatus $status): array
    {
        $sub = $status->subdomain;
        $lines = [
            $this->panelTitle(self::PANEL_SUBDOMAIN, Lang::t('admin.remote_access.panel_subdomain'), Lang::t($sub->stateLabel())),
        ];
        if ($sub->claimed) {
            $lines[] = Lang::t('admin.remote_access.label_subdomain') . ($sub->subdomain ?? '—');
            $lines[] = '    FQDN:        ' . ($sub->fqdn ?? '—');
        } else {
            $lines[] = Lang::t('admin.remote_access.no_subdomain');
        }

        return $lines;
    }

    /** @return list<string> */
    private function relayPanel(RemoteAccessStatus $status): array
    {
        $relay = $status->relay;

        return [
            $this->panelTitle(self::PANEL_RELAY, Lang::t('admin.remote_access.panel_relay'), Lang::t($relay->stateLabel())),
            Lang::t('admin.remote_access.label_connected') . ($relay->connected ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no')),
            Lang::t('admin.remote_access.label_active') . ($relay->active ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no')),
            Lang::t('admin.remote_access.label_since') . ($relay->establishedAt ?? '—'),
        ];
    }

    /** @return list<string> */
    private function portForwardPanel(RemoteAccessStatus $status): array
    {
        $pf = $status->portForward;
        $lines = [
            $this->panelTitle(self::PANEL_PORTFORWARD, Lang::t('admin.remote_access.panel_portforward'), Lang::t($pf->stateLabel())),
        ];
        if ($pf->enabled) {
            $lines[] = Lang::t('admin.remote_access.label_method') . ($pf->method ?? '—');
            $lines[] = Lang::t('admin.remote_access.label_external_ip') . ($pf->externalIp ?? '—');
            $lines[] = Lang::t('admin.remote_access.label_port') . ($pf->externalPort !== null ? (string) $pf->externalPort : '—');
            $lines[] = Lang::t('admin.remote_access.label_hostname') . ($pf->hostname ?? '—');
        } else {
            $lines[] = Lang::t('admin.remote_access.portforward_disabled');
        }

        return $lines;
    }

    /**
     * The read-only candidates sub-view body: a loading / error / empty state, or a
     * windowed table of the discovered candidates (Hostname · IP · Port).
     */
    private function candidatesBody(): string
    {
        if (!$this->candidatesLoaded && $this->candidatesError === null) {
            return "\n  " . Lang::t('admin.remote_access.candidates_loading');
        }
        if ($this->candidatesError !== null) {
            return "\n  {$this->candidatesError}\n\n  " . Lang::t('admin.remote_access.retry_close_hint');
        }
        if ($this->candidates === []) {
            return "\n  " . Lang::t('admin.remote_access.no_candidates') . "\n\n  " . Lang::t('admin.remote_access.close_hint');
        }

        $rows = [];
        foreach ($this->candidates as $candidate) {
            $rows[] = [
                $candidate->hostname === '' ? '—' : $candidate->hostname,
                $candidate->externalIp === '' ? '—' : $candidate->externalIp,
                (string) $candidate->port,
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('admin.remote_access.col_hostname'), 'width' => 0],
            ['title' => 'IP', 'width' => 24],
            ['title' => Lang::t('admin.remote_access.col_port'), 'width' => 8, 'align' => 'right'],
        ], $rows, $this->candidatesSelected, $this->cols - 4, $this->candidatesViewportRows());

        return "\n" . $this->candidatesHeaderLine() . "\n" . $table;
    }

    private function candidatesHeaderLine(): string
    {
        $count = count($this->candidates);

        return $count === 1
            ? Lang::t('admin.remote_access.discovered_one')
            : Lang::t('admin.remote_access.discovered_many', ['count' => $count]);
    }

    private function candidatesViewportRows(): int
    {
        // The body holds the header line, then the table (header + rule = 2 extra
        // rows). Window the data rows to the body height less that chrome.
        return max(1, Chrome::bodyHeight($this->rows) - 3);
    }

    /** The panel header, marked with a ▸ caret when it is the selected panel. */
    private function panelTitle(int $panel, string $label, string $state): string
    {
        $caret = $panel === $this->panel ? '▸ ' : '  ';

        return $caret . $label . ' — ' . $state;
    }

    /** A line under the panels: the busy note, the wizard prompt, or a hint. */
    private function statusLine(): string
    {
        // The armed gate's question is NOT drawn here [phlix-console-admin-006]:
        // it rides the frame's status slot instead (see hint()), where one row is
        // always inside the viewport. Appended to this body stack it landed below
        // the fold on a short terminal while the gate still captured every key.
        if ($this->wizard->isWaitingForUrl()) {
            $prompt = Lang::t('admin.remote_access.hub_url_prompt') . $this->wizard->inputBuffer() . '_';

            // The prompt stays up while the claim request is in flight, so the Working note
            // rides beside it instead of being hidden behind the prompt.
            return ($this->busy || $this->actionBusy) ? $prompt . '   ' . Lang::t('admin.chrome.working') : $prompt;
        }
        if ($this->wizard->isPolling()) {
            return Lang::t('admin.remote_access.claim_code_line', ['code' => $this->wizard->claimCode()]);
        }
        if ($this->busy || $this->actionBusy) {
            return Lang::t('admin.chrome.working');
        }

        return Lang::t('admin.remote_access.panel_action_line', ['panel' => $this->panelName()]);
    }

    private function panelName(): string
    {
        return match ($this->panel) {
            self::PANEL_HUB => Lang::t('admin.remote_access.panel_hub'),
            self::PANEL_SUBDOMAIN => Lang::t('admin.remote_access.panel_subdomain'),
            self::PANEL_RELAY => Lang::t('admin.remote_access.panel_relay'),
            self::PANEL_PORTFORWARD => Lang::t('admin.remote_access.panel_portforward'),
            default => '',
        };
    }

    /** The frame hint reflects the selected panel's available actions. */
    private function hint(): string
    {
        $status = $this->status;
        if ($status === null || $this->error !== null) {
            return 'r  refresh      Esc  back';
        }
        // [phlix-console-admin-006] The armed gate's question rides the frame's
        // status slot, not the body stack: the status leaf is one row that is
        // always inside the viewport, while the body below the four panels can
        // push the question past the fold on a short terminal — keys were
        // captured with nothing on screen to confirm. prompt() is the canonical
        // consequence → instruction grammar, and the (y/n) suffix it carries
        // stands in for the old `y confirm n cancel` key leg; Chrome::fitHint
        // then keeps whole words at both ends of the row, so the sentence's
        // head and the suffix survive an elision at narrow widths.
        if ($this->pending !== null) {
            return $this->pending->prompt();
        }

        return $this->panelActionHint($status) . '      ↑↓  panel      r  refresh      Esc  back';
    }

    private function panelActionHint(RemoteAccessStatus $status): string
    {
        return match ($this->panel) {
            self::PANEL_HUB => $status->hub->paired ? 'u  unenroll' : 'p  pair',
            self::PANEL_SUBDOMAIN => $status->subdomain->claimed ? 'x  release' : 'c  claim',
            self::PANEL_RELAY => 'e  enable      d  disable      p  ping',
            self::PANEL_PORTFORWARD => 'e  enable      d  disable      c  candidates',
            default => '',
        };
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.remote');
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

    public function status(): ?RemoteAccessStatus
    {
        return $this->status;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    /**
     * The live pairing-poll subscription VO, or null when none is armed. Its
     * {@see Poll::remaining()} is the live attempt budget the timer decrements
     * — it drives the chain's terminal timeout verdict and is pinned by
     * PollTest. It is deliberately NOT painted as a UI countdown: a pending
     * tick's AsyncCmd resolves to null, which the Program's AsyncCmd arm
     * dispatches nothing for and repaints nothing on, so a rendered figure
     * would sit frozen at the value it held when the claim landed — the exact
     * stale-countdown illusion [review console-admin-030] retired, just with a
     * live source behind it. Making it animate would require a per-tick
     * dispatch, which the seat's "per-tick Msg family retired" bullet forbids.
     * The r1 screen-level `pairingPollRemaining()` accessor was dead for this
     * reason (no view seat, no test) and is dropped [review console-admin-030
     * r1 minor].
     */
    public function pairingPoll(): ?Poll
    {
        return $this->pairingPoll;
    }

    public function selectedPanel(): int
    {
        return $this->panel;
    }

    public function pendingConfirm(): ?string
    {
        return $this->pending?->label;
    }

    public function isCandidatesOpen(): bool
    {
        return $this->candidatesOpen;
    }

    public function isCandidatesLoaded(): bool
    {
        return $this->candidatesLoaded;
    }

    public function candidatesError(): ?string
    {
        return $this->candidatesError;
    }

    /** @return list<PortForwardCandidate> */
    public function candidatesList(): array
    {
        return $this->candidates;
    }

    public function candidatesSelectedIndex(): int
    {
        return $this->candidatesSelected;
    }
}
