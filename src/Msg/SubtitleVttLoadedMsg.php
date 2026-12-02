<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;
use SugarCraft\Video\Subtitle\WebVtt;

/**
 * The chosen subtitle track has been fetched + parsed (or null when the item has
 * no usable text track / the tracks fetch failed). The
 * {@see \Phlix\Console\Screen\PlayerScreen} shows its active cue while captions
 * are on. Load errors never ride on this message: the fetch chain surfaces them
 * as a ShowToastMsg directly.
 */
final readonly class SubtitleVttLoadedMsg implements Msg
{
    public function __construct(
        public ?WebVtt $captions = null,
    ) {
    }
}
