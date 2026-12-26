<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Trickplay;
use SugarCraft\Core\Msg;

/**
 * The item's trickplay (sprite-preview) data arrived (from
 * `/media/{id}/trickplay`). The {@see \Phlix\Console\Screen\PlayerScreen}
 * uses the sprite + timeline URLs to render thumbnail previews during scrub.
 * Optional — a fetch failure simply leaves the player without scrub previews.
 *
 * Stamped with the requested `mediaId` [review console-msg-009]: the App
 * routes resolved messages to the TOP screen, so a player that advanced to
 * the next episode while this fetch was in flight drops a pair that resolved
 * for the item it left — exactly the hero-poster guard law [S-msg-001].
 */
final readonly class TrickplayLoadedMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public Trickplay $trickplay,
    ) {
    }
}
