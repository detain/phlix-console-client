<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The slow heartbeat of the position-vs-walltime stall watch [finding
 * console-playback-039, S-playback-032]. The frame pump is self-sustaining
 * only while the inner player advances, so a stream that stalls mid-playback
 * (the vendor's stalled decoder fill, which answers null and reads as
 * end-of-stream) leaves the screen with no further frame ticks to sample.
 * This one-second probe keeps comparing the frozen playhead against the
 * wall clock until the picture moves again — the same law {@see
 * \Phlix\Console\Screen\PlayerScreen::trackStall()} runs on every live
 * pump tick, given a clock that survives the pump's death.
 */
final readonly class StallProbeMsg implements Msg
{
}
