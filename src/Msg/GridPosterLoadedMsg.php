<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A grid cell's poster finished rendering; attach it to the card at $index.
 *
 * The optional $generation tags the poster with the fetch generation its
 * producer dispatched it under, so a screen mid-supersession (a new query
 * applied while this load was in flight) can refuse the stale art instead of
 * painting it onto a fresh card [phlix-console-screens-025]. Producers that
 * do not track generations leave it null; consumers treat untagged messages
 * as current (the LibraryFailedMsg doctrine).
 */
final readonly class GridPosterLoadedMsg implements Msg
{
    public function __construct(
        public int $index,
        public string $marker,
        public ?int $imageId = null,
        public ?string $digest = null,
        public ?int $generation = null,
    ) {
    }
}
