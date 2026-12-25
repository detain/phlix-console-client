<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminServerRestartDoneMsg;
use Phlix\Console\Msg\AdminServerRestartFailedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Style\Style;

/**
 * The admin Server Restart screen: triggers a graceful worker reload and
 * confirms it through the server's own ack.
 *
 * ACK-BEFORE-SIGNAL (`AdminRestartController.php:38-41`): the server flushes
 * the JSON ack to the socket BEFORE the deferred SIGUSR2 cycles the worker
 * handling this very request, and the master never dies — the connection
 * therefore stays valid across the reload and the ack IS the completion
 * signal.
 *
 * There is deliberately NO status panel and NO post-restart poll: the
 * pre-S405 init/poll rode `/api/v1/admin/server/status`, a rail the server
 * never registered, so the old poll could only ever burn 10×2s of timers and
 * then fail. The deferred SIGUSR2 re-forks workers while the master survives;
 * a resolved restart promise means the reload is scheduled and underway, which
 * is everything the client can truthfully know.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * ack + flags are private mutable view state set via clone-mutate (the
 * established screen idiom).
 */
final class AdminServerRestartScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TranslatesAuthErrors;
    use HostsConfirmGate;

    // A rejected word names the expected token, not the instruction repeated
    // back as an error [review phlix-console-admin-029]; the confirm/mismatch
    // pair now rides the admin.restart.* catalog keys with the quoted token as
    // the {key}/{word} parameter so every locale keeps the fixed app word
    // [review phlix-console-admin-004].
    // Glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection
    // law); disclosed in scripts/check-i18n-hardcoded.php ratchet keeps.
    private const HINT = 'r  restart server      q/Esc  back';

    /** The server's ack message once the restart resolves ('' never; null = no ack yet). */
    private ?string $ack = null;
    private ?string $error = null;
    private bool $restarting = false;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    /**
     * No startup fetch: the screen shows static guidance until the operator
     * acts (the pre-S405 init polled a rail that never existed server-side).
     */
    public function init(): ?\Closure
    {
        return null;
    }

    private function restartCmd(): \Closure
    {
        // Cmd::promise wraps the chain as an AsyncCmd (a Msg); a bare closure
        // returning the promise would be handed to the Program, dispatched as a
        // Msg, and TypeError inside the future-tick queue — killing the client
        // the moment the operator confirms the restart [phlix-console-admin-001].
        return Cmd::promise(function (): \React\Promise\PromiseInterface {
            return $this->admin->restartServer()->then(
                static fn (string $message): Msg => new AdminServerRestartDoneMsg($message),
                static function (\Throwable $e): \React\Promise\PromiseInterface {
                    return \React\Promise\resolve(
                        self::expiredOr(
                            $e,
                            new AdminServerRestartFailedMsg(Lang::t('admin.restart.failed') . ' ' . ExceptionSentences::sentence($e, 'admin-server-restart-screen'))
                        ),
                    );
                },
            );
        });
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
        if ($msg instanceof AdminServerRestartDoneMsg) {
            return [$this->withDone($msg->message), null];
        }
        if ($msg instanceof AdminServerRestartFailedMsg) {
            return [$this->withError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(Lang::t('admin.restart.title'), $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // The armed gate owns the keys [S-cadmin-009 precedence law]: the gate
        // is consulted BEFORE this screen's own bindings, so Escape while armed
        // routes to the gate's cancel arm — the cancel is the path, not a belt
        // (the old back-nav-first posture was the drift console-admin-014
        // cites). [review phlix-console-admin-024] the Enter/Char arms this
        // screen hand-rolled (M-CONSOLE-65 modifier guard, the ten-codepoint
        // M-CONSOLE-67 cap) now live in ConfirmGate; the screen keeps the
        // toast disclosure.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (): array => $this->fireRestart(),
                onCancel: fn (): array => [$this->withPending(null), null],
                onTyped: fn (ConfirmGate $next): array => [$this->withPending($next), null],
                onMismatch: fn (ConfirmGate $cleared): array => [
                    $this->withPending($cleared),
                    Cmd::send(ShowToastMsg::error(Lang::t('admin.restart.mismatch', ['word' => "'restart'"]))),
                ],
            );

            return $handled ?? [$this, null];
        }

        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->handleRestart();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleRestart(): array
    {
        if ($this->restarting) {
            return [$this, null];
        }

        // First 'r' press - arm the typed-confirm gate (word 'restart' is fixed
        // app text [review phlix-console-admin-004]; ten-codepoint cap [M-CONSOLE-67]).
        return [$this->withPending(ConfirmGate::typedEnter(
            'restart',
            Lang::t('admin.restart.consequence'),
            null,
            'restart',
            codepointBudget: 10,
        )), null];
    }

    /** @return array{self, ?\Closure} */
    private function fireRestart(): array
    {
        $next = clone $this;
        $next->pending = null;
        $next->restarting = true;
        $next->error = null;
        $next->ack = null;

        return [$next, $this->restartCmd()];
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->pending !== null) {
            // Canonical confirm grammar: consequence -> instruction -> live
            // echo [review phlix-console-admin-029]; the quoted word is bolded
            // through the {key} parameter at render time [S-admin-31b].
            $instruction = Lang::t('admin.restart.confirm', ['key' => Style::new()->bold()->render("'restart'")]);

            return "\n  " . Lang::t('admin.restart.consequence') . "\n\n  " . $instruction . ' ' . $this->pending->typed;
        }
        if ($this->restarting || $this->ack !== null) {
            $ack = $this->ack ?? Lang::t('admin.restart.signal_sent');
            $block = "\n  {$ack}\n\n  " . Lang::t('admin.restart.accepted')
                . "\n\n  " . Lang::t('admin.restart.esc_close');

            // [review console-admin-026 / QA-003] $ack is the RAW server ack
            // sentence echoed onto its own body line — unbounded wire text.
            // clampLine fits every leg of the block, so the two fixed hint
            // lines below it survive whole while the ack loses only its tail.
            return Chrome::clampLine($block, $this->cols);
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }

        $accent = Style::new()->bold();
        $lines = [
            '',
            '  ' . Lang::t('admin.restart.press_r', ['key' => $accent->render('r')]),
            '  ' . Lang::t('admin.restart.consequence'),
            '  ' . Lang::t('admin.restart.reload_note'),
        ];

        return implode("\n", $lines);
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    private function withDone(string $message): self
    {
        $next = clone $this;
        $next->ack = $message;
        $next->error = null;
        $next->restarting = false;
        $next->pending = null;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->restarting = false;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.restart');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function error(): ?string
    {
        return $this->error;
    }

    public function isConfirming(): bool
    {
        return $this->pending !== null;
    }

    public function isRestarting(): bool
    {
        return $this->restarting;
    }
}
