<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\MediaItem;
use SugarCraft\Core\Msg;

/**
 * The episode's sibling list (the season's episodes, ordered) arrived — the
 * player's up-next queue. `currentIndex` is where the playing episode sits, or
 * -1 if it wasn't found. Best-effort: absent/failed → no queue, no up-next.
 *
 * Stamped with the episode the hunt was run for (`mediaId`) [review
 * console-msg-009]: the App routes resolved messages to the TOP screen, so a
 * window hunted for a previous episode must not replace the advanced
 * player's own season row.
 */
final readonly class SiblingsLoadedMsg implements Msg
{
    /**
     * @param list<MediaItem> $siblings
     */
    public function __construct(
        public string $mediaId,
        public array $siblings,
        public int $currentIndex,
    ) {
    }
}
