<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Carries the media-item id whose watch-history row the server accepted
 * removing (DELETE /api/v1/users/me/history/{mediaItemId}).
 *
 * Plain value object per docs/dev/client-console.md Step 2: the
 * filter-and-clamp policy is applied screen-side by
 * WatchHistoryScreen::withRemoved().
 */
final readonly class HistoryRemoveDoneMsg implements Msg
{
    public function __construct(
        public string $mediaItemId,
    ) {
    }
}
