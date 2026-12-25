<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A follow-mode poll on the {@see \Phlix\Console\Screen\AdminLogsScreen}
 * settled without data (non-auth failure) [phlix-console-admin-022].
 *
 * This is chain CONTROL, not a failure-text envelope: the failed poll is
 * best-effort — the last-good view stays on screen and nothing is rendered
 * from this msg — so it deliberately carries no `message` and does not wear
 * the Loaded/Failed pairing grammar; its sibling is AdminLogsFollowTickMsg.
 * Its whole job is the settle path: the screen re-arms the next tick when it
 * lands (under the live epoch only), so one dropped request cannot strand
 * the follow chain [finding 051] while the serial re-arm keeps slow polls
 * from stacking [phlix-console-admin-022].
 */
final readonly class AdminLogsFollowRetryMsg implements Msg
{
    public function __construct(
        public int $epoch,
    ) {
    }
}
