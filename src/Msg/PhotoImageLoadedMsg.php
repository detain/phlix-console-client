<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The fullscreen image for the photo currently shown in the
 * {@see \Phlix\Console\Screen\PhotoViewerScreen} finished rendering to ANSI.
 *
 * Carries the load `$generation` it was armed under: navigation, the EXIF
 * toggle (the image reloads at a narrower width) and a resize all bump the
 * generation, so an image resolved for a superseded photo/size is recognised as
 * stale and dropped rather than painted over the current one.
 *
 * Also carries the overlay `imageId` + content `digest` the load resolved
 * (phlix-console-screens-014): on an overlay-placement terminal the id names the
 * layer image the body must embed, and the digest is kept for placement
 * bookkeeping. Inline modes leave both null and paint `$marker` as before.
 */
final readonly class PhotoImageLoadedMsg implements Msg
{
    public function __construct(
        public int $generation,
        public string $marker,
        public ?int $imageId = null,
        public ?string $digest = null,
    ) {
    }
}
