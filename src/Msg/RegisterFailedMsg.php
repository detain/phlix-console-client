<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Registration failed with a user-friendly error message.
 *
 * Grammar exception [S-msg-13]: keeps its Succeeded/Failed pair with
 * {@see RegisterSucceededMsg}; collapsing only one arm would split the stems —
 * allowlisted in the S-msg-18 catalog harness grammar arm.
 */
final readonly class RegisterFailedMsg implements Msg
{
    public function __construct(
        public string $reason,
    ) {
    }
}
