<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;
use SugarCraft\Video\Player;

/**
 * The sugar-video {@see Player} for the requested item has been built (the stream
 * probed, the decoder opened) and is ready to start. Delivered to the
 * {@see \Phlix\Console\Screen\PlayerScreen}, which begins playback.
 *
 * Grammar exception [S-msg-13]: forms a cross-stem pair with
 * {@see PlayerPrepareFailedMsg} (Ready / PrepareFailed) — renaming either
 * arm would split it; allowlisted in the S-msg-18 catalog harness grammar arm.
 */
final readonly class PlayerReadyMsg implements Msg
{
    public function __construct(
        public Player $player,
    ) {
    }
}
