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
 * The kind routes the push: 'media' (the default) opens the title's
 * DetailScreen; 'playlist'/'collection' open the playlist membership screen
 * fed by GET /api/v1/collections/{id} — the same server entity reached from
 * either list screen [S-console-once-14].
 */
final readonly class OpenDetailMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public string $name,
        public string $kind = 'media',
    ) {
    }
}
