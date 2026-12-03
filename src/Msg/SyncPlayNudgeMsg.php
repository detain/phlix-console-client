<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A directed SyncPlay nudge (SPEC §4.2, finding phlix-console-once-039,
 * step S-console-once-32): the server unicast this member a
 * rate-limited correction — "a NUDGE, never a seek" — and the already
 * normalized/clamped play-rate arrives here for the screen to record,
 * surface, and fold into drift math.
 */
final readonly class SyncPlayNudgeMsg implements Msg
{
    public function __construct(
        public float $rate,
    ) {
    }
}
