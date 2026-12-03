<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The user's playlists have been loaded for the add-to-playlist picker.
 */
final readonly class PlaylistChoicesLoadedMsg implements Msg
{
    /**
     * @param list<array{id: string, name: string, library_id?: string}> $playlists
     */
    public function __construct(
        public array $playlists,
    ) {
    }
}
