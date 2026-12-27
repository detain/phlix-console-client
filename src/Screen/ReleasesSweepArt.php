<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Media\PosterLoader;

/**
 * The grid-sweep release body of {@see ReleasesGridArt} — the one teardown
 * shared by the five screens whose poster art hangs off a {@see GridSweep}
 * named <tt>$sweep</tt>: Books, Library, PhotoAlbum, Photos, Search
 * [phlix-console-client__screens::S-screens-041].
 *
 * Requires the using class to define:
 *  - private readonly PosterLoader $posters
 *  - private GridSweep $sweep
 */
trait ReleasesSweepArt
{
    use ReleasesGridArt;

    /**
     * Release every placement the grid sweep tracks, then empty the map with
     * them: a stale digest maps to nothing in the loader, so clearing keeps a
     * late keep-set from pinning art this screen no longer owns
     * [phlix-console-screens-026 law, applied to the exit path].
     */
    protected function releaseGridArt(): void
    {
        foreach ($this->sweep->allDigests() as $digest) {
            $this->posters->release($digest);
        }

        $this->sweep = $this->sweep->withoutAllDigests();
    }
}
