<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * User rating API call failed; reverts the optimistic update and shows a toast.
 *
 * Carries the originating item's id like the toggle-failure family: the App
 * routes resolved messages to the TOP screen, so a stacked DetailScreen must
 * drop a failure that belongs to a sibling screen below it, never revert its
 * own pending snapshot against it.
 */
final readonly class RatingSetFailedMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public string $reason,
    ) {
    }
}
