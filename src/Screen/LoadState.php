<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

/**
 * The single load-state machine for content screens [S-screens-45, CON-39]:
 * a first fetch is in flight, it either lands or fails with a one-line
 * sentence, and a failed load is never also "still loading". Before this
 * concern the list screens each carried byte-identical copies of the property
 * pair and the three transitions below; the clone lives here once now.
 *
 * Composing the trait gives the host `$loading`/`$error` (satisfying
 * {@see RetriesFailedLoad}'s host contract on its own) plus the canonical
 * transitions. {@see withError()} records the failed-load sentence and ends
 * the wait; {@see isLoading()} gates the App shimmer and keeps an error off
 * the skeleton permanently - while a sentence is on screen the body is the
 * error panel, never a spinner.
 *
 * Hosts that store the same state with opposite polarity (`$loaded`) or that
 * must reset screen-local mode flags alongside the error are the follow-up
 * legs [S-screens-45b/45c]; composing this trait next to such a host would
 * fatal on the duplicate property, so that adoption is one sweep per screen.
 */
trait LoadState
{
    /** True while the first fetch is in flight; the App shimmer ticks only then. */
    private bool $loading = true;

    /** One-line failed-load sentence, or null while the state is healthy. */
    private ?string $error = null;

    /**
     * End the first-load wait, recording the failed-load sentence (null only
     * clears the sentence; the wait is over either way). 'r' retries through
     * {@see RetriesFailedLoad}, which re-arms `$loading` explicitly.
     */
    public function withError(?string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loading = false;

        return $next;
    }

    public function isLoading(): bool
    {
        return $this->loading && $this->error === null;
    }

    public function error(): ?string
    {
        return $this->error;
    }
}
