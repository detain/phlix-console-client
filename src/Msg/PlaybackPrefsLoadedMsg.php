<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The server's playback preferences arrived — the
 * {subtitle_mode, preferred_audio_language, preferred_subtitle_language} map
 * read from the `users/me/settings` response's `settings` envelope. The
 * PlayerScreen arms captions (and biases the default subtitle pick) from it;
 * an empty map is the honest nothing-to-honor arm: a fetch failure or a
 * settings shape without the keys leaves the historic default/first fallback
 * completely unchanged. [phlix-console-once-031, S-console-once-24]
 */
final readonly class PlaybackPrefsLoadedMsg implements Msg
{
    /** @param array<string,string|null> $prefs */
    public function __construct(
        public array $prefs,
    ) {
    }
}
