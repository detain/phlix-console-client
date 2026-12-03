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
}
