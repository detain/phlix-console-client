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
 *
 * `pageOffset`/`pageIndex` locate the current episode inside the season
 * paging the hunt walked — the page offset it resolved on plus the index
 * within that page [S-playback-022]. An advance seeds the next player's hunt
 * from these instead of re-walking the season from zero; both are null when
 * the hunt did not locate the episode (exhausted season or bound hit).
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
        public ?int $pageOffset = null,
        public ?int $pageIndex = null,
    ) {
    }
}
