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
 * Carries the result of a shuffle-play request.
 *
 * The payload is the typed {@see ShuffleResult} DTO parsed at the API
 * boundary (ShuffleResult::fromArray), never a raw wire array: a degraded
 * server response cannot make a screen's success handler fatal on a
 * missing key — the DTO totalises it (empty list + 'shuffle' default).
 */
final readonly class ShufflePlayMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public ShuffleResult $result,
    ) {
    }
}
