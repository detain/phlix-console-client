<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The trickplay fetch failed silently — the player carries on without scrub
 * previews. No user-visible error; the scrubber remains usable without
 * thumbnail strips.
 *
 * Names the failed item via `mediaId` [review console-msg-009]: the failure
 * belongs to the item whose sprites were asked for, and the App routes
 * resolved messages to the TOP screen — so the player's guard compares this
 * id against its own before absorbing a miss that was really about the
 * episode the viewer already advanced past.
 */
final readonly class TrickplayFailedMsg implements Msg
{
    public function __construct(
        public string $mediaId,
    ) {
    }
}
