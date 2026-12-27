<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A playlist was created through the console's `n` flow
 * [S-console-once-14b]. The name rides along for the toast; the list
 * itself is re-read from the server, never appended locally.
 */
final readonly class PlaylistCreateDoneMsg implements Msg
{
    public function __construct(
        public string $name,
    ) {
    }
}
