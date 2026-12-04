<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Room context changed (queue/chat/typing/group-list frame arrived) - the
 * player re-reads the service context getters and repaints the overlay
 * [finding phlix-console-once-034].
 */
final readonly class SyncPlayRoomContextMsg implements Msg
{
}
