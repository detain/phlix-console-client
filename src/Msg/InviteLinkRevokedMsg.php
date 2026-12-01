<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * An invite link was revoked — the screen drops the row from its list.
 */
final readonly class InviteLinkRevokedMsg implements Msg
{
}
