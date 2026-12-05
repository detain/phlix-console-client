<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A sign-in session was revoked (the server's 204) — the screen toasts
 * success and re-reads the server's list rather than guessing the new state.
 */
final readonly class DeviceSessionRevokedMsg implements Msg
{
}
