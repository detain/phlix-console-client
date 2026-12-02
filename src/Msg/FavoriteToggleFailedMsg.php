<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The favorite toggle API call failed; reverts the optimistic update
 * and signals the App to show a toast.
 *
 * Carries the originating item's id like its success twin: the App routes
 * resolved messages to the TOP screen, so a stacked DetailScreen (pushed via
 * More Like This while this fetch was in flight) must be able to recognize —
 * and drop — a failure that belongs to a sibling screen below it.
 */
final readonly class FavoriteToggleFailedMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public string $reason,
    ) {
    }
}
