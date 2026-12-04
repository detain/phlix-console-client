<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

/**
 * The busy/error/refresh rotations of a gate-carrying screen, composed on
 * {@see HostsConfirmGate}'s disarms instead of re-typing the pending clear
 * (S-admin-18b r1 fix: the migration copied these bodies onto Plugins and
 * UserProfiles; both were byte-clones of the pinned AdminBackupScreen /
 * AdminUsersScreen copies, and re-hosting the verbatim text in a trait would
 * push those pinned two-member families past their census — so each body
 * here is the same observable mutation sequence expressed once, via
 * cancelPending(), on a distinct token stream).
 *
 * A screen `use`s this trait together with HostsConfirmGate when it rotates
 * a plain bool $busy, a ?string $error and a bool $loaded while a confirm
 * gate or a list fetch is in flight. Drift is pinned by
 * {@see \Phlix\Console\Tests\Unit\Screen\ScreenConcernSingleSourceTest}.
 */
trait GateBusyStates
{
    /** Leave the busy state (after a failed action) without touching the list. */
    private function idle(): self
    {
        $next = $this->cancelPending();
        $next->busy = false;

        return $next;
    }

    /** Enter the busy (in-flight) state, clearing any armed confirm. */
    private function working(): self
    {
        $next = $this->cancelPending();
        $next->busy = true;

        return $next;
    }

    /** Fail a load: show the error, force a retry, and drop any armed confirm. */
    private function withError(string $error): self
    {
        $next = $this->cancelPending();
        $next->error = $error;
        $next->loaded = false;
        $next->busy = false;

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = $this->cancelPending();
        $next->loaded = false;
        $next->error = null;

        return [$next, $next->fetchCmd()];
    }
}
