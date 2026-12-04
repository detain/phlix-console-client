<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Carries the media-item id the server accepted removing from favorites
 * (DELETE /api/v1/media/{id}/favorite) while browsing the Favorites list.
 */
final readonly class FavoriteRemoveDoneMsg implements Msg
{
    public function __construct(
        public string $mediaItemId,
    ) {
    }
}
