<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A title has been added to the playlist by a real membership call.
 *
 * [S-console-once-14c] — carries only the title name for the toast; the
 * members themselves re-read from the server afterwards, so the screen never
 * claims a shape the server did not confirm.
 */
final readonly class PlaylistItemAddedMsg implements Msg
{
    public function __construct(
        public string $name,
    ) {
    }
}
