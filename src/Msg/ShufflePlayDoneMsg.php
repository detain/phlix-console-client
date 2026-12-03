<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\ShuffleResult;
use SugarCraft\Core\Msg;

/**
 * Carries the result of a shuffle-play request (a Done-carrying result
 * per the message-name grammar [S-msg-13]).
 *
 * The payload is the typed {@see ShuffleResult} DTO parsed at the API
 * boundary (ShuffleResult::fromArray), never a raw wire array: a degraded
 * server response cannot make a screen's success handler fatal on a
 * missing key — the DTO totalises it (empty list + 'shuffle' default).
 * The mode is constrained to the backed {@see ShufflePlayMode} enum
 * (the two documented server values) rather than a free-form string;
 * emitter sites pass it via ShufflePlayMode::fromWire().
 */
final readonly class ShufflePlayDoneMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public ShuffleResult $result,
        public ShufflePlayMode $mode,
    ) {
    }
}
