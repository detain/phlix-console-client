<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A grid fetch failed (non-auth); the receiving screen shows the reason.
 *
 * [review console__screens-019] the failure carries the $generation it was
 * requested under (untagged = pre-generation producer, always current) so a
 * superseded query's failure can never paint over a newer query's state, and
 * the $window it covers so a scroll-time failure can rewind the screen's
 * dedup range instead of leaving a permanent hole in the results.
 */
final readonly class LibraryFailedMsg implements Msg
{
    /**
     * @param array{0: int, 1: int}|null $window inclusive [start, end] of the
     *                                        requested range that failed (null when the producer
     *                                        does not tag windows)
     */
    public function __construct(
        public string $reason,
        public ?int $generation = null,
        public ?array $window = null,
    ) {
    }
}
