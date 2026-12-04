<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The Settings form was submitted with a (validated) theme WIRE VALUE and
 * photo-slideshow interval. The wire value is the canonical built-in/catalogue
 * id, or — the never-clobber arm — a server plugin slug the catalogue could not
 * show, preserved verbatim so the save round-trips untouched instead of
 * overwriting the user's choice with a built-in. [phlix-console-once-026,
 * S-console-once-19] The App persists them, applies the theme LIVE, and pops
 * back to the previous screen.
 */
final readonly class SettingsSavedMsg implements Msg
{
    public function __construct(
        public string $themeId,
        public int $slideshowInterval,
    ) {
    }
}
