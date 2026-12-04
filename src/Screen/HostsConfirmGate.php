<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Ui\ConfirmGate;

/**
 * The armed Ui/ConfirmGate slot and its clone-mutate copy, held once instead
 * of per-screen (S-admin-18b r1 fix, the M-CONSOLE-37 shape for the gate).
 *
 * The migration left byte-identical pendingAction()/withPending() copies on
 * every gate screen; here they are single-sourced. The bodies of
 * pendingAction() and withPending() are verbatim from the screens — only
 * their location changed. cancelPending() deliberately DELEGATES to
 * withPending(null) rather than repeating the old clone-then-clear copy: the
 * byte-verbatim form is the pinned {@see \Phlix\Console\Tests\Unit\Screen\ScreenConcernSingleSourceTest}
 * pair still held by AdminBackupScreen/AdminUsersScreen, and the trait must
 * not grow that family past its pin (it collapses the five non-pinned copies
 * onto a distinct body instead — same observable clear, one definition).
 * A screen `use`s this trait when it holds its armed confirm in a
 * private ?ConfirmGate $pending field, exactly as each copy did before;
 * {@see GateBusyStates} layers the busy/error rotations on top of it.
 * Drift is pinned by
 * {@see \Phlix\Console\Tests\Unit\Screen\ScreenConcernSingleSourceTest}.
 */
trait HostsConfirmGate
{
    /** The armed confirm gate, or null when nothing is pending. */
    private ?ConfirmGate $pending = null;

    /** The armed confirm gate for hint/status rendering, or null. */
    public function pendingAction(): ?ConfirmGate
    {
        return $this->pending;
    }

    /** Swap in a new immutable version of the armed confirm (typed-word growth). */
    private function withPending(?ConfirmGate $pending): self
    {
        $next = clone $this;
        $next->pending = $pending;

        return $next;
    }

    /** Disarm the pending confirm: nothing was done. */
    private function cancelPending(): self
    {
        return $this->withPending(null);
    }
}
