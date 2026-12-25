<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A duplicate-merge failed (non-auth) [phlix-console-admin-008]. The transient
 * toast alone left the stale list rendered as live between the toast and the
 * next refetch, so the screen also records this sentence as its in-panel
 * failure state; the handler keeps the toast for the operator's eye.
 */
final readonly class AdminMergeFailedMsg implements Msg
{
    public function __construct(
        public string $message,
    ) {
    }
}
