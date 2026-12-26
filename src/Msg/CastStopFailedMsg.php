<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The explicit `x` stop POST failed — the device may still be streaming, so
 * the {@see \Phlix\Console\Screen\CastScreen} keeps Transport and the
 * device-live affordance and toasts the reason
 * [finding console-playback-054].
 *
 * Grammar: pairs with {@see CastStopDoneMsg}; the Done/Failed shape follows
 * the sibling {@see CastActionDoneMsg}/{@see CastActionFailedMsg} family.
 */
final readonly class CastStopFailedMsg implements Msg
{
    public function __construct(
        public string $reason,
    ) {
    }
}
