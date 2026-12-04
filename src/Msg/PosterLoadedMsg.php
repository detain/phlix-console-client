<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A poster finished rendering; carries the ANSI marker, overlay imageId, and
 * the digest used to track the image in the ImageLayer for releaseAllExcept.
 */
final readonly class PosterLoadedMsg implements Msg
{
    public function __construct(
        public string $railId,
        public string $cardId,
        public string $marker,
        public ?int $imageId = null,
        public ?string $digest = null,
    ) {
    }
}
