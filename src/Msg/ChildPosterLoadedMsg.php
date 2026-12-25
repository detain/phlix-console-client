<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A child grid cell's poster finished rendering. Tagged with the owning
 * `parentId` (see {@see ChildrenLoadedMsg}) so a late poster can't be applied
 * to a different DetailScreen stacked above.
 *
 * Carries the same marker+imageId+digest triple as the hero path
 * ({@see DetailPosterLoadedMsg}): the window `digest` is the release key the
 * producer resolved at placement time [phlix-console-client__screens::S-screens-042],
 * so the screen records it in the sweep's keep-set without recomputing it
 * from the shared image layer.
 */
final readonly class ChildPosterLoadedMsg implements Msg
{
    public function __construct(
        public string $parentId,
        public int $index,
        public string $marker,
        public ?int $imageId = null,
        public ?string $digest = null,
    ) {
    }
}
