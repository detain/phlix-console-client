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
 * Most-watched items have been loaded from the API for the BrowseScreen.
 *
 * Carries the load `$generation` it was fetched under [phlix-console-screens-013]:
 * two rapid 'R' presses (or a page issued just before a refresh) leave both
 * fetches in flight, and only the newest answer may paint the rail — a
 * straggler of a superseded fetch is refused whole by the screen. The tag is
 * a required, non-nullable int per the [phlix-console-msg-008] fail-open law:
 * an optional tag is a tag that quietly stops being stamped.
 */
final readonly class BrowseMostWatchedLoadedMsg implements Msg
{
    /**
     * @param list<MediaItem> $items
     */
    public function __construct(
        public array $items,
        public int $generation,
    ) {
    }
}
