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
 */
final readonly class DetailPosterLoadedMsg implements Msg
{
    public function __construct(
        public string $marker,
        public ?int $imageId = null,
        public ?string $digest = null,
    ) {
    }
}
