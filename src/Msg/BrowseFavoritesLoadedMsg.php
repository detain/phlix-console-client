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
 * Favorites items have been loaded from the API for the BrowseScreen.
 *
 * Grammar exception [S-msg-13]: stays paired with {@see FavoritesLoadedMsg} —
 * both Loaded carriers are live with distinct consumers, so neither collapses;
 * allowlisted in the S-msg-18 catalog harness grammar arm.
 */
final readonly class BrowseFavoritesLoadedMsg implements Msg
{
    /**
     * @param list<MediaItem> $items
     */
    public function __construct(
        public array $items,
    ) {
    }
}
