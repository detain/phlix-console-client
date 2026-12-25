<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

/**
 * Shared 'r' retry arm for content screens whose failed-load hint publishes
 * "r  retry" [CON-44]: clears the error, flips the screen back to loading and
 * re-runs its init() fetch. The host declares `$error` and `$loading` -
 * canonically by composing {@see LoadState}, which owns both.
 *
 * The tuple contract, pinned [S-screens-054]: retryLoad() is a coin flip
 * only to a reader who takes init() for a screen factory. It is not - every
 * host declares `init(): \Closure`, the fetch command itself. Element 0 is
 * the re-initialized screen: the fresh clone with the error cleared and the
 * wait re-armed, which hosts return verbatim from their 'r' arm and the
 * framework installs as the next state. Element 1 is that init() command,
 * dispatched to refill the reset screen. Nothing is discarded - the reset
 * object is what the screen becomes.
 */
trait RetriesFailedLoad
{
    /**
     * In-flight latch [phlix-console-admin-041]: while a fetch is already
     * outstanding the retry key is inert — double-tapping 'r' used to
     * re-dispatch init() on every press and stack requests. Hosts keep their
     * own error-gated arms; the latch covers the hosts whose 'r' arm fires
     * from any non-modal state.
     *
     * @return array{self, ?\Closure}
     */
    private function retryLoad(): array
    {
        if ($this->loading) {
            return [$this, null];
        }

        $next = clone $this;
        $next->error = null;
        $next->loading = true;

        return [$next, $this->init()];
    }
}
