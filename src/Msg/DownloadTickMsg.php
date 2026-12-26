<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A render-loop sample tick for the {@see \Phlix\Console\Screen\DetailScreen}
 * download in flight. [step S-console-once-16]
 *
 * Carries the media id and the `$generation` of the transfer it was armed under.
 * A tick whose stamps no longer match the screen's live download (a terminal
 * landed, the id changed, or a newer press re-took the chain) is dropped, so
 * a stale tick chain dies on its own. Deliberately not one of the deleted
 * progress-carrier msgs: it carries no bytes of its own — the screen samples
 * the live counter when the tick arrives, keeping the byte reporting on the
 * render loop's schedule rather than the stream's.
 */
final readonly class DownloadTickMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public int $generation,
    ) {
    }
}
