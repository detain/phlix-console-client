<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A transport action (pause / resume / stop) succeeded — the
 * {@see \Phlix\Console\Screen\CastScreen} adopts the new `$state` reported by the
 * backend (an empty string when the backend returned none).
 *
 * Grammar exception [S-msg-13]: keeps its Done/Failed pair with
 * {@see CastActionFailedMsg} intact, and the separate {@see CastStartedMsg}
 * stage marker stays as-is; allowlisted in the S-msg-18 catalog harness
 * grammar arm.
 */
final readonly class CastActionDoneMsg implements Msg
{
    public function __construct(
        public string $state,
    ) {
    }
}
