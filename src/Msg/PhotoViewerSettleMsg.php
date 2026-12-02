<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A manual-paging settle timer fired for the {@see \Phlix\Console\Screen\PhotoViewerScreen}
 * (phlix-console-screens-062).
 *
 * Arrow-key repeats bump the load generation per intermediate slide; each keystroke
 * arms this tick instead of a fetch, and the screen loads only when a settle arrives
 * under the CURRENT generation — a burst of paging collapses into a single image +
 * EXIF load for the slide the user stopped on. Older timers are no-ops (the
 * SearchScreen / LibraryScreen debounce idiom, keyed by generation instead of a
 * keystroke sequence number).
 */
final readonly class PhotoViewerSettleMsg implements Msg
{
    public function __construct(
        public int $generation,
    ) {
    }
}
