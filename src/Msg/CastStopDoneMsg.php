<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The explicit `x` stop POST settled successfully — only now does the
 * {@see \Phlix\Console\Screen\CastScreen} demote to the picker and retire the
 * live-session badge; the old arm flipped the badge before the round-trip
 * landed, so a failed stop showed a released device that was still streaming
 * [finding console-playback-054].
 *
 * A bare marker: its classification is its whole payload, the shape
 * adjudicated for prose-free carriers in the msg-property-names law
 * [S-msg-020].
 */
final readonly class CastStopDoneMsg implements Msg
{
}
