<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Playback was denied because the stream limit (concurrent streams) has been reached.
 * The user should stop another stream before continuing.
 *
 * Constant-sentence denial [S-msg-020, finding console-msg-021]: the
 * classification is the whole payload — the sentence never varies and
 * {@see \Phlix\Console\Screen\PlayerScreen} already knows the key, so this
 * carrier holds no prose field and the screen renders
 * Lang::t('player.stream_limit_denied') at the arm.
 */
final readonly class StreamLimitExceededMsg implements Msg
{
}
