<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Signals that a parental-controls mutation completed, carrying the
 * toast-ready server sentence as `$reason`, for
 * {@see \Phlix\Console\Screen\ParentalControlsScreen}.
 */
final readonly class ParentalActionDoneMsg implements Msg
{
    public function __construct(public string $reason)
    {
    }
}
