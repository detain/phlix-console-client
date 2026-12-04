<?php

/**
 * Phlix — a Media Server for Plex clients, using PHP, MySQL, and Roku.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 *
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

/**
 * The busy rotation shared by the admin screens whose fetches show a spinner
 * without a confirmation gate. A host using this trait keeps the three states
 * the screen's drawing code and key handling read: whether its first load has
 * settled, whether a fetch or action is in flight, and why the last one
 * failed. {@see GateBusyStates} covers the screens that also arm a
 * confirmation; a failed fetch there has to disarm it, so its copies route
 * through cancelPending() and differ by that line. These hosts have nothing to
 * disarm, so their bodies were already identical to each other, and the
 * rotation moves here word for word rather than being typed again.
 * [phlix-console-screens-039] [S-screens-45c]
 *
 * The three properties and the shape of their transitions are documented on
 * {@see GateBusyStates}, which also owns the pin on the busy screens. Drift of
 * the shared copies is pinned by
 * {@see \Phlix\Console\Tests\Unit\Screen\ScreenConcernSingleSourceTest}.
 */
trait BusyRotationStates
{
    private bool $loaded = false;

    private bool $busy = false;

    private ?string $error = null;

    /**
     * Fail the load: show the error, stop being loaded and clear the spinner
     */
    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loaded = false;
        $next->busy = false;

        return $next;
    }

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function error(): ?string
    {
        return $this->error;
    }
}
