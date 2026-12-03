<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Building the player failed (e.g. no local ffmpeg, or the probe errored). The
 * {@see \Phlix\Console\Screen\PlayerScreen} shows the reason instead of a frame.
 *
 * Grammar exception [S-msg-13]: forms a cross-stem pair with
 * {@see PlayerReadyMsg} (Ready / PrepareFailed) — renaming either arm
 * would split it; allowlisted in the S-msg-18 catalog harness grammar arm.
 */
final readonly class PlayerPrepareFailedMsg implements Msg
{
    public function __construct(
        public string $reason,
    ) {
    }
}
