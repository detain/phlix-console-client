<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Curated sentence for a refused history clear; the gate is already spent,
 * so the list re-appears under the error line and `r` retries the read.
 */
final readonly class HistoryClearFailedMsg implements Msg
{
    public function __construct(
        public string $reason,
    ) {
    }
}
