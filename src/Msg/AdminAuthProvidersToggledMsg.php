<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * An auth-provider enable/disable landed — the AdminAuthProvidersScreen
 * re-issues the list GET for the authoritative rows instead of blanking the
 * table with an empty payload (the toggle reply carries no rows).
 */
final readonly class AdminAuthProvidersToggledMsg implements Msg
{
}
