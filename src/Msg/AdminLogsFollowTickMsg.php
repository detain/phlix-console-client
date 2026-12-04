<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A follow-mode refresh tick for the {@see \Phlix\Console\Screen\AdminLogsScreen}.
 * Carries the follow-generation `$epoch` it was armed under; a tick whose epoch
 * no longer matches the screen's current follow epoch (follow was toggled off,
 * re-toggled, or the chain was superseded) is dropped, so a stale follow chain
 * dies instead of hammering the logs endpoint forever [finding 051].
 */
final readonly class AdminLogsFollowTickMsg implements Msg
{
    public function __construct(
        public int $epoch,
    ) {
    }
}
