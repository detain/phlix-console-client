<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

/**
 * The one grid-art teardown arm for the poster-composing screens
 * [phlix-console-client__screens::S-screens-041, finding console-screens-043].
 *
 * A grid screen owns image-layer placements through its digest map. Before this
 * concern only DetailScreen released anything on leave, and even its Esc arm
 * cleared no map — so whenever the App popped or replaced a COVERED loading
 * screen (a drill-down buried by the palette, a stack swap on server switch),
 * its tracked posters stayed pinned in the shared {@see \Phlix\Console\Media\PosterLoader}
 * layer for the rest of the process. The App side of the law already exists:
 * {@see App::popScreen()} tears down a popped {@see Teardownable} frame and
 * {@see App::releaseTeardownables()} walks the whole stack on quit and on stack
 * replace. This trait is the screen side it was waiting for — composing it makes
 * every exit door (own Esc, App pop, quit, stack replace) release the session's
 * art through the one teardown the App drives.
 *
 * The latch is the second half, the PlayerScreen idiom (finding
 * console-playback-029): {@see artTornDown()} gates update(), so a fetch that
 * was already in flight when the screen was torn down is DROPPED rather than
 * re-recording its digest into the map the teardown just cleared — the leak a
 * bare release could not close, since the poster arms write the map through
 * {@see GridSweep::recordDigest()} with no torn-down check.
 *
 * The release itself is the host's: a grid sweep's digests live in
 * {@see ReleasesSweepArt} (the five screens whose art hangs off a
 * <tt>$sweep</tt>); Browse's rail-keyed map and Detail's hero + child grid
 * override {@see releaseGridArt()} directly. The latch, the Teardownable arm
 * and the update() gate stay here, single-sourced.
 */
trait ReleasesGridArt
{
    private bool $gridArtTornDown = false;

    /**
     * Release this screen's whole poster session and latch it dead. Idempotent —
     * the App's quit walk may call it again after the screen's own Esc arm ran.
     */
    public function teardown(): void
    {
        if ($this->gridArtTornDown) {
            return;
        }
        $this->gridArtTornDown = true;

        $this->releaseGridArt();
    }

    /**
     * Whether {@see teardown()} has already run — the update() arm every composing
     * screen checks first, so a late fetch result cannot mutate a dying frame.
     */
    protected function artTornDown(): bool
    {
        return $this->gridArtTornDown;
    }

    /**
     * Release every placement this screen's session still tracks. Host-specific
     * by design: see {@see ReleasesSweepArt} for the grid-sweep body.
     */
    abstract protected function releaseGridArt(): void;
}
