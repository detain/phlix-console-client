<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The BookDetailScreen's hero cover finished rendering to ANSI.
 *
 * Carries the overlay `imageId` + window `digest` the load resolved
 * (phlix-console-client__screens::S-screens-013): the digest is the release key
 * the screen keeps for the placement, so the consumer takes it from the message
 * instead of re-deriving it by scanning the image layer on every landing.
 * Inline modes leave both null and paint `$marker` as before.
 *
 * Stamped with the requested `mediaId` [review console-msg-001]: the handler
 * drops a cover whose id is not the book on show, the same stacked-screen
 * law the detail's hero arm follows.
 */
final readonly class BookDetailPosterLoadedMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public string $marker,
        public ?int $imageId = null,
        public ?string $digest = null,
    ) {
    }
}
