<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The server accepted a full watch-history clear
 * (DELETE /api/v1/users/me/history). The screen answers by re-issuing the
 * list fetch rather than blanking from local knowledge alone.
 */
final readonly class HistoryClearDoneMsg implements Msg
{
}
