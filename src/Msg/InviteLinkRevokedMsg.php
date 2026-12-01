<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * An invite link was revoked — the screen toasts and re-reads the list
 * from the server.
 */
final readonly class InviteLinkRevokedMsg implements Msg
{
}
