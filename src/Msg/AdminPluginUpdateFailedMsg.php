<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Plugin update settings failed to load.
 *
 * `$seq` is the fetch attempt token [phlix-console-admin-025]: a superseded
 * attempt's failure may not idle the busy flag a live mutation set.
 */
final readonly class AdminPluginUpdateFailedMsg implements Msg
{
    public function __construct(
        public string $message,
        public int $seq = 0,
    ) {
    }
}
