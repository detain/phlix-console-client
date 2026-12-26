<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Open an item's detail screen — the App pushes a DetailScreen onto the stack.
 * Carries the id (the screen fetches the full detail) plus the already-known
 * name so the header reads correctly during the brief load.
 *
 * The kind routes the push: {@see DetailEntityKind::Media} (the default)
 * opens the title's DetailScreen; Playlist/Collection open the playlist
 * membership screen fed by GET /api/v1/collections/{id} — the same server
 * entity reached from either list screen [S-console-once-14]. The
 * discriminator is enum-backed [S-msg-007]: the routing word is the total
 * set {@see DetailEntityKind}, so a container id can no longer be spelled
 * as a stray string that escapes the App's exhaustive match into the
 * media-detail fetch.
 */
final readonly class OpenDetailMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public string $name,
        public DetailEntityKind $kind = DetailEntityKind::Media,
    ) {
    }
}
