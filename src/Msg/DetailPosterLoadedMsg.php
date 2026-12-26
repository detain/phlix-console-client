<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The detail screen's hero poster finished rendering to ANSI, with overlay
 * imageId and window digest if in pixel-graphics mode.
 *
 * The DetailScreen hero arm consumes all three [review console-msg-002]: on an
 * overlay terminal it embeds the live placement named by `$imageId` (a marker
 * block sized to the hero slot, per .claude/rules/poster-placement-modes.md)
 * and keeps `$digest` as the release key; inline modes paint `$marker` as the
 * poster text and leave the pair null.
 *
 * Stamped with the requested `mediaId` [review console-msg-001]: the App
 * routes resolved messages to the TOP screen, so the handler compares this
 * id against its own — exactly the DetailLoadedMsg/RatingsLoadedMsg law —
 * and a hero that resolved for a different stacked screen is dropped.
 */
final readonly class DetailPosterLoadedMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public string $marker,
        public ?int $imageId = null,
        public ?string $digest = null,
    ) {
    }
}
