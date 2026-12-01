<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * An accept/reject share action succeeded. Carries an app-supplied sentence
 * to toast, never raw server prose; server text must pass Coerce::str/Sanitize
 * at the DTO boundary. The screen refetches the list after applying this.
 */
final readonly class SharedWithMeActionDoneMsg implements Msg
{
    public function __construct(
        public string $message,
    ) {
    }
}
