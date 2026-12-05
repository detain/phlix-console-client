<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

/**
 * Systemic busy-release: a second flag for MUTATIONS in flight, kept apart
 * from the host's `$busy` fetch flag [review phlix-console-admin-013].
 *
 * Before this split every list-load handler cleared `$busy`, so pressing `r`
 * (checked before the busy gate) while a destructive action was still in
 * flight released single-flight protection: a second arm could fire and race
 * the pending mutation. Now `$busy` tracks fetches only and `$actionBusy`
 * tracks dispatched actions; load handlers touching `$busy` can no longer
 * release an action, the input gate blocks on either flag, and only the
 * action's own Done/Failed handlers (or an explicit wizard release) clear
 * `$actionBusy`.
 *
 * The host declares `private bool $busy`; mutations travel three states:
 * `working()->withAction()` at dispatch (busy covers the result fetch,
 * action-busy covers the mutation), `actionLanded()` when the response
 * arrives and the refetch takes over, `actionSettled()` when the action
 * fails or completes straight into a quiet screen.
 */
trait TracksActionBusy
{
    /** @var bool A mutation is in flight (dispatched, not yet answered). */
    private bool $actionBusy = false;

    /**
     * Mark that a mutation has been dispatched on top of the state the
     * caller already built (its `working()` set the fetch-busy flag).
     */
    private function withAction(): self
    {
        $next = clone $this;
        $next->actionBusy = true;

        return $next;
    }

    /**
     * The action's response arrived; its refetch is now the in-flight part.
     * Busy stays set (the load handlers release it), action-busy drops.
     */
    private function actionLanded(): self
    {
        $next = clone $this;
        $next->busy = true;
        $next->actionBusy = false;

        return $next;
    }

    /**
     * The action settled without a refetch (failed, or completed into a
     * quiet screen): both flags down.
     */
    private function actionSettled(): self
    {
        $next = clone $this;
        $next->busy = false;
        $next->actionBusy = false;

        return $next;
    }
}
