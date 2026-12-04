<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Curated sentence for a refused history-row removal; the list stays as it
 * is (the row may still exist server-side, so nothing is dropped locally).
 */
final readonly class HistoryRemoveFailedMsg implements Msg
{
    public function __construct(
        public string $reason,
    ) {
    }
}
