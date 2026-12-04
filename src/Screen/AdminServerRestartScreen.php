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
use Phlix\Console\Msg\AdminServerRestartDoneMsg;
use Phlix\Console\Msg\AdminServerRestartFailedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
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

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const RESTART_FAILED = 'Server restart failed.';
    private const RESTART_CONFIRM = "Type 'restart' and press Enter to confirm";
    // A rejected word names the expected token, not the instruction repeated
    // back as an error [review phlix-console-admin-029].
    private const RESTART_MISMATCH = "That didn't match 'restart'. Nothing was done.";
    private const HINT = 'r  restart server      q/Esc  back';

    /** The server's ack message once the restart resolves ('' never; null = no ack yet). */
    private ?string $ack = null;
    private ?string $error = null;
    private bool $confirming = false;
    private bool $restarting = false;
    /** The characters typed during restart confirmation. */
    private string $typed = '';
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
                        $e instanceof AuthError
                            ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                            : new AdminServerRestartFailedMsg(self::RESTART_FAILED . ' ' . ExceptionSentences::sentence($e, 'admin-server-restart-screen')),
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
        return Chrome::frame('Admin · Server Restart', $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // During confirmation, handle all keys via typed-confirm handler
        if ($this->confirming) {
            return $this->handleConfirmKey($msg);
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

        // First 'r' press - enter confirmation mode
        return [$this->withConfirming(), null];
    }

    /** @return array{self, ?\Closure} */
    private function handleConfirmKey(KeyMsg $msg): array
    {
        // Escape cancels confirmation
        if ($msg->type === KeyType::Escape) {
            return [$this->withConfirming(false)->withTyped(''), null];
        }

        // Enter submits the typed confirmation
        if ($msg->type === KeyType::Enter) {
            if ($this->typed === 'restart') {
                $next = clone $this;
                $next->confirming = false;
                $next->restarting = true;
                $next->error = null;
                $next->ack = null;

                return [$next, $this->restartCmd()];
            }

            return [$this->withTyped(''), Cmd::send(ShowToastMsg::error(self::RESTART_MISMATCH))];
        }

        // Accumulate character input (up to 10 codepoints — M-CONSOLE-67).
        // Modifier-free typing only [review console__tuispec, M-CONSOLE-65 / CONSOLIDATED M16]:
        // ctrl/alt combos carry commands, not text.
        if ($msg->type === KeyType::Char && mb_strlen($this->typed, 'UTF-8') < 10 && !$msg->ctrl && !$msg->alt) {
            return [$this->withTyped($this->typed . $msg->rune), null];
        }

        return [$this, null];
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->confirming) {
            // Canonical confirm grammar: consequence -> instruction -> live
            // echo [review phlix-console-admin-029]; the word is bolded at
            // render time, the const keeps its source literal.
            $instruction = str_replace("'restart'", Style::new()->bold()->render("'restart'"), self::RESTART_CONFIRM);

            return "\n  This will interrupt all active streams.\n\n  {$instruction} {$this->typed}";
        }
        if ($this->restarting || $this->ack !== null) {
            $ack = $this->ack ?? 'Restart signal sent.';

            return "\n  {$ack}\n\n  The restart was accepted; the service is briefly unavailable as it reloads; this console stays connected.\n\n  Press Esc to close this screen.";
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  Press r to retry.";
        }

        $accent = Style::new()->bold();
        $lines = [
            '',
            '  ' . $accent->render('Press r') . ' to restart the server.',
            '  This will interrupt all active streams.',
            '  The reload waits for in-flight requests to finish; the service is briefly unavailable.',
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
        $next->confirming = false;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->restarting = false;

        return $next;
    }

    private function withConfirming(bool $confirming = true): self
    {
        $next = clone $this;
        $next->confirming = $confirming;

        return $next;
    }

    private function withTyped(string $typed): self
    {
        $next = clone $this;
        $next->typed = $typed;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return 'Server Restart';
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
        return $this->confirming;
    }

    public function isRestarting(): bool
    {
        return $this->restarting;
    }
}
