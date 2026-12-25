<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The duplicate groups failed to load.
 *
 * `$seq` is the fetch attempt token [phlix-console-admin-025]: an arrival
 * whose token is not the screen's live one is a superseded refetch's failure
 * and may not idle the merge-busy arm.
 */
final readonly class AdminDuplicatesFailedMsg implements Msg
{
    public function __construct(
        public string $message,
        public int $seq = 0,
    ) {
    }
}
