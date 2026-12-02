<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The fullscreen image fetch/decode for the photo currently shown in the
 * {@see \Phlix\Console\Screen\PhotoViewerScreen} failed permanently
 * (phlix-console-screens-056).
 *
 * Carries the load `$generation` it was armed under, mirroring
 * {@see PhotoImageLoadedMsg}: a failure resolved for a superseded photo/size is
 * dropped rather than noticed over the current one. The screen turns it into a
 * distinct "cannot display" state so a broken photo no longer wears the same dim
 * placeholder as one still arriving.
 */
final readonly class PhotoImageFailedMsg implements Msg
{
    public function __construct(
        public int $generation,
    ) {
    }
}
