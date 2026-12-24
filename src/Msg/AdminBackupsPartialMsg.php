<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Admin\Backup;
use SugarCraft\Core\Msg;

/**
 * The backup list arrived but the schedule leg of the fetch was rejected —
 * the AdminBackupScreen keeps the table and surfaces the message inline on
 * the schedule line instead of blanking the list [review console-admin-012].
 */
final readonly class AdminBackupsPartialMsg implements Msg
{
    /** @param list<Backup> $backups */
    public function __construct(
        public array $backups,
        public string $message,
    ) {
    }
}
