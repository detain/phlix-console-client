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
 * Handoff contract: this message is a one-shot transfer of the live Player
 * instance to the screen being pushed on top — never cloned, buffered, or
 * replayed. The PlayerScreen arms the build (from init(), the transcode
 * fallback, or a quality-switch rebuild) and the App routes async results to
 * the top screen only; the promise behind the build resolves exactly once, so
 * each build emits exactly one Ready. onReady() adopts the instance it carries
 * as the screen's inner player — the auto-play key and any deferred resize
 * flow through the Player's own update, not through a re-delivery of this
 * message — and a later rebuild spawns a fresh Player with a Ready of its own.
 * Nothing holds the instance for a second consumer: a cloned or queued Player
 * would fork the live decoder subprocess it owns.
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
