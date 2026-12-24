<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

/**
 * The shuffle-play mode reported by the server for a shuffle request.
 *
 * Backed values mirror the two documented members of the `mode` field of the
 * `POST /api/v1/shuffle` response (see {@see \Phlix\Console\Api\Dto\ShuffleResult}):
 * 'shuffle' when a container's children were shuffled and queued, 'single'
 * when a leaf item was played as itself. Introduced with the message-name
 * grammar arm [S-msg-13] to constrain the shuffle result carrier's mode to a
 * total set instead of a free-form string.
 */
enum ShufflePlayMode: string
{
    case Shuffle = 'shuffle';
    case Single = 'single';

    /**
     * Boundary parse of a wire mode string into the total enum: an
     * unrecognised value falls back to {@see self::Shuffle}, mirroring the
     * same default {@see \Phlix\Console\Api\Dto\ShuffleResult::fromArray()}
     * applies to a missing key, so the shuffle carrier's $mode is never a
     * stray string that escaped the documented set. The fallback never
     * happens dark: one error_log line names the unknown value — the TUI
     * keeps playing (it must not fail closed) while the log surface records
     * the wire surprise [S-msg-16].
     */
    public static function fromWire(string $mode): self
    {
        $parsed = self::tryFrom($mode);
        if ($parsed === null) {
            error_log('phlix-console: unrecognized shuffle play mode on the wire: ' . $mode);

            return self::Shuffle;
        }

        return $parsed;
    }
}
