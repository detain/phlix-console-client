<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A step of the playlist-creation flow failed [S-console-once-14b].
 * The stage tells the screen whether to tear the flow down (the picker
 * never materialised) or walk back to the name field for a retry.
 */
final readonly class PlaylistCreateFailedMsg implements Msg
{
    public const STAGE_LIBRARIES = 'libraries';
    public const STAGE_CREATE = 'create';

    public function __construct(
        public string $message,
        public string $stage,
    ) {
    }
}
