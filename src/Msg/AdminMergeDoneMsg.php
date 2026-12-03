<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A duplicate-merge succeeded — carries the server's moved/deleted counts to
 * toast; the screen refetches the groups afterwards so the merged-away ids
 * can never be armed again [phlix-console-admin-047].
 */
final readonly class AdminMergeDoneMsg implements Msg
{
    public function __construct(
        public int $moved,
        public int $deleted,
    ) {
    }
}
