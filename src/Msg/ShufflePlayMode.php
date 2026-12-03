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
     * stray string that escaped the documented set.
     */
    public static function fromWire(string $mode): self
    {
        return self::tryFrom($mode) ?? self::Shuffle;
    }
}
