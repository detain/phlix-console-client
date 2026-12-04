<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Signal fired after a subtitle is successfully downloaded, so listening
 * screens (e.g. PlayerScreen) can refresh their available subtitle track list.
 *
 * Produced by the DetailScreen subtitle candidate picker [S-console-once-15]
 * when the POST /subtitles/download round-trip resolves; the player's arm
 * invalidates its cached caption fetch so the next `c` press re-queries the
 * now-larger track list.
 */
final readonly class SubtitleDownloadedMsg implements Msg
{
    public function __construct(
        /** The media item the subtitle was downloaded for. */
        public string $mediaId,
    ) {
    }
}
