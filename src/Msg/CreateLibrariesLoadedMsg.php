<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The library list for the playlist-creation flow has loaded
 * [S-console-once-14b]. Only the screen whose create flow is in its
 * loading phase consumes it; a late response after a cancel is dropped.
 */
final readonly class CreateLibrariesLoadedMsg implements Msg
{
    /**
     * @param list<array{id: string, name: string}> $libraries
     */
    public function __construct(
        public array $libraries,
    ) {
    }
}
