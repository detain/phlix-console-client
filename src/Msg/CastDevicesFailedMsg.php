<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Device discovery failed — the {@see \Phlix\Console\Screen\CastScreen} shows the
 * error state with an `r` retry. (Discovery is per-backend fault-tolerant, so this
 * fires only on a TOTAL fan-out failure: every leg rejected, or the transport died
 * while the legs were being built. The line it carries is a failure line — the
 * "no devices found" placeholder stays reserved for an answering-but-empty
 * network [phlix-console-playback-033].)
 */
final readonly class CastDevicesFailedMsg implements Msg
{
    public function __construct(
        public string $message,
    ) {
    }
}
