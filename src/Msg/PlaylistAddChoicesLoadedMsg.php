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
 * Library titles loaded for the membership screen's add picker.
 *
 * [S-console-once-14c] — the picker is fed by GET /api/v1/media scoped to the
 * playlist's own library; an empty list is still a resolved load (the screen
 * renders the honest empty notice rather than a stuck picker).
 */
final readonly class PlaylistAddChoicesLoadedMsg implements Msg
{
    /**
     * @param list<MediaItem> $items
     */
    public function __construct(
        public array $items,
    ) {
    }
}
