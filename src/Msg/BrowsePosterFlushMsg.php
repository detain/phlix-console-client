<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The Browse poster coalescing flush tick [phlix-console-client__screens::S-screens-016].
 *
 * BrowseScreen buffers arriving {@see PosterLoadedMsg}s instead of rebuilding a
 * rail per arrival; the FIRST arrival of a burst arms one of these via
 * {@see \SugarCraft\Core\Cmd::tick()} (the toastTicking law — a burst shares one
 * in-flight tick, later arrivals never stack a second). On receipt the screen
 * applies every buffered arrival in one pass, so a rail burst costs one state
 * rebuild and one repaint instead of O(arrivals) of each.
 */
final readonly class BrowsePosterFlushMsg implements Msg
{
}
