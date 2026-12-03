<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\AuthUser;
use SugarCraft\Core\Msg;

/**
 * Registration succeeded and the new user is now authenticated.
 *
 * Grammar exception [S-msg-13]: keeps its Succeeded/Failed pair with
 * {@see RegisterFailedMsg}; collapsing only one arm would split the stems —
 * allowlisted in the S-msg-18 catalog harness grammar arm.
 */
final readonly class RegisterSucceededMsg implements Msg
{
    public function __construct(
        public AuthUser $user,
    ) {
    }
}
